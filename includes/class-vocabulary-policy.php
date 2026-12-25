<?php
/**
 * Prohibited and preferred vocabulary.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Lexical deny-list matching on a normalized comparison copy of the text.
 *
 * Matching ignores case, spacing and punctuation: "Rival Brew" also matches
 * "RIVAL-BREW" and "RivalBrew". Whole-term mode never matches inside a longer
 * word, so "tea" does not match "teapot". Punctuation is dropped from terms, so
 * "C++" is treated as "C"; that can only over-match, which leads to review.
 * Synonyms are not detected.
 *
 * @since 0.1.0
 */
class Vocabulary_Policy {

	const MODE_WORDS     = 'words';
	const MODE_SUBSTRING = 'substring';

	/**
	 * Scripts written without spaces between words, where whole-word matching cannot work.
	 */
	const UNSPACED_SCRIPTS = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u';

	/**
	 * Prohibited terms.
	 *
	 * @var string[]
	 */
	private array $prohibited;

	/**
	 * Preferred terms.
	 *
	 * @var string[]
	 */
	private array $preferred;

	/**
	 * Matching mode.
	 *
	 * @var string
	 */
	private string $mode;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $prohibited Prohibited terms.
	 * @param string[] $preferred  Preferred terms.
	 * @param string   $mode       One of the MODE_* constants.
	 */
	public function __construct( array $prohibited, array $preferred = array(), string $mode = self::MODE_WORDS ) {
		$this->prohibited = $prohibited;
		$this->preferred  = $preferred;
		$this->mode       = $mode;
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
		return new self( $settings['prohibited_terms'], $settings['preferred_terms'], $settings['matching_mode'] );
	}

	/**
	 * Prohibited terms found in a text.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text Text to check.
	 * @return string[]
	 */
	public function find_prohibited( string $text ): array {
		$tokens  = self::tokens( $text );
		$compact = implode( '', $tokens );

		return array_values(
			array_filter(
				$this->prohibited,
				fn( string $term ): bool => $this->matches( $term, $tokens, $compact, $text )
			)
		);
	}

	/**
	 * Whether the deny list can be checked reliably for this text on this server.
	 *
	 * Non-ASCII text needs the intl extension: without it, the same visible word can be encoded in ways that do not match.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text Text to check.
	 * @return bool
	 */
	public function can_verify( string $text ): bool {
		return array() === $this->prohibited
			|| function_exists( 'normalizer_normalize' )
			|| ! preg_match( '/[^\x00-\x7F]/', $text . implode( '', $this->prohibited ) );
	}

	/**
	 * Prohibited terms, for the prompt.
	 *
	 * @since 0.1.0
	 *
	 * @return string[]
	 */
	public function prohibited(): array {
		return $this->prohibited;
	}

	/**
	 * Preferred terms that do not contain a prohibited term. The deny list wins.
	 *
	 * @since 0.1.0
	 *
	 * @return string[]
	 */
	public function preferred(): array {
		return array_values( array_filter( $this->preferred, fn( string $term ): bool => array() === $this->find_prohibited( $term ) ) );
	}

	/**
	 * Key under which two spellings of a term count as the same.
	 *
	 * @since 0.1.0
	 *
	 * @param string $term Term.
	 * @return string
	 */
	public static function comparison_key( string $term ): string {
		$key = implode( ' ', self::tokens( $term ) );

		return '' === $key ? $term : $key;
	}

	/**
	 * Whether one term occurs in the prepared text.
	 *
	 * @param string   $term    Term.
	 * @param string[] $tokens  Text tokens.
	 * @param string   $compact Text tokens joined without spaces.
	 * @param string   $text    Original text.
	 * @return bool
	 */
	private function matches( string $term, array $tokens, string $compact, string $text ): bool {
		$needle = implode( '', self::tokens( $term ) );

		if ( '' === $needle ) {
			// The term is only symbols, such as a trademark sign.
			return '' !== $term && str_contains( $text, $term );
		}

		if ( self::MODE_SUBSTRING === $this->mode || preg_match( self::UNSPACED_SCRIPTS, $needle ) ) {
			return str_contains( $compact, $needle );
		}

		// Look for a run of whole tokens that spells the term.
		$count = count( $tokens );
		for ( $start = 0; $start < $count; $start++ ) {
			$run = '';
			for ( $end = $start; $end < $count; $end++ ) {
				$run .= $tokens[ $end ];
				if ( $run === $needle ) {
					return true;
				}
				if ( ! str_starts_with( $needle, $run ) ) {
					break;
				}
			}
		}

		return false;
	}

	/**
	 * Splits text into normalized runs of letters, marks and digits.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function tokens( string $text ): array {
		$tokens = preg_split( '/[^\p{L}\p{M}\p{N}]+/u', self::fold( $text ), -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $tokens ) ? $tokens : array();
	}

	/**
	 * Case-folds text, unifies compatible characters and drops invisible ones.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function fold( string $text ): string {
		$text = wp_check_invalid_utf8( $text );
		// Zero-width characters and soft hyphens could otherwise hide a term.
		$text = (string) preg_replace( '/\p{Cf}+/u', '', $text );

		// Normalization would turn these marks into letters and glue them to the word: "Brand™" would become "brandtm".
		$text = str_replace( array( "\u{2122}", "\u{2120}" ), ' ', $text );

		if ( function_exists( 'normalizer_normalize' ) ) {
			$text = (string) normalizer_normalize( $text, \Normalizer::FORM_KC );
		}
		$text = function_exists( 'mb_convert_case' ) ? mb_convert_case( $text, MB_CASE_FOLD, 'UTF-8' ) : strtolower( $text );

		// Folding can produce decomposed characters again.
		if ( function_exists( 'normalizer_normalize' ) ) {
			$text = (string) normalizer_normalize( $text, \Normalizer::FORM_KC );
		}

		return trim( $text );
	}
}
