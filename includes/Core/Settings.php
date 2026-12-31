<?php
declare(strict_types=1);
namespace WSAISA\Core;

defined( 'ABSPATH' ) || exit;
use WSAISA\Providers\OpenAiCompatibleProvider;
use WSAISA\Security\KeyVault;
use WSAISA\Support\HandoffEmail;

final class Settings {
	public const OPTION                = 'wsaisa_settings';
	public const KEY_OPTION            = 'wsaisa_provider_key';
	public const EMBED_KEY_OPTION      = 'wsaisa_embedding_key';
	public const HANDOFF_SECRET_OPTION = 'wsaisa_handoff_secrets';

	/** @var string[] */
	private const HANDOFF_SECRET_KEYS = array(
		'handoff_telegram_token',
		'handoff_twilio_sid',
		'handoff_twilio_token',
	);

	/**
	 * Every field a preset may carry, with the value assumed when it is omitted.
	 *
	 * `api` picks the wire format (`openai` = Chat Completions, `anthropic` =
	 * Messages), `auth` picks the header the key travels in, `models` is the
	 * starting dropdown, and `embeddings` lists the models the same endpoint can
	 * vectorise with — empty means the provider has no /embeddings route.
	 *
	 * @var array<string, mixed>
	 */
	private const PRESET_DEFAULTS = array(
		'label'      => '',
		'base_url'   => '',
		'model'      => '',
		'key_url'    => '',
		'api'        => 'openai',
		'auth'       => 'bearer',
		'group'      => 'direct',
		'models'     => array(),
		'embeddings' => array(),
		'note'       => '',
	);

