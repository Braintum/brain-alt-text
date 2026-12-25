<?php
/**
 * State of the site for the admin page.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Collects what the overview shows. Uses local data only and never contacts a provider.
 *
 * @since 1.0.0
 */
class Overview {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings         $settings Settings.
	 * @param Job_Repository   $jobs     Job queue.
	 * @param Library_Run      $run      Library run.
	 * @param Rate_Limiter     $limiter  Request limits.
	 * @param Worker_Status    $status   Worker status.
	 * @param Provider_Catalog $catalog  Providers.
	 */
	public function __construct(
		private Settings $settings,
		private Job_Repository $jobs,
		private Library_Run $run,
		private Rate_Limiter $limiter,
		private Worker_Status $status,
		private Provider_Catalog $catalog
	) {}

	/**
	 * Current state.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public function get(): array {
		$settings = $this->settings->all();
		$run      = $this->run->get();
		$counts   = $this->jobs->counts();
		$worker   = $this->status->get();
		$paused   = $this->status->is_paused();
		$allowed  = $this->settings->can_process();
		$queued   = '' === $run['id'] ? 0 : $this->jobs->count_run( $run['id'] );
		$waiting  = $counts[ Job_Repository::QUEUED ] + $counts[ Job_Repository::RETRY_WAIT ];
		$moving   = $allowed && ! $paused && '' === $worker['blocked_reason'];

		return array(
			'allowed'  => $allowed,
			'provider' => '' === $settings['provider_id'] ? '' : $this->catalog->name( $settings['provider_id'] ),
			'model'    => $settings['model_id'],
			'coverage' => ( new Coverage() )->counts(),
			'uploads'  => $settings['auto_uploads'],
			'review'   => 'review_all' === $settings['apply_mode'],
			'paused'   => $paused,
			'blocked'  => '' === $worker['blocked_reason'] ? '' : Labels::reason( $worker['blocked_reason'] ),
			'counts'   => array(
				'waiting'   => $waiting,
				'running'   => $counts[ Job_Repository::RUNNING ],
				'review'    => $counts[ Job_Repository::REVIEW ],
				'succeeded' => $counts[ Job_Repository::SUCCEEDED ],
				'failed'    => $counts[ Job_Repository::FAILED ],
				'skipped'   => $counts[ Job_Repository::SKIPPED ],
				'canceled'  => $counts[ Job_Repository::CANCELED ],
			),
			'usage'    => $this->limiter->usage()['day'],
			'limit'    => $settings['max_requests_day'],
			'pace'     => $settings['max_requests_minute'],
			'limited'  => $this->limiter->usage()['day'] >= $settings['max_requests_day'],
			'maxRun'   => $settings['max_images_run'],
			'run'      => array(
				'id'           => $run['id'],
				'phase'        => $run['phase'],
				'includeBlank' => $run['include_blank'],
				'percent'      => $run['high_water'] > 0 ? min( 100, (int) floor( 100 * $run['cursor'] / $run['high_water'] ) ) : 100,
				'counts'       => $run['counts'],
				'queued'       => $queued,
				'left'         => max( 0, $run['counts']['candidates'] - $queued ),
			),
			'last'     => $worker['last_success_at'] ? $this->ago( $worker['last_success_at'] ) : '',
			'cron'     => ! self::is_cron_disabled(),
			'late'     => $moving && $waiting > 0 && self::is_late(),
			'busy'     => Library_Run::SCANNING === $run['phase'] || ( $allowed && Library_Run::QUEUEING === $run['phase'] ) || ( $moving && $waiting + $counts[ Job_Repository::RUNNING ] > 0 ),
		);
	}

	/**
	 * Whether nothing starts background work: WP-Cron is switched off and no server job replaces it.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function is_cron_disabled(): bool {
		return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON && ! Server_Job::is_active();
	}

	/**
	 * Whether WP-Cron should have started the worker a while ago.
	 *
	 * @return bool
	 */
	private static function is_late(): bool {
		$next = wp_next_scheduled( Scheduler::WORKER_HOOK );

		return false === $next || $next < time() - ( self::is_cron_disabled() ? 2 : 5 ) * MINUTE_IN_SECONDS;
	}

	/**
	 * Why waiting images are not processed right now.
	 *
	 * @since 1.0.0
	 *
	 * @return string Empty when they are just waiting for their turn.
	 */
	public function delay(): string {
		$worker = $this->status->get();
		if ( ! $this->settings->can_process() ) {
			return Labels::reason( 'no_consent' );
		}
		if ( '' !== $worker['blocked_reason'] ) {
			return Labels::reason( $worker['blocked_reason'] );
		}
		if ( $this->status->is_paused() ) {
			return __( 'Background work is paused.', 'brain-alt-text' );
		}
		if ( $this->limiter->usage()['day'] >= $this->settings->all()['max_requests_day'] ) {
			return __( 'The daily limit is reached. Work continues by itself after midnight UTC.', 'brain-alt-text' );
		}
		if ( self::is_late() ) {
			return self::is_cron_disabled()
				? __( 'Background work does not start, because WP-Cron is switched off on this site.', 'brain-alt-text' )
				: __( 'Background work has not started. It needs visits to this site.', 'brain-alt-text' );
		}

		return '';
	}

	/**
	 * Time since a moment.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private function ago( int $time ): string {
		/* translators: %s: Time span, for example "5 minutes". */
		return sprintf( __( '%s ago', 'brain-alt-text' ), human_time_diff( $time ) );
	}
}
