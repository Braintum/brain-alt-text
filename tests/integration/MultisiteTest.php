<?php
/**
 * Separation of the sites of a network.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The tests look at the tables directly.

use BrainAltText\Attachment_Repository;
use BrainAltText\Installer;
use BrainAltText\Job_Repository;
use BrainAltText\Plugin;
use BrainAltText\Rate_Limiter;
use BrainAltText\Scheduler;
use BrainAltText\Settings;
use BrainAltText\Worker_Lock;
use BrainAltText\Worker_Status;

/**
 * Skipped unless WP_MULTISITE=1.
 */
class MultisiteTest extends TestCase {

	private static int $site = 0;

	private int $other = 0;

	/** Creates the second site with real tables, before the suite makes all new tables temporary. */
	public static function wpSetUpBeforeClass( $factory ): void {
		if ( is_multisite() ) {
			self::$site = $factory->blog->create();
			switch_to_blog( self::$site );
			self::assertTrue( Installer::install() );
			restore_current_blog();
		}
	}

	/** Deletes the site for real and checks that its tables are gone. */
	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		if ( self::$site ) {
			$like = $wpdb->esc_like( $wpdb->get_blog_prefix( self::$site ) . 'brain_alt_text_' ) . '%';
			self::assertCount( 2, $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ) );
			wp_delete_site( self::$site );
			self::assertCount( 0, $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) ) );
			self::assertTrue( Installer::install(), 'The main site keeps its tables.' );
		}
	}

	public function set_up(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs WP_MULTISITE=1.' );
		}
		parent::set_up();
		$this->other = self::$site;
	}

	/** Runs a callback on the other site. */
	private function there( callable $callback ) {
		switch_to_blog( $this->other );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	private function photo(): int {
		return $this->attach( 'tea.jpg', $this->image(), 'image/jpeg' );
	}

	private function make_due(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET available_at = '2020-01-01 00:00:00'", Installer::jobs_table() ) );
	}

	private function alt( int $id ): string {
		wp_cache_delete( $id, 'post_meta' );
		return (string) get_post_meta( $id, Attachment_Repository::META_ALT, true );
	}

	public function test_consent_of_one_site_does_not_count_for_another() {
		$this->approve( 'alpha', array( 'auto_uploads' => true ) );
		$this->other = self::factory()->blog->create();
		$this->there(
			function () {
				$this->assertFalse( ( new Settings() )->has_consent() );
				$id = $this->photo();
				$this->assertFalse( Installer::is_installed(), 'An unused site gets no tables.' );
				$this->assertWPError( ( new Plugin() )->reviews()->generate( $id ) );
				$this->assertSame( 0, ( new Plugin() )->worker()->run() );
			}
		);
		$this->assertSame( array(), Fake_State::$calls );
	}

	public function test_each_site_has_its_own_queue_limits_lock_and_pause() {
		$this->approve( 'alpha', array( 'auto_uploads' => true ) + array( 'max_requests_day' => 1 ) );
		$here  = $this->photo();
		$there = $this->there(
			function () {
				$this->approve( 'beta', array( 'auto_uploads' => true ) );
				$this->assertTrue( Installer::maybe_install() );
				$id = $this->photo();
				$this->make_due();
				return $id;
			}
		);
		$this->make_due();

		// The limit, lock and pause of this site must not affect the other one.
		$lock = new Worker_Lock();
		$this->assertTrue( $lock->acquire( 60 ) );
		$this->assertTrue( ( new Rate_Limiter( new Settings() ) )->reserve() );
		( new Worker_Status() )->set_paused( true );
		$this->there(
			function () use ( $there ) {
				$this->assertSame( 1, ( new Plugin() )->worker()->run() );
				$this->assertNotSame( '', $this->alt( $there ) );
				$this->assertSame( 1, ( new Rate_Limiter( new Settings() ) )->usage()['day'] );
			}
		);
		$this->assertSame( array(), Fake_State::calls_to( 'alpha' ) );
		$this->assertSame( '', $this->alt( $here ) );
		$this->assertSame( 'queued', ( new Job_Repository() )->find( $here )->status );
		$this->assertSame( 1, ( new Rate_Limiter( new Settings() ) )->usage()['day'] );
	}

	public function test_main_site_cannot_read_files_of_another_site() {
		$this->approve();
		$file = $this->there( fn() => get_attached_file( $this->photo() ) );
		$this->assertStringContainsString( '/sites/' . $this->other . '/', $file );
		$id = self::factory()->attachment->create_object( $file, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		update_attached_file( $id, $file );

		$result = ( new Plugin() )->reviews()->generate( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'brain_alt_text_file_outside_uploads', $result->get_error_code() );
		$this->assertSame( array(), Fake_State::$calls );
	}

	public function test_deactivation_leaves_other_sites_alone() {
		$this->approve();
		( new Job_Repository() )->enqueue( $this->photo(), 'bulk', 'auto_missing' );
		$this->there(
			function () {
				$this->approve();
				( new Job_Repository() )->enqueue( $this->photo(), 'bulk', 'auto_missing' );
				( new Plugin() )->queue()->wake();
				$this->assertNotFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
			}
		);
		Installer::deactivate();
		$this->there(
			function () {
				$this->assertNotFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
				$this->assertSame( 1, ( new Job_Repository() )->counts()['queued'] );
			}
		);
	}

	public function test_administrator_of_one_site_has_no_rights_on_another() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$here = $this->photo();
		$this->assertTrue( ( new Plugin() )->can_generate( $here ) );
		$this->there(
			function () {
				$id = $this->photo();
				$this->assertFalse( ( new Plugin() )->can_generate( $id ) );
				$this->assertFalse( Plugin::can_decide( $id ) );
				$this->assertFalse( current_user_can( 'manage_options' ) );
			}
		);
	}
}
