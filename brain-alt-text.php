<?php
/**
 * Plugin Name:       Brain Alt Text
 * Description:       Suggests accessible alternative text for Media Library images, using the AI provider you connect in WordPress.
 * Version:           1.0.0
 * Requires at least: 7.0
 * Requires PHP:      8.3
 * Author:            Braintum
 * Author URI:        https://www.braintum.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       brain-alt-text
 * Domain Path:       /languages
 *
 * @package BrainAltText
 */

defined( 'ABSPATH' ) || exit;

// This file must stay parseable on old PHP versions so the version guard can run.
if ( defined( 'BRAIN_ALT_TEXT_VERSION' ) ) {
	return;
}

define( 'BRAIN_ALT_TEXT_VERSION', '1.0.0' );
define( 'BRAIN_ALT_TEXT_FILE', __FILE__ );
define( 'BRAIN_ALT_TEXT_PATH', plugin_dir_path( __FILE__ ) );
define( 'BRAIN_ALT_TEXT_MIN_PHP', '8.3' );
define( 'BRAIN_ALT_TEXT_MIN_WP', '7.0' );

/**
 * Whether the server meets the minimum PHP and WordPress versions.
 *
 * @since 1.0.0
 *
 * @return bool
 */
function brain_alt_text_meets_requirements() {
	return version_compare( PHP_VERSION, BRAIN_ALT_TEXT_MIN_PHP, '>=' )
		&& is_wp_version_compatible( BRAIN_ALT_TEXT_MIN_WP );
}

/**
 * Prints an admin notice on the Plugins screen explaining why the plugin did not load.
 *
 * @since 1.0.0
 *
 * @return void
 */
function brain_alt_text_requirements_notice() {
	$screen = get_current_screen();
	if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) || ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	$message = sprintf(
		/* translators: 1: Required PHP version, 2: Required WordPress version. */
		__( 'Brain Alt Text requires PHP %1$s or later and WordPress %2$s or later. It has not been loaded.', 'brain-alt-text' ),
		BRAIN_ALT_TEXT_MIN_PHP,
		BRAIN_ALT_TEXT_MIN_WP
	);

	printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $message ) );
}

if ( ! brain_alt_text_meets_requirements() ) {
	add_action( 'admin_notices', 'brain_alt_text_requirements_notice' );
	add_action( 'network_admin_notices', 'brain_alt_text_requirements_notice' );
	return;
}

require_once BRAIN_ALT_TEXT_PATH . 'includes/autoload.php';

register_activation_hook( __FILE__, array( \BrainAltText\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \BrainAltText\Installer::class, 'deactivate' ) );

( new \BrainAltText\Plugin() )->boot();
