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
 * site's limits and gets an entry in the request log, whoever asked for it.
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
	 * @param Request_Log           $log         Request log.
	 */
	public function __construct(
		private Settings $settings,
		private Attachment_Repository $attachments,
		private Image_Preparer $images,
		private Prompt_Builder $prompts,
		private AI_Gateway $gateway,
		private Rate_Limiter $limiter,
		private Request_Log $log
	) {}

	/**
	 * Generates a checked suggestion for one attachment. Callers check user capabilities.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $source        What started it, for the log.
	 * @return Suggestion|\WP_Error
	 */
	public function suggest( int $attachment_id, string $source = 'manual' ) {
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
		$entry  = $this->log->start( $attachment_id, $source, $request->provider_id, $request->model_id );
		$start  = microtime( true );
		$result = $this->gateway->generate( $request );
		$time   = (int) round( 1000 * ( microtime( true ) - $start ) );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( $data['attempted'] ) {
				$this->note( $entry, $time, $settings, $result, $data['usage'] ?? array( null, null ) );
			} else {
				$this->limiter->release();
				$this->log->discard( $entry );
			}
			return $result;
		}

		$suggestion = Output_Policy::from_settings( $settings )->evaluate( $result, $image->fingerprint );
		$this->note( $entry, $time, $settings, $suggestion, array( $result->input_tokens, $result->output_tokens ), $result->model_id );

		return $suggestion;
	}

	/**
	 * Completes the entry in the request log.
	 *
	 * @param int                  $entry    Entry.
	 * @param int                  $time     Milliseconds until the answer.
	 * @param array<string, mixed> $settings Settings.
	 * @param Suggestion|\WP_Error $outcome  What came out of the request.
	 * @param array                $usage    Input and output tokens.
	 * @param string               $model_id Model that answered, if known.
	 * @return void
	 */
	private function note( int $entry, int $time, array $settings, $outcome, array $usage, string $model_id = '' ): void {
		$failed = is_wp_error( $outcome );
		$data   = array(
			'status'        => $failed ? Request_Log::FAILED : Request_Log::ANSWERED,
			'reason'        => $failed ? substr( (string) $outcome->get_error_code(), strlen( 'brain_alt_text_' ) ) : null,
			'input_tokens'  => $usage[0],
			'output_tokens' => $usage[1],
			'cost'          => Request_Log::cost( $settings, $usage[0], $usage[1] ),
			'duration'      => $time,
		);
		$this->log->finish( $entry, '' === $model_id ? $data : $data + array( 'model_id' => $model_id ) );
	}
}
