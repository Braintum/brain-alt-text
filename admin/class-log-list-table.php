<?php
/**
 * Table of the request log.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Shows one page of requests.
 *
 * @since 1.0.0
 */
class Log_List_Table extends \WP_List_Table {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Request_Log           $log       Log.
	 * @param array<string, string> $filter    Filter for Request_Log.
	 * @param int                   $total     Number of entries that match.
	 * @param int                   $per_page  Entries per page.
	 * @param array<string, string> $providers Provider names by ID.
	 */
	public function __construct( private Request_Log $log, private array $filter, private int $total, private int $per_page, private array $providers ) {
		parent::__construct(
			array(
				'singular' => 'brain-alt-text-request',
				'plural'   => 'brain-alt-text-requests',
				'ajax'     => false,
			)
		);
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
		$last_page             = max( 1, (int) ceil( $this->total / $this->per_page ) );
		$this->items           = $this->log->page( $this->filter, min( $this->get_pagenum(), $last_page ), $this->per_page );
		_prime_post_caches( array_map( 'intval', array_column( $this->items, 'attachment_id' ) ), false, true );
		$this->set_pagination_args(
			array(
				'total_items' => $this->total,
				'per_page'    => $this->per_page,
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
		return array(
			'image'    => __( 'Image', 'brain-alt-text' ),
			'date'     => __( 'Date', 'brain-alt-text' ),
			'result'   => __( 'Status', 'brain-alt-text' ),
			'model'    => __( 'Model', 'brain-alt-text' ),
			'tokens'   => __( 'Tokens used', 'brain-alt-text' ),
			'cost'     => __( 'Estimated cost', 'brain-alt-text' ),
			'duration' => __( 'Time', 'brain-alt-text' ),
		);
	}

	/**
	 * Text for an empty list.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function no_items(): void {
		if ( Request_Log::ALL === $this->filter ) {
			esc_html_e( 'No requests yet. Each request to your AI provider appears here.', 'brain-alt-text' );
			return;
		}
		esc_html_e( 'No requests match this filter.', 'brain-alt-text' );
	}

	/**
	 * Shows only the page links, because nothing can be done with single entries.
	 *
	 * @param string $which Position: top or bottom.
	 * @return void
	 */
	protected function display_tablenav( $which ): void {
		if ( $this->total > 0 ) {
			echo '<div class="tablenav ' . esc_attr( $which ) . '">';
			$this->pagination( $which );
			echo '<br class="clear"></div>';
		}
	}

	/**
	 * Image column.
	 *
	 * @param object $entry Entry.
	 * @return string
	 */
	protected function column_image( $entry ): string {
		$id = (int) $entry->attachment_id;
		if ( 'attachment' !== get_post_type( $id ) ) {
			/* translators: %d: Attachment ID. */
			return esc_html( sprintf( __( 'Deleted image (ID %d)', 'brain-alt-text' ), $id ) );
		}
		$title = get_the_title( $id );

		return sprintf(
			'%s<a href="%s">%s</a>',
			wp_get_attachment_image( $id, array( 40, 40 ), true, array( 'alt' => '' ) ),
			esc_url( (string) get_edit_post_link( $id, 'raw' ) ),
			esc_html( '' === $title ? __( '(no title)', 'brain-alt-text' ) : $title )
		);
	}

	/**
	 * Date column, in the time zone of the site.
	 *
	 * @param object $entry Entry.
	 * @return string
	 */
	protected function column_date( $entry ): string {
		return esc_html( get_date_from_gmt( $entry->created_at, get_option( 'date_format' ) ) ) . '<br>' . esc_html( get_date_from_gmt( $entry->created_at, 'H:i:s' ) );
	}

	/**
	 * Result column: result, reason and what started the request.
	 *
	 * @param object $entry Entry.
	 * @return string
	 */
	protected function column_result( $entry ): string {
		$styles = array(
			Request_Log::ANSWERED => 'good',
			Request_Log::FAILED   => 'missing',
		);
		$lines  = array( sprintf( '<span class="bat-badge is-%s">%s</span>', esc_attr( $styles[ $entry->status ] ?? 'neutral' ), esc_html( Labels::request( $entry->status ) ) ) );
		if ( null !== $entry->reason ) {
			$lines[] = esc_html( Labels::reason( $entry->reason ) );
		} elseif ( Request_Log::SENT === $entry->status ) {
			$lines[] = strtotime( $entry->created_at . ' UTC' ) < time() - Job_Worker::LEASE
				? esc_html__( 'The request was interrupted. It may still be billed.', 'brain-alt-text' )
				: esc_html__( 'The request is on its way.', 'brain-alt-text' );
		}
		/* translators: %s: What started the request, for example "New upload". */
		$lines[] = '<span class="description">' . esc_html( sprintf( __( 'Started by: %s', 'brain-alt-text' ), Labels::sources()[ $entry->source ] ?? $entry->source ) ) . '</span>';

		return implode( '<br>', $lines );
	}

	/**
	 * Model column.
	 *
	 * @param object $entry Entry.
	 * @return string
	 */
	protected function column_model( $entry ): string {
		$name = esc_html( $this->providers[ $entry->provider_id ] ?? $entry->provider_id );

		return '' === $entry->model_id ? $name : $name . '<br><span class="description">' . esc_html( $entry->model_id ) . '</span>';
	}

	/**
	 * Token column.
	 *
	 * @param object $entry Entry.
	 * @return string
	 */
	protected function column_tokens( $entry ): string {
		if ( null === $entry->input_tokens ) {
			return self::unknown( __( 'Not reported', 'brain-alt-text' ) );
		}

		return sprintf(
			'<strong>%s</strong><br><span class="description">%s</span>',
			esc_html( number_format_i18n( $entry->input_tokens + $entry->output_tokens ) ),
			/* translators: 1: Tokens of the request, 2: Tokens of the answer. */
			esc_html( sprintf( __( '%1$s in, %2$s out', 'brain-alt-text' ), number_format_i18n( $entry->input_tokens ), number_format_i18n( $entry->output_tokens ) ) )
		);
	}

	/**
	 * Cost column.
	 *
	 * @param object $entry Entry.
	 * @return string
	 */
	protected function column_cost( $entry ): string {
		return null === $entry->cost ? self::unknown( __( 'Not known', 'brain-alt-text' ) ) : esc_html( Log_Screen::money( (int) $entry->cost ) );
	}

	/**
	 * Time until the answer.
	 *
	 * @param object $entry Entry.
	 * @return string
	 */
	protected function column_duration( $entry ): string {
		/* translators: %s: Number of seconds. */
		return null === $entry->duration ? self::unknown( __( 'Not known', 'brain-alt-text' ) ) : esc_html( sprintf( __( '%s s', 'brain-alt-text' ), number_format_i18n( $entry->duration / 1000, 1 ) ) );
	}

	/**
	 * A dash with words for screen readers.
	 *
	 * @param string $text Words.
	 * @return string
	 */
	private static function unknown( string $text ): string {
		return '<span aria-hidden="true">–</span><span class="screen-reader-text">' . esc_html( $text ) . '</span>';
	}
}
