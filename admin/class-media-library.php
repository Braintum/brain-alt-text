<?php
/**
 * Alt text in the Media Library.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a column, a filter and a bulk action to the list view, and the generate button to the media popup.
 *
 * @since 1.0.0
 */
class Media_Library {

	const COLUMN = 'brain_alt_text';
	const FILTER = 'brain_alt_text';
	const BULK   = 'brain_alt_text_generate';

	/**
	 * States of the images on the current page.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $states = null;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings              $settings    Settings.
	 * @param Job_Repository        $jobs        Job queue.
	 * @param Attachment_Repository $attachments Attachments.
	 * @param Plugin                $plugin      Service factory.
	 */
	public function __construct(
		private Settings $settings,
		private Job_Repository $jobs,
		private Attachment_Repository $attachments,
		private Plugin $plugin
	) {}

	/**
	 * Registers hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function boot(): void {
		add_filter( 'manage_media_columns', array( $this, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'render_filter' ), 10, 2 );
		add_filter( 'posts_where', array( $this, 'filter_images' ), 10, 2 );
		add_filter( 'bulk_actions-upload', array( $this, 'add_bulk_action' ) );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk_action' ), 10, 3 );
		add_filter( 'removable_query_args', array( $this, 'removable_args' ) );
		add_action( 'admin_notices', array( $this, 'show_result' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue_popup' ) );
	}

	/**
	 * Address of the list view with a filter.
	 *
	 * @since 1.0.0
	 *
	 * @param string $filter One of Coverage::FILTERS.
	 * @return string
	 */
	public static function url( string $filter ): string {
		return add_query_arg(
			array(
				'mode'       => 'list',
				self::FILTER => $filter,
			),
			admin_url( 'upload.php' )
		);
	}

	/**
	 * Adds the column after the file name.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $columns Columns.
	 * @return string[]
	 */
	public function add_column( $columns ): array {
		$columns  = (array) $columns;
		$position = array_search( 'title', array_keys( $columns ), true );
		$position = false === $position ? count( $columns ) : $position + 1;

		return array_slice( $columns, 0, $position, true ) + array( self::COLUMN => __( 'Alt text', 'brain-alt-text' ) ) + $columns;
	}

