<?php
/**
 * Site settings and AI processing consent.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * Typed, bounded access to the per-site settings option.
 *
 * Consent is never accepted from submitted settings: only grant_consent()
 * records it, and changing the provider or widening the data sent revokes it.
 *
 * @since 1.0.0
 */
class Settings {

	const OPTION = 'brain_alt_text_settings';

	/**
	 * Holds the ID of the consent that was withdrawn last.
	 *
	 * It is a separate option, so saving the settings at the same moment cannot bring withdrawn consent back.
	 */
	const REVOKED_OPTION = 'brain_alt_text_revoked';

	/**
	 * Settings schema version.
	 */
	const SCHEMA_VERSION = 1;

	/**
	 * Version of the disclosure text. Raise it when the data sent changes, so every site must consent again.
	 */
	const DISCLOSURE_VERSION = 1;

	const MAX_TERMS       = 200;
	const MAX_TERM_LENGTH = 100;

	/**
	 * Integer settings: default, minimum, maximum.
	 */
	const INTEGERS = array(
		'target_length'       => array( 125, 40, 500 ),
		'max_length'          => array( 300, 60, 1000 ),
		'max_requests_day'    => array( 200, 1, 10000 ),
		'max_requests_minute' => array( 5, 1, 60 ),
		'max_images_run'      => array( 1000, 1, 100000 ),
		'max_attempts'        => array( 3, 1, 5 ),
		'max_input_bytes'     => array( 2 * MB_IN_BYTES, 100 * KB_IN_BYTES, 5 * MB_IN_BYTES ),
		'log_days'            => array( 90, 0, 3650 ),
	);

	/**
	 * Default values.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array_merge(
			array(
				'schema_version'             => self::SCHEMA_VERSION,
				'enabled'                    => false,
				'consent_id'                 => '',
				'consent_version'            => 0,
				'consent_at'                 => 0,
				'consented_provider'         => '',
				'auto_uploads'               => false,
				'apply_mode'                 => 'auto_missing',
				'provider_id'                => '',
				'model_id'                   => '',
				'output_language'            => '',
				'custom_instruction'         => '',
				'brand_context'              => '',
				'preferred_terms'            => array(),
				'prohibited_terms'           => array(),
				'matching_mode'              => Vocabulary_Policy::MODE_WORDS,
				'include_title_context'      => false,
				'editors_can_generate'       => false,
				'price_input'                => '',
				'price_output'               => '',
				'preserve_data_on_uninstall' => true,
			),
			array_map( static fn( array $limits ): int => $limits[0], self::INTEGERS )
		);
	}

	/**
	 * Current settings with defaults filled in.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array_merge( self::defaults(), array_intersect_key( $stored, self::defaults() ) );
	}

	/**
	 * Sanitizes and saves changed settings. Keys that are not given keep their value.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Unslashed settings.
	 * @return array<string, mixed> The saved settings.
	 */
	public function update( array $input ): array {
		$settings = $this->sanitize( $input, $this->all() );
		update_option( self::OPTION, $settings, false );

		return $settings;
	}

	/**
	 * Records that an administrator approved sending images to a provider. Callers check the capability.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider_id Provider named in the disclosure the administrator accepted.
	 * @return bool False when that is not the provider currently selected.
	 */
	public function grant_consent( string $provider_id ): bool {
		$settings = $this->all();
		if ( '' === $provider_id || $provider_id !== $settings['provider_id'] ) {
			return false;
		}

		$settings['consent_id']         = wp_generate_uuid4();
		$settings['consent_version']    = self::DISCLOSURE_VERSION;
		$settings['consent_at']         = time();
		$settings['consented_provider'] = $provider_id;
		update_option( self::OPTION, $settings, false );

		return true;
	}

