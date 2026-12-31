<?php
declare(strict_types=1);

namespace WSAISA\Providers;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Settings;
use WSAISA\Core\WpConnectors;

/**
 * Builds a configured provider from saved settings: it resolves the site
 * owner's own API key and the provider endpoint.
 *
 * Supports two key management modes:
 * - "keyvault" (default): AI Site Assistant's own encrypted storage (XSalsa20/AES-256-GCM),
 *   or the WSAISA_API_KEY constant or environment variable while the vault is empty
 * - "wp_connectors": WordPress 7.0+ native Connectors API (Settings → Connectors)
 */
final class ProviderManager {

	public function is_configured(): bool {
		return '' === $this->missing();
	}

	/**
	 * What is still missing before anything may be sent to an AI provider: `provider`, `connector_key`,
	 * `stored_key`, `server_key`, `key`, `details` or `wp_ai`; empty when AI requests can be made.
	 *
	 * The provider comes first. Until the site owner chose one, a key found in Settings → Connectors,
	 * a constant or the environment is not used, because nobody said which company it belongs to.
	 */
	public function missing(): string {
		if ( '' === Settings::saved_provider() ) {
			return 'provider';
		}
		if ( Settings::uses_wp_ai_client() ) {
			return WordPressAiClientProvider::is_available() ? '' : 'wp_ai';
		}
		if ( '' === $this->resolve_api_key() ) {
			if ( WpConnectors::has_server_key() ) {
				return 'server_key';
			}
			if ( ! WpConnectors::is_connector_mode() ) {
				return 'key';
			}
			return '' === WpConnectors::get_stored_key() ? 'connector_key' : 'stored_key';
		}

		return '' === (string) Settings::get( 'base_url' ) || '' === (string) Settings::get( 'model' ) ? 'details' : '';
	}

	/** Whether a connection that worked stopped because the key outside this plugin was replaced or removed, not because the owner removed it here. */
	public function has_lost_key(): bool {
		$missing = $this->missing();

		return in_array( $missing, array( 'server_key', 'stored_key' ), true )
			|| ( in_array( $missing, array( 'key', 'connector_key' ), true ) && Settings::get( 'external_key_server', false ) && ! Settings::get( 'external_key_stopped', false ) );
	}

	/** Tells the site owner what missing() found and where to fix it. */
	public function missing_message(): string {
		$missing = $this->missing();
		if ( in_array( $missing, array( 'server_key', 'stored_key' ), true )
			&& '' === WpConnectors::saved_key_for( Settings::saved_provider(), (string) Settings::get( 'base_url', '' ), WpConnectors::is_connector_mode() ? 'wp_connectors' : 'keyvault' ) ) {
			return __( 'The API key on your server or in Settings → Connectors was confirmed for another AI service, so it is not sent to this one. Enter a key of this service, or choose the other service again, in AI Site Assistant → Setup & Connection.', 'whitestudio-ai-site-assistant' );
		}

		return match ( $missing ) {
			''              => '',
			'provider'      => __( 'No AI provider is chosen yet. Choose one in AI Site Assistant → Setup & Connection.', 'whitestudio-ai-site-assistant' ),
			'connector_key' => __( 'The AI provider key is missing in Settings → Connectors. Add it there, or choose where the key is kept again in AI Site Assistant → Setup & Connection.', 'whitestudio-ai-site-assistant' ),
			'stored_key'    => __( 'The WSAISA_API_KEY that your AI service used is no longer on your server. The key saved in Settings → Connectors is not confirmed for that service, so nothing is sent. To use it, check the connection and save in AI Site Assistant → Setup & Connection.', 'whitestudio-ai-site-assistant' ),
			'server_key'    => __( 'A WSAISA_API_KEY is set on your server, but it is not confirmed for your AI service, so nothing is sent. To use it, check the connection and save in AI Site Assistant → Setup & Connection.', 'whitestudio-ai-site-assistant' ),
			'key'           => __( 'The API key of your AI provider is missing. Add it in AI Site Assistant → Setup & Connection.', 'whitestudio-ai-site-assistant' ),
			'wp_ai'         => __( 'No AI provider that can generate text is connected in Settings → Connectors, or AI has been turned off on this site.', 'whitestudio-ai-site-assistant' ),
			default         => __( 'The base URL or the model of your AI provider is missing. Add it in AI Site Assistant → Setup & Connection.', 'whitestudio-ai-site-assistant' ),
		};
	}

	/**
	 * @throws ProviderException While no provider was chosen, for a caller that did not ask is_configured().
	 */
	public function make(): ProviderInterface {
		if ( '' === Settings::saved_provider() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never echoed: it reaches only Logger and JSON bodies.
			throw new ProviderException( 'provider_not_configured', $this->missing_message() );
		}
		if ( Settings::uses_wp_ai_client() ) {
			return new UsageCappedProvider(
				new WordPressAiClientProvider(
					(string) Settings::get( 'model', WordPressAiClientProvider::SITE_DEFAULT_MODEL ),
					(float) Settings::get( 'temperature', 0.2 ),
					$this->separate_embedding_provider()
				)
			);
		}

		return new UsageCappedProvider(
			self::build(
				array(
					'provider'           => (string) Settings::get( 'provider', '' ),
					'base_url'           => (string) Settings::get( 'base_url' ),
					'model'              => (string) Settings::get( 'model' ),
					'api_key'            => $this->resolve_api_key(),
					'temperature'        => (float) Settings::get( 'temperature', 0.2 ),
					'embedding_base_url' => (string) Settings::get( 'embedding_base_url', '' ),
					'embedding_model'    => (string) Settings::get( 'embedding_model', '' ),
					// Empty when no separate key is saved: the provider then reuses the chat key, but only at its own host.
					'embedding_api_key'  => Settings::get_embedding_key(),
				)
			)
		);
	}

