<?php
/**
 * Background worker.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Processes waiting jobs, one request at a time per site.
 *
 * @since 1.0.0
 */
class Job_Worker {

	/**
	 * Seconds a worker may hold a job. Must stay well above the request timeout of the gateway.
	 */
	const LEASE = 5 * MINUTE_IN_SECONDS;

	/**
	 * No new job is started after this many seconds.
	 */
	const TIME_BUDGET = 20;

	/**
	 * Most jobs in one run.
	 */
	const MAX_JOBS = 5;

	/**
	 * Seconds to wait after the first, second and any later failure.
	 */
	const BACKOFF = array( MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS );

	/**
	 * How long a new upload may stay without a usable file.
	 */
	const FILE_WAIT = HOUR_IN_SECONDS;

	/**
	 * Errors that affect every image and need an administrator.
	 */
	const SITE_ERRORS = array(
		'ai_blocked',
		'provider_unavailable',
		'provider_not_configured',
		'provider_mismatch',
		'model_unavailable',
		'authentication_failed',
	);

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings              $settings    Settings.
	 * @param Job_Repository        $jobs        Job queue.
	 * @param Attachment_Repository $attachments Attachments.
	 * @param Image_Preparer        $images      Image preparer.
	 * @param Generation_Service    $service     Generation pipeline.
	 * @param Rate_Limiter          $limiter     Request limits.
	 * @param Worker_Lock           $lock        Worker lock.
	 * @param Worker_Status         $status      Worker status.
	 * @param Scheduler             $scheduler   Scheduler.
	 */
	public function __construct(
		private Settings $settings,
		private Job_Repository $jobs,
		private Attachment_Repository $attachments,
		private Image_Preparer $images,
		private Generation_Service $service,
		private Rate_Limiter $limiter,
		private Worker_Lock $lock,
		private Worker_Status $status,
		private Scheduler $scheduler
	) {}

	/**
	 * Processes due jobs until the queue, a limit or the time budget ends the run.
	 *
	 * @since 1.0.0
	 *
	 * @return int Number of jobs handled.
	 */
	public function run(): int {
		if ( ! Installer::maybe_install() || ! $this->may_run() ) {
			return 0;
		}
		if ( ! $this->lock->acquire( self::LEASE ) ) {
			// Another worker is busy. Look again later in case it dies.
			$this->scheduler->schedule_at( time() + MINUTE_IN_SECONDS );
			return 0;
		}

		$handled = 0;
		$start   = time();
		try {
			// If PHP is killed during this run, the next event still comes.
			$this->scheduler->schedule_at( time() + self::LEASE + MINUTE_IN_SECONDS );
			$this->jobs->recover_expired( $this->settings->all()['max_attempts'] );

			while ( $handled < self::MAX_JOBS && time() - $start < self::TIME_BUDGET ) {
				if ( ! $this->may_run() || $this->limiter->available_at() > time() || ! $this->lock->extend( self::LEASE ) ) {
					break;
				}
				$job = $this->jobs->claim( self::LEASE );
				if ( ! $job ) {
					break;
				}
				$this->process( $job );
				++$handled;
			}
		} finally {
			// Whoever took the lock away also decides about the schedule: a newer worker, or the deactivation.
			if ( $this->lock->extend( self::LEASE ) ) {
				if ( $this->may_run() ) {
					$this->scheduler->refresh( max( $this->limiter->available_at(), time() + MINUTE_IN_SECONDS ) );
				} else {
					wp_clear_scheduled_hook( Scheduler::WORKER_HOOK );
				}
				$this->lock->release();
			}
		}//end try

		return $handled;
	}

	/**
	 * Whether processing is approved, enabled and neither paused nor stopped by a site problem.
	 *
	 * @return bool
	 */
	private function may_run(): bool {
		$this->settings->refresh();

		return $this->settings->can_process() && ! $this->status->is_blocked() && ! $this->status->is_paused();
	}

	/**
	 * Processes one claimed job.
	 *
	 * @param object $job Job.
	 * @return void
	 */
	private function process( object $job ): void {
		$id = (int) $job->attachment_id;
		$this->attachments->refresh( $id );

		$eligible = $this->attachments->check_eligible( $id );
		if ( is_wp_error( $eligible ) ) {
			$this->jobs->finish( $job, Job_Repository::SKIPPED, $this->reason( $eligible ) );
			return;
		}
		if ( ! $this->attachments->is_missing_alt( $id ) ) {
			// A worker may have died after saving. Its text is then already in place.
			$ours = null !== $job->candidate && get_post_meta( $id, Attachment_Repository::META_ALT, true ) === $job->candidate;
			$this->jobs->finish( $job, $ours ? Job_Repository::SUCCEEDED : Job_Repository::SKIPPED, $ours ? null : 'has_alt_text' );
			return;
		}

		$alt_state   = $this->attachments->alt_state( $id );
		$fingerprint = $this->settings->fingerprint();
		$suggestion  = $this->service->suggest( $id, $job->source );
		if ( is_wp_error( $suggestion ) ) {
			$this->handle_error( $job, $suggestion );
			return;
		}

		$this->status->succeeded();
		$this->jobs->record(
			$job,
			array(
				'candidate'            => $suggestion->alt_text,
				'provider_id'          => $suggestion->provider_id,
				'model_id'             => $suggestion->model_id,
				'settings_fingerprint' => $fingerprint,
				'source_fingerprint'   => $suggestion->fingerprint,
			)
		);

		$this->apply( $job, $suggestion, $alt_state, $fingerprint );
	}

