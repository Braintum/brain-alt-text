<?php
/**
 * One request to the AI gateway.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Everything that leaves the site for one image.
 *
 * @since 1.0.0
 */
final readonly class Generation_Request {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param string         $provider_id        The approved provider.
	 * @param string         $model_id           Exact model, or empty for the provider's first suitable model.
	 * @param string         $system_instruction System instruction.
	 * @param string         $text               Request text.
	 * @param Prepared_Image $image              Image.
	 */
	public function __construct(
		public string $provider_id,
		public string $model_id,
		public string $system_instruction,
		public string $text,
		public Prepared_Image $image
	) {}
}
