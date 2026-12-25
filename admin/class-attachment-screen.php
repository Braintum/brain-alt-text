<?php
/**
 * Box on the attachment edit screen.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a person ask for a suggestion and mark an image.
 *
 * The suggestion is only copied into the alt text field of WordPress. The person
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
		add_action( 'add_meta_boxes_attachment', array( $this, 'add_box' ) );
		add_action( 'edit_attachment', array( $this, 'save_marks' ) );
	}

	/**
	 * Adds the box to images this plugin supports.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $post Attachment.
	 * @return void
	 */
	public function add_box( $post ): void {
		if ( in_array( $post->post_mime_type, Image_Preparer::MIME_TYPES, true ) && Plugin::can_decide( $post->ID ) ) {
			add_meta_box( 'brain-alt-text', __( 'Brain Alt Text', 'brain-alt-text' ), array( $this, 'render' ), 'attachment', 'side' );
			Admin_Page::enqueue_assets();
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
		$job       = Installer::is_installed() ? $this->jobs->find( $post->ID ) : null;
		$candidate = $job && Job_Repository::REVIEW === $job->status ? (string) $job->candidate : '';
		$marks     = array(
			'decorative' => array( Attachment_Repository::META_DECORATIVE, __( 'This image is decorative and needs no alt text', 'brain-alt-text' ) ),
			'excluded'   => array( Attachment_Repository::META_EXCLUDED, __( 'Never generate alt text for this image', 'brain-alt-text' ) ),
		);

		echo '<div id="brain-alt-text-box" data-attachment="' . (int) $post->ID . '">';
		if ( ! $this->settings->can_process() ) {
			echo '<p>' . esc_html__( 'AI suggestions are switched off for this site.', 'brain-alt-text' ) . '</p>';
			if ( current_user_can( 'manage_options' ) ) {
				printf( '<p><a href="%s">%s</a></p>', esc_url( Admin_Page::url( 'settings' ) ), esc_html__( 'Settings', 'brain-alt-text' ) );
			}
		} elseif ( $this->plugin->can_generate( $post->ID ) && true === $this->attachments->check_eligible( $post->ID ) ) {
			?>
			<p><button type="button" class="button" data-part="generate"><?php esc_html_e( 'Suggest alt text', 'brain-alt-text' ); ?></button></p>
			<p class="description"><?php esc_html_e( 'Sends a reduced copy of this image to your AI provider. The request may be billed.', 'brain-alt-text' ); ?></p>
			<?php
		}
		?>
			<p data-part="message" role="status"></p>
			<div data-part="suggestion"<?php echo '' === $candidate ? ' hidden' : ''; ?>>
				<label for="brain-alt-text-suggestion"><strong><?php esc_html_e( 'Suggestion', 'brain-alt-text' ); ?></strong></label>
				<textarea class="widefat" rows="4" id="brain-alt-text-suggestion"><?php echo esc_textarea( $candidate ); ?></textarea>
				<p><button type="button" class="button" data-part="use"><?php esc_html_e( 'Copy to alt text field', 'brain-alt-text' ); ?></button></p>
			</div>
		<?php
		wp_nonce_field( self::NONCE, self::NONCE, false );
		foreach ( $marks as $mark => list( $key, $label ) ) {
			printf(
				'<p><label><input type="checkbox" name="brain_alt_text_marks[]" value="%s" %s> %s</label></p>',
				esc_attr( $mark ),
				checked( (bool) get_post_meta( $post->ID, $key, true ), true, false ),
				esc_html( $label )
			);
		}
		echo '<p class="description">' . esc_html__( 'These boxes are saved with the Update button. They do not change existing alt text.', 'brain-alt-text' ) . '</p></div>';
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
