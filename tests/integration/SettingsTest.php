<?php
/**
 * Settings and consent.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Settings;

class SettingsTest extends TestCase {

	public function test_everything_is_off_by_default() {
		$settings = new Settings();
		$this->assertFalse( $settings->can_process() );
		$this->assertFalse( $settings->all()['auto_uploads'] );
		$this->assertTrue( $settings->all()['preserve_data_on_uninstall'] );
	}

	public function test_consent_cannot_be_submitted_as_a_setting() {
		$settings = new Settings();
		$settings->update(
			array(
				'provider_id'        => 'alpha',
				'enabled'            => true,
				'consent_version'    => Settings::DISCLOSURE_VERSION,
				'consent_at'         => time(),
				'consented_provider' => 'alpha',
			)
		);
		$this->assertFalse( $settings->has_consent() );
		$this->assertFalse( $settings->all()['enabled'] );
	}

	public function test_consent_is_only_for_the_selected_provider() {
		$settings = new Settings();
		$this->assertFalse( $settings->grant_consent( '' ) );
		$settings->update( array( 'provider_id' => 'alpha' ) );
		$this->assertFalse( $settings->grant_consent( 'beta' ) );
		$this->assertTrue( $settings->grant_consent( 'alpha' ) );
		$this->assertFalse( $settings->can_process(), 'Consent alone does not enable processing.' );
	}

	/** @dataProvider data_revoking_changes */
	public function test_provider_or_scope_changes_revoke_consent( array $change ) {
		$settings = $this->approve();
		$this->assertTrue( $settings->can_process() );

		$settings->update( $change + array( 'enabled' => true ) );
		$this->assertFalse( $settings->has_consent() );
		$this->assertFalse( $settings->can_process() );
	}

	public static function data_revoking_changes(): array {
		return array(
			'other provider' => array( array( 'provider_id' => 'beta' ) ),
			'title context'  => array( array( 'include_title_context' => true ) ),
		);
	}

	public function test_unrelated_changes_keep_consent_and_revoking_stops_processing() {
		$settings = $this->approve();
		$settings->update( array( 'target_length' => 100 ) );
		$this->assertTrue( $settings->can_process() );
		$settings->revoke_consent();
		$this->assertFalse( $settings->can_process() );
	}

	public function test_outdated_disclosure_needs_new_consent() {
		$settings                  = $this->approve();
		$stored                    = $settings->all();
		$stored['consent_version'] = 0;
		update_option( Settings::OPTION, $stored );
		$this->assertFalse( $settings->can_process() );
	}

	public function test_values_are_bounded_and_unknown_keys_dropped() {
		$saved = ( new Settings() )->update(
			array(
				'max_requests_day'   => 999999999,
				'max_attempts'       => -4,
				'max_length'         => 100,
				'target_length'      => 400,
				'matching_mode'      => 'regex',
				'provider_id'        => '../evil',
				'model_id'           => "x\ny",
				'output_language'    => 'de_DE_formal',
				'custom_instruction' => '<script>x</script>' . str_repeat( 'a', 5000 ),
				'prohibited_terms'   => " Rival Brew \nRIVAL-BREW\n\nOtherLeaf",
				'preferred_terms'    => array( 'teapot', array( 'nested' ), 7 ),
				'endpoint'           => 'https://example.com',
			)
		);

		$this->assertSame( 10000, $saved['max_requests_day'] );
		$this->assertSame( 1, $saved['max_attempts'] );
		$this->assertSame( 100, $saved['target_length'] );
		$this->assertSame( 'words', $saved['matching_mode'] );
		$this->assertSame( '', $saved['provider_id'] );
		$this->assertSame( '', $saved['model_id'] );
		$this->assertSame( 'de_DE_formal', $saved['output_language'] );
		$this->assertSame( 4000, strlen( $saved['custom_instruction'] ) );
		$this->assertStringNotContainsString( '<', $saved['custom_instruction'] );
		$this->assertSame( array( 'Rival Brew', 'OtherLeaf' ), $saved['prohibited_terms'] );
		$this->assertSame( array( 'teapot' ), $saved['preferred_terms'] );
		$this->assertArrayNotHasKey( 'endpoint', $saved );
	}

	public function test_a_save_at_the_same_moment_cannot_bring_back_withdrawn_consent() {
		$settings = $this->approve();
		$withdraw = static function ( $value ) use ( &$withdraw ) {
			// Runs after the save has read the settings and before it writes them.
			remove_filter( 'pre_update_option_' . Settings::OPTION, $withdraw );
			( new Settings() )->revoke_consent();
			return $value;
		};
		add_filter( 'pre_update_option_' . Settings::OPTION, $withdraw );
		$settings->update( array( 'target_length' => 90 ) );
		$this->assertFalse( $settings->has_consent() );
		$this->assertFalse( $settings->can_process() );

		$this->assertTrue( $settings->grant_consent( 'alpha' ), 'A new approval works.' );
		$settings->update( array( 'enabled' => true ) );
		$this->assertTrue( $settings->can_process() );
	}
}
