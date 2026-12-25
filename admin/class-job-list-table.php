<?php
/**
 * List of processed images.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Shows the jobs of one status with the actions that fit it.
 *
 * @since 1.0.0
 */
class Job_List_Table extends \WP_List_Table {

	const PER_PAGE = 20;

	/**
	 * Views and the statuses they show.
	 */
	const VIEWS = array( Job_Repository::REVIEW, Job_Repository::QUEUED, Job_Repository::RETRY_WAIT, Job_Repository::RUNNING, Job_Repository::FAILED, Job_Repository::SKIPPED, Job_Repository::CANCELED, Job_Repository::SUCCEEDED );

	/**
	 * Selected status.
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * Number of jobs by status.
	 *
	 * @var array<string, int>
	 */
	private array $counts;

	/**
	 * Provider names by ID.
	 *
	 * @var array<string, string>
	 */
	private array $providers;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Job_Repository   $jobs         Job queue.
	 * @param Provider_Catalog $catalog      Providers.
	 * @param bool             $can_generate Whether requests are allowed right now.
	 */
	public function __construct( private Job_Repository $jobs, Provider_Catalog $catalog, private bool $can_generate ) {
		parent::__construct(
			array(
				'singular' => 'brain-alt-text-image',
				'plural'   => 'brain-alt-text-images',
				'ajax'     => false,
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects what is shown and changes nothing.
		$status          = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		$this->status    = in_array( $status, self::VIEWS, true ) ? $status : Job_Repository::REVIEW;
		$this->counts    = $jobs->counts();
		$this->providers = $catalog->providers();
	}

	/**
	 * Loads the current page.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'image' );
		$last_page             = max( 1, (int) ceil( $this->counts[ $this->status ] / self::PER_PAGE ) );
		$this->items           = $this->jobs->page( $this->status, min( $this->get_pagenum(), $last_page ), self::PER_PAGE );
		_prime_post_caches( array_map( 'intval', array_column( $this->items, 'attachment_id' ) ), false, true );
		$this->set_pagination_args(
			array(
				'total_items' => $this->counts[ $this->status ],
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		$columns = array(
			'image'      => __( 'Image', 'brain-alt-text' ),
			'suggestion' => Job_Repository::REVIEW === $this->status ? __( 'Suggested alt text', 'brain-alt-text' ) : __( 'Alt text', 'brain-alt-text' ),
			'state'      => __( 'Details', 'brain-alt-text' ),
		);

		return Job_Repository::REVIEW === $this->status ? array( 'cb' => '<input type="checkbox">' ) + $columns : $columns;
	}

	/**
	 * Text for an empty list.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function no_items(): void {
		if ( Job_Repository::REVIEW === $this->status ) {
			echo '<strong>' . esc_html__( 'No images to review.', 'brain-alt-text' ) . '</strong> ';
			printf( '<a href="%s">%s</a>', esc_url( Media_Library::url( 'missing' ) ), esc_html__( 'Show images without alt text', 'brain-alt-text' ) );
			return;
		}
		esc_html_e( 'No images with this status.', 'brain-alt-text' );
	}

	/**
	 * Whether the list shows images that wait for the background work.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function shows_waiting(): bool {
		return $this->has_items() && in_array( $this->status, array( Job_Repository::QUEUED, Job_Repository::RETRY_WAIT ), true );
	}

	/**
	 * Links to the other statuses.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$views = array();
		foreach ( self::VIEWS as $status ) {
			if ( 0 === $this->counts[ $status ] && $status !== $this->status && Job_Repository::REVIEW !== $status ) {
				continue;
			}
			$views[ $status ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( Admin_Page::url( 'images', array( 'status' => $status ) ) ),
				$status === $this->status ? ' class="current" aria-current="page"' : '',
				esc_html( Labels::status( $status ) ),
				esc_html( number_format_i18n( $this->counts[ $status ] ) )
			);
		}

		return $views;
	}

	/**
	 * Shows one button for selected suggestions instead of the bulk action bar, and the page links.
	 *
	 * @param string $which Position: top or bottom.
	 * @return void
	 */
	protected function display_tablenav( $which ): void {
		if ( 'top' === $which && Job_Repository::REVIEW === $this->status && $this->has_items() ) {
			echo '<div class="bat-bulk"><button type="button" class="button button-primary" id="bat-save-picked" disabled>' . esc_html__( 'Save selected', 'brain-alt-text' ) . '</button> <span role="status" id="bat-picked"></span></div>';
		}
		if ( $this->get_pagination_arg( 'total_pages' ) > 1 ) {
			echo '<div class="tablenav ' . esc_attr( $which ) . '">';
			$this->pagination( $which );
			echo '<br class="clear"></div>';
		}
	}

	/**
	 * Image column.
	 *
	 * @param object $job Job.
	 * @return string
	 */
	protected function column_image( $job ): string {
		$id    = (int) $job->attachment_id;
		$title = get_the_title( $id );
		$title = '' === $title ? __( '(no title)', 'brain-alt-text' ) : $title;

		return sprintf(
			'%s<strong><a href="%s">%s</a></strong><br>%s',
			wp_get_attachment_image( $id, array( 80, 80 ), true, array( 'alt' => '' ) ),
			esc_url( (string) get_edit_post_link( $id, 'raw' ) ),
			esc_html( $title ),
			/* translators: %d: Attachment ID. */
			esc_html( sprintf( __( 'ID %d', 'brain-alt-text' ), $id ) )
		);
	}

	/**
	 * Checkbox column. Suggestions that replace a text are saved one by one.
	 *
	 * @param object $job Job.
	 * @return string
	 */
	protected function column_cb( $job ): string {
		$id = (int) $job->attachment_id;
		if ( ! Plugin::can_decide( $id ) || '' !== trim( $this->alt( $job ) ) || '' === trim( (string) $job->candidate ) ) {
			return '';
		}

		return sprintf(
			'<input type="checkbox" class="bat-pick" id="bat-pick-%1$d"><label for="bat-pick-%1$d" class="screen-reader-text">%2$s</label>',
			$id,
			/* translators: %s: Image title. */
			esc_html( sprintf( __( 'Select %s', 'brain-alt-text' ), get_the_title( $id ) ) )
		);
	}

	/**
	 * Text column. Open suggestions can be edited, with the buttons right below.
	 *
	 * @param object $job Job.
	 * @return string
	 */
	protected function column_suggestion( $job ): string {
		$alt = $this->alt( $job );
		if ( Job_Repository::REVIEW !== $job->status ) {
			$text = '' === trim( $alt ) ? '<span class="bat-badge is-missing">' . esc_html__( 'Missing', 'brain-alt-text' ) . '</span>' : esc_html( $alt );
			return '<p class="bat-text">' . $text . '</p>' . $this->actions( $job );
		}

		$current = '' === trim( $alt ) ? '' : '<p class="bat-current"><strong>' . esc_html__( 'Current text:', 'brain-alt-text' ) . '</strong> ' . esc_html( $alt ) . '</p>';

		return sprintf(
			'%5$s<label class="screen-reader-text" for="bat-alt-%1$d">%2$s</label><textarea id="bat-alt-%1$d" rows="3" data-expected="%3$s">%4$s</textarea>',
			(int) $job->attachment_id,
			/* translators: %s: Image title. */
			esc_html( sprintf( __( 'Suggested alt text for %s', 'brain-alt-text' ), get_the_title( (int) $job->attachment_id ) ) ),
			esc_attr( $alt ),
			esc_textarea( (string) $job->candidate ),
			$current
		) . $this->actions( $job );
	}

	/**
	 * Status column.
	 *
	 * @param object $job Job.
	 * @return string
	 */
	protected function column_state( $job ): string {
		$lines = array( '<strong>' . esc_html( Labels::status( $job->status ) ) . '</strong>' );
		if ( null !== $job->reason && 'canceled' !== $job->reason ) {
			$lines[] = esc_html( Labels::reason( $job->reason ) );
		}
		if ( null !== $job->provider_id ) {
			$lines[] = esc_html( ( $this->providers[ $job->provider_id ] ?? $job->provider_id ) . ', ' . $job->model_id );
		}
		$lines[] = esc_html( get_date_from_gmt( $job->updated_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );

		return implode( '<br>', $lines );
	}

	/**
	 * Buttons of a row.
	 *
	 * @param object $job Job.
	 * @return string
	 */
	private function actions( $job ): string {
		$id = (int) $job->attachment_id;
		if ( ! Plugin::can_decide( $id ) ) {
			return '';
		}

		$buttons  = array();
		$has_text = '' !== trim( $this->alt( $job ) );
		$again    = __( 'Send this image to your AI provider again? The request may be billed.', 'brain-alt-text' );
		switch ( $job->status ) {
			case Job_Repository::REVIEW:
				$buttons[] = $has_text
					? $this->button( 'approve', __( 'Replace alt text', 'brain-alt-text' ), 'button-primary', __( 'Replace the current alt text of this image?', 'brain-alt-text' ) )
					: $this->button( 'approve', __( 'Save as alt text', 'brain-alt-text' ), 'button-primary' );
				$buttons[] = $this->button( 'generate', __( 'Try again', 'brain-alt-text' ), '', $again );
				$buttons[] = $this->link( 'dismiss', __( 'Dismiss', 'brain-alt-text' ) );
				$buttons[] = $this->link( 'decorative', __( 'Decorative', 'brain-alt-text' ) );
				$buttons[] = $this->link( 'excluded', __( 'Never send to AI', 'brain-alt-text' ) );
				break;
			case Job_Repository::QUEUED:
			case Job_Repository::RETRY_WAIT:
			case Job_Repository::RUNNING:
				if ( Job_Repository::RUNNING !== $job->status && $this->can_generate ) {
					$buttons[] = $this->button( 'generate', __( 'Generate now', 'brain-alt-text' ) );
				}
				$buttons[] = $this->button( 'cancel', __( 'Cancel', 'brain-alt-text' ) );
				$buttons[] = $this->link( 'excluded', __( 'Never send to AI', 'brain-alt-text' ) );
				break;
			case Job_Repository::SKIPPED:
				if ( in_array( $job->reason, array( 'decorative', 'excluded' ), true ) ) {
					$buttons[] = $this->button( 'un' . $job->reason, __( 'Remove mark', 'brain-alt-text' ) );
					break;
				}
				// Falls through, because the other reasons can be tried again.
			case Job_Repository::FAILED:
			case Job_Repository::CANCELED:
				if ( ! $has_text ) {
					$buttons[] = $this->button( 'retry', __( 'Try again', 'brain-alt-text' ), '', $again );
				}
				break;
		}//end switch

		return sprintf( '<div data-attachment="%d" class="brain-alt-text-actions">%s<p role="status" tabindex="-1"></p></div>', $id, implode( ' ', $buttons ) );
	}

	/**
	 * Current alt text of the image of a job.
	 *
	 * @param object $job Job.
	 * @return string
	 */
	private function alt( $job ): string {
		return (string) get_post_meta( (int) $job->attachment_id, Attachment_Repository::META_ALT, true );
	}

	/**
	 * A button the script reacts to.
	 *
	 * @param string $action     Action.
	 * @param string $label      Label.
	 * @param string $class_name More classes.
	 * @param string $confirm    Question to ask first.
	 * @return string
	 */
	private function button( string $action, string $label, string $class_name = '', string $confirm = '' ): string {
		return sprintf(
			'<button type="button" class="%s" data-action="%s"%s>%s</button>',
			esc_attr( trim( 'button ' . $class_name ) ),
			esc_attr( $action ),
			'' === $confirm ? '' : ' data-confirm="' . esc_attr( $confirm ) . '"',
			esc_html( $label )
		);
	}

	/**
	 * A less important action, shown as a link.
	 *
	 * @param string $action Action.
	 * @param string $label  Label.
	 * @return string
	 */
	private function link( string $action, string $label ): string {
		return sprintf( '<button type="button" class="button-link" data-action="%s">%s</button>', esc_attr( $action ), esc_html( $label ) );
	}
}
