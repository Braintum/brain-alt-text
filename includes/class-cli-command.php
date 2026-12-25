<?php
/**
 * WP-CLI commands.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Generates waiting alt text without WP-Cron, and shows the state.
 *
 * Output is not translated, like that of WP-CLI itself.
 *
 * @since 1.0.0
 */
class CLI_Command {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Plugin $plugin Service factory.
	 */
	public function __construct( private Plugin $plugin ) {}

	/**
	 * Processes waiting images, continues a bulk run and cleans up. Meant for a server cron job.
	 *
	 * Sends images to the approved AI provider, which may bill each request. The approval, the limits, Pause and the
	 * setting for automatic saving apply as always. Only images that already wait are processed: new uploads, if
	 * you switched them on, and bulk runs that you started. Two runs at the same time do not process an image twice.
	 *
	 * On a multisite network, add --url to choose the site, and use one cron job for each site.
	 *
	 * ## OPTIONS
	 *
	 * [--time=<seconds>]
	 * : Start no new images after this time. From 1 to 3600.
	 * ---
	 * default: 45
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Process what is waiting now.
	 *     $ wp brain-alt-text work
	 *     Success: Processed: 5. Waiting: 12.
	 *
	 *     # Crontab entry for every minute.
	 *     * * * * * wp brain-alt-text work --path=/var/www/html --quiet
	 *
	 * @since 1.0.0
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function work( $args, $assoc_args ): void {
		$seconds = $assoc_args['time'] ?? '45';
		if ( ! ctype_digit( (string) $seconds ) || $seconds < 1 || $seconds > 3600 ) {
			\WP_CLI::error( 'The time must be a number from 1 to 3600.' );
		}
		if ( ! Installer::maybe_install() ) {
			\WP_CLI::error( 'The database tables of Brain Alt Text could not be created.' );
		}

		$handled = $this->plugin->work( (int) $seconds );
		$state   = $this->plugin->overview()->get();
		$delay   = $state['counts']['waiting'] > 0 || ! $state['allowed'] ? $this->plugin->overview()->delay() : '';
		if ( '' !== $delay ) {
			// A warning and not an error, so a paused site does not send a mail every minute. The dashboard shows the problem.
			\WP_CLI::warning( $delay );
		}
		\WP_CLI::success( sprintf( 'Processed: %d. Waiting: %d.', $handled, $state['counts']['waiting'] ) );
	}

	/**
	 * Shows what is waiting and whether anything stops the work. Sends nothing.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp brain-alt-text status
	 *
	 * @since 1.0.0
	 *
	 * @param string[]              $args       Arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function status( $args, $assoc_args ): void {
		if ( ! Installer::is_installed() ) {
			\WP_CLI::error( 'Brain Alt Text has not been set up on this site.' );
		}

		$state = $this->plugin->overview()->get();
		$delay = $this->plugin->overview()->delay();
		$rows  = array(
			'state'         => '' === $delay ? 'ready' : $delay,
			'provider'      => trim( $state['provider'] . ' ' . $state['model'] ),
			'waiting'       => $state['counts']['waiting'],
			'in progress'   => $state['counts']['running'],
			'needs review'  => $state['counts']['review'],
			'failed'        => $state['counts']['failed'],
			'missing text'  => $state['coverage']['missing'],
			'requests used' => $state['usage'] . ' of ' . $state['limit'] . ' today',
			'server job'    => Server_Job::last_run() ? gmdate( 'Y-m-d H:i:s', Server_Job::last_run() ) . ' UTC' : 'never',
		);
		$items = array();
		foreach ( $rows as $name => $value ) {
			$items[] = array(
				'name'  => $name,
				'value' => $value,
			);
		}
		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $items, array( 'name', 'value' ) );
	}
}
