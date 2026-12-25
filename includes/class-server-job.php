<?php
/**
 * Server cron job that replaces WP-Cron.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Knows whether a server job runs the work with WP-CLI, and how to set one up.
 *
 * @since 1.0.0
 */
class Server_Job {

	/**
	 * Holds the Unix time of the last run.
	 */
	const OPTION = 'brain_alt_text_server_job';

	/**
	 * Notes that the job runs now.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function note(): void {
		update_option( self::OPTION, time(), false );
	}

	/**
	 * Time of the last run.
	 *
	 * @since 1.0.0
	 *
	 * @return int Unix time, or 0.
	 */
	public static function last_run(): int {
		return (int) get_option( self::OPTION );
	}

	/**
	 * Whether the job ran lately. The time leaves room for jobs that run every five minutes.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return self::last_run() > time() - 10 * MINUTE_IN_SECONDS;
	}

	/**
	 * Crontab line for the current site.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function crontab(): string {
		$line = '* * * * * wp brain-alt-text work --path=' . self::quote( untrailingslashit( ABSPATH ) );
		if ( is_multisite() ) {
			$line .= ' --url=' . self::quote( home_url() );
		}

		return $line . ' --quiet';
	}

	/**
	 * Quotes a value for the shell inside a crontab, where % means a new line.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function quote( string $value ): string {
		return "'" . str_replace( array( "'", '%' ), array( "'\\''", '\\%' ), $value ) . "'";
	}
}
