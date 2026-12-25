<?php
/**
 * Provider binding against the real core AI Client.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Generation_Request;
use BrainAltText\Generation_Result;
use BrainAltText\Prepared_Image;
use BrainAltText\WordPress_AI_Gateway;
use WordPress\AiClient\Providers\Http\Exception\ClientException;
use WordPress\AiClient\Providers\Http\Exception\NetworkException;
use WordPress\AiClient\Providers\Http\Exception\ServerException;

class GatewayTest extends TestCase {

	private function send( string $provider = 'alpha', string $model = '' ) {
		return ( new WordPress_AI_Gateway() )->generate(
			new Generation_Request( $provider, $model, 'System rules', 'Describe', new Prepared_Image( $this->image( 'png' ), 'image/png', 'hash' ) )
		);
	}

	private function assert_error( string $code, bool $retryable, bool $attempted, $error, array $more = array() ): void {
		$this->assertWPError( $error );
		$this->assertSame( 'brain_alt_text_' . $code, $error->get_error_code() );
		$this->assertSame(
			array(
				'retryable' => $retryable,
				'attempted' => $attempted,
			) + $more,
			$error->get_error_data()
		);
	}

	/** @dataProvider data_providers */
	public function test_only_the_approved_provider_is_contacted( string $approved, string $other ) {
		$result = $this->send( $approved );

		$this->assertInstanceOf( Generation_Result::class, $result );
		$this->assertSame( $approved, $result->provider_id );
		// The first model is text-only and must be passed over.
		$this->assertSame( $approved . '-vision', $result->model_id );
		$this->assertSame( array(), Fake_State::calls_to( $other ) );
		$this->assertSame( array(), $this->http_requests );
	}

	public static function data_providers(): array {
		return array(
			'first registered'  => array( 'alpha', 'beta' ),
			'second registered' => array( 'beta', 'alpha' ),
		);
	}

	/** Documents why the gateway binds a model first. If this fails, core changed and docs/ai-client-notes.md needs an update. */
	public function test_core_support_check_ignores_the_provider_restriction() {
		wp_ai_client_prompt( 'Hello' )->using_provider( 'alpha' )->is_supported_for_text_generation();

		$this->assertContains( 'beta:list', Fake_State::$calls );
	}

	public function test_unavailable_provider_never_falls_back() {
		Fake_State::$configured['alpha'] = false;
		$this->assert_error( 'provider_not_configured', false, false, $this->send() );
		$this->assert_error( 'provider_unavailable', false, false, $this->send( 'gone' ) );
		$this->assertSame( array(), Fake_State::calls_to( 'beta' ) );
	}

	public function test_exact_model_is_used_or_refused() {
		$this->assertSame( 'alpha-vision-pro', $this->send( 'alpha', 'alpha-vision-pro' )->model_id );

		Fake_State::$calls = array();
		foreach ( array( 'alpha-text', 'alpha-gone', 'beta-vision' ) as $model ) {
			$this->assert_error( 'model_unavailable', false, false, $this->send( 'alpha', $model ) );
		}
		$this->assertStringNotContainsString( 'generate', implode( ' ', Fake_State::$calls ) );
		$this->assertSame( array(), Fake_State::calls_to( 'beta' ) );
	}

	public function test_optional_settings_only_go_to_models_that_support_them() {
		$this->send( 'alpha', 'alpha-vision' );
		$this->assertSame( 'System rules', Fake_State::$config->getSystemInstruction() );
		$this->assertNull( Fake_State::$config->getMaxTokens() );
		$this->assertNull( Fake_State::$config->getOutputSchema() );

		$this->send( 'alpha', 'alpha-vision-pro' );
		$this->assertSame( WordPress_AI_Gateway::MAX_TOKENS, Fake_State::$config->getMaxTokens() );
		$this->assertSame( WordPress_AI_Gateway::RESPONSE_SCHEMA, Fake_State::$config->getOutputSchema() );
	}

	public function test_text_and_image_reach_the_model() {
		$this->send();
		$parts = Fake_State::$messages[0]->getParts();

		$this->assertCount( 1, Fake_State::$messages );
		$this->assertSame( 'Describe', $parts[0]->getText() );
		$this->assertSame( 'image/png', $parts[1]->getFile()->getMimeType() );
	}

	public function test_core_blocks_are_respected() {
		add_filter( 'wp_ai_client_prevent_prompt', '__return_true' );
		$this->assert_error( 'ai_blocked', false, false, $this->send() );
		$this->assertStringNotContainsString( 'generate', implode( ' ', Fake_State::$calls ) );
		remove_all_filters( 'wp_ai_client_prevent_prompt' );

		Fake_State::$calls = array();
		add_filter( 'wp_supports_ai', '__return_false' );
		$this->assert_error( 'ai_blocked', false, false, $this->send() );
		$this->assertSame( array(), Fake_State::$calls );
	}

	/** @dataProvider data_failures */
	public function test_failures_are_classified_without_vendor_details( string $exception, int $status, string $code, bool $retryable ) {
		Fake_State::$exception = new $exception( 'SECRET-KEY at https://api.example.com', $status );
		$error                 = $this->send();

		$this->assert_error( $code, $retryable, true, $error );
		$this->assertStringNotContainsString( 'SECRET', wp_json_encode( $error ) );
		$this->assertSame( array(), Fake_State::calls_to( 'beta' ) );
	}

	public static function data_failures(): array {
		return array(
			'rate limit'  => array( ClientException::class, 429, 'rate_limited', true ),
			'bad key'     => array( ClientException::class, 401, 'authentication_failed', false ),
			'bad request' => array( ClientException::class, 400, 'provider_error', false ),
			'server'      => array( ServerException::class, 503, 'provider_error', true ),
			'network'     => array( NetworkException::class, 0, 'provider_error', true ),
			'unexpected'  => array( \RuntimeException::class, 0, 'provider_error', false ),
			'php error'   => array( \TypeError::class, 0, 'provider_error', false ),
		);
	}

	public function test_refused_and_cut_off_responses_are_errors() {
		Fake_State::$finish = 'content_filter';
		$this->assert_error( 'refused', false, true, $this->send(), array( 'usage' => array( 10, 5 ) ) );
		Fake_State::$finish = 'length';
		$this->assert_error( 'incomplete_response', false, true, $this->send(), array( 'usage' => array( 10, 5 ) ) );
	}
}
