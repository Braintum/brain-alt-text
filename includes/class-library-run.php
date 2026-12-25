<?php
/**
 * Library scan and bulk run.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The run state must be atomic and uncached, and the scan must not load the whole library.

/**
 * Walks through the Media Library in small steps, first to count and then to queue.
 *
 * The scan only counts, so an administrator sees the numbers before anything can
 * cost money. Queueing is a second walk over the same images. The position is
 * stored after every step with a version number: a step saves only if nobody
 * changed the run meanwhile. So a crash repeats at most one step, two processes
 * never work on the same step, and a cancellation always wins.
 *
 * @since 0.1.0
 */
class Library_Run {

	const NONE     = 'none';
	const SCANNING = 'scanning';
	const READY    = 'ready';
	const QUEUEING = 'queueing';
	const LIMITED  = 'limited';
	const DONE     = 'done';
	const CANCELED = 'canceled';

	/**
	 * Images per step.
	 */
	const CHUNK = 200;

	/**
	 * Seconds after which a step counts as crashed.
	 */
	const LEASE = 60;

	const DEFAULTS = array(
		'id'            => '',
		'phase'         => self::NONE,
		'include_blank' => false,
		'cursor'        => 0,
		'high_water'    => 0,
		'limit'         => 0,
		'lease_until'   => 0,
		'updated_at'    => 0,
		'counts'        => array(
			'images'      => 0,
			'candidates'  => 0,
			'blank'       => 0,
			'has_alt'     => 0,
			'marked'      => 0,
			'unsupported' => 0,
			'known'       => 0,
		),
	);

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 *
	 * @param Settings              $settings    Settings.
	 * @param Job_Repository        $jobs        Job queue.
	 * @param Attachment_Repository $attachments Attachments.
	 */
	public function __construct(
		private Settings $settings,
		private Job_Repository $jobs,
		private Attachment_Repository $attachments
	) {}

	/**
	 * Current run.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed> See DEFAULTS.
	 */
	public function get(): array {
		return $this->read()[1];
	}

	/**
	 * Whether a run still has steps to do.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return in_array( $this->get()['phase'], array( self::SCANNING, self::QUEUEING ), true );
	}

	/**
	 * Starts to count images without alt text. Sends and queues nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $include_blank Whether images with an empty alt text count as missing. It may be empty on purpose.
	 * @return bool False when a run is active.
	 */
	public function start_scan( bool $include_blank ): bool {
		global $wpdb;

		list( $version, $run ) = $this->read();
		if ( in_array( $run['phase'], array( self::SCANNING, self::QUEUEING ), true ) ) {
			return false;
		}

		return $this->write(
			$version,
			array_merge(
				self::DEFAULTS,
				array(
					'id'            => wp_generate_uuid4(),
					'phase'         => self::SCANNING,
					'include_blank' => $include_blank,
					// Newer uploads belong to the upload automation.
					'high_water'    => (int) $wpdb->get_var( "SELECT MAX( ID ) FROM {$wpdb->posts}" ),
				)
			)
		);
	}

	/**
	 * Starts to queue the counted images, or continues after the limit of one run was reached.
	 *
	 * @since 0.1.0
	 *
	 * @param string $id Run the administrator confirmed.
	 * @return bool False when that run is not waiting for a start.
	 */
	public function start_queueing( string $id ): bool {
		list( $version, $run ) = $this->read();
		if ( $run['id'] !== $id || ! in_array( $run['phase'], array( self::READY, self::LIMITED ), true ) || ! $this->settings->can_process() ) {
			return false;
		}
		if ( self::READY === $run['phase'] ) {
			$run['cursor'] = 0;
		}
		$run['phase'] = self::QUEUEING;
		$run['limit'] = $this->jobs->count_run( $id ) + $this->settings->all()['max_images_run'];

		return $this->write( $version, $run );
	}

	/**
	 * Ends the run. Jobs that are already queued are not changed here.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function cancel(): void {
		for ( $try = 0; $try < 10; $try++ ) {
			list( $version, $run ) = $this->read();
			if ( in_array( $run['phase'], array( self::NONE, self::DONE, self::CANCELED ), true ) ) {
				return;
			}
			$run['phase']       = self::CANCELED;
			$run['lease_until'] = 0;
			if ( $this->write( $version, $run ) ) {
				return;
			}
		}
	}

	/**
	 * Works on the run for a limited time.
	 *
	 * @since 0.1.0
	 *
	 * @param int $seconds No new step starts after this time.
	 * @return void
	 */
	public function work( int $seconds ): void {
		$end = time() + $seconds;
		do {
			$more = $this->step();
		} while ( $more && time() < $end );
	}

