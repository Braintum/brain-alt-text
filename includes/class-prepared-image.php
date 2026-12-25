<?php
/**
 * Image ready to be sent.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * In-memory derivative without metadata. Never stored.
 *
 * @since 1.0.0
 */
final readonly class Prepared_Image {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param string $bytes       Image bytes.
	 * @param string $mime_type   MIME type of the bytes.
	 * @param string $fingerprint SHA-256 hash of the source file.
	 */
	public function __construct(
		public string $bytes,
		public string $mime_type,
		public string $fingerprint
	) {}

	/**
	 * Data URI for the AI client.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function data_uri(): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data URIs require base64.
		return 'data:' . $this->mime_type . ';base64,' . base64_encode( $this->bytes );
	}
}
