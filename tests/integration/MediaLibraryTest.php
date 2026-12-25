<?php
/**
 * Column, filter and bulk action in the Media Library.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use BrainAltText\Attachment_Repository;
use BrainAltText\Coverage;
use BrainAltText\Job_Repository;
use BrainAltText\Media_Library;
use BrainAltText\Plugin;
use BrainAltText\Settings;

class MediaLibraryTest extends TestCase {

	private Media_Library $library;
	private Job_Repository $jobs;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->jobs    = new Job_Repository();
		$this->library = new Media_Library( new Settings(), $this->jobs, new Attachment_Repository(), new Plugin() );
	}

	public function tear_down(): void {
		remove_filter( 'posts_where', array( $this->library, 'filter_images' ) );
		$GLOBALS['pagenow'] = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		unset( $_GET[ Media_Library::FILTER ] );
		parent::tear_down();
	}

	private function item( ?string $alt = null, string $mime = 'image/jpeg' ): int {
		static $number = 0;
		$id            = self::factory()->attachment->create_object( 'm' . ( ++$number ) . '.jpg', 0, array( 'post_mime_type' => $mime ) );
		if ( null !== $alt ) {
			add_post_meta( $id, Attachment_Repository::META_ALT, wp_slash( $alt ) );
		}
		return $id;
	}

	/** One image for each filter. */
	private function samples(): array {
		$items = array(
			'missing' => $this->item(),
			'blank'   => $this->item( '  ' ),
			'alias'   => $this->item( null, 'image/jpg' ),
			'svg'     => $this->item( null, 'image/svg+xml' ),
			'present' => $this->item( 'A cup' ),
			'marked'  => $this->item(),
			'review'  => $this->item(),
			'file'    => $this->item( null, 'text/csv' ),
		);
		update_post_meta( $items['marked'], Attachment_Repository::META_DECORATIVE, '1' );
		$this->jobs->finish( $this->jobs->begin_manual( $items['review'], 60 ), Job_Repository::REVIEW, 'requested' );
		return $items;
	}

	public function test_counts_and_filters_agree() {
		$items = $this->samples();
		$this->assertSame(
			array(
				'total'       => 7,
				'present'     => 1,
				'marked'      => 1,
				'missing'     => 5,
				'unsupported' => 1,
				'percent'     => 28,
			),
			( new Coverage() )->counts()
		);

		add_filter( 'posts_where', array( $this->library, 'filter_images' ), 10, 2 );
		$GLOBALS['pagenow'] = 'upload.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$expected           = array(
			'missing' => array( 'missing', 'blank', 'alias', 'svg', 'review' ),
			'present' => array( 'present' ),
			'marked'  => array( 'marked' ),
			'review'  => array( 'review' ),
			"' OR 1"  => array_keys( $items ),
		);
		foreach ( $expected as $filter => $names ) {
			$_GET[ Media_Library::FILTER ] = $filter;
			$GLOBALS['wp_the_query']       = new \WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			$found                         = $GLOBALS['wp_the_query']->query(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'fields'         => 'ids',
					'posts_per_page' => -1,
				)
			);
			$this->assertEqualsCanonicalizing( array_values( array_intersect_key( $items, array_flip( $names ) ) ), $found, $filter );
		}
	}

	public function test_an_empty_library_is_complete() {
		$this->assertSame( 100, ( new Coverage() )->counts()['percent'] );
	}

	private function cells( array $ids ): string {
		$GLOBALS['wp_query'] = new \WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride

		$GLOBALS['wp_query']->posts = array_map( 'get_post', $ids );
		$library                    = new Media_Library( new Settings(), $this->jobs, new Attachment_Repository(), new Plugin() );
		ob_start();
		foreach ( $ids as $id ) {
			$library->render_column( Media_Library::COLUMN, $id );
		}
		return (string) ob_get_clean();
	}

	public function test_column_escapes_and_needs_the_same_queries_for_any_number_of_rows() {
		global $wpdb;
		$this->approve();
		$this->assertSame( array( 'cb', 'title', Media_Library::COLUMN, 'author' ), array_keys( $this->library->add_column( array( 'cb' => '', 'title' => '', 'author' => '' ) ) ) ); // phpcs:ignore WordPress.Arrays
		$html = $this->cells( array( $this->item( '"><script>x</script>' ), $this->item( null, 'text/csv' ) ) );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Not an image', $html );

		$queries = array();
		foreach ( array( 2, 12 ) as $count ) {
			$ids = array();
			for ( $i = 0; $i < $count; $i++ ) {
				$ids[] = $this->item();
			}
			wp_cache_flush();
			current_user_can( 'manage_options' );
			_prime_post_caches( $ids );
			get_option( Settings::OPTION );
			$before = $wpdb->num_queries;
			$this->assertSame( $count, substr_count( $this->cells( $ids ), '&quot;can&quot;:true' ) );
			$queries[] = $wpdb->num_queries - $before;
		}
		$this->assertSame( $queries[0], $queries[1] );
	}

	public function test_bulk_action_queues_only_what_it_may() {
		$items = $this->samples();
		$run   = fn() => $this->library->handle_bulk_action( 'upload.php', Media_Library::BULK, array_map( 'strval', $items ) );
		$this->assertArrayNotHasKey( Media_Library::BULK, $this->library->add_bulk_action( array() ) );
		$this->assertSame( 'upload.php', $run(), 'Not approved.' );
		$this->approve();
		$this->assertArrayHasKey( Media_Library::BULK, $this->library->add_bulk_action( array() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'upload.php', $run(), 'Not an administrator.' );
		$this->assertArrayNotHasKey( Media_Library::BULK, $this->library->add_bulk_action( array() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertStringContainsString( 'brain_alt_text_queued=3&brain_alt_text_skipped=5', $run() );
		$this->assertSame( 3, $this->jobs->counts()[ Job_Repository::QUEUED ] );
		$this->assertStringContainsString( 'brain_alt_text_queued=0', $run(), 'Queued once.' );
		$this->jobs->cancel( $items['missing'] );
		$this->assertStringContainsString( 'brain_alt_text_queued=1', $run(), 'Selected again after it was canceled.' );
		$this->assertSame( array(), Fake_State::$calls );
	}

	public function test_images_stored_as_jpg_are_generated() {
		$this->approve();
		$id     = $this->attach( 'alias.jpg', $this->image(), 'image/jpg' );
		$result = ( new Plugin() )->reviews()->generate( $id );
		$this->assertNotWPError( $result );
		$this->assertNotSame( '', $result->alt_text );
	}

	private function request( string $method, string $path, array $data = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, '/brain-alt-text/v1/attachments' . $path );
		$request->set_body_params( $data );
		if ( 'GET' === $method ) {
			$request->set_query_params( $data );
		}
		return rest_do_request( $request );
	}

	public function test_writing_by_hand_works_without_a_provider_and_never_overwrites_unseen_text() {
		$id   = $this->item( 'Old \\ text' );
		$data = array(
			'alt'      => 'New \\ "text"',
			'expected' => 'Something else',
		);
		$this->assertSame( 409, $this->request( 'POST', "/$id/alt", $data )->get_status() );
		$this->assertSame( 200, $this->request( 'POST', "/$id/alt", array( 'expected' => 'Old \\ text' ) + $data )->get_status() );
		$this->assertSame( 'New \\ "text"', get_post_meta( $id, Attachment_Repository::META_ALT, true ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->request( 'POST', "/$id/alt", $data )->get_status() );
		$this->assertSame( 403, $this->request( 'GET', '', array( 'ids' => array( $id ) ) )->get_status() );
	}

	public function test_states_leave_out_images_of_others() {
		$id     = $this->item();
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertCount( 1, $this->request( 'GET', '', array( 'ids' => array( $id, 999999 ) ) )->get_data() );
		wp_set_current_user( $author );
		$this->assertSame( array(), $this->request( 'GET', '', array( 'ids' => array( $id ) ) )->get_data() );
	}
}