	/**
	 * Build a provider from an explicit configuration.
	 *
	 * The preset decides the wire format: Anthropic speaks its own Messages API,
	 * everyone else speaks OpenAI Chat Completions. Callers that let an
	 * administrator try an unsaved endpoint (the Settings test button) go through
	 * here too, so a test always exercises the same code path as real traffic.
	 *
	 * @param array<string, mixed> $config
	 */
	public static function build( array $config ): ProviderInterface {
		$preset = Settings::preset( (string) ( $config['provider'] ?? '' ) );

		$base_url    = (string) ( $config['base_url'] ?? '' );
		$model       = (string) ( $config['model'] ?? '' );
		$api_key     = (string) ( $config['api_key'] ?? '' );
		$temperature = (float) ( $config['temperature'] ?? 0.2 );
		$timeout     = (int) ( $config['timeout'] ?? 45 );
		$embed_url   = (string) ( $config['embedding_base_url'] ?? '' );
		$embed_model = (string) ( $config['embedding_model'] ?? '' );
		$embed_key   = (string) ( $config['embedding_api_key'] ?? '' );

		if ( WordPressAiClientProvider::API === $preset['api'] ) {
			return new WordPressAiClientProvider( '' !== $model ? $model : WordPressAiClientProvider::SITE_DEFAULT_MODEL, $temperature );
		}

		if ( 'anthropic' === $preset['api'] ) {
			return new AnthropicProvider( $base_url, $model, $api_key, $temperature, $timeout, $embed_url, $embed_model, $embed_key );
		}

		return new OpenAiCompatibleProvider(
			$base_url,
			$model,
			$api_key,
			$temperature,
			$timeout,
			$embed_url,
			$embed_model,
			$embed_key,
			(string) $preset['auth']
		);
	}

	/**
	 * Whether semantic (embeddings) retrieval is turned on and can work.
	 */
	public function embeddings_enabled(): bool {
		return (bool) Settings::get( 'embeddings_enabled', false )
			&& $this->is_configured()
			&& '' === Settings::semantic_search_gap( Settings::all(), Settings::has_embedding_key() );
	}

	/**
	 * Tells the site owner why semantic search cannot be turned on.
	 *
	 * @param string $gap What Settings::semantic_search_gap() found.
	 */
	public static function semantic_search_message( string $gap ): string {
		return match ( $gap ) {
			''         => '',
			'provider' => __( 'Semantic search needs an AI provider. Choose one in AI Site Assistant → Setup & Connection first.', 'whitestudio-ai-site-assistant' ),
			'model'    => __( 'Semantic search needs an embedding model. Enter one in Advanced settings first.', 'whitestudio-ai-site-assistant' ),
			'key'      => __( 'Semantic search needs a key for the separate embedding endpoint. Enter it in Advanced settings first.', 'whitestudio-ai-site-assistant' ),
			'address'  => __( 'Semantic search cannot use this embedding endpoint. It must start with https://, contain no user name or password, and be a public address on port 443 or 8080.', 'whitestudio-ai-site-assistant' ),
			/* translators: %s: AI service name, such as DeepSeek. */
			default    => sprintf( __( 'Semantic search needs an embeddings endpoint and %s has none. Add a separate endpoint and key in Advanced settings first.', 'whitestudio-ai-site-assistant' ), (string) Settings::preset( Settings::saved_provider() )['label'] ),
		};
	}

	/**
	 * The embedding model that will be used (for staleness checks).
	 */
	public function embedding_model(): string {
		$model = (string) Settings::get( 'embedding_model', '' );
		return '' !== $model ? $model : 'text-embedding-3-small';
	}

	/**
	 * The embedding endpoint an administrator set up separately in Advanced
	 * settings, used for semantic search when the chat model comes from the
	 * WordPress AI Client (which has no embeddings). Null when none is set.
	 */
	private function separate_embedding_provider(): ?ProviderInterface {
		$base  = (string) Settings::get( 'embedding_base_url', '' );
		$model = (string) Settings::get( 'embedding_model', '' );
		if ( '' === $base || '' === $model || ! Settings::has_embedding_key() ) {
			return null;
		}

		return new OpenAiCompatibleProvider( $base, $model, Settings::get_embedding_key(), 0.0, 45, $base, $model, Settings::get_embedding_key() );
	}

	/**
	 * Resolve the API key from the active key management system.
	 */
	private function resolve_api_key(): string {
		return WpConnectors::get_effective_api_key();
	}

	/**
	 * Get a human-readable label for the active key source.
	 */
	public function get_key_source_label(): string {
		return WpConnectors::get_key_source_label();
	}
}
