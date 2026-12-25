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

	/**
	 * Whether the plugin itself is saving alt text right now.
	 *
	 * @var bool
	 */
	private static bool $saving = false;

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

		$filled = array_filter( $values, static fn( $value ): bool => ! self::is_blank( $value ) );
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

	/**
	 * Whether a stored value has no visible text.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Meta value.
	 * @return bool
	 */
	public static function is_blank( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[\s\p{Z}\p{Cf}]*$/u', $value );
	}

	/**
	 * Saves alt text only if the attachment still has none.
	 *
	 * WordPress has no unique key on post meta and no compare-and-set for blank values. A blank row is therefore
	 * replaced with a conditional UPDATE, and a new row is checked for a competing one after the insert. Another
	 * plugin that writes to the database directly can still win a race in the moment after that check.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $alt           Checked plain text, unslashed.
	 * @return bool False when someone else wrote alt text first or the save failed.
	 */
	public function fill_missing_alt( int $attachment_id, string $alt ): bool {
		$rows = $this->read_alt_rows( $attachment_id );
		if ( array() !== $rows && ! self::is_blank( $rows[0]->meta_value ) ) {
			return false;
		}

		return $this->save_alt( $attachment_id, $alt, $rows );
	}

	/**
	 * Saves text a person approved, if the alt text is still the one that person saw.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $alt           Checked plain text, unslashed.
	 * @param string $expected      Alt text shown to the person; empty for none.
	 * @return bool False when the alt text changed or the save failed.
	 */
	public function save_approved_alt( int $attachment_id, string $alt, string $expected ): bool {
		$rows = $this->read_alt_rows( $attachment_id );
		if ( count( $rows ) > 1 || ( $rows[0]->meta_value ?? '' ) !== $expected ) {
			return false;
		}

		return ( array() !== $rows && $alt === $expected ) || $this->save_alt( $attachment_id, $alt, $rows );
	}

	/**
	 * Whether the plugin itself is saving alt text right now, so hooks can tell it from a person.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public static function is_saving(): bool {
		return self::$saving;
	}

	/**
	 * Writes alt text if the stored rows are still the given ones.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string   $alt           Checked plain text, unslashed.
	 * @param object[] $rows          Rows read before.
	 * @return bool
	 */
	private function save_alt( int $attachment_id, string $alt, array $rows ): bool {
		self::$saving = true;
		try {
			return $this->write_alt( $attachment_id, $alt, $rows );
		} finally {
			self::$saving = false;
		}
	}

	/**
	 * Does the work of save_alt().
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string   $alt           Checked plain text, unslashed.
	 * @param object[] $rows          Rows read before.
	 * @return bool
	 */
	private function write_alt( int $attachment_id, string $alt, array $rows ): bool {
		global $wpdb;

		if ( array() === $rows ) {
			$meta_id = add_post_meta( $attachment_id, self::META_ALT, wp_slash( $alt ), true );
			if ( ! $meta_id ) {
				return false;
			}
			if ( 1 === count( $this->read_alt_rows( $attachment_id ) ) ) {
				return true;
			}

			// Someone saved at the same moment. Remove our row and keep theirs.
			delete_metadata_by_mid( 'post', $meta_id );
			return false;
		}

		if ( 1 !== count( $rows ) ) {
			return false;
		}

		$meta_id = (int) $rows[0]->meta_id;
		$value   = sanitize_meta( self::META_ALT, $alt, 'post', 'attachment' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- update_post_meta() ignores an empty previous value, so it cannot protect a blank row. The cache is cleared below.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND CAST( meta_value AS BINARY ) = CAST( %s AS BINARY )",
				$value,
				$meta_id,
				$rows[0]->meta_value
			)
		);
		wp_cache_delete( $attachment_id, 'post_meta' );
		if ( 1 !== $updated ) {
			return false;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, so caches and search indexes notice the change.
		do_action( 'updated_post_meta', $meta_id, $attachment_id, self::META_ALT, $value );

		return true;
	}

	/**
	 * Drops cached data of an attachment, because a worker can run longer than other requests.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function refresh( int $attachment_id ): void {
		wp_cache_delete( $attachment_id, 'posts' );
		wp_cache_delete( $attachment_id, 'post_meta' );
	}

	/**
	 * Reads the alt rows from the database.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return object[]
	 */
	private function read_alt_rows( int $attachment_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Needs the current rows with their IDs, not the cache.
		return $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $attachment_id, self::META_ALT ) );
	}
}
