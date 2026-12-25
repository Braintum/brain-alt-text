<?php
/**
 * Queue controls.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Site-wide actions on the queue and the library run. Callers check capabilities.
 *
 * @since 0.1.0
 */
class Queue_Control {

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 *
	 * @param Settings       $settings  Settings.
	 * @param Job_Repository $jobs      Job queue.
	 * @param Library_Run    $run       Library run.
	 * @param Worker_Status  $status    Worker status.
	 * @param Scheduler      $scheduler Scheduler.
	 */
	public function __construct(
		private Settings $settings,
		private Job_Repository $jobs,
		private Library_Run $run,
		private Worker_Status $status,
		private Scheduler $scheduler
	) {}

	/**
	 * Schedules waiting work if it is allowed to run now, and removes the event otherwise.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function wake(): void {
		if ( ! Installer::is_installed() ) {
			return;
		}

		$allowed = $this->settings->can_process();
		$phase   = $this->run->get()['phase'];
		if ( Library_Run::SCANNING === $phase || ( Library_Run::QUEUEING === $phase && $allowed ) ) {
			$this->scheduler->schedule_library();
		}

		if ( $allowed && ! $this->status->is_blocked() && ! $this->status->is_paused() ) {
			$this->scheduler->refresh();
		} else {
			wp_clear_scheduled_hook( Scheduler::WORKER_HOOK );
		}
	}

	/**
	 * Continues the library run.
	 *
	 * @since 0.1.0
	 *
	 * @param int $seconds Time budget.
	 * @return void
	 */
	public function work_on_library( int $seconds ): void {
		if ( $this->run->is_active() ) {
			$this->run->work( $seconds );
			$this->wake();
		}
	}

	/**
	 * Pauses the queue.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function pause(): void {
		$this->status->set_paused( true );
		$this->wake();
	}

	/**
	 * Continues after a pause or after a problem that stopped the queue.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function resume(): void {
		$this->status->set_paused( false );
		$this->status->resume();
		$this->wake();
	}

	/**
	 * Cancels the library run and all jobs that have not ended.
	 *
	 * @since 0.1.0
	 *
	 * @return int Number of canceled jobs.
	 */
	public function cancel(): int {
		// The run first, so it cannot queue more after the jobs were canceled.
		$this->run->cancel();
		$canceled = $this->jobs->cancel_all();
		$this->wake();

		return $canceled;
	}

	/**
	 * Queues all failed jobs again.
	 *
	 * @since 0.1.0
	 *
	 * @return int Number of queued jobs.
	 */
	public function retry_failed(): int {
		$queued = $this->jobs->retry_failed();
		$this->wake();

		return $queued;
	}
}
