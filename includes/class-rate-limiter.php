<?php
/**
 * Request limits.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Limits need atomic, uncached updates of the plugin's own table.

/**
 * Hard limits per UTC day and per clock minute, for all requests of a site.
 *
 * One conditional UPDATE checks and counts at the same time, so parallel
 * processes cannot exceed a limit. The minute limit counts clock minutes: two
 * full minutes can follow each other directly.
 *
 * @since 0.1.0
 */
class Rate_Limiter {

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * Counts one request if both limits allow it. Any database problem counts as "not allowed".
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function reserve(): bool {
		global $wpdb;

		if ( ! Installer::maybe_install() ) {
			return false;
		}

		$settings = $this->settings->all();
		$minute   = intdiv( time(), MINUTE_IN_SECONDS );
		$day      = intdiv( time(), DAY_IN_SECONDS );

		// MySQL assigns from left to right, so the counters must be set before the day and minute they belong to.
		return 1 === $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET
					day_count = IF( usage_day = %d, day_count, 0 ) + 1,
					minute_count = IF( usage_minute = %d, minute_count, 0 ) + 1,
					usage_day = %d,
					usage_minute = %d
				WHERE id = 1
					AND ( usage_day <> %d OR day_count < %d )
					AND ( usage_minute <> %d OR minute_count < %d )',
				Installer::state_table(),
				$day,
				$minute,
				$day,
				$minute,
				$day,
				$settings['max_requests_day'],
				$minute,
				$settings['max_requests_minute']
			)
		);
	}

	/**
	 * Gives back a reservation when no request was sent.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function release(): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET
					day_count = IF( usage_day = %d AND day_count > 0, day_count - 1, day_count ),
					minute_count = IF( usage_minute = %d AND minute_count > 0, minute_count - 1, minute_count )
				WHERE id = 1',
				Installer::state_table(),
				intdiv( time(), DAY_IN_SECONDS ),
				intdiv( time(), MINUTE_IN_SECONDS )
			)
		);
	}

	/**
	 * When the next request may be sent.
	 *
	 * @since 0.1.0
	 *
	 * @return int Unix time; now or earlier when a request is possible.
	 */
	public function available_at(): int {
		$settings = $this->settings->all();
		$usage    = $this->usage();

		if ( $usage['day'] >= $settings['max_requests_day'] ) {
			return ( intdiv( time(), DAY_IN_SECONDS ) + 1 ) * DAY_IN_SECONDS;
		}
		if ( $usage['minute'] >= $settings['max_requests_minute'] ) {
			return ( intdiv( time(), MINUTE_IN_SECONDS ) + 1 ) * MINUTE_IN_SECONDS;
		}

		return time();
	}

	/**
	 * Requests counted in the current day and minute.
	 *
	 * @since 0.1.0
	 *
	 * @return array{day: int, minute: int}
	 */
	public function usage(): array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = 1', Installer::state_table() ) );

		return array(
			'day'    => $row && intdiv( time(), DAY_IN_SECONDS ) === (int) $row->usage_day ? (int) $row->day_count : 0,
			'minute' => $row && intdiv( time(), MINUTE_IN_SECONDS ) === (int) $row->usage_minute ? (int) $row->minute_count : 0,
		);
	}
}
