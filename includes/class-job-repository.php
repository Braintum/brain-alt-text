<?php
/**
 * Job queue storage.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The queue lives in the plugin's own table and must not be cached.

/**
 * One row per attachment, holding its latest job.
 *
 * A running job belongs to the worker that knows its lease token. Every change
 * a worker makes checks that token, so a worker that was canceled or lost its
 * lease cannot finish the job.
 *
 * @since 0.1.0
 */
class Job_Repository {

	const QUEUED     = 'queued';
	const RUNNING    = 'running';
	const RETRY_WAIT = 'retry_wait';
	const REVIEW     = 'needs_review';
	const SUCCEEDED  = 'succeeded';
	const SKIPPED    = 'skipped';
	const FAILED     = 'failed';
	const CANCELED   = 'canceled';

	/**
	 * Reason kept forever: a person removed the alt text, so automation must not bring it back.
	 */
	const REASON_CLEARED = 'manually_cleared';

	/**
	 * Adds a job unless the attachment already has one in any state.
	 *
	 * @since 0.1.0
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string      $source        Where the job comes from: upload, bulk or manual.
	 * @param string      $apply_mode    Apply mode setting at this time.
	 * @param int         $delay         Seconds to wait before the first attempt.
	 * @param string|null $run_id        Bulk run.
	 * @return bool Whether a job was added.
	 */
	public function enqueue( int $attachment_id, string $source, string $apply_mode, int $delay = 0, ?string $run_id = null ): bool {
		global $wpdb;

		$now = $this->date();
		$sql = $wpdb->prepare(
			'INSERT IGNORE INTO %i ( attachment_id, source, apply_mode, status, available_at, created_at, updated_at ) VALUES ( %d, %s, %s, %s, %s, %s, %s )',
			Installer::jobs_table(),
			$attachment_id,
			$source,
			$apply_mode,
			self::QUEUED,
			$this->date( $delay ),
			$now,
			$now
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		if ( 1 !== $wpdb->query( $sql ) ) {
			return false;
		}
		if ( null !== $run_id ) {
			$wpdb->update( Installer::jobs_table(), array( 'run_id' => $run_id ), array( 'attachment_id' => $attachment_id ) );
		}

		return true;
	}

	/**
	 * Job of an attachment.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return object|null
	 */
	public function find( int $attachment_id ): ?object {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attachment_id = %d', Installer::jobs_table(), $attachment_id ) );
	}

	/**
	 * Gives the next due job to a worker and counts the attempt.
	 *
	 * The attempt is counted first, so a crash during a request cannot lead to endless paid retries.
	 *
	 * @since 0.1.0
	 *
	 * @param int $seconds Lease time.
	 * @return object|null
	 */
	public function claim( int $seconds ): ?object {
		global $wpdb;

		$table = Installer::jobs_table();
		for ( $try = 0; $try < 5; $try++ ) {
			$now = $this->date();
			$id  = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE status IN ( %s, %s ) AND available_at <= %s ORDER BY available_at, id LIMIT 1',
					$table,
					self::QUEUED,
					self::RETRY_WAIT,
					$now
				)
			);
			if ( ! $id ) {
				return null;
			}

			$claimed = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status = %s, attempts = attempts + 1, lease_token = %s, lease_until = %s, updated_at = %s WHERE id = %d AND status IN ( %s, %s ) AND available_at <= %s',
					$table,
					self::RUNNING,
					wp_generate_uuid4(),
					$this->date( $seconds ),
					$now,
					$id,
					self::QUEUED,
					self::RETRY_WAIT,
					$now
				)
			);
			if ( 1 === $claimed ) {
				return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );
			}
		}//end for

		return null;
	}

	/**
	 * Whether the worker still owns the job. False after cancellation or when the lease ran out.
	 *
	 * @since 0.1.0
	 *
	 * @param object $job Claimed job.
	 * @return bool
	 */
	public function owns( object $job ): bool {
		global $wpdb;

		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND status = %s AND lease_token = %s AND lease_until > %s',
				Installer::jobs_table(),
				$job->id,
				self::RUNNING,
				$job->lease_token,
				$this->date()
			)
		);
	}

	/**
	 * Stores details on a job the worker owns.
	 *
	 * @since 0.1.0
	 *
	 * @param object               $job  Claimed job.
	 * @param array<string, mixed> $data Columns.
	 * @return void
	 */
	public function record( object $job, array $data ): void {
		$this->update_owned( $job, $data );
	}

	/**
	 * Ends a job.
	 *
	 * @since 0.1.0
	 *
	 * @param object      $job    Claimed job.
	 * @param string      $status Final status or REVIEW.
	 * @param string|null $reason Reason code.
	 * @return bool False when the worker no longer owns the job.
	 */
	public function finish( object $job, string $status, ?string $reason = null ): bool {
		$data = array(
			'status'      => $status,
			'reason'      => $reason,
			'lease_token' => null,
			'lease_until' => null,
			'finished_at' => $this->date(),
		);
		if ( self::REVIEW !== $status ) {
			$data['candidate'] = null;
		}

		return $this->update_owned( $job, $data );
	}

	/**
	 * Puts a job back for later.
	 *
	 * @since 0.1.0
	 *
	 * @param object $job           Claimed job.
	 * @param int    $time          Unix time of the next attempt.
	 * @param string $reason        Reason code.
	 * @param bool   $count_attempt False when nothing was sent and the attempt must not count.
	 * @return bool False when the worker no longer owns the job.
	 */
	public function defer( object $job, int $time, string $reason, bool $count_attempt ): bool {
		return $this->update_owned(
			$job,
			array(
				'status'       => $count_attempt ? self::RETRY_WAIT : self::QUEUED,
				'attempts'     => $count_attempt ? (int) $job->attempts : max( 0, (int) $job->attempts - 1 ),
				'available_at' => gmdate( 'Y-m-d H:i:s', $time ),
				'reason'       => $reason,
				'lease_token'  => null,
				'lease_until'  => null,
			)
		);
	}

	/**
	 * Takes over jobs whose worker disappeared. Their request may have been billed, so the attempt still counts.
	 *
	 * @since 0.1.0
	 *
	 * @param int $max_attempts Attempt limit.
	 * @return void
	 */
	public function recover_expired( int $max_attempts ): void {
		global $wpdb;

		$table = Installer::jobs_table();
		$now   = $this->date();
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET
					finished_at = IF( attempts >= %d, %s, NULL ),
					status = IF( attempts >= %d, %s, %s ),
					available_at = %s, reason = %s, lease_token = NULL, lease_until = NULL, updated_at = %s
				WHERE status = %s AND lease_until < %s',
				$table,
				$max_attempts,
				$now,
				$max_attempts,
				self::FAILED,
				self::RETRY_WAIT,
				$now,
				'worker_interrupted',
				$now,
				self::RUNNING,
				$now
			)
		);
	}

	/**
	 * Takes running jobs away from their worker, for example on deactivation.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function release_running(): void {
		global $wpdb;

		$wpdb->update(
			Installer::jobs_table(),
			array(
				'status'      => self::RETRY_WAIT,
				'reason'      => 'worker_interrupted',
				'lease_token' => null,
				'lease_until' => null,
				'updated_at'  => $this->date(),
			),
			array( 'status' => self::RUNNING )
		);
	}

	/**
	 * Cancels a job that is not finished. A request that is already on its way may still be billed.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool Whether a job was canceled.
	 */
	public function cancel( int $attachment_id ): bool {
		return $this->close( $attachment_id, self::CANCELED, 'canceled', array( self::QUEUED, self::RETRY_WAIT, self::RUNNING, self::REVIEW ) );
	}

	/**
	 * Starts a finished job again. Only for an explicit request by a person.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool Whether the job was queued.
	 */
	public function retry( int $attachment_id ): bool {
		global $wpdb;

		$now = $this->date();
		return 1 === $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, attempts = 0, available_at = %s, reason = NULL, candidate = NULL, finished_at = NULL, updated_at = %s
				WHERE attachment_id = %d AND status IN ( %s, %s, %s, %s )',
				Installer::jobs_table(),
				self::QUEUED,
				$now,
				$now,
				$attachment_id,
				self::FAILED,
				self::SKIPPED,
				self::CANCELED,
				self::REVIEW
			)
		);
	}

	/**
	 * Reacts to a person changing existing alt text. Their decision wins over the job.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $cleared       Whether the text was removed instead of replaced.
	 * @return void
	 */
	public function note_manual_change( int $attachment_id, bool $cleared ): void {
		$active = array( self::QUEUED, self::RETRY_WAIT, self::RUNNING );
		if ( $cleared ) {
			$this->close( $attachment_id, self::SKIPPED, self::REASON_CLEARED, array_merge( $active, array( self::REVIEW, self::SUCCEEDED, self::SKIPPED, self::FAILED, self::CANCELED ) ) );
		} else {
			$this->close( $attachment_id, self::SKIPPED, 'manually_edited', $active );
		}
	}

	/**
	 * Deletes the job of an attachment.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function delete( int $attachment_id ): void {
		global $wpdb;

		$wpdb->delete( Installer::jobs_table(), array( 'attachment_id' => $attachment_id ) );
	}

	/**
	 * Deletes old finished jobs. Reviews and manually cleared images are kept.
	 *
	 * @since 0.1.0
	 *
	 * @param int $days Days to keep finished jobs.
	 * @return int Number of deleted jobs.
	 */
	public function purge( int $days ): int {
		global $wpdb;

		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE status IN ( %s, %s, %s, %s ) AND finished_at < %s AND ( reason IS NULL OR reason <> %s ) LIMIT 5000',
				Installer::jobs_table(),
				self::SUCCEEDED,
				self::SKIPPED,
				self::FAILED,
				self::CANCELED,
				$this->date( -$days * DAY_IN_SECONDS ),
				self::REASON_CLEARED
			)
		);
	}

	/**
	 * When the queue next needs a worker.
	 *
	 * @since 0.1.0
	 *
	 * @return int|null Unix time, or null when no work is waiting.
	 */
	public function next_due(): ?int {
		global $wpdb;

		$date = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MIN( due ) FROM (
					SELECT MIN( available_at ) AS due FROM %i WHERE status IN ( %s, %s )
					UNION ALL
					SELECT MIN( lease_until ) AS due FROM %i WHERE status = %s
				) AS work',
				Installer::jobs_table(),
				self::QUEUED,
				self::RETRY_WAIT,
				Installer::jobs_table(),
				self::RUNNING
			)
		);

		return null === $date ? null : (int) strtotime( $date . ' UTC' );
	}

	/**
	 * Ends a job from outside its worker.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string   $status        New status.
	 * @param string   $reason        Reason code.
	 * @param string[] $from          Statuses this applies to.
	 * @return bool
	 */
	private function close( int $attachment_id, string $status, string $reason, array $from ): bool {
		global $wpdb;

		$now          = $this->date();
		$placeholders = implode( ', ', array_fill( 0, count( $from ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only %s placeholders are added, one for each status.
		return 1 === $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, reason = %s, candidate = NULL, lease_token = NULL, lease_until = NULL, finished_at = %s, updated_at = %s WHERE attachment_id = %d AND status IN ( $placeholders )",
				array_merge( array( Installer::jobs_table(), $status, $reason, $now, $now, $attachment_id ), $from )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
	}

	/**
	 * Updates a job only while the worker holds its lease token.
	 *
	 * @param object               $job  Claimed job.
	 * @param array<string, mixed> $data Columns.
	 * @return bool
	 */
	private function update_owned( object $job, array $data ): bool {
		global $wpdb;

		return 1 === $wpdb->update(
			Installer::jobs_table(),
			$data + array( 'updated_at' => $this->date() ),
			array(
				'id'          => $job->id,
				'status'      => self::RUNNING,
				'lease_token' => $job->lease_token,
			)
		);
	}

	/**
	 * UTC date for the database.
	 *
	 * @param int $offset Seconds from now.
	 * @return string
	 */
	private function date( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}
}
