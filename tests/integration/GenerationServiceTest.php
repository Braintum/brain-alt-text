<?php
/**
 * Full pipeline with the core AI Client and fake providers.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Attachment_Repository;
use BrainAltText\Generation_Service;
use BrainAltText\Image_Preparer;
use BrainAltText\Prompt_Builder;
use BrainAltText\Rate_Limiter;
use BrainAltText\Request_Log;
use BrainAltText\Settings;
use BrainAltText\WordPress_AI_Gateway;

class GenerationServiceTest extends TestCase {

	private function suggest( int $id ) {
		return ( new Generation_Service( new Settings(), new Attachment_Repository(), new Image_Preparer(), new Prompt_Builder(), new WordPress_AI_Gateway(), new Rate_Limiter( new Settings() ), new Request_Log() ) )->suggest( $id );
	}

	public function test_no_provider_contact_without_consent() {
		$id       = $this->attach( 'tea.jpg', $this->image(), 'image/jpeg' );
		$settings = new Settings();

		$this->assertSame( 'brain_alt_text_no_consent', $this->suggest( $id )->get_error_code() );
		$settings->update(
			array(
				'provider_id' => 'alpha',
				'enabled'     => true,
			)
		);
		$this->assertSame( 'brain_alt_text_no_consent', $this->suggest( $id )->get_error_code() );
		$this->approve()->revoke_consent();
		$this->assertSame( 'brain_alt_text_no_consent', $this->suggest( $id )->get_error_code() );

		$this->assertSame( array(), Fake_State::$calls );
		$this->assertSame( array(), $this->http_requests );
	}

	public function test_suggestion_is_returned_and_nothing_is_saved() {
		$this->approve();
		$id         = $this->attach( 'tea.jpg', $this->image(), 'image/jpeg', array( 'post_title' => 'Private title' ) );
		$suggestion = $this->suggest( $id );

		$this->assertSame( 'ok', $suggestion->status );
		$this->assertSame( 'Loose black tea leaves beside a cup of amber tea.', $suggestion->alt_text );
		$this->assertSame( 'alpha', $suggestion->provider_id );
		$this->assertFalse( metadata_exists( 'post', $id, Attachment_Repository::META_ALT ) );
		$this->assertStringNotContainsString( 'Private title', wp_json_encode( Fake_State::$messages ) );
		$this->assertSame( array(), Fake_State::calls_to( 'beta' ) );
	}

	public function test_prohibited_answer_needs_review() {
		$this->approve( 'alpha', array( 'prohibited_terms' => array( 'Rival Brew' ) ) );
		Fake_State::$response = '{"status":"ok","alt_text":"A box of RIVAL-BREW tea."}';
		$suggestion           = $this->suggest( $this->attach( 'tea.jpg', $this->image(), 'image/jpeg' ) );

		$this->assertSame( 'needs_review', $suggestion->status );
		$this->assertSame( array( 'prohibited_term' ), $suggestion->reasons );
	}

	public function test_ineligible_attachments_cause_no_requests() {
		$this->approve();
		$decorative = $this->attach( 'a.jpg', $this->image(), 'image/jpeg' );
		$excluded   = $this->attach( 'b.jpg', $this->image(), 'image/jpeg' );
		add_post_meta( $decorative, Attachment_Repository::META_DECORATIVE, 1 );
		add_post_meta( $excluded, Attachment_Repository::META_EXCLUDED, 1 );

		$cases = array(
			'decorative'       => $decorative,
			'excluded'         => $excluded,
			'unsupported_type' => $this->attach( 'c.pdf', '%PDF', 'application/pdf' ),
			'not_attachment'   => self::factory()->post->create(),
			'file_missing'     => self::factory()->attachment->create_object( 'gone.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) ),
		);
		foreach ( $cases as $code => $id ) {
			$this->assertSame( 'brain_alt_text_' . $code, $this->suggest( $id )->get_error_code() );
		}
		$this->assertSame( array(), Fake_State::$calls );
	}

	public function test_alt_states() {
		$repository = new Attachment_Repository();
		$id         = $this->attach( 'a.jpg', $this->image(), 'image/jpeg' );
		$this->assertSame( 'absent', $repository->alt_state( $id ) );

		add_post_meta( $id, Attachment_Repository::META_ALT, " \u{00A0}" );
		$this->assertSame( 'blank', $repository->alt_state( $id ) );
		$this->assertTrue( $repository->is_missing_alt( $id ) );

		add_post_meta( $id, Attachment_Repository::META_ALT, 'Tea' );
		$this->assertSame( 'ambiguous', $repository->alt_state( $id ) );
		$this->assertFalse( $repository->is_missing_alt( $id ) );

		update_post_meta( $id, Attachment_Repository::META_ALT, '0' );
		delete_post_meta( $id, Attachment_Repository::META_ALT );
		add_post_meta( $id, Attachment_Repository::META_ALT, '0' );
		$this->assertSame( 'present', $repository->alt_state( $id ) );
	}

	public function test_every_sent_request_counts_and_others_do_not() {
		$settings = $this->approve( 'alpha', array( 'max_requests_day' => 2 ) );
		$limiter  = new Rate_Limiter( $settings );
		$id       = $this->attach( 'tea.jpg', $this->image(), 'image/jpeg' );

		Fake_State::$configured['alpha'] = false;
		$this->suggest( $id );
		$this->assertSame( 0, $limiter->usage()['day'], 'Nothing was sent.' );

		Fake_State::$configured['alpha'] = true;
		Fake_State::$exception           = new \RuntimeException( 'boom' );
		$this->suggest( $id );
		$this->assertSame( 1, $limiter->usage()['day'], 'A failed request may be billed.' );

		Fake_State::$exception = null;
		$this->suggest( $id );
		Fake_State::$calls = array();
		$this->assertSame( 'brain_alt_text_limit_reached', $this->suggest( $id )->get_error_code() );
		$this->assertSame( array(), Fake_State::$calls );
	}
}
