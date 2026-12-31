<?php
declare(strict_types=1);

namespace WSAISA\Providers;

defined( 'ABSPATH' ) || exit;

use WSAISA\Security\Redactor;
use WSAISA\Usage\UsageTracker;

/**
 * Provider backed by the AI Client that ships in WordPress 7.0+.
 *
 * The site owner picks an AI provider once, in Settings → Connectors, and this
 * plugin uses it through wp_ai_client_prompt(). No API key is stored or sent
 * by this plugin in this mode: WordPress and the provider plugin the owner
 * installed handle credentials and the request.
 *
 * The AI Client covers text and structured (JSON) generation. It has no
 * embeddings endpoint, so semantic search keeps using the separate embedding
 * provider an administrator can configure in Advanced settings; without one,
 * the knowledge base falls back to keyword matching.
 */
final class WordPressAiClientProvider implements ProviderInterface {

	/** Preset key and wire-format identifier used in Settings. */
	public const PRESET = 'wordpress_ai';
	public const API    = 'wp_ai_client';

	/** Model value meaning "let WordPress choose". */
	public const SITE_DEFAULT_MODEL = 'site-default';

	private string $model;
	private float $temperature;
	private ?ProviderInterface $embedding_provider;

	public function __construct( string $model = self::SITE_DEFAULT_MODEL, float $temperature = 0.2, ?ProviderInterface $embedding_provider = null ) {
		$this->model              = trim( $model );
		$this->temperature        = $temperature;
		$this->embedding_provider = $embedding_provider;
	}

	/**
	 * Whether this WordPress ships the AI Client (WordPress 7.0+).
	 */
	public static function is_available(): bool {
		return function_exists( 'wp_ai_client_prompt' );
	}

	/**
	 * Whether a connected provider can generate text right now. Feature
	 * detection only: it makes no API call and costs nothing.
	 */
	public static function is_ready(): bool {
		if ( ! self::is_available() ) {
			return false;
		}

		try {
			return (bool) wp_ai_client_prompt( 'ping' )->is_supported_for_text_generation();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	public function generate_structured_output( string $system_prompt, string $user_prompt ): array {
		$system = $system_prompt . "\n\nReply with a single JSON object and nothing else.";
		$result = $this->generate( $system, $user_prompt, true, 'structured_output' );

		return OpenAiCompatibleProvider::extract_json( $result['content'] );
	}

	public function generate_text( string $system_prompt, string $user_prompt ): array {
		return $this->generate( $system_prompt, $user_prompt, false, 'text_generation' );
	}

	public function generate_embedding( string $text ): array {
		if ( null !== $this->embedding_provider ) {
			return $this->embedding_provider->generate_embedding( $text );
		}

		throw new ProviderException(
			'embeddings_unsupported',
			esc_html__( 'The WordPress AI Client does not provide embeddings. Add a separate embedding provider in Advanced settings, or leave semantic search off and keyword matching is used.', 'whitestudio-ai-site-assistant' )
		);
	}

	public function health_check(): array {
		if ( ! self::is_available() ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_ai_unavailable',
				'message' => __( 'The WordPress AI Client needs WordPress 7.0 or newer.', 'whitestudio-ai-site-assistant' ),
			);
		}
		if ( ! self::is_ready() ) {
			return array(
				'ok'      => false,
				'code'    => 'wp_ai_not_configured',
				'message' => __( 'No AI provider that can generate text is connected in Settings → Connectors, or AI has been turned off on this site.', 'whitestudio-ai-site-assistant' ),
			);
		}

		try {
			$this->generate( '', 'ping', false, 'health_check', self::HEALTH_CHECK_TOKENS );

			return array(
				'ok'      => true,
				'code'    => 'connected',
				'message' => __( 'Connection successful. Requests go through the AI provider connected in Settings → Connectors.', 'whitestudio-ai-site-assistant' ),
			);
		} catch ( ProviderException $e ) {
			return array(
				'ok'      => false,
				'code'    => $e->error_code(),
				'message' => $e->getMessage(),
			);
		}
	}

	/**
	 * Run one prompt through the AI Client.
	 *
	 * Reasoning models refuse `temperature`, and which model WordPress picks is
	 * not known beforehand, so a request refused because of it is sent once more
	 * without it.
	 *
	 * @return array{content:string, usage:array{prompt_tokens:int, completion_tokens:int, total_tokens:int}}
	 * @throws ProviderException
	 */
	private function generate( string $system_prompt, string $user_prompt, bool $json, string $context, int $max_tokens = 0 ): array {
		if ( ! self::is_available() ) {
			throw new ProviderException( 'wp_ai_unavailable', esc_html__( 'The WordPress AI Client needs WordPress 7.0 or newer.', 'whitestudio-ai-site-assistant' ) );
		}

		try {
			$result = $this->run( $system_prompt, $user_prompt, $json, $max_tokens, true );
			if ( null === $result || ( is_wp_error( $result ) && OpenAiCompatibleProvider::rejects_parameter( 'temperature', $result->get_error_message() ) ) ) {
				$result = $this->run( $system_prompt, $user_prompt, $json, $max_tokens, false );
			}
		} catch ( \Throwable $e ) {
			throw new ProviderException( 'provider_error', esc_html( Redactor::text( sanitize_text_field( $e->getMessage() ) ) ) );
		}

		if ( null === $result ) {
			throw new ProviderException( 'wp_ai_not_configured', esc_html__( 'No AI provider that can generate text is connected in Settings → Connectors.', 'whitestudio-ai-site-assistant' ) );
		}
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
			throw new ProviderException( 'provider_error', esc_html( Redactor::text( sanitize_text_field( $result->get_error_message() ) ) ), (int) $status );
		}

		// Counted first: a reply without text was billed as well.
		$usage = self::result_usage( $result );
		$this->track_usage( $usage, $context );

		return array(
			'content' => self::result_text( $result ),
			'usage'   => $usage,
		);
	}

