<?php
/**
 * Generation pipeline.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Consent, eligibility, image, prompt, provider and output checks in one place.
 *
 * The service never saves anything. It does not count requests yet, so nothing
 * user-facing may call it before the rate limiter exists.
 *
 * @since 0.1.0
 */
class Generation_Service {

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 *
	 * @param Settings              $settings    Settings.
	 * @param Attachment_Repository $attachments Attachments.
	 * @param Image_Preparer        $images      Image preparer.
	 * @param Prompt_Builder        $prompts     Prompt builder.
	 * @param AI_Gateway            $gateway     AI gateway.
	 */
	public function __construct(
		private Settings $settings,
		private Attachment_Repository $attachments,
		private Image_Preparer $images,
		private Prompt_Builder $prompts,
		private AI_Gateway $gateway
	) {}

	/**
	 * Generates a checked suggestion for one attachment. Callers check user capabilities.
	 *
	 * @since 0.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return Suggestion|\WP_Error
	 */
	public function suggest( int $attachment_id ) {
		if ( ! $this->settings->can_process() ) {
			return new \WP_Error(
				'brain_alt_text_no_consent',
				__( 'AI processing has not been approved for this site.', 'brain-alt-text' ),
				array(
					'retryable' => false,
					'attempted' => false,
				)
			);
		}

		$eligible = $this->attachments->check_eligible( $attachment_id );
		if ( is_wp_error( $eligible ) ) {
			return $eligible;
		}

		$settings = $this->settings->all();
		$image    = $this->images->prepare( $attachment_id, $settings['max_input_bytes'] );
		if ( is_wp_error( $image ) ) {
			return $image;
		}

		$vocabulary = new Vocabulary_Policy( $settings['prohibited_terms'], $settings['preferred_terms'], $settings['matching_mode'] );
		$title      = $settings['include_title_context'] ? get_post( $attachment_id )->post_title : '';
		$result     = $this->gateway->generate(
			new Generation_Request(
				$settings['provider_id'],
				$settings['model_id'],
				$this->prompts->system_instruction( $settings ),
				$this->prompts->request_text( $settings, $vocabulary, $title ),
				$image
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return ( new Output_Policy( $vocabulary, $settings['max_length'] ) )->evaluate( $result, $image->fingerprint );
	}
}
