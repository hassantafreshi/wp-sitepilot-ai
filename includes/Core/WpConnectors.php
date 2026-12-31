<?php
declare(strict_types=1);

namespace WSAISA\Core;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress 7.0+ Connectors API integration.
 *
 * When WordPress 7's Connectors API is available, the user can choose to
 * manage their AI provider API key through the native Settings → Connectors
 * screen instead of (or alongside) AI Site Assistant's own encrypted KeyVault.
 *
 * The integration is fully backward-compatible: on WordPress < 7.0 the
 * Connectors API functions don't exist, so we fall back to KeyVault silently.
 *
 * @see https://make.wordpress.org/core/2026/03/18/introducing-the-connectors-api-in-wordpress-7-0/
 */
final class WpConnectors {

	/** The connector slug registered with WordPress. */
	public const CONNECTOR_ID = 'whitestudio-ai-site-assistant';

	/** The wp_options key where WP Connectors stores the API key. */
	public const WP_OPTION_KEY = 'wsaisa_wp_connector_key';

	/**
	 * Check whether the WordPress Connectors API is available (WP 7.0+).
	 */
	public static function is_available(): bool {
		// WordPress 7.0 shipped the registry class and the `wp_connectors_init`
		// action; the two function names are pre-release spellings kept for
		// sites that ran a beta.
		return class_exists( 'WP_Connector_Registry' )
			|| function_exists( 'wp_register_connector' )
			|| function_exists( 'wp_connectors_register' );
	}

	/**
	 * Register WhiteStudio AI Site Assistant as a connector in WordPress 7's Connectors API.
	 * Called while the plugin boots, before `init` — safe on WP < 7 (no-ops gracefully).
	 */
	public static function register(): void {
		if ( class_exists( 'WP_Connector_Registry' ) ) {
			add_action( 'wp_connectors_init', array( self::class, 'register_with_registry' ) );
			return;
		}

		if ( ! self::is_available() ) {
			return;
		}

		$args = array(
			'label'       => __( 'WhiteStudio AI Site Assistant', 'whitestudio-ai-site-assistant' ),
			'description' => __( 'AI assistant for WordPress — form creation, content intelligence, and site assistance.', 'whitestudio-ai-site-assistant' ),
			'icon'        => 'dashicons-superhero',
			'auth'        => array(
				'type'          => 'api_key',
				'setting_name'  => self::WP_OPTION_KEY,
				'env_var_name'  => 'WSAISA_API_KEY',
				'constant_name' => 'WSAISA_API_KEY',
				'label'         => __( 'API Key', 'whitestudio-ai-site-assistant' ),
				'description'   => __( 'Enter your AI provider API key (DeepSeek, OpenAI, Qwen, or any OpenAI-compatible provider).', 'whitestudio-ai-site-assistant' ),
				'key_url'       => 'https://platform.deepseek.com/api_keys',
			),
		);

		// WP 7.0 may use either function name depending on the final API.
		if ( function_exists( 'wp_register_connector' ) ) {
			wp_register_connector( self::CONNECTOR_ID, $args );
		} elseif ( function_exists( 'wp_connectors_register' ) ) {
			wp_connectors_register( self::CONNECTOR_ID, $args );
		}
	}

