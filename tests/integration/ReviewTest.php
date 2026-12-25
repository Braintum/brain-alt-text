<?php
/**
 * Suggestions for one image, approval, marks and the REST API.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The tests change queue rows directly.

use BrainAltText\Attachment_Repository;
use BrainAltText\Installer;
use BrainAltText\Job_Repository;
use BrainAltText\Plugin;
use BrainAltText\Rate_Limiter;
use BrainAltText\Settings;
use WordPress\AiClient\Providers\Http\Exception\ServerException;

class ReviewTest extends TestCase {

	const ALT = 'Loose black tea leaves beside a cup of amber tea.';

	private Job_Repository $jobs;

	public function set_up(): void {
		parent::set_up();
		$this->jobs = new Job_Repository();
		$this->login( 'administrator' );
		global $wp_rest_server;
		$wp_rest_server = null;
		rest_get_server();
	}

	private function login( string $role ): int {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );
		return $user;
	}

	private function photo( ?string $alt = null, array $post = array() ): int {
		$id = $this->attach( 'tea.jpg', $this->image(), 'image/jpeg', $post );
		if ( null !== $alt ) {
			update_post_meta( $id, Attachment_Repository::META_ALT, wp_slash( $alt ) );
		}
		return $id;
	}

	/** Sends a request and checks its HTTP status. */
	private function call( int $status, string $path, array $data = array(), string $method = 'POST' ) {
		$request = new \WP_REST_Request( $method, '/brain-alt-text/v1' . $path );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( (object) $data ) );
		$response = rest_do_request( $request );
		$this->assertSame( $status, $response->get_status(), $path . ' ' . wp_json_encode( $response->get_data() ) );
		return $response->get_data();
	}

	private function alt( int $id ): array {
		wp_cache_delete( $id, 'post_meta' );
		return get_post_meta( $id, Attachment_Repository::META_ALT, false );
	}

	private function assert_job( int $id, ?string $status, ?string $reason = null ): void {
		$job = $this->jobs->find( $id );
		$this->assertSame( array( $status, $reason ), array( $job->status ?? null, $job->reason ?? null ) );
	}

	private function used(): int {
		return ( new Rate_Limiter( new Settings() ) )->usage()['day'];
	}

	public function test_suggestion_is_kept_for_review_and_saved_only_on_approval() {
		$this->approve();
		$id     = $this->photo( 'Old "text" \\ here' );
		$result = $this->call( 200, "/attachments/$id/generate" );
		$this->assertSame( array( self::ALT, 'Alpha', 'alpha-vision' ), array( $result['alt'], $result['provider'], $result['model'] ) );
		$this->assertSame( array( 'Old "text" \\ here' ), $this->alt( $id ) );
		$this->assert_job( $id, 'needs_review', 'requested' );
		$this->assertSame( 1, $this->used() );

		$data = array(
			'alt'      => "  Tea \"leaves\" \\ and\n a cup ",
			'expected' => 'Old "text" \\ here',
		);
		$this->call( 200, "/attachments/$id/approve", $data );
		$this->assertSame( array( 'Tea "leaves" \\ and a cup' ), $this->alt( $id ) );
		$this->assert_job( $id, 'succeeded' );
		$this->call( 409, "/attachments/$id/approve", $data );
		$this->assertSame( array(), Fake_State::calls_to( 'beta' ) );
	}

	public function test_approval_rejects_changed_text_and_changed_images() {
		$this->approve();
		$id = $this->photo();
		$this->call( 200, "/attachments/$id/generate" );
		$this->call(
			409,
			"/attachments/$id/approve",
			array(
				'alt'      => 'Tea',
				'expected' => 'Something else',
			)
		);
		file_put_contents( get_attached_file( $id ), $this->image( 'jpeg', 90, 90 ) );
		$this->call(
			409,
			"/attachments/$id/approve",
			array(
				'alt'      => 'Tea',
				'expected' => '',
			)
		);
		$this->assertSame( array(), $this->alt( $id ) );
		$this->assert_job( $id, 'needs_review', 'requested' );
	}

	/** @dataProvider data_rejected_text */
	public function test_approval_applies_the_text_rules( string $alt ) {
		$this->approve( 'alpha', array( 'prohibited_terms' => array( 'Rival Brew' ) ) );
		$id = $this->photo();
		$this->call( 200, "/attachments/$id/generate" );
		$this->call(
			422,
			"/attachments/$id/approve",
			array(
				'alt'      => $alt,
				'expected' => '',
			)
		);
		$this->assertSame( array(), $this->alt( $id ) );
	}

	public static function data_rejected_text(): array {
		return array(
			'prohibited' => array( 'A tin of RIVAL-BREW' ),
			'markup'     => array( 'Tea <script>alert(1)</script>' ),
			'empty'      => array( " \n " ),
			'too long'   => array( str_repeat( 'tea ', 100 ) ),
		);
	}

	public function test_approval_needs_processing_to_be_allowed() {
		$settings = $this->approve();
		$id       = $this->photo();
		$this->call( 200, "/attachments/$id/generate" );
		$settings->revoke_consent();
		$this->call(
			403,
			"/attachments/$id/approve",
			array(
				'alt'      => 'Tea',
				'expected' => '',
			)
		);
		$this->call( 403, "/attachments/$id/generate" );
		$this->assertSame( array(), $this->alt( $id ) );
	}

	public function test_double_click_sends_one_request() {
		$this->approve();
		$id                 = $this->photo();
		Fake_State::$during = function () use ( $id ) {
			Fake_State::$during = null;
			$this->call( 409, "/attachments/$id/generate" );
		};
		$this->call( 200, "/attachments/$id/generate" );
		$this->assertSame( 1, $this->used() );
		$this->assertCount( 1, preg_grep( '/generate/', Fake_State::$calls ) );
	}

	public function test_failed_suggestion_restores_the_job() {
		$this->approve();
		$id = $this->photo();
		$this->jobs->enqueue( $id, 'upload', 'auto_missing', 30 );
		$before                = $this->jobs->find( $id );
		Fake_State::$exception = new ServerException( 'secret https://api.example/key', 500 );
		$error                 = $this->call( 502, "/attachments/$id/generate" );
		$this->assertStringNotContainsString( 'secret', wp_json_encode( $error ) );
		$this->assertEquals( $before, $this->jobs->find( $id ) );

		$other = $this->photo();
		$this->call( 502, "/attachments/$other/generate" );
		$this->assert_job( $other, null );
	}

	public function test_limit_applies_to_suggestions() {
		$this->approve( 'alpha', array( 'max_requests_day' => 1 ) );
		$first  = $this->photo();
		$second = $this->photo();
		$this->call( 200, "/attachments/$first/generate" );
		$this->call( 429, "/attachments/$second/generate" );
		$this->assertCount( 1, preg_grep( '/generate/', Fake_State::$calls ) );
	}

	public function test_interrupted_suggestion_is_not_repeated_unattended() {
		global $wpdb;
		$this->approve();
		$plain   = $this->photo();
		$cleared = $this->photo( 'Text' );
		$this->jobs->enqueue( $cleared, 'upload', 'auto_missing' );
		delete_post_meta( $cleared, Attachment_Repository::META_ALT );
		$this->assert_job( $cleared, 'skipped', 'manually_cleared' );

		$this->jobs->begin_manual( $plain, 60 );
		$this->jobs->begin_manual( $cleared, 60 );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET lease_until = '2020-01-01 00:00:00'", Installer::jobs_table() ) );
		( new Plugin() )->worker()->run();
		$this->assert_job( $plain, 'failed', 'worker_interrupted' );
		$this->assert_job( $cleared, 'skipped', 'manually_cleared' );
		$this->assertSame( array(), Fake_State::$calls );
	}

	public function test_deactivation_ends_a_running_suggestion() {
		$this->approve();
		$id                 = $this->photo();
		Fake_State::$during = static fn() => Installer::deactivate();
		$this->call( 409, "/attachments/$id/generate" );
		$this->assert_job( $id, 'failed', 'worker_interrupted' );
	}

	public function test_cancel_all_spares_a_suggestion_someone_waits_for() {
		$this->approve();
		$id                 = $this->photo();
		Fake_State::$during = static fn() => ( new Plugin() )->queue()->cancel();
		$this->call( 200, "/attachments/$id/generate" );
		$this->assert_job( $id, 'needs_review', 'requested' );
	}

	public function test_possible_decorative_is_never_marked_automatically() {
		$this->approve();
		Fake_State::$response = '{"status":"possible_decorative","alt_text":""}';
		$id                   = $this->photo();
		$result               = $this->call( 200, "/attachments/$id/generate" );
		$this->assertCount( 1, $result['notes'] );
		$this->assert_job( $id, 'needs_review', 'possible_decorative' );
		$this->assertSame( '', get_post_meta( $id, Attachment_Repository::META_DECORATIVE, true ) );
	}

	public function test_text_saved_elsewhere_ends_the_review() {
		$this->approve();
		$used  = $this->photo();
		$other = $this->photo( 'Old' );
		$this->call( 200, "/attachments/$used/generate" );
		$this->call( 200, "/attachments/$other/generate" );
		update_post_meta( $used, Attachment_Repository::META_ALT, self::ALT );
		update_post_meta( $other, Attachment_Repository::META_ALT, 'My own words' );
		$this->assert_job( $used, 'succeeded' );
		$this->assert_job( $other, 'skipped', 'manually_edited' );
	}

	public function test_dismissed_suggestion_is_final_and_kept() {
		global $wpdb;
		$this->approve();
		$id = $this->photo();
		$this->call( 200, "/attachments/$id/generate" );
		$this->call( 200, "/attachments/$id/dismiss" );
		$this->call( 409, "/attachments/$id/dismiss" );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET finished_at = '2020-01-01 00:00:00'", Installer::jobs_table() ) );
		$this->assertSame( 0, $this->jobs->purge( 30 ) );
		$this->assert_job( $id, 'skipped', 'dismissed' );
	}

	public function test_marks_end_the_work_and_can_be_removed() {
		$this->approve();
		$id = $this->photo( 'Keep me' );
		$this->call( 200, "/attachments/$id/generate" );
		$mark = static fn( bool $marked ) => array(
			'mark'   => 'decorative',
			'marked' => $marked,
		);
		$this->call( 200, "/attachments/$id/mark", $mark( true ) );
		$this->assert_job( $id, 'skipped', 'decorative' );
		$this->assertSame( array( 'Keep me' ), $this->alt( $id ) );
		$this->call( 422, "/attachments/$id/generate" );
		$this->call( 200, "/attachments/$id/mark", $mark( false ) );
		$this->assert_job( $id, null );
		$this->call( 200, "/attachments/$id/generate" );
		$this->call(
			400,
			"/attachments/$id/mark",
			array(
				'mark'   => 'anything',
				'marked' => true,
			)
		);
	}

	public function test_cancel_and_retry_one_image() {
		$this->approve();
		$id = $this->photo();
		$this->jobs->enqueue( $id, 'upload', 'auto_missing' );
		$this->call( 200, "/attachments/$id/cancel" );
		$this->call( 409, "/attachments/$id/cancel" );
		$this->call( 200, "/attachments/$id/retry" );
		$this->assert_job( $id, 'queued' );
	}

	public function test_library_and_queue_routes() {
		$this->photo();
		$status = $this->call( 200, '/library/scan', array( 'include_blank' => false ) );
		$this->assertSame( array( 'ready', 1, false ), array( $status['run']['phase'], $status['run']['left'], $status['allowed'] ) );
		$run = array( 'run' => $status['run']['id'] );
		$this->call( 403, '/library/start', $run );
		$this->assertSame( array(), Fake_State::$calls );

		$this->approve();
		$status = $this->call( 200, '/library/start', $run );
		$this->assertSame( array( 'done', 1, 1, true ), array( $status['run']['phase'], $status['run']['queued'], $status['counts']['waiting'], $status['busy'] ) );
		$this->call( 409, '/library/start', $run );
		$status = $this->call( 200, '/queue/pause' );
		$this->assertSame( array( true, false ), array( $status['paused'], $status['busy'] ) );
		$this->assertFalse( $this->call( 200, '/queue/resume' )['paused'] );
		$this->assertSame( 1, $this->call( 200, '/queue/cancel' )['counts']['canceled'] );
		$this->call( 200, '/queue/retry-failed' );
		$this->call( 200, '/status', array(), 'GET' );
		$this->call( 404, '/queue/drop' );
		$this->assertSame( array(), Fake_State::$calls, 'None of these contact a provider.' );
	}

	public function test_work_route_processes_the_queue_within_the_rules() {
		$id = $this->photo();
		$this->login( 'editor' );
		$this->call( 403, '/queue/work' );
		$this->login( 'administrator' );
		$this->call( 200, '/queue/work' );
		$this->assertSame( array(), Fake_State::$calls, 'Nothing happens without approval.' );

		$this->approve();
		$this->jobs->enqueue( $id, 'bulk', 'review' );
		$this->call( 200, '/queue/pause' );
		$this->call( 200, '/queue/work' );
		$this->assert_job( $id, 'queued' );
		$this->call( 200, '/queue/resume' );
		$status = $this->call( 200, '/queue/work' );
		$this->assertSame( 0, $status['counts']['waiting'] );
		$this->assertNotSame( array(), Fake_State::$calls );
	}

	public function test_models_need_consent_and_come_from_the_approved_provider() {
		$this->call( 403, '/models' );
		$this->assertSame( array(), Fake_State::$calls );
		$this->approve();
		$this->assertSame( array( '', 'alpha-vision', 'alpha-vision-pro' ), array_column( $this->call( 200, '/models' ), 'id' ) );
		$this->assertSame( array(), Fake_State::calls_to( 'beta' ) );
		Fake_State::$configured['alpha'] = false;
		$this->call( 502, '/models' );
	}

	public function test_site_routes_are_for_administrators_only() {
		$this->approve( 'alpha', array( 'editors_can_generate' => true ) );
		foreach ( array( 0, $this->login( 'editor' ) ) as $user ) {
			wp_set_current_user( $user );
			$status = $user ? 403 : 401;
			$this->call( $status, '/status', array(), 'GET' );
			foreach ( array( '/models', '/library/continue', '/queue/pause', '/queue/cancel', '/queue/resume', '/queue/retry-failed' ) as $path ) {
				$this->call( $status, $path );
			}
			$this->call( $status, '/library/scan', array( 'include_blank' => true ) );
			$this->call( $status, '/library/start', array( 'run' => wp_generate_uuid4() ) );
		}
		$this->assertSame( array(), Fake_State::$calls );
	}

	public function test_image_routes_check_the_image() {
		$settings = $this->approve();
		$foreign  = $this->photo();
		$approval = array(
			'alt'      => 'Tea',
			'expected' => '',
		);

		$author = $this->login( 'author' );
		$own    = $this->photo( null, array( 'post_author' => $author ) );
		$this->call( 403, "/attachments/$own/generate" );
		$settings->update( array( 'editors_can_generate' => true ) );
		$this->call( 200, "/attachments/$own/generate" );
		$this->call( 200, "/attachments/$own/approve", $approval );
		$this->call( 403, "/attachments/$own/retry" );
		$this->call( 403, "/attachments/$foreign/generate" );
		$this->call( 403, "/attachments/$foreign/approve", $approval );
		$this->call( 403, "/attachments/$foreign/dismiss" );
		$this->call(
			403,
			"/attachments/$foreign/mark",
			array(
				'mark'   => 'excluded',
				'marked' => true,
			)
		);

		$this->login( 'administrator' );
		$post = self::factory()->post->create();
		$this->call( 403, "/attachments/$post/generate" );
		$this->call( 403, '/attachments/999999/generate' );
		$this->assertSame( 1, $this->used() );
	}
}
