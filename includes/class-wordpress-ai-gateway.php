<?php
/**
 * Gateway to the WordPress AI Client.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\UserMessage;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\ModelRequirements;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;

defined( 'ABSPATH' ) || exit;

/**
 * Binds each prompt to one model of the approved provider.
 *
 * The model is looked up in the approved provider and set with using_model()
 * before any support check. This order matters: without a bound model,
 * is_supported_for_text_generation() ignores using_provider() and asks every
 * configured provider for its models, and using_model_preference() falls back to
 * other models. See docs/ai-client-notes.md.
 *
 * @since 1.0.0
 */
class WordPress_AI_Gateway implements AI_Gateway {

	const TIMEOUT = 60.0;

	/**
	 * Limit for one answer. Models that think first count this toward the limit, and a cut off answer is still billed.
	 */
	const MAX_TOKENS = 4096;

	/**
	 * Response shape for models that support structured output.
	 */
	const RESPONSE_SCHEMA = array(
		'type'                 => 'object',
		'properties'           => array(
			'status'   => array(
				'type' => 'string',
				'enum' => array( Suggestion::STATUS_OK, Suggestion::STATUS_REVIEW, Suggestion::STATUS_DECORATIVE ),
			),
			'alt_text' => array( 'type' => 'string' ),
		),
		'required'             => array( 'status', 'alt_text' ),
		'additionalProperties' => false,
	);

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.0.0
	 *
	 * @param Generation_Request $request Request.
	 * @return Generation_Result|\WP_Error
	 */
	public function generate( Generation_Request $request ) {
		if ( ! wp_supports_ai() ) {
			return $this->error( 'ai_blocked' );
		}

		try {
			$registry = AiClient::defaultRegistry();
			if ( ! in_array( $request->provider_id, $registry->getRegisteredProviderIds(), true ) ) {
				return $this->error( 'provider_unavailable' );
			}
			if ( ! $registry->isProviderConfigured( $request->provider_id ) ) {
				return $this->error( 'provider_not_configured' );
			}

			$message  = new UserMessage(
				array(
					new MessagePart( $request->text ),
					new MessagePart( new File( $request->image->data_uri(), $request->image->mime_type ) ),
				)
			);
			$required = new ModelConfig();
			$required->setSystemInstruction( $request->system_instruction );

			$metadata = $this->find_model( $request, $message, $required );
			if ( is_wp_error( $metadata ) ) {
				return $metadata;
			}

			$model = $registry->getProviderModel( $request->provider_id, $metadata->getId() );
			if ( $model->providerMetadata()->getId() !== $request->provider_id ) {
				return $this->error( 'provider_mismatch' );
			}

			$options = new RequestOptions();
			$options->setTimeout( self::TIMEOUT );

			$builder = wp_ai_client_prompt( array( $message ) )
				->using_model( $model )
				->using_system_instruction( $request->system_instruction )
				->using_request_options( $options );

			// Optional settings are added only when the model declares support for them.
			if ( $this->supports( $metadata, $message, $required, static fn( ModelConfig $config ) => $config->setMaxTokens( self::MAX_TOKENS ) ) ) {
				$builder->using_max_tokens( self::MAX_TOKENS );
			}
			$json = static function ( ModelConfig $config ): void {
				$config->setOutputMimeType( 'application/json' );
				$config->setOutputSchema( self::RESPONSE_SCHEMA );
			};
			if ( $this->supports( $metadata, $message, $required, $json ) ) {
				$builder->as_json_response( self::RESPONSE_SCHEMA );
			}

			// False here can also mean that another plugin prevents this prompt.
			if ( true !== $builder->is_supported_for_text_generation() ) {
				return $this->error( 'ai_blocked' );
			}
		} catch ( \Throwable $e ) {
			// Listing models can fail when the provider is unreachable. No image has been sent.
			return $this->error( 'provider_error', true );
		}//end try

		try {
			$result = $builder->generate_text_result();
			if ( is_wp_error( $result ) ) {
				return $this->translate_error( $result );
			}

			return $this->read_result( $result, $request );
		} catch ( \Throwable $e ) {
			return $this->error( 'provider_error', false, true );
		}
	}

	/**
	 * Finds the requested model, or the first suitable one, in the approved provider only.
	 *
	 * @param Generation_Request $request Request.
	 * @param UserMessage        $message Prompt message with the image.
	 * @param ModelConfig        $config  Required configuration.
	 * @return ModelMetadata|\WP_Error
	 */
	private function find_model( Generation_Request $request, UserMessage $message, ModelConfig $config ) {
		$models = AiClient::defaultRegistry()->findProviderModelsMetadataForSupport(
			$request->provider_id,
			ModelRequirements::fromPromptData( CapabilityEnum::textGeneration(), array( $message ), $config )
		);

		foreach ( $models as $model ) {
			if ( '' === $request->model_id || $model->getId() === $request->model_id ) {
				return $model;
			}
		}

		return $this->error( 'model_unavailable' );
	}

