<?php
/**
 * WordPress test suite configuration.
 *
 * Values come from environment variables so CI and local machines can differ.
 * Create tests/wp-tests-config.local.php (git-ignored) to override locally.
 *
 * The test suite DROPS AND RECREATES every table in the configured database.
 * Never point it at a database that holds real content.
 *
 * @package BrainAltText\Tests
 */

if ( file_exists( __DIR__ . '/wp-tests-config.local.php' ) ) {
	require __DIR__ . '/wp-tests-config.local.php';
}

$brain_alt_text_env = static function ( string $name, string $fallback ): string {
	$value = getenv( $name );
	return ( false === $value || '' === $value ) ? $fallback : $value;
};

if ( ! defined( 'ABSPATH' ) ) {
	// Default: the WordPress install this plugin lives in (wp-content/plugins/<plugin>/tests).
	define( 'ABSPATH', rtrim( $brain_alt_text_env( 'WP_CORE_DIR', dirname( __DIR__, 4 ) ), '/' ) . '/' );
}

defined( 'DB_NAME' ) || define( 'DB_NAME', $brain_alt_text_env( 'WP_TESTS_DB_NAME', 'brain_alt_text_tests' ) );
defined( 'DB_USER' ) || define( 'DB_USER', $brain_alt_text_env( 'WP_TESTS_DB_USER', 'root' ) );
defined( 'DB_PASSWORD' ) || define( 'DB_PASSWORD', $brain_alt_text_env( 'WP_TESTS_DB_PASSWORD', 'root' ) );
defined( 'DB_HOST' ) || define( 'DB_HOST', $brain_alt_text_env( 'WP_TESTS_DB_HOST', '127.0.0.1' ) );
defined( 'DB_CHARSET' ) || define( 'DB_CHARSET', 'utf8mb4' );
defined( 'DB_COLLATE' ) || define( 'DB_COLLATE', '' );

if ( ! preg_match( '/test/i', DB_NAME ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI test guard.
	fwrite( STDERR, 'Refusing to run: the test database name must contain "test" because the suite drops all tables.' . PHP_EOL );
	exit( 1 );
}

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Brain Alt Text Tests' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );

define( 'AUTH_KEY', 'brain-alt-text-tests' );
define( 'SECURE_AUTH_KEY', 'brain-alt-text-tests' );
define( 'LOGGED_IN_KEY', 'brain-alt-text-tests' );
define( 'NONCE_KEY', 'brain-alt-text-tests' );
define( 'AUTH_SALT', 'brain-alt-text-tests' );
define( 'SECURE_AUTH_SALT', 'brain-alt-text-tests' );
define( 'LOGGED_IN_SALT', 'brain-alt-text-tests' );
define( 'NONCE_SALT', 'brain-alt-text-tests' );
