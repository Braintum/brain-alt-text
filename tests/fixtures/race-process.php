<?php
/**
 * Child process of ConcurrencyTest. Loads WordPress on the test database and competes with its siblings.
 *
 * Usage: php race-process.php <reserve|claim|lock> <start time>
 *
 * @package BrainAltText\Tests
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$_SERVER['HTTP_HOST']       = 'example.org';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

define( 'DISABLE_WP_CRON', true );
require dirname( __DIR__ ) . '/wp-tests-config.php';
require ABSPATH . 'wp-settings.php';
if ( ! defined( 'BRAIN_ALT_TEXT_VERSION' ) ) {
	require dirname( __DIR__, 2 ) . '/brain-alt-text.php';
}

time_sleep_until( max( (float) $argv[2], microtime( true ) + 0.001 ) );

$wins = array();
if ( 'reserve' === $argv[1] ) {
	$limiter = new BrainAltText\Rate_Limiter( new BrainAltText\Settings() );
	for ( $i = 0; $i < 10; $i++ ) {
		$wins[] = $limiter->reserve() ? 1 : 0;
	}
} elseif ( 'claim' === $argv[1] ) {
	$jobs = new BrainAltText\Job_Repository();
	for ( $i = 0; $i < 40; $i++ ) {
		$job = $jobs->claim( 300 );
		if ( $job ) {
			$wins[] = (int) $job->attachment_id;
		}
	}
} else {
	$wins[] = ( new BrainAltText\Worker_Lock() )->acquire( 300 ) ? 1 : 0;
}

echo 'RESULT:' . wp_json_encode( $wins );
