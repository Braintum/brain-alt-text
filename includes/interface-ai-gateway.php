<?php
/**
 * AI gateway contract.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one image to the approved provider. Callers must check consent first.
 *
 * @since 0.1.0
 */
interface AI_Gateway {

	/**
	 * Generates a response using only the provider named in the request.
	 *
	 * Error data has two booleans: `retryable` (a later attempt may work) and
	 * `attempted` (a generation request was sent and may be billed).
	 *
	 * @since 0.1.0
	 *
	 * @param Generation_Request $request Request.
	 * @return Generation_Result|\WP_Error
	 */
	public function generate( Generation_Request $request );
}
