<?php // phpcs:ignore Squiz.Commenting.FileComment.Missing -- The block below is the file comment.
/**
 * PHPUnit bootstrap for the WordPress integration suite.
 *
 * @package BrainAltText\Tests
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

if ( false === getenv( 'WP_PHPUNIT__TESTS_CONFIG' ) ) {
	putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Test bootstrap only.
}

$brain_alt_text_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
if ( false === $brain_alt_text_tests_dir || '' === $brain_alt_text_tests_dir ) {
	$brain_alt_text_tests_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
}

require_once $brain_alt_text_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/brain-alt-text.php';
	}
);

// The suite deletes uploads it did not know before, so keep it away from the uploads of the site this copy lives in.
tests_add_filter(
	'upload_dir',
	static function ( $dirs ) {
		$base = get_temp_dir() . 'brain_alt_text_test_uploads';
		foreach ( array( 'path', 'basedir' ) as $key ) {
			$dirs[ $key ] = str_replace( WP_CONTENT_DIR . '/uploads', $base, $dirs[ $key ] );
		}
		return $dirs;
	}
);

require $brain_alt_text_tests_dir . '/includes/bootstrap.php';
require_once __DIR__ . '/TestCase.php';

// Create the tables before the first test: inside a test the suite would turn them into temporary tables.
BrainAltText\Installer::install();
