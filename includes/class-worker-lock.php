<?php
/**
 * Worker lock.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- A lock needs atomic, uncached updates of the plugin's own table.

/**
 * Lets one worker per site run at a time. The lock expires, so a crashed worker cannot block the queue forever.
 *
 * @since 0.1.0
 */
class Worker_Lock {

	/**
	 * Token of the lock held by this object, or empty.
	 *
	 * @var string
	 */
	private string $token = '';

	/**
	 * Takes the lock if it is free or expired.
	 *
	 * @since 0.1.0
	 *
	 * @param int $seconds Seconds until the lock expires.
	 * @return bool
	 */
	public function acquire( int $seconds ): bool {
		global $wpdb;

		$token  = wp_generate_uuid4();
		$locked = 1 === $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET lock_token = %s, lock_until = %d WHERE id = 1 AND ( lock_token = '' OR lock_until < %d )",
				Installer::state_table(),
				$token,
				time() + $seconds,
				time()
			)
		);

		$this->token = $locked ? $token : '';

		return $locked;
	}

	/**
	 * Extends the lock. Fails when the lock was taken away, for example by deactivating the plugin.
	 *
	 * @since 0.1.0
	 *
	 * @param int $seconds Seconds until the lock expires.
	 * @return bool
	 */
	public function extend( int $seconds ): bool {
		global $wpdb;

		if ( '' === $this->token ) {
			return false;
		}

		// A new token makes sure that the row changes, so the number of changed rows is reliable.
		$token    = wp_generate_uuid4();
		$extended = 1 === $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET lock_token = %s, lock_until = %d WHERE id = 1 AND lock_token = %s',
				Installer::state_table(),
				$token,
				time() + $seconds,
				$this->token
			)
		);

		$this->token = $extended ? $token : '';

		return $extended;
	}

	/**
	 * Takes the lock away from any worker. That worker stops before its next job.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public static function revoke(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "UPDATE %i SET lock_token = '', lock_until = 0 WHERE id = 1", Installer::state_table() ) );
	}

	/**
	 * Releases the lock if this object still holds it.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function release(): void {
		global $wpdb;

		if ( '' !== $this->token ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET lock_token = '', lock_until = 0 WHERE id = 1 AND lock_token = %s", Installer::state_table(), $this->token ) );
			$this->token = '';
		}
	}
}
