<?php
/**
 * Request log: entries, sums, filter, cleanup and the tab.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Admin_Page;
use BrainAltText\Installer;
use BrainAltText\Job_Repository;
use BrainAltText\Log_Screen;
use BrainAltText\Plugin;
use BrainAltText\Provider_Catalog;
use BrainAltText\Request_Log;
use BrainAltText\Settings;
use WordPress\AiClient\Providers\Http\Exception\ClientException;

class LogTest extends TestCase {

	private Request_Log $log;

	public function set_up(): void {
		parent::set_up();
		$this->log = new Request_Log();
		// The real processes of ConcurrencyTest leave entries behind.
		$this->log->clear();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$_GET = array();
		unset( $GLOBALS['wp_settings_errors'], $GLOBALS['current_screen'] );
		parent::tear_down();
	}

	private function photo(): int {
		return $this->attach( 'tea.jpg', $this->image(), 'image/jpeg' );
	}

	private function entries( array $filter = array() ): array {
		return $this->log->page( $filter + Request_Log::ALL, 1, 1000 );
	}

	/** Adds an entry with a given UTC date. */
	private function add( string $date, array $data = array() ): int {
		global $wpdb;
		$id = $this->log->start( $data['attachment_id'] ?? 1, $data['source'] ?? 'manual', 'alpha', 'alpha-vision' );
		$this->log->finish( $id, array( 'created_at' => $date ) + array_diff_key( $data, array_flip( array( 'attachment_id', 'source' ) ) ) );
		$this->assertSame( '', $wpdb->last_error );
		return $id;
	}

	private function page( array $query = array() ): string {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		set_current_screen( 'media_page_brain-alt-text' );
		$_GET = array( 'tab' => 'log' ) + $query;
		$page = new Admin_Page( new Settings(), new Job_Repository(), new Provider_Catalog(), new Plugin() );
		$page->add_menu();
		$page->prepare();
		ob_start();
		$page->render();
		return (string) ob_get_clean();
	}

	public function test_a_successful_request_is_logged_with_tokens_and_cost() {
		$this->approve(
			'alpha',
			array(
				'price_input'  => '0.75',
				'price_output' => '4,5',
			)
		);
		$id = $this->photo();
		$this->assertNotWPError( ( new Plugin() )->reviews()->generate( $id ) );

		$entries = $this->entries();
		$this->assertCount( 1, $entries );
		$entry = $entries[0];
		$this->assertSame( array( (string) $id, 'manual', 'alpha', 'alpha-vision', 'answered', null ), array( $entry->attachment_id, $entry->source, $entry->provider_id, $entry->model_id, $entry->status, $entry->reason ) );
		// 10 x 0.75 + 5 x 4.5 = 30 millionths of a dollar.
		$this->assertSame( array( '10', '5', '30' ), array( $entry->input_tokens, $entry->output_tokens, $entry->cost ) );
		$this->assertNotNull( $entry->duration );
		$this->assertStringNotContainsString( 'amber tea', wp_json_encode( $entry ), 'The log holds no answers.' );
	}

	public function test_background_requests_name_their_source() {
		$this->approve( 'alpha', array( 'auto_uploads' => true ) );
		$this->photo();
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE %i SET available_at = '2020-01-01 00:00:00'", Installer::jobs_table() ) ); // phpcs:ignore WordPress.DB
		( new Plugin() )->worker()->run();
		$this->assertSame( array( 'upload' ), array_column( $this->entries(), 'source' ) );
		$this->assertNull( $this->entries()[0]->cost, 'No prices, no cost.' );
	}

	public function test_failed_requests_are_logged_and_requests_that_were_not_sent_are_not() {
		$this->approve();
		$id      = $this->photo();
		$reviews = fn() => ( new Plugin() )->reviews()->generate( $id );

		Fake_State::$configured['alpha'] = false;
		$this->assertWPError( $reviews() );
		$this->assertCount( 0, $this->entries() );

		Fake_State::$configured['alpha'] = true;
		Fake_State::$exception           = new ClientException( 'SECRET-KEY', 429 );
		$this->assertWPError( $reviews() );
		$entry = $this->entries()[0];
		$this->assertSame( array( 'failed', 'rate_limited', null, null ), array( $entry->status, $entry->reason, $entry->input_tokens, $entry->cost ) );
		$this->assertStringNotContainsString( 'SECRET', wp_json_encode( $entry ) );

		Fake_State::$exception = null;
		Fake_State::$finish    = 'length';
		$this->assertWPError( $reviews() );
		$this->assertSame( array( 'incomplete_response', '10' ), array( $this->entries()[0]->reason, $this->entries()[0]->input_tokens ), 'A useless answer is billed, too.' );

		Fake_State::$finish   = 'stop';
		Fake_State::$response = 'not json';
		$this->assertWPError( $reviews() );
		$this->assertSame( array( 'failed', 'invalid_response', '5' ), array( $this->entries()[0]->status, $this->entries()[0]->reason, $this->entries()[0]->output_tokens ) );
	}

	public function test_a_request_is_visible_while_it_is_on_its_way() {
		$this->approve();
		$seen               = null;
		Fake_State::$during = function () use ( &$seen ) {
			$seen = $this->entries();
		};
		( new Plugin() )->reviews()->generate( $this->photo() );
		$this->assertSame( array( 'sent' ), array_column( $seen, 'status' ) );
	}

	public function test_a_broken_log_never_stops_a_request() {
		global $wpdb;
		$this->approve();
		$id     = $this->photo();
		$break  = static fn( $query ) => str_contains( $query, 'brain_alt_text_log' ) ? 'SELECT broken' : $query;
		add_filter( 'query', $break );
		$shown  = $wpdb->suppress_errors();
		$result = ( new Plugin() )->reviews()->generate( $id );
		$wpdb->suppress_errors( $shown );
		remove_filter( 'query', $break );
		$this->assertNotWPError( $result );
	}

	public function test_sums_follow_the_filter() {
		$this->add(
			'2026-03-10 12:00:00',
			array(
				'status'        => 'answered',
				'input_tokens'  => 100,
				'output_tokens' => 10,
				'cost'          => 7,
			)
		);
		$this->add(
			'2026-03-11 12:00:00',
			array(
				'status' => 'failed',
				'source' => 'upload',
			)
		);
		$all = $this->log->totals( Request_Log::ALL );
		$this->assertSame( array( 2, 1, 1, 100, 10, 1, 7 ), array_values( $all ) );
		$this->assertSame( 1, $this->log->totals( array( 'source' => 'upload' ) + Request_Log::ALL )['requests'] );
		$this->assertSame( 0, $this->log->totals( array( 'from' => '2026-04-01 00:00:00' ) + Request_Log::ALL )['input'] );
	}

	public function test_days_of_the_filter_use_the_time_zone_of_the_site() {
		update_option( 'timezone_string', 'Europe/Berlin' );
		( new Settings() )->update( array( 'log_days' => 0 ) );
		// 10 March in Berlin lasts from 23:00 UTC on 9 March to 23:00 UTC on 10 March.
		foreach ( array( '2026-03-09 22:59:59', '2026-03-09 23:00:00', '2026-03-10 22:59:59', '2026-03-10 23:00:00' ) as $i => $date ) {
			$this->add( $date, array( 'attachment_id' => 900001 + $i ) );
		}
		$html = $this->page(
			array(
				'from' => '2026-03-10',
				'to'   => '2026-03-10',
			)
		);
		$this->assertSame( array( false, true, true, false ), array_map( static fn( $id ) => str_contains( $html, "(ID $id)" ), range( 900001, 900004 ) ) );
		$this->assertStringContainsString( '900002', $this->page( array( 'from' => '2026-03-10', 'to' => '2026-03-09' ) ), 'Swapped dates are put in order.' ); // phpcs:ignore WordPress.Arrays
		$this->assertStringContainsString( '900001', $this->page( array( 'from' => '2026-02-31' ) ), 'An impossible date is ignored.' );
	}

	public function test_pages_and_odd_input() {
		( new Settings() )->update( array( 'log_days' => 0 ) );
		for ( $i = 1; $i <= 45; $i++ ) {
			$this->add( gmdate( 'Y-m-d H:i:s', 1700000000 + $i ), array( 'attachment_id' => 900000 + $i ) );
		}
		$count = static fn( string $html ) => substr_count( $html, 'Deleted image' );
		$this->assertSame( 20, $count( $this->page() ) );
		$this->assertSame( 45, $count( $this->page( array( 'rows' => '50' ) ) ) );
		$this->assertSame( 20, $count( $this->page( array( 'rows' => '999999' ) ) ) );
		$_REQUEST['paged'] = '3';
		$html              = $this->page();
		$this->assertSame( 5, $count( $html ) );
		$this->assertStringContainsString( '900001', $html );
		$_REQUEST['paged'] = '99999999999999999999';
		$this->assertSame( 5, $count( $this->page() ) );
		unset( $_REQUEST['paged'] );
		$html = $this->page(
			array(
				'from'   => array( 'x' ),
				'to'     => '"><script>',
				'result' => "' OR 1=1",
				'source' => '<b>',
			)
		);
		$this->assertStringNotContainsString( '"><script>', $html );
		$this->assertSame( 20, $count( $html ) );
	}

	public function test_old_entries_are_deleted_by_maintenance_and_when_the_time_is_shortened() {
		$this->add( gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ) );
		$this->add( gmdate( 'Y-m-d H:i:s', time() - 50 * DAY_IN_SECONDS ) );
		$this->add( gmdate( 'Y-m-d H:i:s' ) );

		$settings = new Settings();
		$settings->update( array( 'log_days' => 0 ) );
		( new Plugin() )->run_maintenance();
		$this->assertCount( 3, $this->entries() );

		$settings->update( array( 'log_days' => 90 ) );
		( new Plugin() )->run_maintenance();
		$this->assertCount( 2, $this->entries() );

		$settings->update( array( 'log_days' => 30 ) );
		$this->assertCount( 1, $this->entries(), 'Saving applies the shorter time at once.' );
	}

	public function test_only_administrators_with_a_nonce_can_empty_the_log() {
		$this->add( gmdate( 'Y-m-d H:i:s' ) );
		$stop = static function ( $location ) {
			throw new \RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput
		};
		add_filter( 'wp_redirect', $stop );
		$clear = function ( string $nonce ) {
			$_REQUEST['_wpnonce'] = $nonce;
			try {
				( new Log_Screen( new Settings(), new Provider_Catalog(), $this->log ) )->clear();
			} catch ( \WPDieException | \RuntimeException $e ) {
				return $e->getMessage();
			}
		};

		$clear( 'wrong' );
		$this->assertCount( 1, $this->entries() );
		$admin = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$clear( wp_create_nonce( Log_Screen::CLEAR ) );
		$this->assertCount( 1, $this->entries() );
		wp_set_current_user( $admin );
		$this->assertStringContainsString( 'tab=log', $clear( wp_create_nonce( Log_Screen::CLEAR ) ) );
		$this->assertCount( 0, $this->entries() );
		unset( $_REQUEST['_wpnonce'] );
	}

	public function test_prices_are_checked_and_belong_to_one_model() {
		$settings = $this->approve( 'alpha', array( 'model_id' => 'alpha-vision' ) );
		$prices   = static fn( array $saved ) => array( $saved['price_input'], $saved['price_output'] );
		$input    = array(
			'price_input'  => '0.75',
			'price_output' => '4.5',
		);
		$this->assertSame( array( '0.75', '4.5' ), $prices( $settings->update( $input ) ) );
		$this->assertSame( array( '', '' ), $prices( $settings->update( $input + array( 'model_id' => 'alpha-vision-pro' ) ) ) );
		$this->assertSame( array( '1', '0' ), $prices( $settings->update( array( 'price_input' => 1, 'price_output' => '0', 'model_id' => 'alpha-vision' ) ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( array( '', '' ), $prices( $settings->update( array( 'price_input' => '-1', 'price_output' => 'free' ) ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertTrue( $settings->can_process(), 'Prices do not touch the approval.' );
	}

	public function test_waiting_images_say_why_and_can_be_generated_now() {
		$this->approve();
		$id     = $this->photo();
		$plugin = new Plugin();
		( new Job_Repository() )->enqueue( $id, 'upload', 'auto_missing' );
		$state = static fn() => ( new Plugin() )->image_state()->get( array( $id ) )[ $id ];

		wp_clear_scheduled_hook( 'brain_alt_text_worker' );
		wp_schedule_single_event( time() + 30, 'brain_alt_text_worker' );
		$this->assertSame( array( true, true, true, '' ), array( $state()['busy'], $state()['waiting'], $state()['can'], $state()['note'] ) );

		wp_clear_scheduled_hook( 'brain_alt_text_worker' );
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'brain_alt_text_worker' );
		$this->assertStringContainsString( 'Background work', $state()['note'] );
		$plugin->queue()->pause();
		$this->assertStringContainsString( 'paused', $state()['note'] );

		$this->assertNotWPError( $plugin->reviews()->generate( $id ) );
		$this->assertSame( array( false, false ), array( $state()['busy'], $state()['waiting'] ) );
		$this->assertNotSame( '', $state()['suggestion'] );
	}
}
