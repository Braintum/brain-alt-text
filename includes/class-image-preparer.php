<?php
/**
 * Creates the reduced image that is sent to the AI provider.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a local attachment file and re-encodes it small and without metadata.
 *
 * @since 1.0.0
 */
class Image_Preparer {

	const MIME_TYPES = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * Other names that imports and older plugins store for the same formats. The file itself is checked before it is sent.
	 */
	const MIME_ALIASES = array( 'image/jpg', 'image/pjpeg', 'image/x-png' );

	const MAX_SOURCE_BYTES = 50 * MB_IN_BYTES;
	const MAX_PIXELS       = 50000000;

	/**
	 * Longest side to try, in order, until the result fits the byte limit.
	 */
	const SIZES = array( 1024, 768, 512 );

	/**
	 * Whether a stored MIME type names a supported format.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mime_type MIME type of the attachment.
	 * @return bool
	 */
	public static function supports( string $mime_type ): bool {
		return in_array( $mime_type, array( ...self::MIME_TYPES, ...self::MIME_ALIASES ), true );
	}

	/**
	 * Prepares an attachment's image.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $max_bytes     Largest allowed result.
	 * @return Prepared_Image|\WP_Error
	 */
	public function prepare( int $attachment_id, int $max_bytes ) {
		$file = $this->resolve_file( $attachment_id );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$mime_type = $this->check_source( $file );
		if ( is_wp_error( $mime_type ) ) {
			return $mime_type;
		}

		// PNG keeps transparency; a dark logo flattened to JPEG could turn into a black box.
		$output_type = 'image/jpeg' === $mime_type ? 'image/jpeg' : 'image/png';

		// Hash first: if the file is replaced from here on, the result no longer matches it and goes to review.
		$fingerprint = hash_file( 'sha256', $file );
		try {
			$bytes = $this->encode( $file, $output_type, $max_bytes );
		} catch ( \Throwable $e ) {
			$bytes = $this->error( 'unreadable_image' );
		}
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}

