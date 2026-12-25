<?php
/**
 * Real parallel processes on the test database.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Installer;
use BrainAltText\Job_Repository;
use BrainAltText\Settings;

class ConcurrencyTest extends TestCase {

	const PROCESSES = 6;

	public function tear_down(): void {
		global $wpdb;
		// These tests commit, so clean up by hand.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::jobs_table() ) ); // phpcs:ignore WordPress.DB
		$this->reset_state();
		delete_option( Settings::OPTION );
		self::commit_transaction();
		parent::tear_down();
	}

	private function reset_state(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET usage_day = 0, day_count = 0, usage_minute = 0, minute_count = 0, lock_token = '', lock_until = 0", Installer::state_table() ) ); // phpcs:ignore WordPress.DB
	}

	/** Starts all processes for the same moment and returns their results. */
	private function race( string $mode ): array {
		self::commit_transaction();
		$start     = (string) ( microtime( true ) + 2 );
		$processes = array();
		for ( $i = 0; $i < self::PROCESSES; $i++ ) {
			$pipes = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Test only: real processes are the point.
			$process     = proc_open(
				array( PHP_BINARY, dirname( __DIR__ ) . '/fixtures/race-process.php', $mode, $start ),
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
}