	/**
	 * Withdraws consent and stops all processing.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function revoke_consent(): void {
		$settings = $this->all();
		if ( '' !== $settings['consent_id'] ) {
			update_option( self::REVOKED_OPTION, $settings['consent_id'], false );
		}
		update_option( self::OPTION, self::without_consent( $settings ), false );
	}

	/**
	 * Whether the selected provider has valid consent for the current disclosure.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function has_consent(): bool {
		return self::is_consented( $this->all() );
	}

	/**
	 * Whether external AI processing is allowed right now.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function can_process(): bool {
		return true === $this->all()['enabled'] && $this->has_consent();
	}

	/**
	 * Drops the cached settings, so a running worker sees changes made by other requests.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function refresh(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( self::REVOKED_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Hash of everything that influences a suggestion or its approval.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function fingerprint(): string {
		$keys = array(
			'provider_id',
			'model_id',
			'consent_id',
			'output_language',
			'custom_instruction',
			'brand_context',
			'preferred_terms',
			'prohibited_terms',
			'matching_mode',
			'target_length',
			'max_length',
			'include_title_context',
		);

		return hash( 'sha256', (string) wp_json_encode( array_intersect_key( $this->all(), array_flip( $keys ) ) ) );
	}

	/**
	 * Merges submitted values into the current settings.
	 *
	 * @param array<string, mixed> $input   Unslashed input.
	 * @param array<string, mixed> $current Current settings.
	 * @return array<string, mixed>
	 */
	private function sanitize( array $input, array $current ): array {
		$settings                   = $current;
		$settings['schema_version'] = self::SCHEMA_VERSION;

		foreach ( array( 'enabled', 'auto_uploads', 'include_title_context', 'editors_can_generate', 'preserve_data_on_uninstall' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$settings[ $key ] = is_scalar( $input[ $key ] ) && rest_sanitize_boolean( $input[ $key ] );
			}
		}

		foreach ( self::INTEGERS as $key => list( $default_value, $min, $max ) ) {
			if ( array_key_exists( $key, $input ) ) {
				$settings[ $key ] = is_numeric( $input[ $key ] )
					? min( $max, max( $min, (int) $input[ $key ] ) )
					: $default_value;
			}
		}
		$settings['target_length'] = min( $settings['target_length'], $settings['max_length'] );

		$enums = array(
			'apply_mode'    => array( 'auto_missing', 'review_all' ),
			'matching_mode' => array( Vocabulary_Policy::MODE_WORDS, Vocabulary_Policy::MODE_SUBSTRING ),
		);
		foreach ( $enums as $key => $allowed ) {
			if ( isset( $input[ $key ] ) && in_array( $input[ $key ], $allowed, true ) ) {
				$settings[ $key ] = $input[ $key ];
			}
		}

		// Identifiers are matched exactly against the provider registry later. Anything malformed becomes "not set".
		$patterns = array(
			'provider_id'     => '/^[a-z0-9][a-z0-9_-]{0,99}$/iD',
			'model_id'        => '~^[a-z0-9][a-z0-9_.:/@-]{0,199}$~iD',
			'output_language' => '/^[a-z]{2,3}(_[a-z0-9]{1,20}){0,3}$/iD',
		);
		foreach ( $patterns as $key => $pattern ) {
			if ( array_key_exists( $key, $input ) ) {
				$value            = is_string( $input[ $key ] ) ? trim( $input[ $key ] ) : '';
				$settings[ $key ] = preg_match( $pattern, $value ) ? $value : '';
			}
		}

		foreach ( array( 'custom_instruction', 'brand_context' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$value            = is_string( $input[ $key ] ) ? sanitize_textarea_field( $input[ $key ] ) : '';
				$settings[ $key ] = mb_substr( $value, 0, 4000 );
			}
		}

		foreach ( array( 'preferred_terms', 'prohibited_terms' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$settings[ $key ] = $this->sanitize_terms( $input[ $key ] );
			}
		}

		// Prices per million tokens, only used to estimate the cost in the log. An empty string means unknown.
		foreach ( array( 'price_input', 'price_output' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$value            = is_scalar( $input[ $key ] ) ? str_replace( ',', '.', trim( (string) $input[ $key ] ) ) : '';
				$settings[ $key ] = is_numeric( $value ) && $value >= 0 && $value <= 10000 ? (string) round( (float) $value, 4 ) : '';
			}
		}
		// A price belongs to a model, so the old one must not be used for another model.
		$prices = static fn( array $of ): array => array( $of['price_input'], $of['price_output'] );
		if ( array( $settings['provider_id'], $settings['model_id'] ) !== array( $current['provider_id'], $current['model_id'] ) && $prices( $settings ) === $prices( $current ) ) {
			$settings['price_input']  = '';
			$settings['price_output'] = '';
		}

		$scope_widened = $settings['include_title_context'] && ! $current['include_title_context'];
		if ( $scope_widened || $settings['provider_id'] !== $current['provider_id'] ) {
			$settings = self::without_consent( $settings );
		}
		if ( ! self::is_consented( $settings ) ) {
			$settings['enabled'] = false;
		}

		return $settings;
	}

	/**
	 * Normalizes a term list given as an array or one term per line.
	 *
	 * @param mixed $terms Submitted terms.
	 * @return string[]
	 */
	private function sanitize_terms( $terms ): array {
		if ( is_string( $terms ) ) {
			$terms = preg_split( '/\R/u', $terms );
		}
		if ( ! is_array( $terms ) ) {
			return array();
		}

		$clean = array();
		foreach ( $terms as $term ) {
			$term = is_string( $term ) ? mb_substr( sanitize_text_field( $term ), 0, self::MAX_TERM_LENGTH ) : '';
			$key  = Vocabulary_Policy::comparison_key( $term );
			if ( '' !== $term && ! isset( $clean[ $key ] ) ) {
				$clean[ $key ] = $term;
			}
			if ( count( $clean ) >= self::MAX_TERMS ) {
				break;
			}
		}

		return array_values( $clean );
	}

	/**
	 * Whether a settings array holds consent for its own provider.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return bool
	 */
	private static function is_consented( array $settings ): bool {
		return '' !== $settings['provider_id']
			&& $settings['provider_id'] === $settings['consented_provider']
			&& self::DISCLOSURE_VERSION === $settings['consent_version']
			&& '' !== $settings['consent_id']
			&& get_option( self::REVOKED_OPTION ) !== $settings['consent_id'];
	}

	/**
	 * Returns settings with consent removed and processing off.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return array<string, mixed>
	 */
	private static function without_consent( array $settings ): array {
		$settings['enabled']            = false;
		$settings['consent_id']         = '';
		$settings['consent_version']    = 0;
		$settings['consent_at']         = 0;
		$settings['consented_provider'] = '';

		return $settings;
	}
}
