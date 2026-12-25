<?php
/**
 * Generate button and marks on the attachment edit screen.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a person ask for a suggestion and mark an image.
 *
 * A suggestion only goes into the alt text field of WordPress. The person
 * saves it with the normal Update button, so unsaved typing is never lost.
 *
 * @since 1.0.0
 */
class Attachment_Screen {

	const NONCE = 'brain_alt_text_marks_nonce';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Plugin $plugin Service factory.
	 */
	public function __construct( private Plugin $plugin ) {}

	/**
	 * Registers hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'edit_form_after_title', array( $this, 'render_control' ), 20 );
		add_action( 'add_meta_boxes_attachment', array( $this, 'add_box' ) );
		add_action( 'edit_attachment', array( $this, 'save_marks' ) );
	}

	/**
	 * Prints the control. The script moves it below the alt text field, where WordPress has no hook.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public function render_control( $post ): void {
		$state = 'attachment' === $post->post_type ? $this->plugin->image_state()->get( array( $post->ID ) ) : array();
		if ( isset( $state[ $post->ID ] ) ) {
			Media_Library::enqueue_control();
			Media_Library::mount( $state[ $post->ID ], 'field' );
		}
	}

	/**
	 * Adds the box with the marks to images.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $post Attachment.
	 * @return void
	 */
	public function add_box( $post ): void {
		if ( str_starts_with( $post->post_mime_type, 'image/' ) && Plugin::can_decide( $post->ID ) ) {
			add_meta_box( 'brain-alt-text', __( 'Alt text options', 'brain-alt-text' ), array( $this, 'render' ), 'attachment', 'side' );
		}
	}

	/**
	 * Prints the box.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $post Attachment.
	 * @return void
	 */
	public function render( $post ): void {
		$marks = array(
			'decorative' => array( Attachment_Repository::META_DECORATIVE, __( 'Decorative image', 'brain-alt-text' ), __( 'It adds no information, so it needs no alt text.', 'brain-alt-text' ) ),
			'excluded'   => array( Attachment_Repository::META_EXCLUDED, __( 'Never send to AI', 'brain-alt-text' ), __( 'Bulk runs and new upload rules skip this image.', 'brain-alt-text' ) ),
		);

		wp_nonce_field( self::NONCE, self::NONCE, false );
		foreach ( $marks as $mark => list( $key, $label, $help ) ) {
			printf(
				'<p><label><input type="checkbox" name="brain_alt_text_marks[]" value="%1$s" aria-describedby="bat-mark-%1$s" %2$s> <strong>%3$s</strong></label><br><span class="description" id="bat-mark-%1$s">%4$s</span></p>',
				esc_attr( $mark ),
				checked( (bool) get_post_meta( $post->ID, $key, true ), true, false ),
				esc_html( $label ),
				esc_html( $help )
			);
		}
		echo '<p class="description">' . esc_html__( 'Choose Update to save.', 'brain-alt-text' ) . '</p>';
	}

	/**
	 * Saves the checkboxes with the attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function save_marks( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- A nonce is only compared.
		if ( ! isset( $_POST[ self::NONCE ], $_POST['post_ID'] ) || ! is_string( $_POST[ self::NONCE ] ) || (int) $_POST['post_ID'] !== $attachment_id || ! wp_verify_nonce( $_POST[ self::NONCE ], self::NONCE ) || ! Plugin::can_decide( $attachment_id ) ) {
			return;
		}

		$checked = isset( $_POST['brain_alt_text_marks'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['brain_alt_text_marks'] ) ) : array();
		foreach ( array( 'decorative', 'excluded' ) as $mark ) {
			$this->plugin->reviews()->mark( $attachment_id, $mark, in_array( $mark, $checked, true ) );
		}
	}
}
