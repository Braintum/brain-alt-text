<?php
/**
 * A checked alt text suggestion.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Result of the generation pipeline. Only STATUS_OK may ever be saved without a person reviewing it.
 *
 * @since 1.0.0
 */
final readonly class Suggestion {

	const STATUS_OK         = 'ok';
	const STATUS_REVIEW     = 'needs_review';
	const STATUS_DECORATIVE = 'possible_decorative';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $status      One of the STATUS_* constants.
	 * @param string   $alt_text    Plain text, possibly empty when a review is needed.
	 * @param string[] $reasons     Stable codes explaining why a review is needed.
	 * @param string   $provider_id Provider that answered.
	 * @param string   $model_id    Model that answered.
	 * @param string   $fingerprint Hash of the image file the text describes.
	 */
	public function __construct(
		public string $status,
		public string $alt_text,
		public array $reasons = array(),
		public string $provider_id = '',
		public string $model_id = '',
		public string $fingerprint = ''
	) {}
}
