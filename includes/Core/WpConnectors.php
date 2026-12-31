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
 * Connectors API functions don't exist, so Setup offers only the KeyVault.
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
		$server = self::get_server_key();
		if ( '' !== $server ) {
			return $server;
		}

		return self::get_stored_key();
	}

	/** The key saved in Settings → Connectors. */
	public static function get_stored_key(): string {
		$stored = get_option( self::WP_OPTION_KEY, '' );

		return is_string( $stored ) ? trim( $stored ) : '';
	}

	/**
	 * The key saved in Settings → Connectors, unless a key set on the server was in use at the last save in
	 * Setup. Once that one is replaced or removed, the saved key may belong to another company, so it waits
	 * until the owner checks it in Setup. So does a key that was confirmed for another service before.
	 */
	private static function get_usable_stored_key(): string {
		$stored = self::get_stored_key();
		$owner  = self::recorded_service( $stored );
		if ( '' !== $owner && substr( $owner, (int) strrpos( $owner, '|' ) ) !== self::service( '', (string) Settings::get( 'base_url', '' ) ) ) {
			return ''; // Confirmed for another address than the saved one.
		}

		return ! Settings::get( 'external_key_server', false ) || self::key_id( $stored ) === (string) Settings::get( 'external_key_id', '' ) ? $stored : '';
	}

	/** The key set outside WordPress: the WSAISA_API_KEY environment variable or PHP constant. */
	private static function get_server_key(): string {
		$env = getenv( 'WSAISA_API_KEY' );
		if ( is_string( $env ) && '' !== trim( $env ) ) {
			return trim( $env );
		}

		return defined( 'WSAISA_API_KEY' ) ? trim( (string) constant( 'WSAISA_API_KEY' ) ) : '';
	}

	public static function has_server_key(): bool {
		return '' !== self::get_server_key();
	}

	/** Whether a key is the one set on the server. */
	public static function is_server_key( string $key ): bool {
		return '' !== $key && self::get_server_key() === $key;
	}

	/**
	 * Whether the key set on the server is the one that was in use when Setup was last saved. Nobody
	 * said which company a new or changed one belongs to, so it waits until the owner checks it there.
	 */
	private static function is_server_key_confirmed(): bool {
		return self::has_server_key()
			&& ! Settings::get( 'external_key_stopped', false )
			&& self::key_id( self::get_server_key() ) === (string) Settings::get( 'external_key_id', '' );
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
		if ( '' !== self::get_server_key() ) {
			return 'constant';
		}

		return self::has_api_key() ? 'wordpress_connectors' : 'none';
	}

	/**
	 * Return the source that actually supplied the effective provider key.
	 *
	 * A corrupt vault ciphertext can make get_effective_api_key() fall back to
	 * a confirmed key set on the server. In that situation callers must describe that
	 * source rather than falsely claiming that the active credential was read
	 * from the encrypted vault.
	 *
	 * @return string 'keyvault'|'environment'|'constant'|'wordpress_connectors'|'none'
	 */
	public static function get_effective_api_key_source(): string {
		if ( ! self::is_connector_mode() && '' !== Settings::get_api_key() ) {
			return 'keyvault';
		}
		if ( self::is_server_key_confirmed() ) {
			return self::get_api_key_source();
		}

		return self::is_connector_mode() && '' !== self::get_usable_stored_key() ? 'wordpress_connectors' : 'none';
	}

	/**
	 * Check whether a key is available through the WP Connectors system.
	 */
	public static function has_api_key(): bool {
		return '' !== self::get_api_key();
	}

	/** Whether the site owner chose Settings → Connectors as the place of the key. */
	public static function is_connector_mode(): bool {
		return 'wp_connectors' === (string) Settings::get( 'key_management', 'keyvault' );
	}

	/**
	 * Determine which key management mode is active.
	 *
	 * @return string 'wp_connectors' | 'keyvault' | 'none'
	 */
	public static function get_active_mode(): string {
		if ( self::is_connector_mode() ) {
			return '' !== self::get_effective_api_key() ? 'wp_connectors' : 'none';
		}
		if ( Settings::has_api_key() ) {
			return 'keyvault';
		}

		return self::is_server_key_confirmed() ? 'wp_connectors' : 'none';
	}

	/**
	 * Get the effective API key from the place the site owner chose in Setup.
	 *
	 * - Connector: only the key of Settings → Connectors. Removing it there stops
	 *   all requests, even while an older key is still in the vault.
	 * - Vault: the encrypted key. Without one, the key set on the server, which
	 *   is the only way to use it before WordPress 7.0. A key in Settings →
	 *   Connectors is left alone, as that screen promises.
	 *
	 * In both cases the key set on the server counts only while it is the one saved in Setup, and
	 * nothing takes its place when it is replaced or removed.
	 */
	public static function get_effective_api_key(): string {
		$connector = self::is_connector_mode();
		$vault     = $connector ? '' : Settings::get_api_key();
		if ( '' !== $vault ) {
			return $vault;
		}
		if ( self::is_server_key_confirmed() ) {
			return self::get_server_key();
		}

		return $connector ? self::get_usable_stored_key() : '';
	}

	/**
	 * The stored key that may be sent to an endpoint chosen in Setup, or an
	 * empty string.
	 *
	 * A key belongs to the provider it was issued by, so it is reused only for
	 * the provider and host it was confirmed for, whatever was in use since then.
	 * A key kept outside the vault (Settings → Connectors, constant, environment)
	 * can be replaced without this plugin noticing: a new one may be tried with
	 * any service. Setup names the service that gets a key set on the server; see
	 * uses_server_key(). With the Connector storage that key comes first, also while
	 * the one saved there is in use: Settings → Connectors shows it as the key and
	 * lets nobody change it.
	 *
	 * @param string $key_mode Key storage chosen in Setup. Without it only the key in use is returned.
	 */
	public static function saved_key_for( string $provider, string $base_url, string $key_mode = '' ): string {
		$connector = 'wp_connectors' === $key_mode;
		$saved     = Settings::is_saved_endpoint( $provider, $base_url );
		$in_use    = self::get_effective_api_key();
		if ( '' === $key_mode ) {
			return $saved ? $in_use : '';
		}

		$vault = $connector ? '' : Settings::get_api_key();
		$key   = $connector ? self::get_api_key() : ( '' !== $vault ? $vault : self::get_server_key() );
		$owner = self::service_of( $key );
		if ( '' !== $owner ) {
			return self::service( $provider, $base_url ) === $owner ? $key : '';
		}
		if ( $saved && ( '' === $vault || $vault === $in_use ) ) { // A vault key that is not in use was left by some earlier service.
			return $key;
		}

		$known = '' !== $vault
			|| self::key_id( $key ) === (string) Settings::get( 'external_key_id', '' )
			|| ( ! self::is_connector_mode() && $key === $in_use );

		return $known ? '' : $key;
	}

	/** Whether saved_key_for() answers with the key set on the server, which Setup then tells the owner. */
	public static function uses_server_key( string $provider, string $base_url, string $key_mode ): bool {
		return self::has_server_key()
			&& ( 'wp_connectors' === $key_mode || '' === Settings::get_api_key() )
			&& self::saved_key_for( $provider, $base_url, $key_mode ) === self::get_server_key();
	}

	/**
	 * Recognises a key kept outside the vault without storing it. It does not depend on the salts of
	 * WordPress: replacing those would otherwise stop AI on a site that works with the server key.
	 */
	public static function key_id( string $key ): string {
		return '' === $key ? '' : hash_hmac( 'sha256', $key, 'wsaisa_external_key' );
	}

	/** A provider and its host, as setup-wizard.js writes them too. */
	public static function service( string $provider, string $base_url ): string {
		return $provider . '|' . strtolower( (string) wp_parse_url( $base_url, PHP_URL_HOST ) );
	}

	/** The service a key was confirmed for, or an empty string. Like Settings::saved_provider(), `custom` when its preset no longer exists. */
	public static function service_of( string $key ): string {
		$owner = self::recorded_service( $key );
		if ( '' === $owner ) {
			return '';
		}
		$provider = (string) strstr( $owner, '|', true );

		return ( isset( Settings::presets()[ $provider ] ) ? $provider : 'custom' ) . strstr( $owner, '|' );
	}

	private static function recorded_service( string $key ): string {
		$owners = (array) Settings::get( 'key_owners', array() );

		return '' === $key ? '' : (string) ( $owners[ self::key_id( $key ) ] ?? '' );
	}

	/** The same for the key set on the server. */
	public static function server_key_service(): string {
		return self::service_of( self::get_server_key() );
	}

	/** Notes the service a key was confirmed for, without storing the key. The newest twenty are kept. */
	public static function remember_service( string $key, string $provider, string $base_url ): void {
		if ( '' === $key || '' === $provider ) {
			return;
		}
		$id     = self::key_id( $key );
		$owners = array_diff_key( (array) Settings::get( 'key_owners', array() ), array( $id => 1 ) );

		$owners[ $id ] = self::service( $provider, $base_url );
		Settings::update( array( 'key_owners' => array_slice( $owners, -20, null, true ) ) );
	}

	/**
	 * Get a human-readable label for the active key source.
	 */
	public static function get_key_source_label(): string {
		if ( Settings::uses_wp_ai_client() ) {
			return __( 'Managed by WordPress in Settings → Connectors. This plugin needs no key of its own.', 'whitestudio-ai-site-assistant' );
		}

		return match ( self::get_effective_api_key_source() ) {
			'keyvault'             => __( 'AI Site Assistant Encrypted Vault', 'whitestudio-ai-site-assistant' ),
			'constant'             => __( 'The WSAISA_API_KEY constant', 'whitestudio-ai-site-assistant' ),
			'environment'          => __( 'The WSAISA_API_KEY environment variable', 'whitestudio-ai-site-assistant' ),
			'wordpress_connectors' => __( 'WordPress Connectors (Settings → Connectors)', 'whitestudio-ai-site-assistant' ),
			default                => self::is_connector_mode()
				? __( 'Settings → Connectors, but no key is saved there', 'whitestudio-ai-site-assistant' )
				: __( 'No API key configured', 'whitestudio-ai-site-assistant' ),
		};
	}
}