	/**
	 * Prints a cell. The script turns it into the control.
	 *
	 * @since 1.0.0
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Attachment ID.
	 * @return void
	 */
	public function render_column( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		if ( null === $this->states ) {
			// One query for the whole page instead of one for each row.
			$this->states = $this->plugin->image_state()->get( array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts ?? array(), 'ID' ) ) );
		}
		$post_id = (int) $post_id;
		if ( isset( $this->states[ $post_id ] ) ) {
			self::mount( $this->states[ $post_id ], 'list' );
		} elseif ( wp_attachment_is_image( $post_id ) ) {
			echo esc_html( (string) get_post_meta( $post_id, Attachment_Repository::META_ALT, true ) );
		} else {
			echo '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'Not an image', 'brain-alt-text' ) . '</span>';
		}
	}

	/**
	 * Prints the place for a control.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $state State from Image_State.
	 * @param string               $mode  Either list or field.
	 * @return void
	 */
	public static function mount( array $state, string $mode ): void {
		printf(
			'<div class="bat-control" data-mode="%s" data-state="%s">%s</div>',
			esc_attr( $mode ),
			esc_attr( (string) wp_json_encode( $state ) ),
			esc_html( $state['alt'] )
		);
	}

	/**
	 * Prints the filter.
	 *
	 * @since 1.0.0
	 *
	 * @param string $post_type Post type.
	 * @param string $which     Position: top, bottom or bar.
	 * @return void
	 */
	public function render_filter( $post_type, $which = 'top' ): void {
		if ( 'attachment' !== $post_type || 'bottom' === $which || ! Installer::is_installed() ) {
			return;
		}

		$options = array(
			''        => __( 'All alt texts', 'brain-alt-text' ),
			'missing' => __( 'Missing alt text', 'brain-alt-text' ),
			'present' => __( 'Has alt text', 'brain-alt-text' ),
			'review'  => __( 'Suggestion ready', 'brain-alt-text' ),
			'marked'  => __( 'Decorative or excluded', 'brain-alt-text' ),
		);
		$current = self::current_filter();
		echo '<label for="bat-filter" class="screen-reader-text">' . esc_html__( 'Filter by alt text', 'brain-alt-text' ) . '</label>';
		echo '<select name="' . esc_attr( self::FILTER ) . '" id="bat-filter">';
		foreach ( $options as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * Limits the list to the chosen filter.
	 *
	 * @since 1.0.0
	 *
	 * @param string    $where SQL.
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	public function filter_images( $where, $query ) {
		global $pagenow, $wpdb;

		$filter = self::current_filter();
		if ( '' === $filter || 'upload.php' !== $pagenow || ! $query->is_main_query() || ! Installer::is_installed() ) {
			return $where;
		}

		return $where . " AND {$wpdb->posts}.post_mime_type LIKE 'image/%' AND " . Coverage::condition( $filter );
	}

	/**
	 * Adds the bulk action for administrators once a provider is connected.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $actions Actions.
	 * @return string[]
	 */
	public function add_bulk_action( $actions ): array {
		$actions = (array) $actions;
		if ( current_user_can( 'manage_options' ) && $this->settings->can_process() ) {
			$actions[ self::BULK ] = __( 'Generate missing alt text', 'brain-alt-text' );
		}

		return $actions;
	}

	/**
	 * Queues the selected images. WordPress has checked the nonce.
	 *
	 * @since 1.0.0
	 *
	 * @param string $location Address to return to.
	 * @param string $action   Action.
	 * @param int[]  $ids      Selected attachments.
	 * @return string
	 */
	public function handle_bulk_action( $location, $action, $ids ) {
		if ( self::BULK !== $action || ! current_user_can( 'manage_options' ) || ! $this->settings->can_process() || ! Installer::maybe_install() ) {
			return $location;
		}

		$run    = wp_generate_uuid4();
		$mode   = $this->settings->all()['apply_mode'];
		$ids    = array_map( 'intval', (array) $ids );
		$queued = 0;
		foreach ( $ids as $id ) {
			if ( ! Plugin::can_decide( $id ) || true !== $this->attachments->check_eligible( $id ) || ! $this->attachments->is_missing_alt( $id ) ) {
				continue;
			}
			// Images that failed or were canceled before are tried again, because someone selected them.
			$queued += (int) ( $this->jobs->enqueue( $id, 'bulk', $mode, 0, $run ) || $this->jobs->retry( $id ) );
		}
		if ( $queued > 0 ) {
			$this->plugin->queue()->wake();
		}

		return add_query_arg(
			array(
				'brain_alt_text_queued'  => $queued,
				'brain_alt_text_skipped' => count( $ids ) - $queued,
				// Proves that this person started the work, so that opening a foreign link never does.
				'brain_alt_text_work'    => $queued > 0 && Overview::is_cron_disabled() ? wp_create_nonce( 'brain_alt_text_work' ) : false,
			),
			$location
		);
	}

	/**
	 * Removes the result from the address after it was shown.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $args Query arguments.
	 * @return string[]
	 */
	public function removable_args( $args ): array {
		return array_merge( (array) $args, array( 'brain_alt_text_queued', 'brain_alt_text_skipped', 'brain_alt_text_work' ) );
	}

	/**
	 * Shows the result of the bulk action.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function show_result(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Shows two numbers and changes nothing.
		if ( 'upload' !== ( get_current_screen()->id ?? '' ) || ! isset( $_GET['brain_alt_text_queued'], $_GET['brain_alt_text_skipped'] ) ) {
			return;
		}
		$queued  = absint( $_GET['brain_alt_text_queued'] );
		$skipped = absint( $_GET['brain_alt_text_skipped'] );
		$here    = $queued > 0 && wp_verify_nonce( sanitize_key( $_GET['brain_alt_text_work'] ?? '' ), 'brain_alt_text_work' );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$lines = array();
		if ( $queued > 0 ) {
			/* translators: %s: Number of images. */
			$lines[] = sprintf( _n( 'Alt text for %s image is being generated in the background. This list updates by itself.', 'Alt text for %s images is being generated in the background. This list updates by itself.', $queued, 'brain-alt-text' ), number_format_i18n( $queued ) );
		}
		if ( $here ) {
			$lines[] = __( 'Keep this page open until it is done, because WP-Cron is switched off on this site.', 'brain-alt-text' );
		}
		if ( $skipped > 0 ) {
			/* translators: %s: Number of items. */
			$lines[] = sprintf( _n( '%s item was left out, because it has alt text, a mark or an open suggestion, or its format is not supported.', '%s items were left out, because they have alt text, a mark or an open suggestion, or their format is not supported.', $skipped, 'brain-alt-text' ), number_format_i18n( $skipped ) );
		}
		if ( $lines ) {
			wp_admin_notice(
				esc_html( implode( ' ', $lines ) ),
				array(
					'type'        => $queued > 0 ? 'success' : 'warning',
					'dismissible' => true,
					// Without WP-Cron, the script continues the work this person just started.
					'attributes'  => $here ? array( 'data-bat-work' => '1' ) : array(),
				)
			);
		}
	}

	/**
	 * Loads the control in the Media Library.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public function enqueue( $hook ): void {
		if ( 'upload.php' === $hook ) {
			self::enqueue_control();
		}
	}

	/**
	 * Loads the control wherever WordPress loads the media popup in the admin area.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function enqueue_popup(): void {
		if ( is_admin() && current_user_can( 'upload_files' ) ) {
			self::enqueue_control();
		}
	}

	/**
	 * Loads script and style of the control.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function enqueue_control(): void {
		$url = plugin_dir_url( BRAIN_ALT_TEXT_FILE );
		wp_enqueue_style( 'brain-alt-text-control', $url . 'assets/control.css', array(), Plugin::asset_version( 'control.css' ) );
		wp_enqueue_script( 'brain-alt-text-control', $url . 'assets/control.js', array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), Plugin::asset_version( 'control.js' ), array( 'in_footer' => true ) );
		wp_set_script_translations( 'brain-alt-text-control', 'brain-alt-text' );
	}

	/**
	 * Chosen filter.
	 *
	 * @return string
	 */
	private static function current_filter(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects what is shown and changes nothing.
		$filter = isset( $_GET[ self::FILTER ] ) && is_string( $_GET[ self::FILTER ] ) ? sanitize_key( $_GET[ self::FILTER ] ) : '';

		return in_array( $filter, Coverage::FILTERS, true ) ? $filter : '';
	}
}
