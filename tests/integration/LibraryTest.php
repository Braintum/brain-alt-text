<?php
/**
 * Library scan, bulk run and queue controls.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The tests change queue rows directly.

use BrainAltText\Attachment_Repository;
use BrainAltText\Installer;
use BrainAltText\Job_Repository;
use BrainAltText\Library_Run;
use BrainAltText\Plugin;
use BrainAltText\Scheduler;
use BrainAltText\Settings;
use BrainAltText\Worker_Status;

class LibraryTest extends TestCase {

	private Job_Repository $jobs;
	private Library_Run $run;

	public function set_up(): void {
		parent::set_up();
		$this->jobs = new Job_Repository();
		$this->run  = $this->new_run();
	}

	private function new_run(): Library_Run {
		return new Library_Run( new Settings(), new Job_Repository(), new Attachment_Repository() );
	}

	/** Creates attachments without files. The scan does not need them. */
	private function images( int $count, array $meta = array(), string $mime = 'image/jpeg' ): array {
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$id    = self::factory()->attachment->create_object( "i$i.jpg", 0, array( 'post_mime_type' => $mime ) );
			$ids[] = $id;
			foreach ( $meta as $key => $value ) {
				add_post_meta( $id, $key, $value );
			}
		}
		return $ids;
	}

	private function scan( bool $include_blank = false ): array {
		$this->assertTrue( $this->run->start_scan( $include_blank ) );
		$this->run->work( 30 );
		return $this->run->get();
	}

	private function start(): array {
		$this->assertTrue( $this->run->start_queueing( $this->run->get()['id'] ) );
		$this->run->work( 30 );
		return $this->run->get();
	}

	private function state( string $column ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i', $column, Installer::state_table() ) );
	}

	public function test_scan_counts_every_kind_and_queues_nothing() {
		$this->images( 3 );
		$this->images( 2, array( Attachment_Repository::META_ALT => ' ' ) );
		$this->images( 1, array( Attachment_Repository::META_ALT => 'Tea' ) );
		$this->images( 1, array( Attachment_Repository::META_DECORATIVE => 1 ) );
		$this->images( 1, array( Attachment_Repository::META_EXCLUDED => 1 ) );
		$this->images( 1, array(), 'image/svg+xml' );
		$this->images( 1, array(), 'application/pdf' );
		$known = $this->images( 2 );
		$this->jobs->enqueue( $known[0], 'upload', 'auto_missing' );
		$this->jobs->enqueue( $known[1], 'upload', 'auto_missing' );
		$this->jobs->cancel( $known[1] );

		$run = $this->scan();
		$this->assertSame( 'ready', $run['phase'] );
		$this->assertSame(
			array(
				'images'      => 11,
				'candidates'  => 4,
				'blank'       => 2,
				'has_alt'     => 1,
				'marked'      => 2,
				'unsupported' => 1,
				'known'       => 1,
			),
			$run['counts']
		);
		$this->assertSame( 6, $this->scan( true )['counts']['candidates'] );
		$this->assertSame( 1, array_sum( array_diff_key( $this->jobs->counts(), array( 'canceled' => 0 ) ) ) );
		$this->assertSame( array(), Fake_State::$calls );
		$this->assertSame( array(), $this->http_requests );
	}

	public function test_empty_library() {
		$run = $this->scan();
		$this->assertSame( array( 'ready', 0 ), array( $run['phase'], $run['counts']['images'] ) );
	}

	public function test_start_needs_consent_and_the_confirmed_run() {
		$this->images( 1 );
		$id = $this->scan()['id'];
		$this->assertFalse( $this->run->start_queueing( $id ) );
		$this->approve();
		$this->assertFalse( $this->run->start_queueing( wp_generate_uuid4() ) );
		$this->assertTrue( $this->run->start_queueing( $id ) );
		$this->assertFalse( $this->run->start_queueing( $id ), 'A double click starts once.' );
		$this->assertFalse( $this->run->start_scan( false ), 'No scan while a run is active.' );
	}

	public function test_run_stops_at_its_limit_and_continues_on_request() {
		$this->approve( 'alpha', array( 'max_images_run' => 2 ) );
		$ids = $this->images( 5 );
		$this->scan();
		$late = $this->images( 1 );

		$run = $this->start();
		$this->assertSame( 'limited', $run['phase'] );
		$this->assertSame( 2, $this->jobs->count_run( $run['id'] ) );
		$this->run->work( 30 );
		$this->assertSame( 2, $this->jobs->count_run( $run['id'] ), 'Nothing more without a new start.' );
		$this->assertSame( 'limited', $this->start()['phase'] );
		$this->assertSame( 'done', $this->start()['phase'] );
		$this->assertSame( 5, $this->jobs->count_run( $run['id'] ) );
		$this->assertCount( 5, $this->jobs->statuses( array_merge( $ids, $late ) ), 'Later uploads are not part of the run.' );
	}

	public function test_library_larger_than_a_step_is_covered_once() {
		global $wpdb;
		$this->approve( 'alpha', array( 'max_images_run' => 100000 ) );
		$values = implode( ',', array_fill( 0, 1000, "( 'attachment', 'inherit', 'image/png', '', '', '', '', '', '' )" ) );
		for ( $i = 0; $i < 10; $i++ ) {
			$wpdb->query( "INSERT INTO {$wpdb->posts} ( post_type, post_status, post_mime_type, post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered ) VALUES $values" ); // phpcs:ignore WordPress.DB
		}

		$this->assertSame( 10000, $this->scan()['counts']['candidates'] );
		$this->assertSame( 'done', $this->start()['phase'] );
		$this->assertSame( 10000, $this->jobs->counts()['queued'] );
	}

	public function test_crashed_step_is_repeated_after_its_lease() {
		global $wpdb;
		$this->images( 3 );
		$this->run->start_scan( false );
		$data                = json_decode( $this->state( 'run_data' ), true );
		$data['lease_until'] = time() + 50;
		$wpdb->update( Installer::state_table(), array( 'run_data' => wp_json_encode( $data ) ), array( 'id' => 1 ) );
		$this->run->work( 1 );
		$this->assertSame( 'scanning', $this->run->get()['phase'], 'Another process works on this step.' );

		$data['lease_until'] = time() - 1;
		$wpdb->update( Installer::state_table(), array( 'run_data' => wp_json_encode( $data ) ), array( 'id' => 1 ) );
		$this->new_run()->work( 1 );
		$this->assertSame( array( 'ready', 3 ), array( $this->run->get()['phase'], $this->run->get()['counts']['candidates'] ) );
	}

	public function test_cancel_during_a_step_also_cancels_what_it_queued() {
		$this->approve();
		$ids = $this->images( 3 );
		$this->scan();
		$this->run->start_queueing( $this->run->get()['id'] );

		// The cancellation arrives after the first image of the step was queued.
		$canceled = false;
		$filter   = function ( $query ) use ( &$canceled, $ids ) {
			if ( ! $canceled && str_contains( $query, 'INSERT IGNORE' ) && str_contains( $query, (string) $ids[1] ) ) {
				$canceled = true;
				( new Plugin() )->queue()->cancel();
			}
			return $query;
		};
		add_filter( 'query', $filter );
		$this->run->work( 30 );
		remove_filter( 'query', $filter );

		$this->assertTrue( $canceled );
		$this->assertSame( 'canceled', $this->run->get()['phase'] );
		$this->assertSame( array( 'canceled' ), array_values( array_unique( $this->jobs->statuses( $ids ) ) ) );
	}

	public function test_canceled_images_can_be_queued_by_a_new_run_but_dismissed_ones_not() {
		$this->approve();
		$ids = $this->images( 2 );
		$this->scan();
		$this->start();
		( new Plugin() )->queue()->cancel();
		$this->assertSame( 2, $this->jobs->counts()['canceled'] );

		$job = $this->jobs->begin_manual( $ids[0], 60 );
		$this->jobs->finish( $job, Job_Repository::REVIEW );
		$this->jobs->end_review( $ids[0], false );
		$this->scan();
		$this->start();
		$this->assertEquals(
			array(
				$ids[0] => 'skipped',
				$ids[1] => 'queued',
			),
			$this->jobs->statuses( $ids )
		);
	}

	public function test_queueing_waits_while_processing_is_off() {
		$settings = $this->approve();
		$this->images( 2 );
		$this->scan();
		$this->run->start_queueing( $this->run->get()['id'] );
		$settings->update( array( 'enabled' => false ) );
		$this->run->work( 5 );
		$this->assertSame( 0, $this->jobs->counts()['queued'] );
		$settings->update( array( 'enabled' => true ) );
		$this->run->work( 5 );
		$this->assertSame( 2, $this->jobs->counts()['queued'] );
	}

	public function test_cron_finishes_a_run_when_the_page_is_closed() {
		$this->approve();
		$this->images( 2 );
		$queue = ( new Plugin() )->queue();
		$this->run->start_scan( false );
		$queue->wake();
		$this->assertNotFalse( wp_next_scheduled( Scheduler::LIBRARY_HOOK ) );
		wp_clear_scheduled_hook( Scheduler::LIBRARY_HOOK );
		do_action( Scheduler::LIBRARY_HOOK );
		$this->assertSame( 'ready', $this->run->get()['phase'] );
		$this->assertFalse( wp_next_scheduled( Scheduler::LIBRARY_HOOK ), 'Queueing needs a person.' );

		$this->run->start_queueing( $this->run->get()['id'] );
		do_action( Scheduler::LIBRARY_HOOK );
		$this->assertSame( 'done', $this->run->get()['phase'] );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );

		Installer::deactivate();
		$this->assertFalse( wp_next_scheduled( Scheduler::LIBRARY_HOOK ) );
	}

	public function test_lost_library_event_is_restored() {
		$this->run->start_scan( false );
		wp_clear_scheduled_hook( Scheduler::LIBRARY_HOOK );
		do_action( Scheduler::MAINTENANCE_HOOK );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::LIBRARY_HOOK ) );
	}

	public function test_pause_stops_the_worker_until_resume() {
		$this->approve( 'alpha', array( 'auto_uploads' => true ) );
		$first = $this->attach( 'a.jpg', $this->image(), 'image/jpeg' );
		$this->attach( 'b.jpg', $this->image(), 'image/jpeg' );
		$this->make_due();
		$queue = ( new Plugin() )->queue();

		Fake_State::$during = static fn() => $queue->pause();
		$this->assertSame( 1, ( new Plugin() )->worker()->run(), 'The running request finishes, the next one does not start.' );
		$this->assertSame( 'succeeded', $this->jobs->find( $first )->status );
		$this->assertFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
		$this->assertSame( 0, ( new Plugin() )->worker()->run() );

		$this->attach( 'c.jpg', $this->image(), 'image/jpeg' );
		$this->assertSame( 2, $this->jobs->counts()['queued'], 'Uploads still queue.' );
		$this->assertFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
		( new Settings() )->update( array( 'target_length' => 90 ) );
		$this->assertTrue( ( new Worker_Status() )->is_paused(), 'Saving settings does not end a pause.' );

		Fake_State::$during = null;
		$queue->resume();
		$this->assertNotFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
		$this->make_due();
		$this->assertSame( 2, ( new Plugin() )->worker()->run() );
	}

	public function test_resume_also_clears_a_site_problem() {
		$this->approve();
		$this->jobs->enqueue( $this->images( 1 )[0], 'bulk', 'auto_missing' );
		( new Worker_Status() )->block( 'authentication_failed' );
		( new Plugin() )->queue()->resume();
		$this->assertFalse( ( new Worker_Status() )->is_blocked() );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
	}

	public function test_retry_failed_only_touches_failed_jobs() {
		$this->approve();
		$ids = $this->images( 3 );
		foreach ( array( Job_Repository::FAILED, Job_Repository::SKIPPED, Job_Repository::REVIEW ) as $i => $status ) {
			$this->jobs->enqueue( $ids[ $i ], 'bulk', 'auto_missing' );
			$this->jobs->finish( $this->jobs->claim( 60 ), $status, 'refused' );
		}
		$this->assertSame( 1, ( new Plugin() )->queue()->retry_failed() );
		$this->assertSame( array( 'queued', 'skipped', 'needs_review' ), array_values( $this->jobs->statuses( $ids ) ) );
		$this->assertSame( '0', $this->jobs->find( $ids[0] )->attempts );
	}

	private function make_due(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET available_at = '2020-01-01 00:00:00'", Installer::jobs_table() ) );
	}
}