	/**
	 * Whether a model supports the prompt with extra configuration.
	 *
	 * @param ModelMetadata $metadata  Model.
	 * @param UserMessage   $message   Prompt message.
	 * @param ModelConfig   $required  Required configuration.
	 * @param callable      $configure Receives a copy of the configuration and changes it.
	 * @return bool
	 */
	private function supports( ModelMetadata $metadata, UserMessage $message, ModelConfig $required, callable $configure ): bool {
		$config = ModelConfig::fromArray( $required->toArray() );
		$configure( $config );

		return ModelRequirements::fromPromptData( CapabilityEnum::textGeneration(), array( $message ), $config )->areMetBy( $metadata );
	}

	/**
	 * Reads the response text and checks who answered.
	 *
	 * @param GenerativeAiResult $result  SDK result.
	 * @param Generation_Request $request Request.
	 * @return Generation_Result|\WP_Error
	 */
	private function read_result( GenerativeAiResult $result, Generation_Request $request ) {
		$provider_id = $result->getProviderMetadata()->getId();
		if ( $provider_id !== $request->provider_id ) {
			return $this->error( 'provider_mismatch', false, true );
		}

		$usage         = $this->usage( $result );
		$finish_reason = $result->getCandidates()[0]->getFinishReason();
		if ( $finish_reason->isContentFilter() ) {
			return $this->error( 'refused', false, true, $usage );
		}
		if ( $finish_reason->isLength() ) {
			return $this->error( 'incomplete_response', false, true, $usage );
		}

		return new Generation_Result( $result->toText(), $provider_id, $result->getModelMetadata()->getId(), ...$usage );
	}

	/**
	 * Reads the used tokens.
	 *
	 * Some providers count thinking as part of the answer and some only in the total. The total without the request
	 * covers both.
	 *
	 * @param GenerativeAiResult $result SDK result.
	 * @return array{int|null, int|null} Input and output tokens, or null when the provider did not report them.
	 */
	private function usage( GenerativeAiResult $result ): array {
		$usage = $result->getTokenUsage();
		$input = $usage->getPromptTokens();
		if ( $input <= 0 ) {
			return array( null, null );
		}

		return array( $input, max( 0, $usage->getCompletionTokens(), $usage->getTotalTokens() - $input ) );
	}

	/**
	 * Maps a core error to a safe error. Provider messages can contain URLs or account details and are dropped.
	 *
	 * @param \WP_Error $error Error from the core prompt builder.
	 * @return \WP_Error
	 */
	private function translate_error( \WP_Error $error ): \WP_Error {
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;

		switch ( $error->get_error_code() ) {
			case 'prompt_prevented':
				return $this->error( 'ai_blocked' );
			case 'prompt_network_error':
			case 'prompt_upstream_server_error':
				return $this->error( 'provider_error', true, true );
			case 'prompt_client_error':
				if ( 429 === $status ) {
					return $this->error( 'rate_limited', true, true );
				}
				if ( 401 === $status || 403 === $status ) {
					return $this->error( 'authentication_failed', false, true );
				}
				if ( 408 === $status ) {
					return $this->error( 'provider_error', true, true );
				}
		}

		return $this->error( 'provider_error', false, true );
	}

	/**
	 * Creates an error.
	 *
	 * @param string $reason    Reason code.
	 * @param bool   $retryable Whether a later attempt may work.
	 * @param bool   $attempted Whether a generation request was sent and may be billed.
	 * @param array  $usage     Input and output tokens of an answer that cannot be used.
	 * @return \WP_Error
	 */
	private function error( string $reason, bool $retryable = false, bool $attempted = false, array $usage = array() ): \WP_Error {
		$messages = array(
			'ai_blocked'              => __( 'AI requests are blocked on this site.', 'brain-alt-text' ),
			'provider_unavailable'    => __( 'The approved AI provider is not available. Check Settings > Connectors.', 'brain-alt-text' ),
			'provider_not_configured' => __( 'The approved AI provider is not connected. Check Settings > Connectors.', 'brain-alt-text' ),
			'provider_mismatch'       => __( 'The request could not be limited to the approved AI provider.', 'brain-alt-text' ),
			'model_unavailable'       => __( 'The approved AI provider has no matching model that can read images.', 'brain-alt-text' ),
			'authentication_failed'   => __( 'The AI provider rejected the credentials. Check Settings > Connectors.', 'brain-alt-text' ),
			'rate_limited'            => __( 'The AI provider is limiting requests. Try again later.', 'brain-alt-text' ),
			'refused'                 => __( 'The AI provider declined to describe this image.', 'brain-alt-text' ),
			'incomplete_response'     => __( 'The AI provider returned an incomplete response.', 'brain-alt-text' ),
			'provider_error'          => __( 'The AI provider could not complete the request.', 'brain-alt-text' ),
		);

		return new \WP_Error(
			'brain_alt_text_' . $reason,
			$messages[ $reason ],
			array(
				'retryable' => $retryable,
				'attempted' => $attempted,
			) + ( array() === $usage ? array() : array( 'usage' => $usage ) )
		);
	}
}