	/**
	 * One AI Client call.
	 *
	 * @return mixed The client's result, a WP_Error, or null when no connected model supports the request.
	 */
	private function run( string $system_prompt, string $user_prompt, bool $json, int $max_tokens, bool $with_temperature ) {
		$builder = wp_ai_client_prompt( $user_prompt );
		if ( '' !== trim( $system_prompt ) ) {
			$builder = $builder->using_system_instruction( $system_prompt );
		}
		if ( $with_temperature ) {
			$builder = $builder->using_temperature( $this->temperature );
		}
		if ( $max_tokens > 0 ) {
			$builder = $builder->using_max_tokens( $max_tokens );
		}
		if ( '' !== $this->model && self::SITE_DEFAULT_MODEL !== $this->model ) {
			// A preference, not a requirement: WordPress falls back to any
			// suitable model the connected provider offers.
			$builder = $builder->using_model_preference( $this->model );
		}
		if ( $json ) {
			$builder = $builder->as_json_response();
		}

		return $builder->is_supported_for_text_generation() ? $builder->generate_text_result() : null;
	}

	/**
	 * Text of a GenerativeAiResult.
	 *
	 * @param mixed $result
	 */
	private static function result_text( $result ): string {
		if ( is_string( $result ) ) {
			return $result;
		}
		if ( is_object( $result ) && is_callable( array( $result, 'toText' ) ) ) {
			try {
				return (string) $result->toText();
			} catch ( \Throwable $e ) {
				// The client throws when the reply holds no text part.
				unset( $e );
			}
		}

		throw new ProviderException( 'provider_bad_response', esc_html__( 'The WordPress AI Client returned an empty response.', 'whitestudio-ai-site-assistant' ) );
	}

	/**
	 * Token usage of a GenerativeAiResult, or zeros when the provider reports none.
	 *
	 * @param mixed $result
	 * @return array{prompt_tokens:int, completion_tokens:int, total_tokens:int}
	 */
	private static function result_usage( $result ): array {
		$usage = array(
			'prompt_tokens'     => 0,
			'completion_tokens' => 0,
			'total_tokens'      => 0,
		);
		if ( ! is_object( $result ) || ! is_callable( array( $result, 'getTokenUsage' ) ) ) {
			return $usage;
		}

		$tokens = $result->getTokenUsage();
		if ( ! is_object( $tokens ) ) {
			return $usage;
		}
		foreach ( array(
			'prompt_tokens'     => 'getPromptTokens',
			'completion_tokens' => 'getCompletionTokens',
			'total_tokens'      => 'getTotalTokens',
		) as $key => $method ) {
			if ( is_callable( array( $tokens, $method ) ) ) {
				$usage[ $key ] = (int) $tokens->$method();
			}
		}
		if ( 0 === $usage['total_tokens'] ) {
			$usage['total_tokens'] = $usage['prompt_tokens'] + $usage['completion_tokens'];
		}

		return $usage;
	}

	/**
	 * @param array{prompt_tokens:int, completion_tokens:int, total_tokens:int} $usage
	 */
	private function track_usage( array $usage, string $context ): void {
		if ( 'health_check' === $context ) {
			return;
		}
		try {
			( new UsageTracker() )->record( 'wordpress-ai:' . $this->model, $usage['prompt_tokens'], $usage['completion_tokens'], $context );
		} catch ( \Throwable $e ) {
			// Usage tracking must never break the main flow.
			unset( $e );
		}
	}
}
