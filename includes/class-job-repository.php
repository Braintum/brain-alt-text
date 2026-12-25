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
 * @since 1.0.0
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
	 * Reason kept forever: a person rejected the suggestion.
	 */
	const REASON_DISMISSED = 'dismissed';

	/**
	 * Statuses of jobs that have not ended.
	 */
	const ACTIVE = array( self::QUEUED, self::RETRY_WAIT, self::RUNNING );

	/**
	 * Adds a job unless the attachment already has one in any state.
	 *
	 * A bulk run also takes over canceled jobs, because an administrator asked for the whole library again.
	 *
	 * @since 1.0.0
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
			"INSERT IGNORE INTO %i ( attachment_id, run_id, source, apply_mode, status, available_at, created_at, updated_at ) VALUES ( %d, NULLIF( %s, '' ), %s, %s, %s, %s, %s, %s )",
			Installer::jobs_table(),
			$attachment_id,
			(string) $run_id,
			$source,
			$apply_mode,
			self::QUEUED,
			$this->date( $delay ),
			$now,
			$now
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		if ( 1 === $wpdb->query( $sql ) ) {
			return true;
		}
		if ( null === $run_id ) {
			return false;
		}

		return 1 === $wpdb->update(
			Installer::jobs_table(),
			array(
				'run_id'       => $run_id,
				'source'       => $source,
				'apply_mode'   => $apply_mode,
				'status'       => self::QUEUED,
				'attempts'     => 0,
				'available_at' => $this->date( $delay ),
				'reason'       => null,
				'candidate'    => null,
				'finished_at'  => null,
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array(
				'attachment_id' => $attachment_id,
				'status'        => self::CANCELED,
			)
		);
	}

	/**
	 * Job of an attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return object|null
	 */
	public function find( int $attachment_id ): ?object {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attachment_id = %d', Installer::jobs_table(), $attachment_id ) );
	}

	/**
	 * Jobs of several attachments.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $attachment_ids Attachment IDs.
	 * @return array<int, object> Jobs by attachment ID.
	 */
	public function find_many( array $attachment_ids ): array {
		global $wpdb;

		if ( array() === $attachment_ids ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $attachment_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only %d placeholders are added, one for each ID.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE attachment_id IN ( $placeholders )", array_merge( array( Installer::jobs_table() ), $attachment_ids ) )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return array_column( $rows, null, 'attachment_id' );
	}

	/**
	 * Gives the next due job to a worker and counts the attempt.
	 *
	 * The attempt is counted first, so a crash during a request cannot lead to endless paid retries.
	 *
	 * @since 1.0.0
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
	 * @since 1.0.0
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
	 * @since 1.0.0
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
	 * @since 1.0.0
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
	 * @since 1.0.0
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
	 * @since 1.0.0
	 *
	 * @param int $max_attempts Attempt limit.
	 * @return void
	 */
	public function recover_expired( int $max_attempts ): void {
		global $wpdb;

		$table = Installer::jobs_table();
		$now   = $this->date();
		$this->end_interrupted_manual( $now );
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
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function release_running(): void {
		global $wpdb;

		$this->end_interrupted_manual();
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
	 * Cancels a job that has not ended. A request that is already on its way may still be billed.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool Whether a job was canceled.
	 */
	public function cancel( int $attachment_id ): bool {
		return $this->close( $attachment_id, self::CANCELED, 'canceled', self::ACTIVE );
	}

	/**
	 * Cancels all waiting and running jobs, except suggestions a person is waiting for.
	 *
	 * @since 1.0.0
	 *
	 * @param string|null $run_id Only jobs of this bulk run.
	 * @return int Number of canceled jobs.
	 */
	public function cancel_all( ?string $run_id = null ): int {
		global $wpdb;

		$now = $this->date();
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, reason = 'canceled', candidate = NULL, lease_token = NULL, lease_until = NULL, finished_at = %s, updated_at = %s
				WHERE ( status IN ( %s, %s ) OR ( status = %s AND source <> 'manual' ) ) AND ( %s = '' OR run_id = %s )",
				Installer::jobs_table(),
				self::CANCELED,
				$now,
				$now,
				self::QUEUED,
				self::RETRY_WAIT,
				self::RUNNING,
				(string) $run_id,
				(string) $run_id
			)
		);
	}

	/**
	 * Queues all failed jobs again. Only for an explicit request by a person.
	 *
	 * @since 1.0.0
	 *
	 * @return int Number of queued jobs.
	 */
	public function retry_failed(): int {
		global $wpdb;

		$now = $this->date();
		return (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, attempts = 0, available_at = %s, reason = NULL, candidate = NULL, finished_at = NULL, updated_at = %s WHERE status = %s',
				Installer::jobs_table(),
				self::QUEUED,
				$now,
				$now,
				self::FAILED
			)
		);
	}

	/**
	 * Starts a finished job again. Only for an explicit request by a person.
	 *
	 * @since 1.0.0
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
				WHERE attachment_id = %d AND status IN ( %s, %s, %s )',
				Installer::jobs_table(),
				self::QUEUED,
				$now,
				$now,
				$attachment_id,
				self::FAILED,
				self::SKIPPED,
				self::CANCELED
			)
		);
	}

	/**
	 * Reacts to a person changing existing alt text. Their decision wins over the job.
	 *
	 * @since 1.0.0
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $cleared       Whether the text was removed instead of replaced.
	 * @return void
	 */
	public function note_manual_change( int $attachment_id, bool $cleared ): void {
		if ( $cleared ) {
			$this->close( $attachment_id, self::SKIPPED, self::REASON_CLEARED, array_merge( self::ACTIVE, array( self::REVIEW, self::SUCCEEDED, self::SKIPPED, self::FAILED, self::CANCELED ) ) );
		} else {
			$this->close( $attachment_id, self::SKIPPED, 'manually_edited', self::ACTIVE );
		}
	}

	/**
	 * Ends an open review after a person saved alt text elsewhere, for example on the attachment screen.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $alt           Saved alt text.
	 * @return void
	 */
	public function note_saved_text( int $attachment_id, string $alt ): void {
		$job = $this->find( $attachment_id );
		if ( $job && self::REVIEW === $job->status ) {
			$used = $job->candidate === $alt;
			$this->close( $attachment_id, $used ? self::SUCCEEDED : self::SKIPPED, $used ? null : 'manually_edited', array( self::REVIEW ) );
		}
	}

	/**
	 * Ends an open review.
	 *
	 * @since 1.0.0
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $approved      Whether the suggestion was saved. Otherwise it was rejected.
	 * @return bool Whether there was an open review.
	 */
	public function end_review( int $attachment_id, bool $approved ): bool {
		return $this->close( $attachment_id, $approved ? self::SUCCEEDED : self::SKIPPED, $approved ? null : self::REASON_DISMISSED, array( self::REVIEW ) );
	}

	/**
	 * Ends open work on an image that was marked as decorative or excluded.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $reason        Reason code of the mark.
	 * @return void
	 */
	public function note_mark( int $attachment_id, string $reason ): void {
		$this->close( $attachment_id, self::SKIPPED, $reason, array_merge( self::ACTIVE, array( self::REVIEW ) ) );
	}

	/**
	 * Forgets a job that ended because of a mark, so the next library scan finds the image again.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $reason        Reason code of the mark.
	 * @return void
	 */
	public function forget_mark( int $attachment_id, string $reason ): void {
		global $wpdb;

		$wpdb->delete(
			Installer::jobs_table(),
			array(
				'attachment_id' => $attachment_id,
				'status'        => self::SKIPPED,
				'reason'        => $reason,
			)
		);
	}

	/**
	 * Starts a suggestion that a person is waiting for. Fails while another request for the image is running.
	 *
	 * The previous row is kept in memory, so restore() can bring it back when no suggestion was made.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $seconds       Lease time.
	 * @return object|null Job with the extra property `previous`.
	 */
	public function begin_manual( int $attachment_id, int $seconds ): ?object {
		global $wpdb;

		$now      = $this->date();
		$previous = $this->find( $attachment_id );
		$lease    = array(
			'source'      => 'manual',
			'apply_mode'  => 'review_all',
			'status'      => self::RUNNING,
			'lease_token' => wp_generate_uuid4(),
			'lease_until' => $this->date( $seconds ),
			'updated_at'  => $now,
		);

		if ( ! $previous ) {
			$started = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO %i ( attachment_id, source, apply_mode, status, attempts, lease_token, lease_until, available_at, created_at, updated_at ) VALUES ( %d, %s, %s, %s, 1, %s, %s, %s, %s, %s )',
					Installer::jobs_table(),
					$attachment_id,
					$lease['source'],
					$lease['apply_mode'],
					$lease['status'],
					$lease['lease_token'],
					$lease['lease_until'],
					$now,
					$now,
					$now
				)
			);
		} elseif ( self::RUNNING === $previous->status && $previous->lease_until >= $now ) {
			return null;
		} else {
			$started = $wpdb->update(
				Installer::jobs_table(),
				$lease,
				array(
					'id'          => $previous->id,
					'status'      => $previous->status,
					'lease_token' => $previous->lease_token,
					'updated_at'  => $previous->updated_at,
				)
			);
		}//end if
		if ( 1 !== $started ) {
			return null;
		}

		$job = $this->find( $attachment_id );
		if ( ! $job || $job->lease_token !== $lease['lease_token'] ) {
			return null;
		}
		$job->previous = $previous;

		return $job;
	}

	/**
	 * Brings back the state before begin_manual().
	 *
	 * @since 1.0.0
	 *
	 * @param object $job Job from begin_manual().
	 * @return void
	 */
	public function restore( object $job ): void {
		global $wpdb;

		if ( $job->previous ) {
			$this->update_owned( $job, array_diff_key( (array) $job->previous, array( 'id' => 0 ) ) );
			return;
		}

		$wpdb->delete(
			Installer::jobs_table(),
			array(
				'id'          => $job->id,
				'lease_token' => $job->lease_token,
			)
		);
	}

	/**
	 * Status of several attachments.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $attachment_ids Attachment IDs.
	 * @return array<int, string> Status by attachment ID. Attachments without a job are left out.
	 */
	public function statuses( array $attachment_ids ): array {
		global $wpdb;

		if ( array() === $attachment_ids ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $attachment_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only %d placeholders are added, one for each ID.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT attachment_id, status FROM %i WHERE attachment_id IN ( $placeholders )", array_merge( array( Installer::jobs_table() ), $attachment_ids ) )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return array_column( $rows, 'status', 'attachment_id' );
	}

	/**
	 * Number of jobs in each status.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		global $wpdb;

		$counts = array_fill_keys( array( self::QUEUED, self::RETRY_WAIT, self::RUNNING, self::REVIEW, self::SUCCEEDED, self::SKIPPED, self::FAILED, self::CANCELED ), 0 );
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS number FROM %i GROUP BY status', Installer::jobs_table() ) ) as $row ) {
			$counts[ $row->status ] = (int) $row->number;
		}

		return $counts;
	}

	/**
	 * Number of jobs a bulk run has added.
	 *
	 * @since 1.0.0
	 *
	 * @param string $run_id Bulk run.
	 * @return int
	 */
	public function count_run( string $run_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %s', Installer::jobs_table(), $run_id ) );
	}

	/**
	 * One page of jobs in a status, latest change first.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status   Status.
	 * @param int    $page     Page number, starting at 1.
	 * @param int    $per_page Jobs per page.
	 * @return object[]
	 */
	public function page( string $status, int $page, int $per_page ): array {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE status = %s ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d',
				Installer::jobs_table(),
				$status,
				$per_page,
				( max( 1, $page ) - 1 ) * $per_page
			)
		);
	}

	/**
	 * Deletes the job of an attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function delete( int $attachment_id ): void {
		global $wpdb;

		$wpdb->delete( Installer::jobs_table(), array( 'attachment_id' => $attachment_id ) );
	}

	/**
	 * Deletes old finished jobs. Reviews and decisions of a person are kept.
	 *
	 * @since 1.0.0
	 *
	 * @param int $days Days to keep finished jobs.
	 * @return int Number of deleted jobs.
	 */
	public function purge( int $days ): int {
		global $wpdb;

		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE status IN ( %s, %s, %s, %s ) AND finished_at < %s AND ( reason IS NULL OR reason NOT IN ( %s, %s ) ) LIMIT 5000',
				Installer::jobs_table(),
				self::SUCCEEDED,
				self::SKIPPED,
				self::FAILED,
				self::CANCELED,
				$this->date( -$days * DAY_IN_SECONDS ),
				self::REASON_CLEARED,
				self::REASON_DISMISSED
			)
		);
	}

	/**
	 * When the queue next needs a worker.
	 *
	 * @since 1.0.0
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
	 * @param ?string  $reason        Reason code.
	 * @param string[] $from          Statuses this applies to.
	 * @return bool
	 */
	private function close( int $attachment_id, string $status, ?string $reason, array $from ): bool {
		global $wpdb;

		$now          = $this->date();
		$placeholders = implode( ', ', array_fill( 0, count( $from ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only %s placeholders are added, one for each status.
		return 1 === $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, reason = NULLIF( %s, '' ), candidate = NULL, lease_token = NULL, lease_until = NULL, finished_at = %s, updated_at = %s WHERE attachment_id = %d AND status IN ( $placeholders )",
				array_merge( array( Installer::jobs_table(), $status, (string) $reason, $now, $now, $attachment_id ), $from )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
	}

	/**
	 * Ends manual requests whose process disappeared. The person can ask again, so they are never repeated unattended.
	 *
	 * An earlier decision of a person that the row still holds stays in force.
	 *
	 * @param string $expired_at Only requests whose lease ended before this date. All by default.
	 * @return void
	 */
	private function end_interrupted_manual( string $expired_at = '9999-12-31 00:00:00' ): void {
		global $wpdb;

		$now = $this->date();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET
					status = IF( reason IN ( %s, %s ), %s, %s ),
					reason = IF( reason IN ( %s, %s ), reason, 'worker_interrupted' ),
					candidate = NULL, lease_token = NULL, lease_until = NULL, finished_at = %s, updated_at = %s
				WHERE status = %s AND source = 'manual' AND lease_until < %s",
				Installer::jobs_table(),
				self::REASON_CLEARED,
				self::REASON_DISMISSED,
				self::SKIPPED,
				self::FAILED,
				self::REASON_CLEARED,
				self::REASON_DISMISSED,
				$now,
				$now,
				self::RUNNING,
				$expired_at
			)
		);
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
