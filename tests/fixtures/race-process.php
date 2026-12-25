<?php
/**
 * Child process of ConcurrencyTest. Loads WordPress on the test database and competes with its siblings.
 *
 * Usage: php race-process.php <mode> <start time> [ID]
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

// Same uploads directory as the parent, see bootstrap.php.
add_filter(
	'upload_dir',
	static function ( $dirs ) {
		$base = get_temp_dir() . 'brain_alt_text_test_uploads';
		foreach ( array( 'path', 'basedir' ) as $key ) {
			$dirs[ $key ] = str_replace( WP_CONTENT_DIR . '/uploads', $base, $dirs[ $key ] );
		}
		return $dirs;
	}
);

require __DIR__ . '/fake-providers.php';
BrainAltText\Tests\Fake_State::reset();
WordPress\AiClient\AiClient::defaultRegistry()->registerProvider( BrainAltText\Tests\Fake_Alpha::class );
// Slow enough that the other processes arrive while a request is running, also on a busy machine.
BrainAltText\Tests\Fake_State::$during = static fn() => usleep( 'suggest' === $argv[1] ? 1000000 : 100000 );

$id     = (int) ( $argv[3] ?? 0 );
$plugin = new BrainAltText\Plugin();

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
} elseif ( 'library' === $argv[1] ) {
	for ( $i = 0; $i < 60; $i++ ) {
		$plugin->queue()->work_on_library( 1 );
		usleep( 5000 );
	}
} elseif ( 'library-cancel' === $argv[1] ) {
	// One process cancels as soon as the others have queued the first images.
	if ( 0 === (int) $argv[4] ) {
		$jobs  = new BrainAltText\Job_Repository();
		$until = microtime( true ) + 10;
		while ( 0 === $jobs->counts()['queued'] && microtime( true ) < $until ) {
			usleep( 1000 );
		}
		$plugin->queue()->cancel();
	} else {
		$plugin->queue()->work_on_library( 2 );
	}
} elseif ( 'suggest' === $argv[1] ) {
	$wins[] = is_wp_error( $plugin->reviews()->generate( $id ) ) ? 0 : 1;
} elseif ( 'worker' === $argv[1] ) {
	for ( $i = 0; $i < 12; $i++ ) {
		$plugin->worker()->run();
		usleep( 50000 );
	}
	$wins[] = count( preg_grep( '/generate/', BrainAltText\Tests\Fake_State::$calls ) );
} elseif ( 'save' === $argv[1] ) {
	$wins[] = ( new BrainAltText\Attachment_Repository() )->fill_missing_alt( $id, 'Text of process ' . getmypid() ) ? 1 : 0;
} else {
	$wins[] = ( new BrainAltText\Worker_Lock() )->acquire( 300 ) ? 1 : 0;
}

echo 'RESULT:' . wp_json_encode( $wins );