		return $fingerprint ? new Prepared_Image( $bytes, $output_type, $fingerprint ) : $this->error( 'file_missing' );
	}

	/**
	 * Hash of the attachment's current file.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string Empty when the file is not available.
	 */
	public function fingerprint( int $attachment_id ): string {
		$file = $this->resolve_file( $attachment_id );

		return is_wp_error( $file ) ? '' : (string) hash_file( 'sha256', $file );
	}

	/**
	 * Resolves the attachment to a regular file inside this site's uploads directory.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|\WP_Error
	 */
	private function resolve_file( int $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! is_string( $file ) || '' === $file || wp_is_stream( $file ) ) {
			return $this->error( 'file_missing' );
		}

		$path = realpath( $file );
		$base = realpath( wp_get_upload_dir()['basedir'] );
		if ( false === $path || false === $base || ! is_file( $path ) || ! is_readable( $path ) ) {
			return $this->error( 'file_missing' );
		}
		if ( ! str_starts_with( $path, trailingslashit( $base ) ) ) {
			return $this->error( 'file_outside_uploads' );
		}
		// The uploads of the main site of a network contain the folders of all other sites.
		if ( is_multisite() && is_main_site() && str_starts_with( $path, trailingslashit( $base ) . 'sites/' ) ) {
			return $this->error( 'file_outside_uploads' );
		}

		return $path;
	}

	/**
	 * Checks size, real type and dimensions before anything is decoded.
	 *
	 * @param string $file File path.
	 * @return string|\WP_Error Real MIME type.
	 */
	private function check_source( string $file ) {
		if ( filesize( $file ) > self::MAX_SOURCE_BYTES ) {
			return $this->error( 'image_too_large' );
		}

		$mime_type = wp_get_image_mime( $file );
		if ( ! in_array( $mime_type, self::MIME_TYPES, true ) ) {
			return $this->error( 'unsupported_type' );
		}

		$size = wp_getimagesize( $file );
		if ( ! $size || $size[0] < 1 || $size[1] < 1 ) {
			return $this->error( 'unreadable_image' );
		}

		wp_raise_memory_limit( 'image' );
		$pixels = $size[0] * $size[1];
		$limit  = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		// A decoded truecolor image takes a little over four bytes per pixel.
		if ( $pixels > self::MAX_PIXELS || ( $limit > 0 && $pixels * 5 > $limit - memory_get_usage( true ) ) ) {
			return $this->error( 'image_too_large' );
		}

		if ( $this->is_animated( $file, $mime_type ) ) {
			return $this->error( 'animated_image' );
		}

		return $mime_type;
	}

	/**
	 * Whether a PNG or WebP file is animated.
	 *
	 * @param string $file      File path.
	 * @param string $mime_type Real MIME type.
	 * @return bool
	 */
	private function is_animated( string $file, string $mime_type ): bool {
		if ( 'image/jpeg' === $mime_type ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the start of a local file.
		$head = (string) file_get_contents( $file, false, null, 0, 64 * KB_IN_BYTES );
		if ( 'image/webp' === $mime_type ) {
			return 'VP8X' === substr( $head, 12, 4 ) && strlen( $head ) > 20 && ( ord( $head[20] ) & 0x02 );
		}

		// In an animated PNG the acTL chunk comes before the first image data.
		$control = strpos( $head, 'acTL' );
		$data    = strpos( $head, 'IDAT' );
		return false !== $control && ( false === $data || $control < $data );
	}

	/**
	 * Re-encodes the image, reducing it until it fits.
	 *
	 * @param string $file        Source path.
	 * @param string $output_type Output MIME type.
	 * @param int    $max_bytes   Largest allowed result.
	 * @return string|\WP_Error Image bytes.
	 */
	private function encode( string $file, string $output_type, int $max_bytes ) {
		$editor = wp_get_image_editor( $file, array( 'output_mime_type' => $output_type ) );
		if ( is_wp_error( $editor ) ) {
			return $this->error( 'unreadable_image' );
		}
		// Apply the rotation stored in EXIF, because the metadata is removed below.
		$editor->maybe_exif_rotate();

		foreach ( self::SIZES as $side ) {
			$size = $editor->get_size();
			if ( max( $size['width'], $size['height'] ) > $side ) {
				$resized = $editor->resize( $side, $side );
				if ( is_wp_error( $resized ) ) {
					return $this->error( 'unreadable_image' );
				}
			}

			$bytes = $this->read_encoded( $editor, $output_type );
			if ( is_wp_error( $bytes ) || strlen( $bytes ) <= $max_bytes ) {
				return $bytes;
			}
		}

		return $this->error( 'image_too_large' );
	}

	/**
	 * Saves the editor's image to a temporary file, reads it back and deletes the file.
	 *
	 * @param \WP_Image_Editor $editor      Image editor.
	 * @param string           $output_type Output MIME type.
	 * @return string|\WP_Error Image bytes without metadata.
	 */
	private function read_encoded( \WP_Image_Editor $editor, string $output_type ) {
		$extension = 'image/png' === $output_type ? 'png' : 'jpg';
		$target    = get_temp_dir() . 'brain-alt-text-' . wp_generate_password( 32, false ) . '.' . $extension;
		$saved     = null;

		try {
			$saved = $editor->save( $target, $output_type );
			// Another plugin can change the output format through a core filter, so look at the real file.
			if ( is_wp_error( $saved ) || wp_get_image_mime( $saved['path'] ) !== $output_type ) {
				return $this->error( 'unreadable_image' );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local temporary file.
			$bytes = (string) file_get_contents( $saved['path'] );
		} finally {
			wp_delete_file( $target );
			if ( is_array( $saved ) && $saved['path'] !== $target ) {
				wp_delete_file( $saved['path'] );
			}
		}

		$clean = 'image/png' === $output_type ? $this->strip_png( $bytes ) : $this->strip_jpeg( $bytes );

		return null === $clean ? $this->error( 'unreadable_image' ) : $clean;
	}

	/**
	 * Removes EXIF, XMP, IPTC, comments and other application data from a JPEG.
	 *
	 * Imagick keeps this data, including GPS positions, when an image is saved without resizing.
	 *
	 * @param string $bytes JPEG.
	 * @return string|null Null when the structure is not understood.
	 */
	private function strip_jpeg( string $bytes ): ?string {
		if ( ! str_starts_with( $bytes, "\xFF\xD8" ) ) {
			return null;
		}

		$clean  = "\xFF\xD8";
		$offset = 2;
		$length = strlen( $bytes );
		while ( $offset + 4 <= $length ) {
			if ( "\xFF" !== $bytes[ $offset ] ) {
				return null;
			}
			$marker = ord( $bytes[ $offset + 1 ] );
			if ( 0xFF === $marker ) {
				++$offset;
				continue;
			}
			if ( 0xDA === $marker ) {
				// Image data starts here. Drop anything after the end marker, such as an appended second image.
				$end = strpos( $bytes, "\xFF\xD9", $offset );
				return false === $end ? null : $clean . substr( $bytes, $offset, $end + 2 - $offset );
			}

			$segment = 2 + unpack( 'n', $bytes, $offset + 2 )[1];
			// Keep APP0 (JFIF) and APP14 (color transform), which decoders need.
			$is_metadata = 0xFE === $marker || ( $marker >= 0xE1 && $marker <= 0xEF && 0xEE !== $marker );
			if ( ! $is_metadata ) {
				$clean .= substr( $bytes, $offset, $segment );
			}
			$offset += $segment;
		}//end while

		return null;
	}

	/**
	 * Keeps only the PNG chunks needed to show the image.
	 *
	 * @param string $bytes PNG.
	 * @return string|null Null when the structure is not understood.
	 */
	private function strip_png( string $bytes ): ?string {
		$signature = "\x89PNG\r\n\x1a\n";
		if ( ! str_starts_with( $bytes, $signature ) ) {
			return null;
		}

		$clean  = $signature;
		$offset = 8;
		$length = strlen( $bytes );
		while ( $offset + 12 <= $length ) {
			$chunk = 12 + unpack( 'N', $bytes, $offset )[1];
			$type  = substr( $bytes, $offset + 4, 4 );
			if ( $offset + $chunk > $length ) {
				return null;
			}
			if ( in_array( $type, array( 'IHDR', 'PLTE', 'tRNS', 'gAMA', 'sRGB', 'IDAT', 'IEND' ), true ) ) {
				$clean .= substr( $bytes, $offset, $chunk );
			}
			if ( 'IEND' === $type ) {
				return $clean;
			}
			$offset += $chunk;
		}

		return null;
	}

	/**
	 * Creates an error with a message that contains no file paths.
	 *
	 * @param string $reason Reason code.
	 * @return \WP_Error
	 */
	private function error( string $reason ): \WP_Error {
		$messages = array(
			'file_missing'         => __( 'The image file is not available on this server.', 'brain-alt-text' ),
			'file_outside_uploads' => __( 'The image file is outside the uploads directory.', 'brain-alt-text' ),
			'unsupported_type'     => __( 'Only JPEG, PNG and WebP images are supported.', 'brain-alt-text' ),
			'animated_image'       => __( 'Animated images are not supported.', 'brain-alt-text' ),
			'image_too_large'      => __( 'The image is too large to process.', 'brain-alt-text' ),
			'unreadable_image'     => __( 'The image could not be read.', 'brain-alt-text' ),
		);

		return new \WP_Error(
			'brain_alt_text_' . $reason,
			$messages[ $reason ],
			array(
				'retryable' => false,
				'attempted' => false,
			)
		);
	}
}
