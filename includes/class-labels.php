<?php
/**
 * Text for status and reason codes.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Translates stored codes for people.
 *
 * @since 1.0.0
 */
class Labels {

	/**
	 * Name of a job status.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status( string $status ): string {
		$labels = array(
			Job_Repository::QUEUED     => __( 'Waiting', 'brain-alt-text' ),
			Job_Repository::RETRY_WAIT => __( 'Waiting to try again', 'brain-alt-text' ),
			Job_Repository::RUNNING    => __( 'In progress', 'brain-alt-text' ),
			Job_Repository::REVIEW     => __( 'Needs review', 'brain-alt-text' ),
			Job_Repository::SUCCEEDED  => __( 'Saved', 'brain-alt-text' ),
			Job_Repository::SKIPPED    => __( 'Skipped', 'brain-alt-text' ),
			Job_Repository::FAILED     => __( 'Failed', 'brain-alt-text' ),
			Job_Repository::CANCELED   => __( 'Canceled', 'brain-alt-text' ),
		);

		return $labels[ $status ] ?? $status;
	}

	/**
	 * Result of a request in the log.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function request( string $status ): string {
		return self::requests()[ $status ] ?? $status;
	}

	/**
	 * Results of requests.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public static function requests(): array {
		return array(
			Request_Log::ANSWERED => __( 'Successful', 'brain-alt-text' ),
			Request_Log::FAILED   => __( 'Failed', 'brain-alt-text' ),
			Request_Log::SENT     => __( 'No answer', 'brain-alt-text' ),
		);
	}

	/**
	 * What can start a request.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public static function sources(): array {
		return array(
			'manual' => __( 'Generate button', 'brain-alt-text' ),
			'upload' => __( 'New upload', 'brain-alt-text' ),
			'bulk'   => __( 'Bulk run', 'brain-alt-text' ),
		);
	}

	/**
	 * Explanation of a reason code.
	 *
	 * @since 1.0.0
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function reason( string $reason ): string {
		$labels = array(
			// Why a person should look at a suggestion.
			'requested'                 => __( 'You asked for this suggestion.', 'brain-alt-text' ),
			'review_all'                => __( 'This site reviews every suggestion.', 'brain-alt-text' ),
			'model_requested_review'    => __( 'The AI model was not sure about this image.', 'brain-alt-text' ),
			'possible_decorative'       => __( 'The image may be decorative.', 'brain-alt-text' ),
			'settings_changed'          => __( 'The settings changed while the text was generated.', 'brain-alt-text' ),
			'policy_changed'            => __( 'The text does not follow the current rules.', 'brain-alt-text' ),
			'alt_text_changed'          => __( 'The alt text changed while the text was generated.', 'brain-alt-text' ),
			'image_changed'             => __( 'The image changed while the text was generated.', 'brain-alt-text' ),
			// Problems with a text.
			'empty'                     => __( 'The text is empty.', 'brain-alt-text' ),
			'invalid_encoding'          => __( 'The text contains invalid characters.', 'brain-alt-text' ),
			'control_characters'        => __( 'The text contains control characters.', 'brain-alt-text' ),
			'markup'                    => __( 'The text contains HTML.', 'brain-alt-text' ),
			'too_long'                  => __( 'The text is longer than the allowed maximum.', 'brain-alt-text' ),
			'boilerplate'               => __( 'The text starts with a phrase such as "image of" or is a file name.', 'brain-alt-text' ),
			'prohibited_term'           => __( 'The text contains a prohibited term.', 'brain-alt-text' ),
			'vocabulary_not_verifiable' => __( 'This server could not check the text for prohibited terms.', 'brain-alt-text' ),
			// Why nothing was generated or saved.
			'has_alt_text'              => __( 'The image already has alt text.', 'brain-alt-text' ),
			'manually_edited'           => __( 'Someone wrote the alt text by hand.', 'brain-alt-text' ),
			'manually_cleared'          => __( 'Someone removed the alt text on purpose.', 'brain-alt-text' ),
			'dismissed'                 => __( 'The suggestion was dismissed.', 'brain-alt-text' ),
			'canceled'                  => __( 'Canceled by an administrator.', 'brain-alt-text' ),
			'decorative'                => __( 'The image is marked as decorative.', 'brain-alt-text' ),
			'excluded'                  => __( 'The image is excluded.', 'brain-alt-text' ),
			'not_attachment'            => __( 'The image is no longer in the Media Library.', 'brain-alt-text' ),
			'unsupported_type'          => __( 'Only JPEG, PNG and WebP images are supported.', 'brain-alt-text' ),
			'file_outside_uploads'      => __( 'The image file is outside the uploads folder.', 'brain-alt-text' ),
			'unreadable_image'          => __( 'The image file could not be read.', 'brain-alt-text' ),
			'image_too_large'           => __( 'The image is too large.', 'brain-alt-text' ),
			'animated_image'            => __( 'Animated images are not supported.', 'brain-alt-text' ),
			'file_missing'              => __( 'The image file is not on this server.', 'brain-alt-text' ),
			'worker_interrupted'        => __( 'The request was interrupted.', 'brain-alt-text' ),
			// Problems with the provider.
			'no_consent'                => __( 'AI processing is not approved for this site.', 'brain-alt-text' ),
			'limit_reached'             => __( 'The request limit of this site is reached.', 'brain-alt-text' ),
			'ai_blocked'                => __( 'AI requests are blocked on this site.', 'brain-alt-text' ),
			'provider_unavailable'      => __( 'The approved AI provider is not installed.', 'brain-alt-text' ),
			'provider_not_configured'   => __( 'The approved AI provider is not connected.', 'brain-alt-text' ),
			'provider_mismatch'         => __( 'The request could not be limited to the approved AI provider.', 'brain-alt-text' ),
			'model_unavailable'         => __( 'The approved AI provider has no matching model that can read images.', 'brain-alt-text' ),
			'authentication_failed'     => __( 'The AI provider rejected the credentials.', 'brain-alt-text' ),
			'rate_limited'              => __( 'The AI provider is limiting requests.', 'brain-alt-text' ),
			'refused'                   => __( 'The AI provider declined to describe this image.', 'brain-alt-text' ),
			'incomplete_response'       => __( 'The AI provider returned an incomplete response.', 'brain-alt-text' ),
			'invalid_response'          => __( 'The AI model answered in an unexpected format.', 'brain-alt-text' ),
			'provider_error'            => __( 'The AI provider could not complete the request.', 'brain-alt-text' ),
		);

		return $labels[ $reason ] ?? __( 'The image could not be processed.', 'brain-alt-text' );
	}
}