	/**
	 * Add the AI Site Assistant key slot to the WordPress 7 connector registry.
	 *
	 * The setting name is the option AI Site Assistant already reads, so a key saved
	 * in Settings → Connectors is the key get_api_key() returns. The type is
	 * not `ai_provider`: that type is reserved for WP AI Client providers and
	 * would report the slot as disconnected even when a key is stored.
	 *
	 * @param object $registry WP_Connector_Registry instance.
	 */
	public static function register_with_registry( $registry ): void {
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'register' ) ) {
			return;
		}
		if ( method_exists( $registry, 'is_registered' ) && $registry->is_registered( self::CONNECTOR_ID ) ) {
			return;
		}

		$registry->register(
			self::CONNECTOR_ID,
			array(
				'name'           => __( 'WhiteStudio AI Site Assistant', 'whitestudio-ai-site-assistant' ),
				'description'    => __( 'The AI provider key AI Site Assistant uses when Setup is set to WordPress Connector.', 'whitestudio-ai-site-assistant' ),
				'type'           => 'ai_assistant',
				'authentication' => array(
					'method'        => 'api_key',
					'setting_name'  => self::WP_OPTION_KEY,
					'constant_name' => 'WSAISA_API_KEY',
					'env_var_name'  => 'WSAISA_API_KEY',
				),
				'plugin'         => array(
					'file'      => plugin_basename( WSAISA_FILE ),
					'is_active' => '__return_true',
				),
			)
		);
	}

	/**
	 * Get the API key from the WordPress Connectors system.
	 *
	 * Resolution order (matches WP Connectors convention):
	 * 1. Environment variable (WSAISA_API_KEY)
	 * 2. PHP constant (WSAISA_API_KEY)
	 * 3. wp_options (set via Settings → Connectors UI)
	 *
	 * @return string The API key, or empty string if not set.
	 */
	public static function get_api_key(): string {
		// 1. Environment variable.
		$env = getenv( 'WSAISA_API_KEY' );
		if ( is_string( $env ) && '' !== trim( $env ) ) {
			return trim( $env );
		}

		// 2. PHP constant.
		if ( defined( 'WSAISA_API_KEY' ) && '' !== trim( (string) constant( 'WSAISA_API_KEY' ) ) ) {
			return trim( (string) constant( 'WSAISA_API_KEY' ) );
		}

		// 3. wp_options (set via WP Connectors UI or our fallback).
		$stored = get_option( self::WP_OPTION_KEY, '' );

		return is_string( $stored ) ? trim( $stored ) : '';
	}

	/**
	 * Return the actual source of the WordPress-Connectors-compatible key.
	 *
	 * This is intentionally separate from the active management mode: a key
	 * from an environment variable or PHP constant is not stored or encrypted
	 * by this plugin and Health must not describe it as though it were.
	 *
	 * @return string 'environment'|'constant'|'wordpress_connectors'|'none'
	 */
	public static function get_api_key_source(): string {
		$env = getenv( 'WSAISA_API_KEY' );
		if ( is_string( $env ) && '' !== trim( $env ) ) {
			return 'environment';
		}

		if ( defined( 'WSAISA_API_KEY' ) && '' !== trim( (string) constant( 'WSAISA_API_KEY' ) ) ) {
			return 'constant';
		}

		$stored = get_option( self::WP_OPTION_KEY, '' );
		if ( is_string( $stored ) && '' !== trim( $stored ) ) {
			return 'wordpress_connectors';
		}

		return 'none';
	}

	/**
	 * Return the source that actually supplied the effective provider key.
	 *
	 * A legacy or corrupt vault ciphertext can make get_effective_api_key()
	 * fall back to a WordPress-Connectors-compatible key. In that situation
	 * callers must describe the fallback source rather than falsely claiming
	 * that the active credential was read from the encrypted vault.
	 *
	 * @return string 'keyvault'|'environment'|'constant'|'wordpress_connectors'|'none'
	 */
	public static function get_effective_api_key_source(): string {
		if ( 'keyvault' === self::get_active_mode() && '' !== Settings::get_api_key() ) {
			return 'keyvault';
		}

		return self::get_api_key_source();
	}

	/**
	 * Check whether a key is available through the WP Connectors system.
	 */
	public static function has_api_key(): bool {
		return '' !== self::get_api_key();
	}

	/**
	 * Determine which key management mode is active.
	 *
	 * @return string 'wp_connectors' | 'keyvault' | 'none'
	 */
	public static function get_active_mode(): string {
		$preference = (string) Settings::get( 'key_management', 'keyvault' );

		if ( 'wp_connectors' === $preference && self::is_available() && self::has_api_key() ) {
			return 'wp_connectors';
		}

		if ( Settings::has_api_key() ) {
			return 'keyvault';
		}

		if ( self::has_api_key() ) {
			return 'wp_connectors';
		}

		return 'none';
	}

	/**
	 * Get the effective API key, respecting the user's key management preference.
	 *
	 * Priority:
	 * 1. If user chose "wp_connectors" and it's available → use WP Connectors key
	 * 2. Otherwise → use AI Site Assistant KeyVault (encrypted)
	 * 3. Fallback → check WP Connectors anyway (in case key was set there)
	 */
	public static function get_effective_api_key(): string {
		$mode = self::get_active_mode();

		if ( 'wp_connectors' === $mode ) {
			return self::get_api_key();
		}

		// Default: use KeyVault.
		$key = Settings::get_api_key();
		if ( '' !== $key ) {
			return $key;
		}

		// Fallback: check WP Connectors.
		return self::get_api_key();
	}

	/**
	 * The stored key that may be sent to an endpoint chosen in Setup, or an
	 * empty string.
	 *
	 * A key belongs to the provider it was issued by, so it is reused only for
	 * the saved provider and host. A key kept outside the vault (Settings →
	 * Connectors, constant, environment) can be replaced without this plugin
	 * noticing: it is refused for another provider only while it is still the
	 * key that was in use at the last save.
	 *
	 * @param string $key_mode Key storage chosen in the form; empty for the saved one.
	 */
	public static function saved_key_for( string $provider, string $base_url, string $key_mode = '' ): string {
		$key_mode  = '' !== $key_mode ? $key_mode : (string) Settings::get( 'key_management', 'keyvault' );
		$vault_key = 'wp_connectors' === $key_mode && self::is_available() ? '' : Settings::get_api_key();
		$key       = '' !== $vault_key ? $vault_key : self::get_api_key();
		if ( '' === $key || Settings::is_saved_endpoint( $provider, $base_url ) ) {
			return $key;
		}

		return '' === $vault_key && self::external_key_id() !== (string) Settings::get( 'external_key_id', '' ) ? $key : '';
	}

	/** Recognises the key kept outside the vault without storing it. */
	public static function external_key_id(): string {
		$key = self::get_api_key();

		return '' === $key ? '' : hash_hmac( 'sha256', $key, wp_salt( 'auth' ) );
	}

	/**
	 * Get a human-readable label for the active key source.
	 */
	public static function get_key_source_label(): string {
		$mode = self::get_active_mode();

		return match ( $mode ) {
			'wp_connectors' => __( 'WordPress Connectors (Settings → Connectors)', 'whitestudio-ai-site-assistant' ),
			'keyvault'      => __( 'AI Site Assistant Encrypted Vault', 'whitestudio-ai-site-assistant' ),
			default         => __( 'No API key configured', 'whitestudio-ai-site-assistant' ),
		};
	}
}
