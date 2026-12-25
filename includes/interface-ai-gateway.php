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
 * @since 1.0.0
 */
interface AI_Gateway {

	/**
	 * Generates a response using only the provider named in the request.
	 *
	 * Error data has two booleans: `retryable` (a later attempt may work) and
	 * `attempted` (a generation request was sent and may be billed). When the
	 * provider answered but the answer cannot be used, `usage` holds its input
	 * and output tokens.
	 *
	 * @since 1.0.0
	 *
	 * @param Generation_Request $request Request.
	 * @return Generation_Result|\WP_Error
	 */
	public function generate( Generation_Request $request );
}
