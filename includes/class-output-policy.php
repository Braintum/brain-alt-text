<?php
/**
 * Server-side checks on model output.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Parses the model response and validates candidate text.
 *
 * Text is never truncated or repaired: a candidate that breaks a rule goes to
 * review. check() must run again right before saving, because the settings may
 * have changed since the text was generated.
 *
 * @since 0.1.0
 */
class Output_Policy {

	const MAX_RESPONSE_BYTES = 16384;

	/**
	 * Vocabulary rules.
	 *
	 * @var Vocabulary_Policy
	 */
	private Vocabulary_Policy $vocabulary;

	/**
	 * Longest accepted alt text in characters.
	 *
	 * @var int
	 */
	private int $max_length;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 *
	 * @param Vocabulary_Policy $vocabulary Vocabulary rules.
	 * @param int               $max_length Longest accepted alt text in characters.
	 */
	public function __construct( Vocabulary_Policy $vocabulary, int $max_length ) {
		$this->vocabulary = $vocabulary;
		$this->max_length = $max_length;
	}

	/**
	 * Creates the policy for the current settings.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return self
	 */
	public static function from_settings( array $settings ): self {
		return new self( Vocabulary_Policy::from_settings( $settings ), $settings['max_length'] );
	}

	/**
	 * Turns a raw model response into a checked suggestion.
	 *
	 * @since 0.1.0
	 *
	 * @param Generation_Result $result      Model response.
	 * @param string            $fingerprint Hash of the source image.
	 * @return Suggestion|\WP_Error Error when the response is not the agreed JSON object.
	 */
	public function evaluate( Generation_Result $result, string $fingerprint = '' ) {
		$data = $this->decode( $result->text );
		if ( null === $data ) {
			return new \WP_Error(
				'brain_alt_text_invalid_response',
				__( 'The AI model returned a response in an unexpected format.', 'brain-alt-text' ),
				array(
					'retryable' => false,
					'attempted' => true,
				)
			);
		}

		$status  = $data['status'];
		$alt     = trim( $data['alt_text'] );
		$reasons = array();

		// An empty text is fine when the model itself asks for a review.
		if ( Suggestion::STATUS_OK === $status || '' !== $alt ) {
			$reasons = $this->check( $alt );
		}
		if ( Suggestion::STATUS_OK === $status && array() !== $reasons ) {
			$status = Suggestion::STATUS_REVIEW;
		} elseif ( Suggestion::STATUS_REVIEW === $status ) {
			$reasons[] = 'model_requested_review';
		}

		// Markup and control characters have no use for a reviewer either.
		if ( array_intersect( array( 'invalid_encoding', 'control_characters', 'markup' ), $reasons ) ) {
			$alt = '';
		}

		return new Suggestion( $status, $alt, $reasons, $result->provider_id, $result->model_id, $fingerprint );
	}

	/**
	 * Checks candidate alt text.
	 *
	 * @since 0.1.0
	 *
	 * @param string $alt Candidate.
	 * @return string[] Problem codes; empty when the text may be saved automatically.
	 */
	public function check( string $alt ): array {
		if ( ! preg_match( '//u', $alt ) ) {
			return array( 'invalid_encoding' );
		}
		if ( ! preg_match( '/[\p{L}\p{N}]/u', $alt ) ) {
			return array( 'empty' );
		}

		$problems = array();
		$decoded  = html_entity_decode( $alt, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		if ( preg_match( '/[\p{Cc}\x{2028}\x{2029}]/u', $decoded ) ) {
			$problems[] = 'control_characters';
		}
		if ( $decoded !== $alt || preg_match( '~<[a-z/!?]~i', $decoded ) ) {
			$problems[] = 'markup';
		}
		if ( mb_strlen( $alt ) > $this->max_length ) {
			$problems[] = 'too_long';
		}
		if (
			preg_match( '/^(an?\s+|the\s+)?(image|picture|photo|photograph|graphic|icon)(\s+of\b|[.!]?$)/iu', $alt )
			|| preg_match( '/^\S+\.(jpe?g|png|webp|gif)$/i', $alt )
		) {
			$problems[] = 'boilerplate';
		}
		if ( array() !== $this->vocabulary->find_prohibited( $decoded ) ) {
			$problems[] = 'prohibited_term';
		} elseif ( ! $this->vocabulary->can_verify( $decoded ) ) {
			$problems[] = 'vocabulary_not_verifiable';
		}

		return $problems;
	}

	/**
	 * Decodes the agreed response object.
	 *
	 * @param string $text Raw response.
	 * @return array{status: string, alt_text: string}|null
	 */
	private function decode( string $text ): ?array {
		if ( strlen( $text ) > self::MAX_RESPONSE_BYTES ) {
			return null;
		}

		$text = trim( $text );
		// Many models wrap JSON in one Markdown code fence. Nothing else around the object is accepted.
		if ( preg_match( '/^```(?:json)?\s*(\{.*\})\s*```$/is', $text, $match ) ) {
			$text = $match[1];
		}
		if ( ! str_starts_with( $text, '{' ) ) {
			return null;
		}

		$data = json_decode( $text, true, 4 );
		if ( ! is_array( $data ) || ! is_string( $data['status'] ?? null ) || ! is_string( $data['alt_text'] ?? '' ) ) {
			return null;
		}
		if ( ! in_array( $data['status'], array( Suggestion::STATUS_OK, Suggestion::STATUS_REVIEW, Suggestion::STATUS_DECORATIVE ), true ) ) {
			return null;
		}

		return array(
			'status'   => $data['status'],
			'alt_text' => $data['alt_text'] ?? '',
		);
	}
}
