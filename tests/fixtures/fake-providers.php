<?php
/**
 * Fake providers for the real core AI registry. They count every call and never use the network.
 *
 * @package BrainAltText\Tests
 */

namespace BrainAltText\Tests;

use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\Contracts\ProviderInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

/**
 * Shared, resettable state of the fakes.
 */
final class Fake_State {

	/** @var string[] Calls such as "alpha:list", "alpha:configured" and "alpha:generate:alpha-vision". */
	public static array $calls = array();

	/** @var array<string, bool> */
	public static array $configured = array();

	/** @var string */
	public static string $response = '';

	/** @var string */
	public static string $finish = 'stop';

	/** @var \Throwable|null */
	public static ?\Throwable $exception = null;

	/** @var array|null Last prompt messages. */
	public static ?array $messages = null;

	/** @var ModelConfig|null */
	public static ?ModelConfig $config = null;

	/** @var callable|null Runs while a request is "on its way". */
	public static $during = null;

	public static function reset(): void {
		self::$during     = null;
		self::$calls      = array();
		self::$configured = array(
			'alpha' => true,
			'beta'  => true,
		);
		self::$response   = '{"status":"ok","alt_text":"Loose black tea leaves beside a cup of amber tea."}';
		self::$finish     = 'stop';
		self::$exception  = null;
		self::$messages   = null;
		self::$config     = null;
	}

	public static function calls_to( string $provider ): array {
		return array_values( array_filter( self::$calls, static fn( $call ) => str_starts_with( $call, $provider . ':' ) ) );
	}
}

final class Fake_Availability implements ProviderAvailabilityInterface {
	public function __construct( private string $provider ) {}

	public function isConfigured(): bool {
		Fake_State::$calls[] = $this->provider . ':configured';
		return Fake_State::$configured[ $this->provider ];
	}
}

final class Fake_Directory implements ModelMetadataDirectoryInterface {
	public function __construct( private string $provider ) {}

	public function listModelMetadata(): array {
		Fake_State::$calls[] = $this->provider . ':list';
		return self::models( $this->provider );
	}

	public function hasModelMetadata( string $id ): bool {
		return isset( self::models( $this->provider )[ $id ] );
	}

	public function getModelMetadata( string $id ): ModelMetadata {
		return array_column( array_map( static fn( $model ) => array( $model->getId(), $model ), self::models( $this->provider ) ), 1, 0 )[ $id ];
	}

	/** Text-only first, then a basic vision model, then one with optional features. */
	public static function models( string $provider ): array {
		$text   = array( ModalityEnum::text() );
		$vision = array( ModalityEnum::text(), ModalityEnum::image() );
		$base   = static fn( array $input ) => array(
			new SupportedOption( OptionEnum::inputModalities(), array( $input ) ),
			new SupportedOption( OptionEnum::systemInstruction() ),
		);
		$extra  = array(
			new SupportedOption( OptionEnum::maxTokens() ),
			new SupportedOption( OptionEnum::outputMimeType() ),
			new SupportedOption( OptionEnum::outputSchema() ),
		);
		$can    = array( CapabilityEnum::textGeneration() );

		return array(
			new ModelMetadata( $provider . '-text', 'Text', $can, $base( $text ) ),
			new ModelMetadata( $provider . '-vision', 'Vision', $can, $base( $vision ) ),
			new ModelMetadata( $provider . '-vision-pro', 'Vision Pro', $can, array_merge( $base( $vision ), $extra ) ),
		);
	}
}

final class Fake_Model implements ModelInterface, TextGenerationModelInterface {
	private ModelConfig $config;

	public function __construct( private ProviderMetadata $provider, private ModelMetadata $model, ?ModelConfig $config ) {
		$this->config = $config ?? new ModelConfig();
	}

	public function metadata(): ModelMetadata {
		return $this->model;
	}

	public function providerMetadata(): ProviderMetadata {
		return $this->provider;
	}

	public function setConfig( ModelConfig $config ): void {
		$this->config = $config;
	}

	public function getConfig(): ModelConfig {
		return $this->config;
	}

	public function generateTextResult( array $prompt ): GenerativeAiResult {
		Fake_State::$calls[]  = $this->provider->getId() . ':generate:' . $this->model->getId();
		Fake_State::$messages = $prompt;
		Fake_State::$config   = $this->config;
		if ( Fake_State::$during ) {
			( Fake_State::$during )();
		}
		if ( Fake_State::$exception ) {
			throw Fake_State::$exception;
		}

		return new GenerativeAiResult(
			'result-1',
			array( new Candidate( new ModelMessage( array( new MessagePart( Fake_State::$response ) ) ), FinishReasonEnum::from( Fake_State::$finish ) ) ),
			new TokenUsage( 10, 5, 15 ),
			$this->provider,
			$this->model
		);
	}
}

abstract class Fake_Provider implements ProviderInterface {
	const ID = '';

	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata( static::ID, ucfirst( static::ID ), ProviderTypeEnum::cloud() );
	}

	public static function model( string $id, ?ModelConfig $config = null ): ModelInterface {
		return new Fake_Model( self::metadata(), ( new Fake_Directory( static::ID ) )->getModelMetadata( $id ), $config );
	}

	public static function availability(): ProviderAvailabilityInterface {
		return new Fake_Availability( static::ID );
	}

	public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new Fake_Directory( static::ID );
	}
}

final class Fake_Alpha extends Fake_Provider {
	const ID = 'alpha';
}

final class Fake_Beta extends Fake_Provider {
	const ID = 'beta';
}