	/**
	 * Saves the suggestion if nothing changed since the job started. Otherwise leaves it to a person.
	 *
	 * @param object     $job         Job.
	 * @param Suggestion $suggestion  Suggestion.
	 * @param string     $alt_state   Alt state before the request.
	 * @param string     $fingerprint Settings fingerprint before the request.
	 * @return void
	 */
	private function apply( object $job, Suggestion $suggestion, string $alt_state, string $fingerprint ): void {
		$id = (int) $job->attachment_id;
		$this->settings->refresh();
		$this->attachments->refresh( $id );
		$settings = $this->settings->all();

		$eligible = $this->attachments->check_eligible( $id );
		if ( is_wp_error( $eligible ) ) {
			$this->jobs->finish( $job, Job_Repository::SKIPPED, $this->reason( $eligible ) );
			return;
		}
		if ( ! $this->attachments->is_missing_alt( $id ) ) {
			$this->jobs->finish( $job, Job_Repository::SKIPPED, 'has_alt_text' );
			return;
		}

		$review = null;
		if ( Suggestion::STATUS_OK !== $suggestion->status ) {
			$review = $suggestion->reasons[0] ?? $suggestion->status;
		} elseif ( ! $this->settings->can_process() || $this->settings->fingerprint() !== $fingerprint ) {
			$review = 'settings_changed';
		} elseif ( $this->attachments->alt_state( $id ) !== $alt_state ) {
			$review = 'alt_text_changed';
		} elseif ( $this->images->fingerprint( $id ) !== $suggestion->fingerprint ) {
			$review = 'image_changed';
		} elseif ( array() !== Output_Policy::from_settings( $settings )->check( $suggestion->alt_text ) ) {
			$review = 'policy_changed';
		} elseif ( 'auto_missing' !== $settings['apply_mode'] || 'auto_missing' !== $job->apply_mode ) {
			$review = 'review_all';
		}
		if ( null !== $review ) {
			$this->jobs->finish( $job, Job_Repository::REVIEW, $review );
			return;
		}

		// Last check before saving: the job may have been canceled while the request was running.
		if ( ! $this->jobs->owns( $job ) ) {
			return;
		}
		if ( $this->attachments->fill_missing_alt( $id, $suggestion->alt_text ) ) {
			$this->jobs->finish( $job, Job_Repository::SUCCEEDED );
		} else {
			$this->jobs->finish( $job, Job_Repository::REVIEW, 'alt_text_changed' );
		}
	}

	/**
	 * Decides what happens to a job after an error.
	 *
	 * @param object    $job   Job.
	 * @param \WP_Error $error Error from the generation service.
	 * @return void
	 */
	private function handle_error( object $job, \WP_Error $error ): void {
		$reason = $this->reason( $error );
		$data   = $error->get_error_data();

		if ( in_array( $reason, self::SITE_ERRORS, true ) ) {
			$this->status->block( $reason );
			$this->jobs->defer( $job, time(), $reason, false );
			return;
		}
		if ( 'no_consent' === $reason ) {
			$this->jobs->defer( $job, time(), $reason, false );
			return;
		}
		if ( 'limit_reached' === $reason ) {
			$this->jobs->defer( $job, max( $this->limiter->available_at(), time() + MINUTE_IN_SECONDS ), $reason, false );
			return;
		}
		if ( 'file_missing' === $reason && time() - strtotime( $job->created_at . ' UTC' ) < self::FILE_WAIT ) {
			$this->jobs->defer( $job, time() + 2 * MINUTE_IN_SECONDS, $reason, false );
			return;
		}

		if ( ! empty( $data['retryable'] ) && (int) $job->attempts < $this->settings->all()['max_attempts'] ) {
			$wait = self::BACKOFF[ min( (int) $job->attempts, count( self::BACKOFF ) ) - 1 ];
			$this->jobs->defer( $job, time() + $wait + wp_rand( 0, intdiv( $wait, 4 ) ), $reason, true );
			return;
		}

		// Nothing was sent for local problems such as an unsupported file: that is a skip, not a failure.
		$failed = ! empty( $data['attempted'] ) || ! empty( $data['retryable'] );
		$this->jobs->finish( $job, $failed ? Job_Repository::FAILED : Job_Repository::SKIPPED, $reason );
	}

	/**
	 * Short reason code of an error.
	 *
	 * @param \WP_Error $error Error.
	 * @return string
	 */
	private function reason( \WP_Error $error ): string {
		return substr( (string) $error->get_error_code(), strlen( 'brain_alt_text_' ) );
	}
}
