<?php
/**
 * Background work without WP-Cron.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Job_Repository;
use BrainAltText\Library_Run;
use BrainAltText\Plugin;
use BrainAltText\Request_Log;
use BrainAltText\Scheduler;
use BrainAltText\Server_Job;

class ServerJobTest extends TestCase {

	private function queue( int $count ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			( new Job_Repository() )->enqueue( $this->attach( "t$i.jpg", $this->image(), 'image/jpeg' ), 'bulk', 'auto_missing' );
		}
	}

	private function sent(): int {
		return count( preg_grep( '/generate/', Fake_State::$calls ) );
	}

	public function test_work_processes_more_than_one_batch_and_respects_the_limits() {
		$this->approve( 'alpha', array( 'max_requests_minute' => 60 ) + array( 'max_requests_day' => 7 ) );
		$this->queue( 9 );
		$this->assertSame( 7, ( new Plugin() )->work( 45 ) );
		$this->assertSame( 7, $this->sent() );
		$this->assertSame( 2, ( new Job_Repository() )->counts()['queued'] );
		$this->assertSame( 0, ( new Plugin() )->work( 45 ), 'The limit is still reached.' );
	}

	public function test_work_sends_nothing_without_approval_or_while_paused() {
		$this->queue( 1 );
		$this->assertSame( 0, ( new Plugin() )->work( 45 ) );
		$this->approve();
		( new Plugin() )->queue()->pause();
		$this->assertSame( 0, ( new Plugin() )->work( 45 ) );
		$this->assertSame( 0, $this->sent() );
		( new Plugin() )->queue()->resume();
		$this->assertSame( 1, ( new Plugin() )->work( 45 ) );
	}

	public function test_work_finishes_a_library_run() {
		$this->approve();
		$this->attach( 'a.jpg', $this->image(), 'image/jpeg' );
		$run = new Library_Run( new \BrainAltText\Settings(), new Job_Repository(), new \BrainAltText\Attachment_Repository() );
		$this->assertTrue( $run->start_scan( false ) );
		( new Plugin() )->work( 45 );
		$this->assertSame( Library_Run::READY, $run->get()['phase'], 'Counting goes on, but only a person can start the run.' );
		$this->assertSame( 0, $this->sent() );
		$run->start_queueing( $run->get()['id'] );
		$this->assertSame( 1, ( new Plugin() )->work( 45 ) );
	}

	public function test_work_does_the_daily_cleanup_once_a_day() {
		$log = new Request_Log();
		$old = static function () use ( $log ) {
			$log->finish( $log->start( 1, 'manual', 'alpha', '' ), array( 'created_at' => '2020-01-01 00:00:00' ) );
		};
		$log->clear();
		$old();
		wp_clear_scheduled_hook( Scheduler::MAINTENANCE_HOOK );
		wp_schedule_event( time() - 60, 'daily', Scheduler::MAINTENANCE_HOOK );
		( new Plugin() )->work( 1 );
		$this->assertSame( 0, $log->totals( Request_Log::ALL )['requests'] );
		$this->assertGreaterThan( time() + 23 * HOUR_IN_SECONDS, wp_next_scheduled( Scheduler::MAINTENANCE_HOOK ) );
		$old();
		( new Plugin() )->work( 1 );
		$this->assertSame( 1, $log->totals( Request_Log::ALL )['requests'] );
	}

	public function test_the_plugin_knows_whether_the_job_runs() {
		$this->assertFalse( Server_Job::is_active() );
		( new Plugin() )->work( 1 );
		$this->assertTrue( Server_Job::is_active() );
		update_option( Server_Job::OPTION, time() - HOUR_IN_SECONDS );
		$this->assertFalse( Server_Job::is_active() );
		$this->assertStringContainsString( "wp brain-alt-text work --path='" . untrailingslashit( ABSPATH ) . "'", Server_Job::crontab() );
		$this->assertSame( is_multisite(), str_contains( Server_Job::crontab(), '--url=' ) );
	}
}
