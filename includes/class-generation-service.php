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
 * The service never saves anything. Every request it sends counts toward the
 * site's limits, whoever asked for it.
 *
 * @since 1.0.0
 */
class Generation_Service {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings              $settings    Settings.
	 * @param Attachment_Repository $attachments Attachments.
	 * @param Image_Preparer        $images      Image preparer.
	 * @param Prompt_Builder        $prompts     Prompt builder.
	 * @param AI_Gateway            $gateway     AI gateway.
	 * @param Rate_Limiter          $limiter     Request limits.
	 */
	public function __construct(
		private Settings $settings,
		private Attachment_Repository $attachments,
		private Image_Preparer $images,
		private Prompt_Builder $prompts,
		private AI_Gateway $gateway,
		private Rate_Limiter $limiter
	) {}

	/**
	 * Generates a checked suggestion for one attachment. Callers check user capabilities.
	 *
	 * @since 1.0.0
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

		$vocabulary = Vocabulary_Policy::from_settings( $settings );
		$title      = $settings['include_title_context'] ? get_post( $attachment_id )->post_title : '';
		$request    = new Generation_Request(
			$settings['provider_id'],
			$settings['model_id'],
			$this->prompts->system_instruction( $settings ),
			$this->prompts->request_text( $settings, $vocabulary, $title ),
			$image
		);

		// Count the request before it is sent. It is given back only when the gateway is sure that nothing was sent.
		if ( ! $this->limiter->reserve() ) {
			return new \WP_Error(
				'brain_alt_text_limit_reached',
				__( 'The request limit of this site is reached. Try again later.', 'brain-alt-text' ),
				array(
					'retryable' => true,
					'attempted' => false,
				)
			);
		}
		$result = $this->gateway->generate( $request );
		if ( is_wp_error( $result ) && ! $result->get_error_data()['attempted'] ) {
			$this->limiter->release();
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return Output_Policy::from_settings( $settings )->evaluate( $result, $image->fingerprint );
	}
}
