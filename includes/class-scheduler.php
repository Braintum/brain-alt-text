<?php
/**
 * WP-Cron scheduling.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules the worker only while work is waiting.
 *
 * @since 1.0.0
 */
class Scheduler {

	const WORKER_HOOK      = 'brain_alt_text_worker';
	const MAINTENANCE_HOOK = 'brain_alt_text_maintenance';
	const LIBRARY_HOOK     = 'brain_alt_text_library';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Job_Repository $jobs Job queue.
	 */
	public function __construct( private Job_Repository $jobs ) {}

	/**
	 * Schedules the worker for the next waiting job.
	 *
	 * @since 1.0.0
	 *
	 * @param int $earliest Do not run before this Unix time.
	 * @return void
	 */
	public function refresh( int $earliest = 0 ): void {
		$due = $this->jobs->next_due();
		if ( null === $due ) {
			wp_clear_scheduled_hook( self::WORKER_HOOK );
			return;
		}

		$this->schedule_at( max( $due, $earliest, time() ), true );
	}

	/**
	 * Schedules one worker run.
	 *
	 * @since 1.0.0
	 *
	 * @param int  $time    Unix time.
	 * @param bool $replace Whether to replace an earlier run. A later one is always replaced.
	 * @return void
	 */
	public function schedule_at( int $time, bool $replace = false ): void {
		$existing = wp_next_scheduled( self::WORKER_HOOK );
		if ( false !== $existing && ( $existing === $time || ( $existing < $time && ! $replace ) ) ) {
			return;
		}

		wp_clear_scheduled_hook( self::WORKER_HOOK );
		wp_schedule_single_event( $time, self::WORKER_HOOK );
	}

	/**
	 * Schedules the next part of a library scan, for the case that nobody keeps the page open.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function schedule_library(): void {
		if ( ! wp_next_scheduled( self::LIBRARY_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::LIBRARY_HOOK );
		}
	}

	/**
	 * Schedules the daily cleanup.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function schedule_maintenance(): void {
		if ( ! wp_next_scheduled( self::MAINTENANCE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::MAINTENANCE_HOOK );
		}
	}

	/**
	 * Removes all scheduled events.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function clear(): void {
		wp_clear_scheduled_hook( self::WORKER_HOOK );
		wp_clear_scheduled_hook( self::MAINTENANCE_HOOK );
		wp_clear_scheduled_hook( self::LIBRARY_HOOK );
	}
}