	/**
	 * Does one step.
	 *
	 * @return bool Whether another step may follow now.
	 */
	private function step(): bool {
		list( $version, $run ) = $this->read();
		$queueing              = self::QUEUEING === $run['phase'];
		if ( ( ! $queueing && self::SCANNING !== $run['phase'] ) || $run['lease_until'] > time() ) {
			return false;
		}
		if ( $queueing && ! $this->settings->can_process() ) {
			return false;
		}

		$run['lease_until'] = time() + self::LEASE;
		if ( ! $this->write( $version, $run ) ) {
			return false;
		}

		$run                = $this->walk( $run );
		$run['lease_until'] = 0;
		if ( $this->write( $version + 1, $run ) ) {
			return in_array( $run['phase'], array( self::SCANNING, self::QUEUEING ), true );
		}

		// Canceled during this step: also cancel what it just queued.
		$now = $this->get();
		if ( $now['id'] === $run['id'] && self::CANCELED === $now['phase'] ) {
			$this->jobs->cancel_all( $run['id'] );
		}

		return false;
	}

	/**
	 * Handles the next images and moves the position.
	 *
	 * @param array<string, mixed> $run Run.
	 * @return array<string, mixed>
	 */
	private function walk( array $run ): array {
		global $wpdb;

		$ids = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s AND ID > %d AND ID <= %d ORDER BY ID LIMIT %d",
					'image/%',
					$run['cursor'],
					$run['high_water'],
					self::CHUNK
				)
			)
		);
		_prime_post_caches( $ids, false, true );

		$queueing = self::QUEUEING === $run['phase'];
		$statuses = $this->jobs->statuses( $ids );
		$left     = $queueing ? $run['limit'] - $this->jobs->count_run( $run['id'] ) : 0;
		$mode     = $this->settings->all()['apply_mode'];

		foreach ( $ids as $id ) {
			$kind = $this->classify( $id, $statuses[ $id ] ?? null );
			if ( 'blank' === $kind && $run['include_blank'] ) {
				$kind = 'candidates';
			}

			if ( ! $queueing ) {
				++$run['counts']['images'];
				++$run['counts'][ $kind ];
			} elseif ( 'candidates' === $kind ) {
				if ( $left <= 0 ) {
					$run['phase'] = self::LIMITED;
					return $run;
				}
				$left -= (int) $this->jobs->enqueue( $id, 'bulk', $mode, 0, $run['id'] );
			}
			$run['cursor'] = $id;
		}

		if ( count( $ids ) < self::CHUNK ) {
			$run['phase'] = $queueing ? self::DONE : self::READY;
		}

		return $run;
	}

	/**
	 * Decides what an image is for this run. The worker checks everything again later.
	 *
	 * @param int         $id     Attachment ID.
	 * @param string|null $status Status of its job.
	 * @return string Key in the counts.
	 */
	private function classify( int $id, ?string $status ): string {
		$eligible = $this->attachments->check_eligible( $id );
		if ( is_wp_error( $eligible ) ) {
			return in_array( $eligible->get_error_code(), array( 'brain_alt_text_decorative', 'brain_alt_text_excluded' ), true ) ? 'marked' : 'unsupported';
		}
		if ( ! $this->attachments->is_missing_alt( $id ) ) {
			return 'has_alt';
		}
		if ( null !== $status && Job_Repository::CANCELED !== $status ) {
			return 'known';
		}

		return Attachment_Repository::ALT_BLANK === $this->attachments->alt_state( $id ) ? 'blank' : 'candidates';
	}

	/**
	 * Reads the run.
	 *
	 * @return array{int, array<string, mixed>} Version and run.
	 */
	private function read(): array {
		global $wpdb;

		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT run_version, run_data FROM %i WHERE id = 1', Installer::state_table() ) );
		$data = json_decode( (string) ( $row->run_data ?? '' ), true );

		return array( (int) ( $row->run_version ?? 0 ), array_replace_recursive( self::DEFAULTS, is_array( $data ) ? $data : array() ) );
	}

	/**
	 * Saves the run if it still has the given version.
	 *
	 * @param int                  $version Version that was read.
	 * @param array<string, mixed> $run     Run.
	 * @return bool
	 */
	private function write( int $version, array $run ): bool {
		global $wpdb;

		$run['updated_at'] = time();

		return 1 === $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET run_data = %s, run_version = %d WHERE id = 1 AND run_version = %d',
				Installer::state_table(),
				(string) wp_json_encode( $run ),
				$version + 1,
				$version
			)
		);
	}
}