	/**
	 * The provider catalogue.
	 *
	 * Model lists are a starting point, not a hard-coded truth: every provider
	 * here also answers `GET {base_url}/models`, and the Settings screen refreshes
	 * the dropdown from that live list on request. Anything not listed can still
	 * be typed in by hand.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function presets(): array {
		$presets = array(
			'openai'     => array(
				'label'      => 'OpenAI',
				'base_url'   => 'https://api.openai.com/v1',
				'model'      => 'gpt-5.6-luna',
				'key_url'    => 'https://platform.openai.com/api-keys',
				'models'     => array(
					'gpt-5.6-sol'   => 'GPT-5.6 Sol (flagship)',
					'gpt-5.6-terra' => 'GPT-5.6 Terra (balanced)',
					'gpt-5.6-luna'  => 'GPT-5.6 Luna (cost-optimised)',
					'gpt-5.5'       => 'GPT-5.5',
					'gpt-5.4'       => 'GPT-5.4',
					'gpt-5.4-mini'  => 'GPT-5.4 mini',
					'gpt-5.4-nano'  => 'GPT-5.4 nano',
					'gpt-5.2'       => 'GPT-5.2',
					'gpt-5.1'       => 'GPT-5.1',
				),
				'embeddings' => array(
					'text-embedding-3-small' => 'text-embedding-3-small',
					'text-embedding-3-large' => 'text-embedding-3-large',
				),
			),
			'anthropic'  => array(
				'label'    => 'Anthropic (Claude)',
				'base_url' => 'https://api.anthropic.com/v1',
				'model'    => 'claude-opus-5',
				'key_url'  => 'https://console.anthropic.com/settings/keys',
				'api'      => 'anthropic',
				'auth'     => 'x-api-key',
				'models'   => array(
					'claude-opus-5'     => 'Claude Opus 5',
					'claude-opus-4-8'   => 'Claude Opus 4.8',
					'claude-opus-4-7'   => 'Claude Opus 4.7',
					'claude-opus-4-6'   => 'Claude Opus 4.6',
					'claude-sonnet-5'   => 'Claude Sonnet 5',
					'claude-sonnet-4-6' => 'Claude Sonnet 4.6',
					'claude-haiku-4-5'  => 'Claude Haiku 4.5',
					'claude-fable-5'    => 'Claude Fable 5',
				),
				'note'     => __( 'Anthropic speaks its own Messages API, which AI Site Assistant handles natively. It has no embeddings endpoint, so semantic search needs a separate embedding provider below.', 'whitestudio-ai-site-assistant' ),
			),
			'gemini'     => array(
				'label'      => 'Google Gemini',
				'base_url'   => 'https://generativelanguage.googleapis.com/v1beta/openai',
				'model'      => 'gemini-3.6-flash',
				'key_url'    => 'https://aistudio.google.com/apikey',
				'models'     => array(
					'gemini-3.7-flash'       => 'Gemini 3.7 Flash',
					'gemini-3.6-flash'       => 'Gemini 3.6 Flash',
					'gemini-3.5-flash'       => 'Gemini 3.5 Flash',
					'gemini-3.5-flash-lite'  => 'Gemini 3.5 Flash-Lite',
					'gemini-3.1-flash-lite'  => 'Gemini 3.1 Flash-Lite',
					'gemini-3.1-pro-preview' => 'Gemini 3.1 Pro (preview)',
					'gemini-2.5-pro'         => 'Gemini 2.5 Pro',
					'gemini-2.5-flash'       => 'Gemini 2.5 Flash',
					'gemini-2.5-flash-lite'  => 'Gemini 2.5 Flash-Lite',
				),
				'embeddings' => array(
					'gemini-embedding-001' => 'gemini-embedding-001',
				),
				'note'       => __( 'Uses Google’s OpenAI-compatible endpoint, so the same key works for chat and embeddings.', 'whitestudio-ai-site-assistant' ),
			),
			'deepseek'   => array(
				'label'    => 'DeepSeek',
				'base_url' => 'https://api.deepseek.com/v1',
				'model'    => 'deepseek-v4-flash',
				'key_url'  => 'https://platform.deepseek.com/api_keys',
				'models'   => array(
					'deepseek-v4-flash' => 'DeepSeek V4 Flash',
					'deepseek-v4-pro'   => 'DeepSeek V4 Pro',
					'deepseek-chat'     => 'deepseek-chat (alias)',
					'deepseek-reasoner' => 'deepseek-reasoner (alias)',
				),
			),
			'qwen'       => array(
				'label'      => 'Qwen (Alibaba Model Studio)',
				'base_url'   => 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1',
				'model'      => 'qwen-plus',
				'key_url'    => 'https://bailian.console.alibabacloud.com/?tab=model#/api-key',
				'models'     => array(
					'qwen3-max'  => 'Qwen3-Max',
					'qwen-max'   => 'Qwen-Max',
					'qwen-plus'  => 'Qwen-Plus',
					'qwen-turbo' => 'Qwen-Turbo',
					'qwen-flash' => 'Qwen-Flash',
				),
				'embeddings' => array(
					'text-embedding-v4' => 'text-embedding-v4',
					'text-embedding-v3' => 'text-embedding-v3',
				),
				'note'       => __( 'Mainland-China accounts use https://dashscope.aliyuncs.com/compatible-mode/v1 instead.', 'whitestudio-ai-site-assistant' ),
			),
			'mistral'    => array(
				'label'      => 'Mistral AI',
				'base_url'   => 'https://api.mistral.ai/v1',
				'model'      => 'mistral-medium-3-5-26-04',
				'key_url'    => 'https://console.mistral.ai/api-keys',
				'models'     => array(
					'mistral-large-3-25-12'    => 'Mistral Large 3',
					'mistral-medium-3-5-26-04' => 'Mistral Medium 3.5',
					'mistral-small-4-0-26-03'  => 'Mistral Small 4',
					'ministral-3-14b-25-12'    => 'Ministral 3 14B',
					'ministral-3-8b-25-12'     => 'Ministral 3 8B',
					'ministral-3-3b-25-12'     => 'Ministral 3 3B',
					'codestral-25-08'          => 'Codestral',
				),
				'embeddings' => array(
					'mistral-embed-23-12'   => 'Mistral Embed',
					'codestral-embed-25-05' => 'Codestral Embed',
				),
			),
			'groq'       => array(
				'label'    => 'Groq',
				'base_url' => 'https://api.groq.com/openai/v1',
				'model'    => 'openai/gpt-oss-20b',
				'key_url'  => 'https://console.groq.com/keys',
				'models'   => array(
					'openai/gpt-oss-120b' => 'GPT-OSS 120B',
					'openai/gpt-oss-20b'  => 'GPT-OSS 20B',
				),
				'note'     => __( 'Groq is very fast but has no embeddings endpoint — pick a separate embedding provider for semantic search.', 'whitestudio-ai-site-assistant' ),
			),
			'perplexity' => array(
				'label'    => 'Perplexity',
				'base_url' => 'https://api.perplexity.ai',
				'model'    => 'sonar-pro',
				'key_url'  => 'https://www.perplexity.ai/account/api/keys',
				'models'   => array(
					'sonar'               => 'Sonar',
					'sonar-pro'           => 'Sonar Pro',
					'sonar-reasoning-pro' => 'Sonar Reasoning Pro',
					'sonar-deep-research' => 'Sonar Deep Research',
				),
				'note'     => __( 'Perplexity answers from live web search.', 'whitestudio-ai-site-assistant' ),
			),
			'azure'      => array(
				'label'    => 'Azure OpenAI',
				'base_url' => 'https://YOUR-RESOURCE.openai.azure.com/openai/v1',
				'model'    => '',
				'key_url'  => 'https://portal.azure.com/',
				'auth'     => 'api-key',
				'note'     => __( 'Replace YOUR-RESOURCE with your Azure resource name. The model is your deployment name, so pick it from your Azure portal rather than a fixed list.', 'whitestudio-ai-site-assistant' ),
			),
			'openrouter' => array(
				'label'    => 'OpenRouter',
				'base_url' => 'https://openrouter.ai/api/v1',
				'model'    => 'openai/gpt-5.6-luna',
				'key_url'  => 'https://openrouter.ai/keys',
				'group'    => 'gateway',
				'models'   => array(
					'openai/gpt-5.6-luna'        => 'OpenAI GPT-5.6 Luna',
					'openai/gpt-5.6-sol'         => 'OpenAI GPT-5.6 Sol',
					'anthropic/claude-opus-5'    => 'Anthropic Claude Opus 5',
					'anthropic/claude-sonnet-5'  => 'Anthropic Claude Sonnet 5',
					'google/gemini-3.6-flash'    => 'Google Gemini 3.6 Flash',
					'deepseek/deepseek-v4-flash' => 'DeepSeek V4 Flash',
				),
				'note'     => __( 'One key for many vendors. Use “Refresh from provider” to pull OpenRouter’s current catalogue.', 'whitestudio-ai-site-assistant' ),
			),
			'aimlapi'    => array(
				'label'    => 'AI/ML API',
				'base_url' => 'https://api.aimlapi.com/v1',
				'model'    => '',
				'key_url'  => 'https://aimlapi.com/app/keys',
				'group'    => 'gateway',
				'note'     => __( 'Aggregator with 1000+ models behind one key. Use “Refresh from provider” to load the current list.', 'whitestudio-ai-site-assistant' ),
			),
			'novita'     => array(
				'label'    => 'Novita AI',
				'base_url' => 'https://api.novita.ai/openai/v1',
				'model'    => '',
				'key_url'  => 'https://novita.ai/settings/key-management',
				'group'    => 'gateway',
				'note'     => __( 'Open-model inference cloud. Use “Refresh from provider” to load the current list.', 'whitestudio-ai-site-assistant' ),
			),
			'edenai'     => array(
				'label'    => 'Eden AI',
				'base_url' => 'https://api.edenai.run/v3',
				'model'    => '',
				'key_url'  => 'https://app.edenai.run/admin/iam/api-keys',
				'group'    => 'gateway',
				'note'     => __( 'Multi-provider gateway. Model names are vendor-prefixed — use “Refresh from provider” to load them.', 'whitestudio-ai-site-assistant' ),
			),
			'custom'     => array(
				'label' => __( 'Custom (OpenAI-compatible)', 'whitestudio-ai-site-assistant' ),
				'group' => 'custom',
				'note'  => __( 'Any endpoint that implements POST /chat/completions. Paste the base URL up to but not including /chat/completions.', 'whitestudio-ai-site-assistant' ),
			),
		);

		// WordPress 7.0+ ships its own AI Client. When it is present, offer it
		// first: the site owner connects a provider once in Settings →
		// Connectors and this plugin uses it without storing a key of its own.
		if ( \WSAISA\Providers\WordPressAiClientProvider::is_available() ) {
			$presets = array(
				\WSAISA\Providers\WordPressAiClientProvider::PRESET => array(
					'label'  => __( 'WordPress AI (Settings → Connectors)', 'whitestudio-ai-site-assistant' ),
					'api'    => \WSAISA\Providers\WordPressAiClientProvider::API,
					'auth'   => 'none',
					'group'  => 'wordpress',
					'model'  => \WSAISA\Providers\WordPressAiClientProvider::SITE_DEFAULT_MODEL,
					'models' => array(
						\WSAISA\Providers\WordPressAiClientProvider::SITE_DEFAULT_MODEL => __( 'Site default (chosen by WordPress)', 'whitestudio-ai-site-assistant' ),
					),
					'note'   => __( 'Uses the AI provider connected in Settings → Connectors. This plugin stores no key in this mode.', 'whitestudio-ai-site-assistant' ),
				),
			) + $presets;
		}

		foreach ( $presets as $key => $preset ) {
			$presets[ $key ] = array_merge( self::PRESET_DEFAULTS, $preset );
		}

		/**
		 * Filter the AI provider catalogue.
		 *
		 * Lets a site add a private endpoint without editing the plugin. Each
		 * entry accepts the keys listed in PRESET_DEFAULTS.
		 *
		 * @param array<string, array<string, mixed>> $presets
		 */
		$filtered = apply_filters( 'wsaisa_provider_presets', $presets );

