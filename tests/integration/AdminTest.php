<?php
/**
 * Admin screens and settings forms.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Admin_Page;
use BrainAltText\Attachment_Repository;
use BrainAltText\Attachment_Screen;
use BrainAltText\Job_Repository;
use BrainAltText\Plugin;
use BrainAltText\Provider_Catalog;
use BrainAltText\Settings;
use BrainAltText\Settings_Screen;

class AdminTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		unset( $GLOBALS['wp_settings_errors'], $GLOBALS['current_screen'] );
		parent::tear_down();
	}

	/** Submits a form and returns the notices. */
	private function submit( string $action, array $data, bool $nonce = true ): array {
		$GLOBALS['wp_settings_errors'] = array();

		$_POST                = wp_slash( $data );
		$_REQUEST['_wpnonce'] = $nonce ? wp_create_nonce( $action ) : 'wrong';
		$stop                 = static function ( $location ) {
			throw new \RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput
		};
		add_filter( 'wp_redirect', $stop );
		try {
			( new Settings_Screen( new Settings(), new Provider_Catalog() ) )->{ str_replace( 'brain_alt_text_', '', $action ) }();
			$this->fail( 'No redirect.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'page=brain-alt-text', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $stop );
		}
		return array_column( $GLOBALS['wp_settings_errors'], 'type' );
	}

	/** Prints a tab as WordPress would. */
	private function page( string $tab, array $query = array() ): string {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		set_current_screen( 'media_page_brain-alt-text' );
		$_GET = array( 'tab' => $tab ) + $query;
		$page = new Admin_Page( new Settings(), new Job_Repository(), new Provider_Catalog(), new Plugin() );
		$page->add_menu();
		$page->prepare();
		ob_start();
		$page->render();
		return (string) ob_get_clean();
	}

	public function test_save_changes_known_settings_and_never_grants_consent() {
		$notices  = $this->submit(
			Settings_Screen::SAVE,
			array(
				'settings' => array(
					'provider_id'        => 'alpha',
					'enabled'            => '1',
					'auto_uploads'       => '1',
					'consent_version'    => '1',
					'consented_provider' => 'alpha',
					'brand_context'      => 'We sell "Meadow Cup" tea \\ o\'clock',
					'prohibited_terms'   => "Rival Brew\nOtherLeaf",
					'max_input_kb'       => '500',
				),
			)
		);
		$settings = ( new Settings() )->all();
		$this->assertSame( array( 'success' ), $notices );
		$this->assertSame( array( 'alpha', true, false ), array( $settings['provider_id'], $settings['auto_uploads'], $settings['enabled'] ) );
		$this->assertSame( 'We sell "Meadow Cup" tea \\ o\'clock', $settings['brand_context'] );
		$this->assertSame( array( 'Rival Brew', 'OtherLeaf' ), $settings['prohibited_terms'] );
		$this->assertSame( 500 * KB_IN_BYTES, $settings['max_input_bytes'] );
		$this->assertFalse( ( new Settings() )->has_consent() );
	}

	public function test_save_reports_adjusted_values_conflicts_and_lost_consent() {
		$this->approve();
		$notices = $this->submit(
			Settings_Screen::SAVE,
			array(
				'settings' => array(
					'provider_id'      => 'beta',
					'max_requests_day' => '99999999',
					'output_language'  => 'not a language',
					'preferred_terms'  => 'Rival-Brew',
					'prohibited_terms' => 'rival brew',
				),
			)
		);
		$this->assertSame( array( 'success', 'warning', 'warning', 'warning', 'warning' ), $notices );
		$this->assertFalse( ( new Settings() )->can_process() );
	}

	public function test_approval_needs_the_box_and_the_text_that_was_shown() {
		( new Settings() )->update( array( 'provider_id' => 'alpha' ) );
		$form = array(
			'provider' => 'alpha',
			'titles'   => '0',
		);
		$this->assertSame( array( 'error' ), $this->submit( Settings_Screen::APPROVE, $form ) );
		$form['agree'] = '1';
		$this->assertSame( array( 'error' ), $this->submit( Settings_Screen::APPROVE, array( 'provider' => 'unknown' ) + $form ) );
		$this->assertSame( array( 'error' ), $this->submit( Settings_Screen::APPROVE, array( 'provider' => '' ) + $form ) );
		( new Settings() )->update( array( 'include_title_context' => true ) );
		$this->assertSame( array( 'error' ), $this->submit( Settings_Screen::APPROVE, $form ) );
		$this->assertFalse( ( new Settings() )->has_consent() );
		$this->assertSame( array( 'success' ), $this->submit( Settings_Screen::APPROVE, array( 'titles' => '1' ) + $form ) );
		$this->assertTrue( ( new Settings() )->can_process() );
		$this->submit( Settings_Screen::REVOKE, array() );
		$this->assertFalse( ( new Settings() )->has_consent() );
		$this->assertSame( array(), preg_grep( '/generate/', Fake_State::$calls ), 'Approving sends no image.' );
	}

	public function test_approval_uses_the_provider_chosen_in_the_form() {
		( new Settings() )->update(
			array(
				'provider_id' => 'alpha',
				'model_id'    => 'alpha-vision',
			)
		);
		$this->submit(
			Settings_Screen::APPROVE,
			array(
				'provider' => 'beta',
				'titles'   => '0',
				'agree'    => '1',
			)
		);
		$settings = ( new Settings() )->all();
		$this->assertSame( array( 'beta', 'beta', '' ), array( $settings['provider_id'], $settings['consented_provider'], $settings['model_id'] ), 'A model of another provider is not kept.' );
		$this->assertSame( array(), preg_grep( '/alpha/', Fake_State::$calls ), 'Only the approved provider was asked for its models.' );
	}

	/** @dataProvider data_actions */
	public function test_forms_need_nonce_and_capability( string $action ) {
		$this->approve();
		$before = get_option( Settings::OPTION );
		$data   = array(
			'settings' => array( 'provider_id' => 'beta' ),
			'agree'    => '1',
			'provider' => 'alpha',
			'titles'   => '0',
		);
		foreach ( array( 'administrator' => false, 'editor' => true ) as $role => $nonce ) { // phpcs:ignore WordPress.Arrays
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			try {
				$this->submit( $action, $data, $nonce );
				$this->fail( "$role was allowed." );
			} catch ( \WPDieException $e ) {
				$this->assertSame( $before, get_option( Settings::OPTION ) );
			}
		}
	}

	public static function data_actions(): array {
		return array( array( Settings_Screen::SAVE ), array( Settings_Screen::APPROVE ), array( Settings_Screen::REVOKE ) );
	}

	public function test_requirements_notice_stays_on_the_plugins_screen() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		foreach ( array( 'dashboard', 'upload', 'edit-post' ) as $screen ) {
			set_current_screen( $screen );
			$this->assertSame( '', get_echo( 'brain_alt_text_requirements_notice' ), $screen );
		}
		foreach ( array( 'plugins', 'plugins-network' ) as $screen ) {
			set_current_screen( $screen );
			$this->assertStringContainsString( 'is-dismissible', get_echo( 'brain_alt_text_requirements_notice' ), $screen );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', get_echo( 'brain_alt_text_requirements_notice' ) );
	}

	public function test_opening_the_pages_contacts_nobody() {
		$this->approve( 'alpha', array( 'brand_context' => '</textarea><script>x</script>' ) );
		$jobs = new Job_Repository();
		$id   = $this->attach( 'a.jpg', $this->image(), 'image/jpeg', array( 'post_title' => '<script>title</script>' ) );
		add_post_meta( $id, Attachment_Repository::META_ALT, 'Old "><script>alt</script>' );
		$job = $jobs->begin_manual( $id, 60 );
		$jobs->record( $job, array( 'candidate' => '</textarea><script>candidate</script>' ) );
		$jobs->finish( $job, Job_Repository::REVIEW, 'requested' );

		$overview = $this->page( 'overview' );
		$this->assertStringContainsString( 'brain-alt-text-overview', $overview );
		$this->assertStringNotContainsString( 'bat-setup-title', $overview, 'Setup is done.' );
		$settings = $this->page( 'settings' );
		$this->assertStringContainsString( 'Withdraw approval', $settings );
		$images = $this->page( 'images' );
		$this->assertStringContainsString( 'data-action="approve"', $images );
		$this->assertStringContainsString( 'Replace alt text', $images );
		foreach ( Job_Repository::ACTIVE as $status ) {
			$this->assertStringContainsString( 'No images', $this->page( 'images', array( 'status' => $status ) ) );
		}
		$this->assertStringNotContainsString( '<script>', $settings . $images );
		$this->assertSame( array(), Fake_State::$calls );
		$this->assertSame( array(), $this->http_requests );
	}

	public function test_support_shows_contact_and_details_without_private_data() {
		$this->approve( 'alpha', array( 'brand_context' => 'Secret Tea Company' ) );
		$html = $this->page( 'support' );
		$this->assertStringContainsString( 'href="https://www.braintum.com/support/"', $html );
		$this->assertStringContainsString( 'href="mailto:support@braintum.com"', $html );
		$this->assertStringContainsString( 'assets/logo.svg', $html );

		$this->assertSame( 1, preg_match( '/<textarea[^>]*>(.*)<\/textarea>/s', $html, $match ) );
		$this->assertStringContainsString( 'PHP: ' . PHP_VERSION, $match[1] );
		$this->assertStringContainsString( 'AI provider: alpha', $match[1] );
		$this->assertStringContainsString( 'Images: 0 waiting, 0 to review, 0 failed', $match[1] );
		foreach ( array( 'Secret Tea', wp_parse_url( home_url(), PHP_URL_HOST ), get_option( 'admin_email' ), ABSPATH ) as $private ) {
			$this->assertStringNotContainsString( $private, $match[1] );
		}
		$this->assertSame( array(), Fake_State::$calls );
		$this->assertSame( array(), $this->http_requests );
	}

	public function test_privacy_text_is_suggested() {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		set_current_screen( 'dashboard' );
		// Core checks for updates here, which needs the network.
		remove_all_actions( 'admin_init' );
		( new Admin_Page( new Settings(), new Job_Repository(), new Provider_Catalog(), new Plugin() ) )->boot();
		do_action( 'admin_init' );
		$parts = array_filter( \WP_Privacy_Policy_Content::get_suggested_policy_text(), static fn( $part ) => 'Brain Alt Text' === $part['plugin_name'] );
		$this->assertCount( 1, $parts );
		$this->assertStringContainsString( 'without camera and location data', reset( $parts )['policy_text'] );
	}

	public function test_setup_shows_the_next_step() {
		$this->assertStringContainsString( 'Choose and approve', $this->page( 'overview' ) );
		$this->approve()->update( array( 'enabled' => false ) );
		$this->assertStringContainsString( 'Switch processing on', $this->page( 'overview' ) );
	}

	public function test_model_dropdown_lists_small_models_first_and_keeps_the_saved_one() {
		$this->approve( 'alpha', array( 'model_id' => 'alpha-old' ) );
		update_option(
			Provider_Catalog::MODELS_OPTION,
			array(
				'provider' => 'alpha',
				'models'   => array(
					'alpha-large' => 'Large',
					'alpha-mini'  => 'Mini',
				),
			)
		);
		$screen = new Settings_Screen( new Settings(), new Provider_Catalog() );
		$groups = $screen->models( 'alpha', 'alpha-old' );
		$this->assertSame( array( '', 'Small models', 'Other models' ), array_keys( $groups ) );
		$this->assertSame( array( '', 'alpha-old' ), array_keys( $groups[''] ) );
		$this->assertSame( array( 'alpha-mini' => 'Mini' ), $groups['Small models'] );
		$this->assertSame( array( '' ), array_keys( $screen->models( 'beta', '' ) ), 'The list of another provider is not used.' );
		$this->assertStringContainsString( '<optgroup label="Small models">', $this->page( 'settings' ) );
		foreach ( array( 'gpt-5.4-mini', 'gpt-5.4-nano-2026-03-17', 'claude-haiku-5-5', 'gemini-2.5-flash' ) as $id ) {
			$this->assertTrue( Provider_Catalog::is_small( $id ), $id );
		}
		foreach ( array( 'gemini-2.5-pro', 'gpt-5.4', 'administrator-1' ) as $id ) {
			$this->assertFalse( Provider_Catalog::is_small( $id ), $id );
		}
	}

	public function test_disclosure_names_the_provider_and_what_is_sent() {
		( new Settings() )->update( array( 'provider_id' => 'beta' ) );
		$html = $this->page( 'settings' );
		$this->assertStringContainsString( 'I approve sending this data to <strong data-part="provider-name">Beta</strong>.', $html );
		$this->assertStringNotContainsString( '<li>the title of the image</li>', $html );
		( new Settings() )->update( array( 'include_title_context' => true ) );
		$this->assertStringContainsString( '<li>the title of the image</li>', $this->page( 'settings' ) );
	}

	public function test_assets_load_only_on_the_plugin_page() {
		set_current_screen( 'dashboard' );
		do_action( 'admin_enqueue_scripts', 'index.php' );
		do_action( 'wp_enqueue_scripts' );
		$this->assertFalse( wp_script_is( 'brain-alt-text-admin' ) );
		$this->assertFalse( wp_style_is( 'brain-alt-text-admin' ) );
	}

	public function test_asset_version_changes_with_the_file() {
		$time = filemtime( BRAIN_ALT_TEXT_PATH . 'assets/admin.css' );
		$this->assertSame( BRAIN_ALT_TEXT_VERSION . '-' . $time, Plugin::asset_version( 'admin.css' ) );
	}

	public function test_attachment_screen_says_why_generating_is_not_possible() {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$plugin = new Plugin();
		$screen = new Attachment_Screen( $plugin );
		$id     = $this->attach( 'a.jpg', $this->image(), 'image/jpeg' );
		$render = function () use ( $screen, $id ) {
			ob_start();
			$screen->render_control( get_post( $id ) );
			$this->assertSame( 1, preg_match( '/data-mode="field" data-state="([^"]*)"/', (string) ob_get_clean(), $match ) );
			return json_decode( html_entity_decode( $match[1], ENT_QUOTES ), true );
		};
		$state  = $render();
		$this->assertFalse( $state['can'] );
		$this->assertStringContainsString( 'No AI provider', $state['note'] );
		$this->assertStringContainsString( 'tab=settings', $state['link'] );
		$this->approve();
		$this->assertTrue( $render()['can'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$state = $render();
		$this->assertFalse( $state['can'] );
		$this->assertStringContainsString( 'Only administrators', $state['note'] );
		$this->assertSame( '', $state['link'] );

		$_POST = array(
			'post_ID'              => $id,
			'brain_alt_text_marks' => array( 'excluded' ),
		);
		$screen->save_marks( $id );
		$this->assertSame( '', get_post_meta( $id, Attachment_Repository::META_EXCLUDED, true ), 'Needs a nonce.' );
		$_POST[ Attachment_Screen::NONCE ] = wp_create_nonce( Attachment_Screen::NONCE );
		$screen->save_marks( $id );
		$this->assertSame( '1', get_post_meta( $id, Attachment_Repository::META_EXCLUDED, true ) );
		$this->assertSame( '', get_post_meta( $id, Attachment_Repository::META_DECORATIVE, true ) );
		unset( $_POST['brain_alt_text_marks'] );
		$screen->save_marks( $id );
		$this->assertSame( '', get_post_meta( $id, Attachment_Repository::META_EXCLUDED, true ) );
		$this->assertSame( array(), Fake_State::$calls );
	}

	public function test_image_list_needs_the_same_queries_for_any_number_of_rows() {
		global $wpdb;
		$this->approve();
		$jobs    = new Job_Repository();
		$queries = array();
		foreach ( array( 1, 11 ) as $count ) {
			for ( $i = 0; $i < $count; $i++ ) {
				$id = self::factory()->attachment->create_object( "l$i.jpg", 0, array( 'post_mime_type' => 'image/jpeg' ) );
				$jobs->finish( $jobs->begin_manual( $id, 60 ), Job_Repository::REVIEW );
			}
			$this->page( 'images' );
			wp_cache_flush();
			wp_get_current_user();
			$before = $wpdb->num_queries;
			$html   = $this->page( 'images' );
			$this->assertStringContainsString( 'data-action="approve"', $html );
			$queries[] = $wpdb->num_queries - $before;
		}
		$this->assertSame( $queries[0], $queries[1] );
	}

	public function test_absurd_page_numbers_show_the_last_page() {
		$_REQUEST['paged'] = '99999999999999999999';
		$this->assertStringContainsString( 'No images', $this->page( 'images' ) );
		unset( $_REQUEST['paged'] );
	}

	public function test_front_end_boot_costs_no_queries() {
		global $wpdb;
		$this->approve();
		$before = $wpdb->num_queries;
		( new Plugin() )->boot();
		$this->assertSame( $before, $wpdb->num_queries );
	}
}
