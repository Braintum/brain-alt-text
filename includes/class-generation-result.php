<?php
/**
 * Raw answer from the AI gateway.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Unchecked model output with the provider and model that produced it.
 *
 * @since 1.0.0
 */
final readonly class Generation_Result {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $text          Raw response text.
	 * @param string   $provider_id   Provider that answered.
	 * @param string   $model_id      Model that answered.
	 * @param int|null $input_tokens  Tokens of the request, if the provider reported them.
	 * @param int|null $output_tokens Tokens of the answer, including those a model used to think.
	 */
	public function __construct(
		public string $text,
		public string $provider_id,
		public string $model_id,
		public ?int $input_tokens = null,
		public ?int $output_tokens = null
	) {}
}
