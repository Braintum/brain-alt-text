<?php
/**
 * Worker status.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers why the worker stopped and when it last succeeded.
 *
 * Problems such as rejected credentials affect every image. The worker then
 * stops until an administrator resumes it, instead of failing the whole queue.
 *
 * @since 1.0.0
 */
class Worker_Status {

	const OPTION = 'brain_alt_text_worker';

	/**
	 * Current status.
	 *
	 * @since 1.0.0
	 *
	 * @return array{blocked_reason: string, blocked_at: int, last_success_at: int}
	 */
	public function get(): array {
		wp_cache_delete( self::OPTION, 'options' );
		$stored   = get_option( self::OPTION );
		$defaults = array(
			'blocked_reason'  => '',
			'blocked_at'      => 0,
			'last_success_at' => 0,
		);

		return is_array( $stored ) ? array_merge( $defaults, array_intersect_key( $stored, $defaults ) ) : $defaults;
	}

	/**
	 * Whether the worker must not run.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_blocked(): bool {
		return '' !== $this->get()['blocked_reason'];
	}

	/**
	 * Whether an administrator paused the queue. Read without a cache, because a running worker must notice it.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_paused(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; see above.
		return '0' !== $wpdb->get_var( $wpdb->prepare( 'SELECT paused_at FROM %i WHERE id = 1', Installer::state_table() ) );
	}

	/**
	 * Pauses or continues the queue. A request that is already on its way still finishes.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $paused Whether to pause.
	 * @return void
	 */
	public function set_paused( bool $paused ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		$wpdb->update( Installer::state_table(), array( 'paused_at' => $paused ? time() : 0 ), array( 'id' => 1 ) );
	}

	/**
	 * Stops the worker.
	 *
	 * @since 1.0.0
	 *
	 * @param string $reason Reason code.
	 * @return void
	 */
	public function block( string $reason ): void {
		$this->save(
			array(
				'blocked_reason' => $reason,
				'blocked_at'     => time(),
			)
		);
	}

	/**
	 * Lets the worker run again.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function resume(): void {
		if ( $this->is_blocked() ) {
			$this->save(
				array(
					'blocked_reason' => '',
					'blocked_at'     => 0,
				)
			);
		}
	}

	/**
	 * Records a successful request.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function succeeded(): void {
		$this->save( array( 'last_success_at' => time() ) );
	}

	/**
	 * Saves changed values.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return void
	 */
	private function save( array $values ): void {
		update_option( self::OPTION, array_merge( $this->get(), $values ), false );
	}
}
