<?php
/**
 * Upload hook, queue, worker and saving.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Attachment_Repository;
use BrainAltText\Installer;
use BrainAltText\Job_Repository;
use BrainAltText\Job_Worker;
use BrainAltText\Plugin;
use BrainAltText\Rate_Limiter;
use BrainAltText\Scheduler;
use BrainAltText\Settings;
use BrainAltText\Worker_Lock;
use BrainAltText\Worker_Status;
use WordPress\AiClient\Providers\Http\Exception\ClientException;
use WordPress\AiClient\Providers\Http\Exception\ServerException;

class WorkerTest extends TestCase {

	const ALT = 'Loose black tea leaves beside a cup of amber tea.';

	private Job_Repository $jobs;

	public function set_up(): void {
		parent::set_up();
		$this->jobs = new Job_Repository();
	}

	/** Uploads an image on an opted-in site and makes its job due. */
	private function upload( array $settings = array() ): int {
		$this->approve( 'alpha', $settings + array( 'auto_uploads' => true ) );
		$id = $this->attach( 'tea.jpg', $this->image(), 'image/jpeg' );
		$this->make_due();
		return $id;
	}

	private function make_due(): void {
		$this->sql( "UPDATE %i SET available_at = '2020-01-01 00:00:00'" );
	}

	private function sql( string $query ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( $query, Installer::jobs_table() ) ); // phpcs:ignore WordPress.DB
	}

	private function run_worker(): int {
		return ( new Plugin() )->worker()->run();
	}

	private function alt( int $id ): array {
		wp_cache_delete( $id, 'post_meta' );
		return get_post_meta( $id, Attachment_Repository::META_ALT, false );
	}

	private function assert_job( int $id, string $status, ?string $reason = null ): object {
		$job = $this->jobs->find( $id );
		$this->assertNotNull( $job );
		$this->assertSame( array( $status, $reason ), array( $job->status, $job->reason ) );
		return $job;
	}

	private function generations(): int {
		return count( array_filter( Fake_State::$calls, static fn( $call ) => str_contains( $call, ':generate:' ) ) );
	}

	public function test_upload_is_queued_only_after_opt_in_and_without_contacting_anyone() {
		$id = $this->attach( 'a.jpg', $this->image(), 'image/jpeg' );
		$this->assertNull( $this->jobs->find( $id ) );
		$this->approve();
		$id = $this->attach( 'b.jpg', $this->image(), 'image/jpeg' );
		$this->assertNull( $this->jobs->find( $id ) );

		( new Settings() )->update( array( 'auto_uploads' => true ) );
		$id  = $this->attach( 'c.jpg', $this->image(), 'image/jpeg' );
		$job = $this->assert_job( $id, 'queued' );
		$this->assertSame( 'upload', $job->source );
		$this->assertGreaterThan( time() + 20, wp_next_scheduled( Scheduler::WORKER_HOOK ) );
		$this->assertNull( $this->jobs->find( $this->attach( 'd.pdf', '%PDF', 'application/pdf' ) ) );
		$this->assertSame( 0, $this->run_worker(), 'The job is not due yet.' );
		$this->assertSame( array(), Fake_State::$calls );
	}

	public function test_missing_alt_is_filled_once() {
		$id = $this->upload();
		$this->assertFalse( $this->jobs->enqueue( $id, 'bulk', 'auto_missing' ), 'One job per attachment.' );
		do_action( Scheduler::WORKER_HOOK );

		$job = $this->assert_job( $id, 'succeeded' );
		$this->assertSame( array( self::ALT ), $this->alt( $id ) );
		$this->assertSame( array( 'alpha', 'alpha-vision', null, '1' ), array( $job->provider_id, $job->model_id, $job->candidate, $job->attempts ) );

		( new Plugin() )->queue_upload( $id );
		$this->make_due();
		$this->assertSame( 0, $this->run_worker() );
		$this->assertSame( 1, $this->generations() );
		$this->assertFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
	}

	public function test_blank_row_is_filled_in_place_with_quotes_and_backslashes_intact() {
		$id = $this->upload();
		add_post_meta( $id, Attachment_Repository::META_ALT, '' );
		$alt                  = 'A "Tea\\Time" tin & cup';
		Fake_State::$response = wp_json_encode(
			array(
				'status'   => 'ok',
				'alt_text' => $alt,
			)
		);
		$this->run_worker();
		$this->assertSame( array( $alt ), $this->alt( $id ) );

		$id = $this->upload();
		$this->run_worker();
		$this->assertSame( array( $alt ), $this->alt( $id ) );
	}

	public function test_existing_text_is_kept_without_a_request() {
		$id = $this->upload();
		add_post_meta( $id, Attachment_Repository::META_ALT, 'Mine' );
		$this->run_worker();
		$this->assert_job( $id, 'skipped', 'has_alt_text' );
		$this->assertSame( array( 'Mine' ), $this->alt( $id ) );
		$this->assertSame( array(), Fake_State::$calls );
	}

	/** @dataProvider data_changes_during_request */
	public function test_changes_during_the_request_win( callable $change, string $status, string $reason, array $alt ) {
		$id                 = $this->upload();
		Fake_State::$during = static fn() => $change( $id );
		$this->run_worker();
		$this->assert_job( $id, $status, $reason );
		$this->assertSame( $alt, $this->alt( $id ) );
		$this->assertSame( 1, $this->generations() );
	}

	public static function data_changes_during_request(): array {
		$key = Attachment_Repository::META_ALT;
		return array(
			'person writes'   => array( static fn( $id ) => add_post_meta( $id, $key, 'Mine' ), 'skipped', 'has_alt_text', array( 'Mine' ) ),
			'person blanks'   => array( static fn( $id ) => add_post_meta( $id, $key, '' ), 'needs_review', 'alt_text_changed', array( '' ) ),
			'decorative'      => array( static fn( $id ) => add_post_meta( $id, Attachment_Repository::META_DECORATIVE, 1 ), 'skipped', 'decorative', array() ),
			'canceled'        => array( static fn( $id ) => ( new Job_Repository() )->cancel( $id ), 'canceled', 'canceled', array() ),
			'deactivated'     => array( static fn() => Installer::deactivate(), 'retry_wait', 'worker_interrupted', array() ),
			'consent revoked' => array( static fn() => ( new Settings() )->revoke_consent(), 'needs_review', 'settings_changed', array() ),
			'new deny term'   => array( static fn() => ( new Settings() )->update( array( 'prohibited_terms' => 'tea' ) ), 'needs_review', 'settings_changed', array() ),
			'review mode'     => array( static fn() => ( new Settings() )->update( array( 'apply_mode' => 'review_all' ) ), 'needs_review', 'review_all', array() ),
			'image replaced'  => array( static fn( $id ) => file_put_contents( get_attached_file( $id ), 'x', FILE_APPEND ), 'needs_review', 'image_changed', array() ),
		);
	}

	public function test_deactivation_during_a_request_schedules_nothing() {
		$this->upload();
		Fake_State::$during = static fn() => Installer::deactivate();
		$this->run_worker();
		$this->assertFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
	}

	public function test_deleting_the_attachment_during_the_request_leaves_nothing() {
		$id                 = $this->upload();
		Fake_State::$during = static fn() => wp_delete_attachment( $id, true );
		$this->run_worker();
		$this->assertNull( $this->jobs->find( $id ) );
		$this->assertSame( array(), $this->alt( $id ) );
	}

	public function test_competing_insert_keeps_the_other_text() {
		$id    = $this->upload();
		$other = static function ( $object_id, $key ) use ( &$other ) {
			remove_action( 'add_post_meta', $other );
			if ( Attachment_Repository::META_ALT === $key ) {
				add_post_meta( $object_id, $key, 'Theirs' );
			}
		};
		add_action( 'add_post_meta', $other, 10, 2 );
		$this->run_worker();
		$this->assert_job( $id, 'needs_review', 'alt_text_changed' );
		$this->assertSame( array( 'Theirs' ), $this->alt( $id ) );
	}

	public function test_cleared_text_is_not_generated_again() {
		foreach ( array( 'update', 'delete' ) as $way ) {
			$id = $this->upload();
			$this->run_worker();
			if ( 'update' === $way ) {
				update_post_meta( $id, Attachment_Repository::META_ALT, '' );
			} else {
				delete_post_meta( $id, Attachment_Repository::META_ALT );
			}
			$this->assert_job( $id, 'skipped', 'manually_cleared' );
			$this->sql( "UPDATE %i SET finished_at = '2020-01-01 00:00:00'" );
			do_action( Scheduler::MAINTENANCE_HOOK );
			$this->assertFalse( $this->jobs->enqueue( $id, 'bulk', 'auto_missing' ) );
		}
	}

	public function test_review_cases_keep_the_candidate() {
		$id = $this->upload( array( 'apply_mode' => 'review_all' ) );
		$this->run_worker();
		$this->assertSame( self::ALT, $this->assert_job( $id, 'needs_review', 'review_all' )->candidate );

		$id = $this->upload(
			array(
				'prohibited_terms' => 'amber',
				'apply_mode'       => 'auto_missing',
			)
		);
		$this->run_worker();
		$this->assert_job( $id, 'needs_review', 'prohibited_term' );
		$this->assertSame( array(), $this->alt( $id ) );
	}

	public function test_temporary_errors_back_off_and_then_fail() {
		Fake_State::$exception = new ServerException( 'down', 503 );
		$id                    = $this->upload( array( 'max_attempts' => 2 ) );
		$this->run_worker();
		$job = $this->assert_job( $id, 'retry_wait', 'provider_error' );
		$this->assertGreaterThanOrEqual( time() + 55, strtotime( $job->available_at . ' UTC' ) );
		$this->assertSame( 0, $this->run_worker(), 'Not before the wait is over.' );

		$this->make_due();
		$this->run_worker();
		$this->assert_job( $id, 'failed', 'provider_error' );
		$this->assertSame( 2, $this->generations() );

		Fake_State::$exception = null;
		$this->assertTrue( $this->jobs->retry( $id ) );
		$this->run_worker();
		$this->assert_job( $id, 'succeeded' );
	}

	public function test_bad_response_fails_without_retry() {
		Fake_State::$response = 'Sure, here it is';
		$id                   = $this->upload();
		$this->run_worker();
		$this->assert_job( $id, 'failed', 'invalid_response' );
	}

	public function test_site_problem_stops_the_queue_until_settings_are_saved() {
		Fake_State::$exception = new ClientException( 'bad key', 401 );
		$first                 = $this->upload();
		$second                = $this->upload();
		$this->run_worker();

		$this->assertSame( '0', $this->assert_job( $first, 'queued', 'authentication_failed' )->attempts );
		$this->assert_job( $second, 'queued' );
		$this->assertSame( 1, $this->generations() );
		$this->assertFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
		$this->assertSame( 0, $this->run_worker() );

		Fake_State::$exception = null;
		( new Settings() )->update( array( 'target_length' => 90 ) );
		$this->assertFalse( ( new Worker_Status() )->is_blocked() );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
		$this->run_worker();
		$this->assert_job( $first, 'succeeded' );
		$this->assert_job( $second, 'succeeded' );
	}

	public function test_limits_pause_the_queue() {
		$first  = $this->upload( array( 'max_requests_day' => 1 ) );
		$second = $this->upload( array( 'max_requests_day' => 1 ) );
		$this->run_worker();
		$this->assert_job( $first, 'succeeded' );
		$this->assertSame( '0', $this->assert_job( $second, 'queued' )->attempts );
		$this->assertSame( ( new Rate_Limiter( new Settings() ) )->available_at(), wp_next_scheduled( Scheduler::WORKER_HOOK ) );
		$this->assertSame( 0, wp_next_scheduled( Scheduler::WORKER_HOOK ) % DAY_IN_SECONDS );
	}

	public function test_counters_restart_with_a_new_minute_and_day() {
		global $wpdb;
		$settings = $this->approve(
			'alpha',
			array(
				'max_requests_day'    => 1,
				'max_requests_minute' => 1,
			)
		);
		$limiter  = new Rate_Limiter( $settings );
		$this->assertTrue( $limiter->reserve() );
		$this->assertFalse( $limiter->reserve() );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET usage_minute = usage_minute - 1, usage_day = usage_day - 1', Installer::state_table() ) ); // phpcs:ignore WordPress.DB
		$this->assertTrue( $limiter->reserve() );
		$this->assertSame(
			array(
				'day'    => 1,
				'minute' => 1,
			),
			$limiter->usage()
		);
	}

	public function test_new_upload_waits_for_its_file_but_not_forever() {
		$id   = $this->upload();
		$file = get_attached_file( $id );
		unlink( $file );
		$this->run_worker();
		$this->assertSame( '0', $this->assert_job( $id, 'queued', 'file_missing' )->attempts );

		$this->sql( "UPDATE %i SET available_at = '2020-01-01 00:00:00', created_at = '2020-01-01 00:00:00'" );
		$this->run_worker();
		$this->assert_job( $id, 'skipped', 'file_missing' );
		$this->assertSame( array(), Fake_State::$calls );
	}

	public function test_dead_worker_is_recovered_and_attempts_stay_bounded() {
		$id  = $this->upload( array( 'max_attempts' => 2 ) );
		$job = $this->jobs->claim( Job_Worker::LEASE );
		$this->assertTrue( $this->jobs->owns( $job ) );
		$this->sql( "UPDATE %i SET lease_until = '2020-01-01 00:00:00'" );
		$this->assertFalse( $this->jobs->owns( $job ) );

		$this->jobs->recover_expired( 2 );
		$this->assert_job( $id, 'retry_wait', 'worker_interrupted' );
		$this->assertFalse( $this->jobs->finish( $job, Job_Repository::SUCCEEDED ), 'The old worker cannot finish it.' );

		$this->jobs->claim( Job_Worker::LEASE );
		$this->sql( "UPDATE %i SET lease_until = '2020-01-01 00:00:00'" );
		$this->jobs->recover_expired( 2 );
		$this->assert_job( $id, 'failed', 'worker_interrupted' );
	}

	public function test_text_saved_by_a_dead_worker_is_recognized() {
		$id  = $this->upload();
		$job = $this->jobs->claim( Job_Worker::LEASE );
		$this->jobs->record( $job, array( 'candidate' => self::ALT ) );
		$this->assertTrue( ( new Attachment_Repository() )->fill_missing_alt( $id, self::ALT ) );
		$this->sql( "UPDATE %i SET lease_until = '2020-01-01 00:00:00'" );

		$this->run_worker();
		$this->assert_job( $id, 'succeeded' );
		$this->assertSame( 0, $this->generations() );
	}

	public function test_second_worker_does_nothing_while_one_is_active() {
		$id   = $this->upload();
		$lock = new Worker_Lock();
		$this->assertTrue( $lock->acquire( 60 ) );
		$this->assertTrue( $lock->extend( 60 ), 'The owner can extend it.' );
		$this->assertFalse( ( new Worker_Lock() )->acquire( 60 ) );
		$this->assertFalse( ( new Worker_Lock() )->extend( 60 ) );
		$this->assertSame( 0, $this->run_worker() );
		$this->assert_job( $id, 'queued' );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );

		$lock->release();
		$this->assertSame( 1, $this->run_worker() );
	}

	public function test_nothing_runs_without_consent() {
		$this->upload();
		( new Settings() )->revoke_consent();
		$this->assertSame( 0, $this->run_worker() );
		$this->assertSame( array(), Fake_State::$calls );
		$this->assertFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
	}

	public function test_deactivation_keeps_jobs_and_activation_resumes_them() {
		$id = $this->upload();
		Installer::deactivate();
		$this->assertFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::MAINTENANCE_HOOK ) );
		$this->assert_job( $id, 'queued' );

		( new Scheduler( $this->jobs ) )->refresh();
		$this->assertNotFalse( wp_next_scheduled( Scheduler::WORKER_HOOK ) );
	}

	public function test_cleanup_deletes_only_old_finished_jobs() {
		$done = $this->upload();
		$this->run_worker();
		$open = $this->upload( array( 'apply_mode' => 'review_all' ) );
		$this->run_worker();
		do_action( Scheduler::MAINTENANCE_HOOK );
		$this->assert_job( $done, 'succeeded' );

		$this->sql( "UPDATE %i SET finished_at = '2020-01-01 00:00:00'" );
		do_action( Scheduler::MAINTENANCE_HOOK );
		$this->assertNull( $this->jobs->find( $done ) );
		$this->assert_job( $open, 'needs_review', 'review_all' );
	}
}