		return is_array( $filtered ) && array() !== $filtered ? $filtered : $presets;
	}

	/**
	 * One preset with every key present, so callers never have to null-check.
	 *
	 * @return array<string, mixed>
	 */
	public static function preset( string $key ): array {
		$presets = self::presets();
		$preset  = isset( $presets[ $key ] ) && is_array( $presets[ $key ] ) ? $presets[ $key ] : array();

		return array_merge( self::PRESET_DEFAULTS, $preset );
	}

	/**
	 * The saved provider: empty while none was chosen, or `custom` when its preset no longer exists.
	 * Its saved URL and model keep working, because an unknown preset speaks the OpenAI format.
	 */
	public static function saved_provider(): string {
		$provider = (string) self::get( 'provider', '' );

		return '' === $provider || isset( self::presets()[ $provider ] ) ? $provider : 'custom';
	}

	/**
	 * Whether this provider is known to have no embeddings endpoint. A gateway or a custom endpoint
	 * may have one, and Azure depends on the deployments of its owner.
	 */
	public static function lacks_embeddings( string $provider ): bool {
		$preset = self::preset( $provider );

		return array() === (array) $preset['embeddings']
			&& ( 'openai' !== $preset['api'] || ( 'direct' === $preset['group'] && '' !== $preset['model'] ) );
	}

	/**
	 * Why semantic search cannot work with these settings: `provider`, `model`, `endpoint`, `address` or `key`; empty when it can.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function semantic_search_gap( array $settings, bool $has_key ): string {
		$provider = (string) ( $settings['provider'] ?? '' );
		if ( '' === $provider ) {
			return 'provider';
		}
		if ( '' === trim( (string) ( $settings['embedding_model'] ?? '' ) ) ) {
			return 'model';
		}
		if ( '' === trim( (string) ( $settings['embedding_base_url'] ?? '' ) ) ) {
			return self::lacks_embeddings( $provider ) ? 'endpoint' : '';
		}

		if ( ! self::is_usable_endpoint( trim( (string) $settings['embedding_base_url'] ) ) ) {
			return 'address';
		}

		if ( $has_key ) {
			return '';
		}
		// These two never lend a key to the separate endpoint.
		if ( 'openai' !== self::preset( $provider )['api'] ) {
			return 'key';
		}
		// Another company's service needs its own key. An unknown host may be a private server without one.
		$host = static fn( mixed $url ): string => strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		$chat = trim( (string) ( $settings['base_url'] ?? '' ) );
		$to   = $host( trim( (string) $settings['embedding_base_url'] ) );

		return $host( '' !== $chat ? $chat : self::preset( $provider )['base_url'] ) !== $to
			&& in_array( $to, array_map( $host, array_column( self::presets(), 'base_url' ) ), true ) ? 'key' : '';
	}

	/**
	 * Whether a request to this embedding endpoint would be sent at all. WordPress refuses local addresses
	 * and unusual ports. It is asked only about those, because its check looks up the host.
	 */
	private static function is_usable_endpoint( string $url ): bool {
		$host  = (string) wp_parse_url( $url, PHP_URL_HOST );
		$local = null !== wp_parse_url( $url, PHP_URL_PORT ) || ! str_contains( $host, '.' ) || false !== filter_var( $host, FILTER_VALIDATE_IP );

		return OpenAiCompatibleProvider::is_safe_endpoint( OpenAiCompatibleProvider::join_endpoint( $url, '/embeddings' ) ) && ( ! $local || false !== wp_http_validate_url( $url ) );
	}

	/** Whether these are the saved provider and the host the saved key was entered for. */
	public static function is_saved_endpoint( string $provider, string $base_url ): bool {
		$host = static fn( string $url ): string => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		return self::saved_provider() === $provider && $host( (string) self::get( 'base_url', '' ) ) === $host( $base_url );
	}

	/**
	 * The saved provider's wire format: `openai` or `anthropic`.
	 */
	public static function provider_api(): string {
		return 'anthropic' === self::preset( (string) self::get( 'provider', '' ) )['api'] ? 'anthropic' : 'openai';
	}

	/**
	 * Whether a preset needs its own endpoint and API key. The WordPress AI
	 * Client preset does not: WordPress holds the connection.
	 */
	public static function preset_needs_key( string $provider ): bool {
		return \WSAISA\Providers\WordPressAiClientProvider::API !== self::preset( $provider )['api'];
	}

	/**
	 * Whether the saved provider is the WordPress AI Client (no plugin-held key).
	 */
	public static function uses_wp_ai_client(): bool {
		return \WSAISA\Providers\WordPressAiClientProvider::API === self::preset( (string) self::get( 'provider', '' ) )['api'];
	}

	/**
	 * Whether the connected provider can turn a recording into text. Recordings go to the OpenAI-compatible
	 * /audio/transcriptions address with the plugin's own key: Anthropic has no such service, and with the
	 * WordPress AI Client the plugin holds neither an address nor a key.
	 */
	public static function voice_input_supported(): bool {
		return 'anthropic' !== self::provider_api() && ! self::uses_wp_ai_client();
	}

	public static function defaults(): array {
		return array(
			// Empty until the site owner chooses one: a key alone must never send anything to a company nobody picked.
			'provider'                 => '',
			'base_url'                 => '',
			'model'                    => '',
			// Marks settings without the provider that earlier versions stored by default; see migrate_default_provider().
			'provider_revision'        => 1,
			'temperature'              => 0.2,
			'default_form_status'      => 'draft',
			'key_management'           => 'keyvault',
			// Which key kept outside the vault belongs to the saved provider; see WpConnectors::saved_key_for().
			'external_key_id'          => '',
			// The service each key was confirmed for, by WpConnectors::key_id(); kept while another key is in use.
			'key_owners'               => array(),
			// Whether that key was the one set on the server; see WpConnectors::get_usable_stored_key().
			'external_key_server'      => false,
			// Set when the vault key is removed: that key is then not used either until Setup is saved again.
			'external_key_stopped'     => false,
			// 1 once the settings record whose key is whose; see migrate_key_records().
			'key_revision'             => 1,
			'kb_post_types'            => array(),
			'kb_auto_index'            => true,
			'widget'                   => self::widget_defaults(),
			'embeddings_enabled'       => false,
			'embedding_base_url'       => '',
			'embedding_model'          => 'text-embedding-3-small',
			'voice_model'              => 'whisper-1',
			'voice_responses_enabled'  => false,
			'public_assistant_enabled' => false,
			'form_composer_enabled'    => true,
			'efb_copilot_enabled'      => true,
			'content_studio_enabled'   => true,
			// Empty means the site's Administration Email Address is used. This
			// recipient is server-owned and is never accepted from an AI prompt.
			'form_notification_email'  => '',
			// Store Assistant (WooCommerce) on/off preference.
			'woocommerce'              => array(
				'enabled' => true,
			),
		);
	}

	/**
	 * The per-part colours the widget customiser can override.
	 *
	 * @var string[]
	 */
	public const WIDGET_COLOR_KEYS = array(
		'head_from',
		'head_to',
		'user',
		'ai_bg',
		'ai_text',
		'panel',
		'msgs',
		'border',
		'input',
		'send',
		'handoff',
		'bubble',
	);

	/** The four icon slots offered by the widget customiser. */
	public const WIDGET_ICON_KEYS = array( 'avatar', 'voice', 'handoff', 'float' );

	/** Contact details the handoff card can ask a visitor for, in display order. */
	public const HANDOFF_FIELD_KEYS = array( 'name', 'email', 'phone', 'website' );

	/** Per detail: not asked, asked but optional, or required before the conversation can be sent. */
	public const HANDOFF_FIELD_MODES = array( 'off', 'optional', 'required' );

	/**
	 * Revision of the shipped widget defaults, stored as widget.defaults_revision.
	 *
	 * Revision 2 (S3.3.1, owner decision D-25): the chat no longer opens on its own, replies are
	 * not read aloud unless the site owner turns it on, and the panel uses the mockup's 392×624.
	 */
	public const WIDGET_DEFAULTS_REVISION = 2;

	/**
	 * Legacy values that no admin screen ever wrote, mapped to their revision-2 defaults.
	 *
	 * Settings::update() stores the whole widget_defaults() on every save, so these values sit in
	 * the option of any site that saved anything before revision 2 without anyone choosing them.
	 *
	 * @var array<string, array{0:int, 1:int}>
	 */
	private const WIDGET_LEGACY_DEFAULTS = array(
		'auto_open' => array( 5, 0 ),
	);

	/**
	 * Colours derived from the brand colour and theme. These are the starting
	 * point the customiser opens with, and the values used when the customiser
	 * is off.
	 *
	 * @return array<string, string>
	 */
	public static function widget_derived_colors( string $brand, string $theme ): array {
		$dark = 'dark' === $theme;

		return array(
			'head_from' => $brand,
			// The same colour as the start keeps the header plain until the owner picks a second one.
			'head_to'   => $brand,
			'user'      => $brand,
			'send'      => $brand,
			'bubble'    => $brand,
			'handoff'   => $brand,
			'panel'     => $dark ? '#1f2937' : '#ffffff',
			'msgs'      => $dark ? '#111827' : '#f9fafb',
			'ai_bg'     => $dark ? '#1f2937' : '#ffffff',
			'ai_text'   => $dark ? '#f3f4f6' : '#1f2937',
			'input'     => $dark ? '#111827' : '#f9fafb',
			'border'    => $dark ? '#374151' : '#e5e7eb',
		);
	}

	/**
	 * The colours visitors see: the customiser's per-part palette over the ones derived from the brand colour and theme.
	 *
	 * @param array<string, mixed> $widget Widget settings.
	 * @return array<string, string>
	 */
	public static function widget_colors( array $widget ): array {
		$brand   = sanitize_hex_color( (string) ( $widget['color'] ?? '' ) ) ?: '#202a8d';
		$theme   = 'dark' === ( $widget['theme'] ?? 'light' ) ? 'dark' : 'light';
		$derived = self::widget_derived_colors( $brand, $theme );

		return empty( $widget['custom_colors'] ) ? $derived : array_merge( $derived, array_filter( array_map( static fn( $color ) => is_string( $color ) ? sanitize_hex_color( $color ) : '', (array) ( $widget['colors'] ?? array() ) ) ) );
	}

	/**
	 * Text colours for the parts whose background an owner can choose. The theme alone cannot decide them: a palette
	 * saved with the light theme keeps its light backgrounds under the dark one. The colours of the theme come first,
	 * so a widget that follows its theme looks the same.
	 *
	 * assets/admin/widget-settings.js draws its live preview by the same rules.
	 *
	 * @param array<string, string> $colors From widget_colors().
	 * @return array<string, string> text, secondary, faint and accent for each of panel, msgs and input ("msgs_text"), and what stands on
	 *                               the coloured parts: user_text, head_text, handoff_text, chip_text and the icons send_text and bubble_text.
	 */
	public static function widget_text_colors( array $colors, string $theme ): array {
		$neutral = array(
			'text'      => array( '#1f2937', '#f3f4f6' ),
			'secondary' => array( '#5b5e7d', '#9ca3af' ),
			'faint'     => array( '#686b8a', '#9098a6' ),
		);

		$on_color = array( '#ffffff', '#1f2937' );

		$out = array(
			'user_text'    => self::readable_color( $colors['user'], $on_color ),
			'head_text'    => self::readable_color( array( $colors['head_from'], $colors['head_to'] ), $on_color ),
			'handoff_text' => self::readable_color( $colors['handoff'], $on_color ),
			'chip_text'    => self::readable_color( '#ffffff', array( $colors['head_from'], '#1f2937' ) ),
			'send_text'    => self::readable_color( $colors['send'], $on_color, 3 ),
			'bubble_text'  => self::readable_color( $colors['bubble'], $on_color, 3 ),
		);
		foreach ( array( 'panel', 'msgs', 'input' ) as $part ) {
			foreach ( $neutral as $role => $wanted ) {
				$out[ $part . '_' . $role ] = self::readable_color( $colors[ $part ], 'dark' === $theme ? array_reverse( $wanted ) : $wanted );
			}
			// A brand colour chosen for white disappears on a dark background.
			$out[ $part . '_accent' ] = '#ffffff' === self::readable_color( $colors[ $part ], array() )
				? '#e5e7eb'
				: self::readable_color( $colors[ $part ], array( $colors['head_from'], '#1f2937' ) );
		}

		return $out;
	}

	/**
	 * The first of the wanted colours with enough contrast to the background, or else black or white, of which one always has it.
	 *
	 * @param string|string[] $background Hex colour, or both ends of a gradient. Black and white may then both be too weak: the better one is returned.
	 * @param string[]        $wanted     Hex colours, best first.
	 * @param float           $minimum    Contrast ratio; WCAG asks 4.5 for text and 3 for icons.
	 */
	public static function readable_color( $background, array $wanted, float $minimum = 4.5 ): string {
		$behind   = array_map( array( self::class, 'luminance' ), (array) $background );
		$contrast = static function ( string $color ) use ( $behind ): float {
			$front = self::luminance( $color );

			return min( array_map( static fn( float $back ): float => ( max( $front, $back ) + 0.05 ) / ( min( $front, $back ) + 0.05 ), $behind ) );
		};
		foreach ( $wanted as $color ) {
			if ( $contrast( $color ) >= $minimum ) {
				return $color;
			}
		}

		return $contrast( '#000000' ) > $contrast( '#ffffff' ) ? '#000000' : '#ffffff';
	}

	/** Relative luminance of a hex colour (WCAG), 0 for black to 1 for white. */
	private static function luminance( string $hex ): float {
		$hex = ltrim( $hex, '#' );
		$hex = 3 === strlen( $hex ) ? (string) preg_replace( '/./', '$0$0', $hex ) : $hex;
		$sum = 0.0;
		foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
			$part = hexdec( substr( $hex, 2 * $i, 2 ) ) / 255;
			$sum += $weight * ( $part <= 0.04045 ? $part / 12.92 : ( ( $part + 0.055 ) / 1.055 ) ** 2.4 );
		}

		return $sum;
	}

	public static function widget_defaults(): array {
		return array(
			'enabled'                      => true,
			'position'                     => 'bottom-right',
			'theme'                        => 'light',
			'color'                        => '#202a8d',
			'bg'                           => '#ffffff',
			'title'                        => 'Chat with us',
			'subtitle'                     => 'AI Assistant',
			'greeting'                     => 'Hi! How can I help you?',
			'suggestions'                  => array(),
			'panel_radius'                 => 20,
			'msg_radius'                   => 14,
			'bubble_radius'                => 30,
			'custom_colors'                => false,
			'colors'                       => array(),
			'icons'                        => array(),
			// Seconds before the panel opens by itself; 0 keeps it closed and shows the nudge instead.
			'auto_open'                    => 0,
			'voice_enabled'                => true,
			'voice_auto'                   => false,
			'conversation_logging_enabled' => false,
			'conversation_notice'          => 'This conversation may be recorded to help our support team.',
			'handoff_enabled'              => false,
			'handoff_text'                 => 'Talk to a human',
			'handoff_email_enabled'        => false,
			'handoff_telegram_enabled'     => false,
			'handoff_twilio_enabled'       => false,
			'handoff_email_to'             => '',
			'handoff_telegram_chat'        => '',
			'handoff_twilio_from'          => '',
			'handoff_twilio_to'            => '',
			'handoff_fields'               => array_fill_keys( self::HANDOFF_FIELD_KEYS, 'off' ),
			// 'all' shows the widget everywhere; 'exclude' hides it where widget_exclusions() matches.
			'widget_visibility'            => 'all',
			'exclude_types'                => array(),
			'exclude_cats'                 => array(),
			'exclude_ids'                  => array(),
			// Read with exclude_ids so nothing saved is lost; the page picker writes exclude_ids only.
			'exclude_pages'                => array(),
			'defaults_revision'            => self::WIDGET_DEFAULTS_REVISION,
		);
	}

	/** The most single entries the widget can be hidden on. */
	public const WIDGET_EXCLUDE_IDS_MAX = 200;

	/**
	 * Where the widget is hidden while widget_visibility is 'exclude', normalised.
	 *
	 * Entry IDs are merged from exclude_ids, exclude_pages and widget_exclude_ids (the key an
	 * earlier renderer read), so a choice stored under any of them still applies.
	 *
	 * @param array<string, mixed> $widget
	 * @return array{ids: array<int, int>, types: array<int, string>, cats: array<int, int>}
	 */
	public static function widget_exclusions( array $widget ): array {
		$ids = array();
		foreach ( array( 'exclude_ids', 'exclude_pages', 'widget_exclude_ids' ) as $key ) {
			foreach ( (array) ( $widget[ $key ] ?? array() ) as $id ) {
				$id = self::positive_id( $id );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}

		$types = array();
		foreach ( (array) ( $widget['exclude_types'] ?? array() ) as $type ) {
			$type = is_scalar( $type ) ? sanitize_key( (string) $type ) : '';
			if ( '' !== $type ) {
				$types[ $type ] = $type;
			}
		}

		$cats = array();
		foreach ( (array) ( $widget['exclude_cats'] ?? array() ) as $cat ) {
			$cat = self::positive_id( $cat );
			if ( $cat > 0 ) {
				$cats[ $cat ] = $cat;
			}
		}

		return array(
			'ids'   => array_slice( array_values( $ids ), 0, self::WIDGET_EXCLUDE_IDS_MAX ),
			'types' => array_values( $types ),
			'cats'  => array_values( $cats ),
		);
	}

	/**
	 * A stored or posted ID as a positive integer, or 0. Unlike absint(), -3 stays invalid
	 * instead of becoming 3, and an array never casts to 1.
	 *
	 * @param mixed $value
	 */
	public static function positive_id( $value ): int {
		if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return 0;
		}
		return max( 0, (int) $value );
	}

	/**
	 * The visitor-facing default copy, in the current language.
	 *
	 * Keys match widget_defaults(), which keeps these strings in English.
	 *
	 * @return array{title:string, subtitle:string, greeting:string, conversation_notice:string, handoff_text:string}
	 */
	public static function widget_default_copy(): array {
		return array(
			'title'               => __( 'Chat with us', 'whitestudio-ai-site-assistant' ),
			'subtitle'            => __( 'AI Assistant', 'whitestudio-ai-site-assistant' ),
			'greeting'            => __( 'Hi! How can I help you?', 'whitestudio-ai-site-assistant' ),
			'conversation_notice' => __( 'This conversation may be recorded to help our support team.', 'whitestudio-ai-site-assistant' ),
			'handoff_text'        => __( 'Talk to a human', 'whitestudio-ai-site-assistant' ),
		);
	}

	/**
	 * The widget's header, greeting, recording notice and handoff button as visitors should read them.
	 *
	 * The shipped defaults are stored in English, because Settings::update() writes them on every
	 * save. A stored value equal to its default was therefore never written by anyone, so it is
	 * shown in the current language. Anything the site owner typed comes back exactly as saved.
	 *
	 * @param array<string, mixed> $widget
	 * @return array{title:string, subtitle:string, greeting:string, conversation_notice:string, handoff_text:string}
	 */
	public static function widget_copy( array $widget ): array {
		$defaults = self::widget_defaults();
		$copy     = self::widget_default_copy();
		foreach ( $copy as $key => $translated ) {
			$stored = $widget[ $key ] ?? $defaults[ $key ];
			$stored = is_scalar( $stored ) ? (string) $stored : '';
			if ( $stored !== $defaults[ $key ] ) {
				$copy[ $key ] = $stored;
			}
		}
		return $copy;
	}

	/**
	 * The Answer Desk has one public runtime contract.
	 *
	 * Its Integration switch deliberately controls whether the visitor-facing
	 * assistant exists at all, while the Widget switch controls whether that
	 * assistant is visible. Keeping the two checks together prevents the
	 * Conversations and Handoff admin surfaces from referring to a different
	 * renderer than the one visitors receive.
	 */
	public static function answer_desk_enabled(): bool {
		$settings = self::all();
		$widget   = isset( $settings['widget'] ) && is_array( $settings['widget'] )
			? $settings['widget']
			: array();

		return ! empty( $settings['public_assistant_enabled'] ) && ! empty( $widget['enabled'] );
	}

	/**
	 * A visitor may be offered handoff only when the Answer Desk is live and
	 * at least one enabled delivery channel has the fields it needs.
	 *
	 * This is intentionally shared by the renderer, chat engine and public
	 * endpoint. A checked-but-incomplete channel must never create a button
	 * which then fails after a visitor has pressed it.
	 */
	public static function answer_desk_handoff_available(): bool {
		if ( ! self::answer_desk_enabled() ) {
			return false;
		}

		$widget = (array) self::get( 'widget', array() );
		if ( empty( $widget['handoff_enabled'] ) ) {
			return false;
		}

		$has_email    = ! empty( $widget['handoff_email_enabled'] ) && false !== is_email( HandoffEmail::resolve_recipient( $widget ) );
		$has_telegram = ! empty( $widget['handoff_telegram_enabled'] )
			&& self::has_handoff_secret( 'handoff_telegram_token' )
			&& '' !== trim( (string) ( $widget['handoff_telegram_chat'] ?? '' ) );
		$has_twilio   = ! empty( $widget['handoff_twilio_enabled'] )
			&& self::has_handoff_secret( 'handoff_twilio_sid' )
			&& self::has_handoff_secret( 'handoff_twilio_token' )
			&& '' !== trim( (string) ( $widget['handoff_twilio_from'] ?? '' ) )
			&& '' !== trim( (string) ( $widget['handoff_twilio_to'] ?? '' ) );

		return $has_email || $has_telegram || $has_twilio;
	}

	/**
	 * The contact details the handoff card asks for, each 'off', 'optional' or 'required'. A missing or
	 * unknown value is 'off', so nothing is collected unless the site owner chose it.
	 *
	 * @return array<string,string>
	 */
	public static function handoff_fields(): array {
		$widget = (array) self::get( 'widget', array() );
		$stored = isset( $widget['handoff_fields'] ) && is_array( $widget['handoff_fields'] ) ? $widget['handoff_fields'] : array();
		$fields = array();
		foreach ( self::HANDOFF_FIELD_KEYS as $key ) {
			$mode           = (string) ( $stored[ $key ] ?? 'off' );
			$fields[ $key ] = in_array( $mode, self::HANDOFF_FIELD_MODES, true ) ? $mode : 'off';
		}
		return $fields;
	}

	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return self::defaults();
		}

		// Credentials never travel with general settings, even internally.
		$widget = isset( $stored['widget'] ) && is_array( $stored['widget'] ) ? $stored['widget'] : array();
		if ( array() !== $widget ) {
			foreach ( self::HANDOFF_SECRET_KEYS as $key ) {
				unset( $widget[ $key ] );
			}
		}

		$settings           = array_merge( self::defaults(), $stored );
		$settings['widget'] = array_merge( self::widget_defaults(), $widget );

		return $settings;
	}

	public static function get( string $key, $fallback = null ) {
		$s = self::all();
		return array_key_exists( $key, $s ) ? $s[ $key ] : $fallback;
	}

	public static function update( array $data ): void {
		$widget_update = array();
		if ( isset( $data['widget'] ) && is_array( $data['widget'] ) ) {
			$widget_update = $data['widget'];
			foreach ( self::HANDOFF_SECRET_KEYS as $key ) {
				if ( ! array_key_exists( $key, $widget_update ) ) {
					continue;
				}
				$value = $widget_update[ $key ];
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					self::set_handoff_secret( $key, trim( $value ) );
				}
				unset( $widget_update[ $key ] );
			}
			unset( $data['widget'] );
		}
		$existing = self::all();
		$updated  = array_merge( $existing, $data );
		if ( array() !== $widget_update ) {
			$updated['widget'] = array_merge( (array) $existing['widget'], $widget_update );
		}
		update_option( self::OPTION, $updated, false );
	}

	public static function set_api_key( string $plaintext ): void {
		if ( '' === $plaintext ) {
			delete_option( self::KEY_OPTION );
			return;
		}
		$vault     = KeyVault::fromWordPress();
		$encrypted = $vault->encrypt( $plaintext );
		update_option( self::KEY_OPTION, $encrypted, false );
	}

	public static function get_api_key(): string {
		$stored = get_option( self::KEY_OPTION, '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return ''; }
		try {
			$vault = KeyVault::fromWordPress();
			return $vault->decrypt( $stored );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	public static function has_api_key(): bool {
		$stored = get_option( self::KEY_OPTION, '' );
		return is_string( $stored ) && '' !== $stored;
	}

	// ── Embedding API key (optional, separate provider for /embeddings) ──

	public static function set_embedding_key( string $plaintext ): void {
		if ( '' === $plaintext ) {
			delete_option( self::EMBED_KEY_OPTION );
			return;
		}
		$vault     = KeyVault::fromWordPress();
		$encrypted = $vault->encrypt( $plaintext );
		update_option( self::EMBED_KEY_OPTION, $encrypted, false );
		self::update( array( 'embedding_key_host' => self::embedding_host() ) );
	}

	/** The host that receives embedding requests: a blank endpoint means the AI service. */
	private static function embedding_host(): string {
		$endpoint = trim( (string) self::get( 'embedding_base_url', '' ) );

		return strtolower( (string) wp_parse_url( '' !== $endpoint ? $endpoint : trim( (string) self::get( 'base_url', '' ) ), PHP_URL_HOST ) );
	}

	/**
	 * The separate embedding key; empty when none is set or it cannot be read. Never the main
	 * key instead: it may belong to another company than the embedding endpoint. For the same
	 * reason it is empty while requests go to another host than when it was saved.
	 */
	public static function get_embedding_key(): string {
		$stored = get_option( self::EMBED_KEY_OPTION, '' );
		if ( self::has_embedding_key() ) {
			try {
				$vault = KeyVault::fromWordPress();
				return $vault->decrypt( $stored );
			} catch ( \Throwable $e ) {
				return '';
			}
		}

		return '';
	}

	/** Whether an embedding key is stored at all, also one that belongs to another host and is not used. */
	public static function embedding_key_stored(): bool {
		$stored = get_option( self::EMBED_KEY_OPTION, '' );

		return is_string( $stored ) && '' !== $stored;
	}

	public static function has_embedding_key(): bool {

		$stored = get_option( self::EMBED_KEY_OPTION, '' );
		return is_string( $stored ) && '' !== $stored && self::get( 'embedding_key_host', self::embedding_host() ) === self::embedding_host();
	}

	/**
	 * Store delivery-provider credentials separately from regular settings.
	 * Empty values deliberately delete a credential rather than storing a blank
	 * encrypted token.
	 */
	public static function set_handoff_secret( string $key, string $plaintext ): bool {

		if ( ! in_array( $key, self::HANDOFF_SECRET_KEYS, true ) ) {
			return false;
		}

		$secrets = self::handoff_secrets();
		if ( '' === $plaintext ) {
			unset( $secrets[ $key ] );
			update_option( self::HANDOFF_SECRET_OPTION, $secrets, false );
			return true;
		}

		try {
			$secrets[ $key ] = KeyVault::fromWordPress()->encrypt( $plaintext );
			update_option( self::HANDOFF_SECRET_OPTION, $secrets, false );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	public static function get_handoff_secret( string $key ): string {

		if ( ! in_array( $key, self::HANDOFF_SECRET_KEYS, true ) ) {
			return '';
		}

		$stored = self::handoff_secrets()[ $key ] ?? '';
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}

		try {
			return KeyVault::fromWordPress()->decrypt( $stored );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	public static function has_handoff_secret( string $key ): bool {
		return '' !== self::get_handoff_secret( $key );
	}

	/**
	 * Every credential configured on this site in plain text, so the log can blank it wherever it appears.
	 *
	 * The log viewer asks for this once per logged value, so the decrypted list is kept until a stored value changes.
	 *
	 * @return string[]
	 */
	public static function configured_secrets(): array {
		static $source  = null;
		static $secrets = array();

		$stored = array( get_option( self::KEY_OPTION, '' ), get_option( self::EMBED_KEY_OPTION, '' ), self::handoff_secrets(), WpConnectors::get_api_key(), WpConnectors::get_stored_key() );
		if ( $stored !== $source ) {
			$source  = $stored;
			$secrets = array( self::get_api_key(), self::get_embedding_key(), WpConnectors::get_api_key(), WpConnectors::get_stored_key() );
			foreach ( self::HANDOFF_SECRET_KEYS as $key ) {
				$secrets[] = self::get_handoff_secret( $key );
			}
		}
		return $secrets;
	}

	/**
	 * One-time migration for installations that stored handoff credentials in
	 * the general settings option before encrypted storage existed.
	 */
	public static function migrate_legacy_handoff_secrets(): void {

		$settings = get_option( self::OPTION, array() );
		if ( ! is_array( $settings ) || empty( $settings['widget'] ) || ! is_array( $settings['widget'] ) ) {
			return;
		}

		$changed = false;
		if ( empty( $settings['widget']['handoff_email_to'] ) && ! empty( $settings['widget']['handoff_email'] ) ) {
			$email = sanitize_email( (string) $settings['widget']['handoff_email'] );
			if ( '' !== $email ) {
				$settings['widget']['handoff_email_to'] = $email;
				$changed                                = true;
			}
		}
		if ( array_key_exists( 'handoff_email', $settings['widget'] ) ) {
			unset( $settings['widget']['handoff_email'] );
			$changed = true;
		}
		foreach ( self::HANDOFF_SECRET_KEYS as $key ) {
			$value = $settings['widget'][ $key ] ?? '';
			if ( is_string( $value ) && '' !== $value ) {
				if ( ! self::set_handoff_secret( $key, $value ) ) {
					continue;
				}
			}
			if ( array_key_exists( $key, $settings['widget'] ) ) {
				unset( $settings['widget'][ $key ] );
				$changed = true;
			}
		}

		if ( $changed ) {
			update_option( self::OPTION, $settings, false );
		}
	}

	/**
	 * One-time move of stored widget values off defaults that nobody chose.
	 *
	 * Only the exact legacy values in WIDGET_LEGACY_DEFAULTS move, only for keys that had no admin
	 * control before revision 2, and only while the stored widget carries no revision marker.
	 * Values a site owner can set on a screen, such as voice_auto and panel_radius, are never
	 * touched. Sites that never saved settings read the new defaults directly.
	 */
	public static function migrate_widget_defaults(): void {
		$settings = get_option( self::OPTION, array() );
		if ( ! is_array( $settings ) || empty( $settings['widget'] ) || ! is_array( $settings['widget'] ) ) {
			return;
		}

		$widget   = $settings['widget'];
		$revision = $widget['defaults_revision'] ?? 0;
		if ( is_numeric( $revision ) && (int) $revision >= self::WIDGET_DEFAULTS_REVISION ) {
			return;
		}

		foreach ( self::WIDGET_LEGACY_DEFAULTS as $key => $move ) {
			if ( isset( $widget[ $key ] ) && is_numeric( $widget[ $key ] ) && (int) $widget[ $key ] === $move[0] ) {
				$widget[ $key ] = $move[1];
			}
		}
		$widget['defaults_revision'] = self::WIDGET_DEFAULTS_REVISION;
		$settings['widget']          = $widget;
		update_option( self::OPTION, $settings, false );
	}

	/**
	 * One-time removal of the provider that earlier versions stored on activation.
	 *
	 * They shipped DeepSeek as the default, so finding it in the option does not mean that somebody
	 * chose it. Setup alone writes the values checked here, so any of them proves a choice; that site
	 * keeps its provider. Otherwise it is cleared and nothing is sent until one is chosen. A chosen
	 * DeepSeek whose vault key was removed later leaves no trace, so AdminMenu::provider_notice()
	 * tells the owner when a key exists that worked until now.
	 *
	 * WordPress runs the activation of a network once, so its other sites may have no stored settings.
	 * Every release recorded the version of its handoff table, which tells whether one ran there. A new
	 * site only gets the mark.
	 */
	public static function migrate_default_provider(): void {
		$settings = get_option( self::OPTION, array() );
		if ( ! is_array( $settings ) || isset( $settings['provider_revision'] ) ) {
			return;
		}
		if ( array() === $settings ) {
			if ( false !== get_option( 'sitepilot_ai_settings' ) ) {
				return; // RebrandMigrator has yet to bring these settings over, and it never overwrites stored ones.
			}
			if ( false === get_option( 'wsaisa_handoff_inbox_schema' ) ) {
				update_option( self::OPTION, array( 'provider_revision' => 1 ), false );
				return;
			}
		}

		$shipped   = array(
			'provider'       => 'deepseek',
			'base_url'       => 'https://api.deepseek.com/v1',
			'model'          => 'deepseek-v4-flash',
			'key_management' => 'keyvault',
		);
		$settings += $shipped;
		$chosen    = self::has_api_key()
			|| '' !== (string) ( $settings['external_key_id'] ?? '' )
			|| (int) get_option( 'wsaisa_provider_verified', 0 ) > 0
			|| $shipped['key_management'] !== $settings['key_management']
			|| $shipped['provider'] !== $settings['provider']
			|| $shipped['base_url'] !== $settings['base_url']
			|| ! in_array( $settings['model'], array( $shipped['model'], 'deepseek-chat' ), true );

		if ( ! $chosen ) {
			unset( $settings['provider'], $settings['base_url'], $settings['model'] );
			if ( WpConnectors::has_api_key() ) {
				$settings['provider_cleared'] = true;
			}
		} elseif ( 'wordpress_connectors' === WpConnectors::get_api_key_source() && '' === self::get_api_key() ) {
			// They also used the key in Settings → Connectors when the vault was empty. Name that place now.
			$settings['key_management'] = 'wp_connectors';
		}

		$settings['provider_revision'] = 1;
		update_option( self::OPTION, $settings, false );
	}

	/**
	 * One-time record of the keys that earlier versions used without noting where they belong: the host
	 * of the embedding key, and the key outside the vault that this site works with. Without it such a
	 * site would need a new Setup, and its keys could go to another service.
	 *
	 * Every save in Setup needed a passed check, and removing the vault key deleted its record. So a key
	 * on the server without that record took over after a removal: it stays unused until Setup is saved.
	 *
	 * Runs after migrate_default_provider(), which decides whether a provider was chosen at all.
	 */
	public static function migrate_key_records(): void {
		$settings = get_option( self::OPTION, array() );
		if ( ! is_array( $settings ) || array() === $settings || 1 === ( $settings['key_revision'] ?? 0 ) ) {
			return;
		}

		$before = $settings;
		if ( self::embedding_key_stored() && ! isset( $settings['embedding_key_host'] ) ) {
			$settings['embedding_key_host'] = self::embedding_host();
		}

		$settings['key_revision'] = 1;
		if ( ! WpConnectors::is_connector_mode() && '' !== self::get_api_key() && ! self::uses_wp_ai_client() && '' !== self::saved_provider() ) {
			$settings['key_owners'] = array( WpConnectors::key_id( self::get_api_key() ) => WpConnectors::service( self::saved_provider(), (string) self::get( 'base_url', '' ) ) );
		} elseif ( ! in_array( (string) self::get( 'provider', '' ), array( '', \WSAISA\Providers\WordPressAiClientProvider::PRESET ), true ) && ( WpConnectors::is_connector_mode() || '' === self::get_api_key() ) ) {
			$key    = WpConnectors::is_connector_mode() || WpConnectors::has_server_key() ? WpConnectors::get_api_key() : '';
			$worked = (int) get_option( 'wsaisa_provider_verified', 0 ) > 0;
			if ( ! WpConnectors::has_server_key() && $worked && 'cli' === PHP_SAPI ) {
				// The connection worked, perhaps with a variable that only the web server has. Look again there.
				$settings['key_revision'] = 0;
			} else {
				$settings['external_key_id']     = $worked || ! WpConnectors::has_server_key() ? WpConnectors::key_id( $key ) : '';
				$settings['external_key_server'] = WpConnectors::has_server_key();
				if ( '' !== $settings['external_key_id'] ) {
					$settings['key_owners'] = array( $settings['external_key_id'] => WpConnectors::service( self::saved_provider(), (string) self::get( 'base_url', '' ) ) );
				}
			}
		}
		if ( $before !== $settings ) {
			update_option( self::OPTION, $settings, false );
		}
	}

	/**
	 * The one approved recipient for new independent AI Site Assistant Forms.
	 *
	 * Form instructions cannot set or override this value. A form stores the
	 * resolved address at approval time so later settings changes do not reroute
	 * an already-approved form unexpectedly.
	 */
	public static function form_notification_email(): string {

		$configured = self::valid_email( (string) self::get( 'form_notification_email', '' ) );
		if ( '' !== $configured ) {
			return $configured;
		}

		return self::valid_email( (string) get_option( 'admin_email', '' ) );
	}

	private static function valid_email( string $email ): string {

		$email = sanitize_email( trim( $email ) );
		if ( '' === $email ) {
			return '';
		}
		if ( function_exists( 'is_email' ) ) {
			return is_email( $email ) ? $email : '';
		}

		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
	}

	/** @return array<string,string> */
	private static function handoff_secrets(): array {

		$stored = get_option( self::HANDOFF_SECRET_OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}
}
