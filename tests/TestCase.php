<?php
/**
 * Base test case.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Settings;
use WordPress\AiClient\AiClient;

require_once __DIR__ . '/fixtures/fake-providers.php';

/**
 * Registers the fake providers, blocks the network and creates image fixtures.
 */
abstract class TestCase extends \WP_UnitTestCase {

	/** @var string[] URLs requested through the WordPress HTTP API. */
	protected array $http_requests = array();

	public function set_up(): void {
		parent::set_up();
		$registry = AiClient::defaultRegistry();
		foreach ( array( Fake_Alpha::class, Fake_Beta::class ) as $provider ) {
			if ( ! $registry->hasProvider( $provider ) ) {
				$registry->registerProvider( $provider );
			}
		}
		Fake_State::reset();

		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				$this->http_requests[] = $url;
				return new \WP_Error( 'blocked', 'No network in tests.' );
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/** Selects, approves and enables a provider. */
	protected function approve( string $provider = 'alpha', array $more = array() ): Settings {
		$settings = new Settings();
		$settings->update( array( 'provider_id' => $provider ) + $more );
		$this->assertTrue( $settings->grant_consent( $provider ) );
		$settings->update( array( 'enabled' => true ) );
		return $settings;
	}

	/** Creates an attachment whose file has the given bytes. */
	protected function attach( string $name, string $bytes, string $mime, array $post = array() ): int {
		$upload = wp_upload_bits( $name, null, $bytes );
		$this->assertFalse( $upload['error'] );
		return self::factory()->attachment->create_object( $upload['file'], 0, array( 'post_mime_type' => $mime ) + $post );
	}

	/** Encodes a two-color test image. */
	protected function image( string $format = 'jpeg', int $width = 200, int $height = 100 ): string {
		$image = imagecreatetruecolor( $width, $height );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );
		imagefilledrectangle( $image, 0, 0, intdiv( $width, 2 ), $height, imagecolorallocate( $image, 200, 30, 30 ) );
		ob_start();
		( 'image' . $format )( $image );
		return (string) ob_get_clean();
	}
}
