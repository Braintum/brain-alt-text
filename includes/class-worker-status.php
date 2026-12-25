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
 * @since 0.1.0
 */
class Worker_Status {

	const OPTION = 'brain_alt_text_worker';

	/**
	 * Current status.
	 *
	 * @since 0.1.0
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
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_blocked(): bool {
		return '' !== $this->get()['blocked_reason'];
	}

	/**
	 * Stops the worker.
	 *
	 * @since 0.1.0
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
	 * @since 0.1.0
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
	 * @since 0.1.0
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
