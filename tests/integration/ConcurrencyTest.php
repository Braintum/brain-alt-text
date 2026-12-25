<?php
/**
 * Real parallel processes on the test database.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The tests commit and look at the tables directly.

use BrainAltText\Attachment_Repository;
use BrainAltText\Installer;
use BrainAltText\Job_Repository;
use BrainAltText\Library_Run;
use BrainAltText\Settings;

class ConcurrencyTest extends TestCase {

	const PROCESSES = 6;

	/** @var int[] Committed attachments. */
	private array $committed = array();

	public function tear_down(): void {
		global $wpdb;
		foreach ( $this->committed as $id ) {
			wp_delete_attachment( $id, true );
		}
		// These tests commit, so clean up by hand.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::jobs_table() ) ); // phpcs:ignore WordPress.DB
		$this->reset_state();
		delete_option( Settings::OPTION );
		delete_option( 'brain_alt_text_worker' );
		_set_cron_array( array() );
		self::commit_transaction();
		parent::tear_down();
	}

	private function reset_state(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET usage_day = 0, day_count = 0, usage_minute = 0, minute_count = 0, lock_token = '', lock_until = 0, run_data = NULL, run_version = 0", Installer::state_table() ) ); // phpcs:ignore WordPress.DB
	}

	/** Starts all processes for the same moment and returns their results. */
	private function race( string $mode, int $id = 0 ): array {
		self::commit_transaction();
		$start     = (string) ( microtime( true ) + 2 );
		$processes = array();
		for ( $i = 0; $i < self::PROCESSES; $i++ ) {
			$pipes = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Test only: real processes are the point.
			$process     = proc_open(
				array( PHP_BINARY, dirname( __DIR__ ) . '/fixtures/race-process.php', $mode, $start, (string) $id, (string) $i ),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
			$processes[] = array( $process, $pipes );
		}

		$results = array();
		foreach ( $processes as list( $process, $pipes ) ) {
			$output = stream_get_contents( $pipes[1] );
			$errors = stream_get_contents( $pipes[2] );
			proc_close( $process );
			$this->assertStringContainsString( 'RESULT:', $output, $output . $errors );
			$results[] = json_decode( substr( $output, strpos( $output, 'RESULT:' ) + 7 ), true );
		}
		return $results;
	}

	public function test_parallel_requests_never_exceed_the_limit() {
		( new Settings() )->update(
			array(
				'max_requests_day'    => 17,
				'max_requests_minute' => 60,
			)
		);
		$this->assertSame( 17, array_sum( array_merge( ...$this->race( 'reserve' ) ) ) );
	}

	public function test_every_job_is_claimed_exactly_once() {
		$jobs = new Job_Repository();
		for ( $id = 1; $id <= 40; $id++ ) {
			$jobs->enqueue( $id, 'bulk', 'auto_missing', -10 );
		}
		$claimed = array_merge( ...$this->race( 'claim' ) );
		$this->assertSame( count( $claimed ), count( array_unique( $claimed ) ), 'No job was claimed twice.' );
		sort( $claimed );
		$this->assertSame( range( 1, 40 ), $claimed );
	}

	public function test_only_one_process_gets_the_worker_lock() {
		$this->assertSame( 1, array_sum( array_merge( ...$this->race( 'lock' ) ) ) );
	}

	private function photos( int $count ): array {
		for ( $i = 0; $i < $count; $i++ ) {
			$this->committed[] = $this->attach( "race$i.jpg", $this->image(), 'image/jpeg' );
		}
		return $this->committed;
	}

	/** Counts and confirms a run over images without files. */
	private function start_run( int $count, int $limit ): Library_Run {
		$this->approve( 'alpha', array( 'max_images_run' => $limit ) );
		for ( $i = 0; $i < $count; $i++ ) {
			$this->committed[] = self::factory()->attachment->create_object( "r$i.jpg", 0, array( 'post_mime_type' => 'image/jpeg' ) );
		}
		$run = new Library_Run( new Settings(), new Job_Repository(), new Attachment_Repository() );
		$this->assertTrue( $run->start_scan( false ) );
		$run->work( 30 );
		$this->assertSame( $count, $run->get()['counts']['candidates'] );
		$this->assertTrue( $run->start_queueing( $run->get()['id'] ) );
		return $run;
	}

	public function test_parallel_library_steps_respect_the_run_limit() {
		$run = $this->start_run( 700, 450 );
		$this->race( 'library' );
		$this->assertSame( 'limited', $run->get()['phase'] );
		$this->assertSame( 450, ( new Job_Repository() )->counts()['queued'] );
	}

	public function test_nothing_stays_queued_after_a_cancellation() {
		$run = $this->start_run( 700, 1000 );
		$this->race( 'library-cancel' );
		$this->assertSame( 'canceled', $run->get()['phase'] );
		$counts = ( new Job_Repository() )->counts();
		$this->assertSame( 0, $counts['queued'] );
		$this->assertGreaterThan( 0, $counts['canceled'], 'The cancellation came while images were being queued.' );
	}

	public function test_parallel_clicks_send_one_request() {
		$this->approve();
		$this->assertSame( 1, array_sum( array_merge( ...$this->race( 'suggest', $this->photos( 1 )[0] ) ) ) );
	}

	public function test_parallel_workers_send_one_request_per_image() {
		$this->approve( 'alpha', array( 'max_requests_minute' => 60 ) );
		$jobs = new Job_Repository();
		$ids  = $this->photos( 8 );
		foreach ( $ids as $id ) {
			$jobs->enqueue( $id, 'bulk', 'auto_missing', -10 );
		}
		$this->assertSame( 8, array_sum( array_merge( ...$this->race( 'worker' ) ) ) );
		$this->assertSame( 8, $jobs->counts()['succeeded'] );
		wp_cache_flush();
		foreach ( $ids as $id ) {
			$this->assertCount( 1, get_post_meta( $id, Attachment_Repository::META_ALT, false ) );
		}
	}

	/** @dataProvider data_alt_before */
	public function test_parallel_saves_leave_one_text( ?string $before ) {
		global $wpdb;
		$id = $this->photos( 1 )[0];
		if ( null !== $before ) {
			add_post_meta( $id, Attachment_Repository::META_ALT, $before );
		}
		$wins = array_sum( array_merge( ...$this->race( 'save', $id ) ) );
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $id, Attachment_Repository::META_ALT ) );
		// Without a unique key, processes that insert at the same moment may all step back. They never leave two texts.
		$this->assertLessThanOrEqual( 1, $wins );
		$this->assertCount( $wins, $rows );
		if ( null !== $before ) {
			$this->assertSame( 1, $wins );
		}
	}

	public static function data_alt_before(): array {
		return array(
			'no row'    => array( null ),
			'blank row' => array( ' ' ),
		);
	}
}
