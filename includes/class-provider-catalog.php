<?php
/**
 * Providers and models an administrator can choose.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Models\DTO\ModelRequirements;
use WordPress\AiClient\Providers\Models\DTO\RequiredOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the provider registry of the core AI Client.
 *
 * @since 0.1.0
 */
class Provider_Catalog {

	/**
	 * Names of the installed providers. Never contacts them, so it cannot say whether they are connected.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string> Name by provider ID.
	 */
	public function providers(): array {
		$providers = array();
		try {
			$registry = AiClient::defaultRegistry();
			foreach ( $registry->getRegisteredProviderIds() as $id ) {
				$class            = $registry->getProviderClassName( $id );
				$providers[ $id ] = $class::metadata()->getName();
			}
		} catch ( \Throwable $e ) {
			return $providers;
		}

		return $providers;
	}

	/**
	 * Name of a provider, or its ID when it is not installed.
	 *
	 * @since 0.1.0
	 *
	 * @param string $id Provider ID.
	 * @return string
	 */
	public function name( string $id ): string {
		return $this->providers()[ $id ] ?? $id;
	}

	/**
	 * Models of the approved provider that read images and write text. May contact that provider.
	 *
	 * @since 0.1.0
	 *
	 * @param Settings $settings Settings.
	 * @return array<string, string>|\WP_Error Name by model ID.
	 */
	public function models( Settings $settings ) {
		if ( ! $settings->can_process() ) {
			return new \WP_Error( 'brain_alt_text_no_consent', __( 'Approve the provider and switch processing on first.', 'brain-alt-text' ), array( 'status' => 403 ) );
		}

		$failed = new \WP_Error( 'brain_alt_text_models_unavailable', __( 'The models could not be loaded. Check the connection under Settings > Connectors.', 'brain-alt-text' ), array( 'status' => 502 ) );
		if ( ! wp_supports_ai() ) {
			return $failed;
		}
		try {
			$registry = AiClient::defaultRegistry();
			$provider = $settings->all()['provider_id'];
			if ( ! $registry->hasProvider( $provider ) || ! $registry->isProviderConfigured( $provider ) ) {
				return $failed;
			}

			$needs  = new ModelRequirements(
				array( CapabilityEnum::textGeneration() ),
				array(
					new RequiredOption( OptionEnum::inputModalities(), array( ModalityEnum::text(), ModalityEnum::image() ) ),
					new RequiredOption( OptionEnum::systemInstruction(), 'text' ),
				)
			);
			$models = array();
			foreach ( $registry->findProviderModelsMetadataForSupport( $provider, $needs ) as $model ) {
				$models[ $model->getId() ] = $model->getName();
			}
			return $models;
		} catch ( \Throwable $e ) {
			return $failed;
		}//end try
	}
}
