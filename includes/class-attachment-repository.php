<?php
/**
 * Attachment state and eligibility.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Reads alt text and plugin markers from attachments.
 *
 * @since 0.1.0
 */
class Attachment_Repository {

	const META_ALT        = '_wp_attachment_image_alt';
	const META_DECORATIVE = '_brain_alt_text_decorative';
	const META_EXCLUDED   = '_brain_alt_text_excluded';

	const ALT_ABSENT    = 'absent';
	const ALT_BLANK     = 'blank';
	const ALT_PRESENT   = 'present';
	const ALT_AMBIGUOUS = 'ambiguous';

	/**
	 * State of the stored alt text.
	 *
	 * Absent and blank differ because a blank value may be intentional. Several rows where one has text are ambiguous.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string One of the ALT_* constants.
	 */
	public function alt_state( int $attachment_id ): string {
		$values = get_post_meta( $attachment_id, self::META_ALT, false );
		if ( ! is_array( $values ) || array() === $values ) {
			return self::ALT_ABSENT;
		}

		$filled = array_filter( $values, static fn( $value ): bool => ! is_string( $value ) || ! preg_match( '/^[\s\p{Z}\p{Cf}]*$/u', $value ) );
		if ( array() === $filled ) {
			return self::ALT_BLANK;
		}

		return 1 === count( $values ) ? self::ALT_PRESENT : self::ALT_AMBIGUOUS;
	}

	/**
	 * Whether a suggestion may be generated for an attachment at all.
	 *
	 * Existing alt text does not matter here: a person may ask for a suggestion and compare. Automatic jobs also
	 * require is_missing_alt().
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return true|\WP_Error
	 */
	public function check_eligible( int $attachment_id ) {
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type || 'trash' === $post->post_status ) {
			return new \WP_Error( 'brain_alt_text_not_attachment', __( 'This is not a Media Library item.', 'brain-alt-text' ) );
		}
		if ( ! in_array( $post->post_mime_type, Image_Preparer::MIME_TYPES, true ) ) {
			return new \WP_Error( 'brain_alt_text_unsupported_type', __( 'Only JPEG, PNG and WebP images are supported.', 'brain-alt-text' ) );
		}
		if ( get_post_meta( $attachment_id, self::META_DECORATIVE, true ) ) {
			return new \WP_Error( 'brain_alt_text_decorative', __( 'This image is marked as decorative.', 'brain-alt-text' ) );
		}
		if ( get_post_meta( $attachment_id, self::META_EXCLUDED, true ) ) {
			return new \WP_Error( 'brain_alt_text_excluded', __( 'This image is excluded from generation.', 'brain-alt-text' ) );
		}

		return true;
	}

	/**
	 * Whether the attachment has no meaningful alt text.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_missing_alt( int $attachment_id ): bool {
		return in_array( $this->alt_state( $attachment_id ), array( self::ALT_ABSENT, self::ALT_BLANK ), true );
	}
}
