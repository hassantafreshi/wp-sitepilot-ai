<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\EasyFormBuilderConnector;
use WSAISA\Connectors\WooCommerceConnector;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Core\Settings;
use WSAISA\Core\WpConnectors;
use WSAISA\Providers\ProviderManager;
use WSAISA\Usage\UsageTracker;

/**
 * Setup & Settings — one screen.
 *
 * This used to be two pages: a four-step first-run wizard and a settings form
 * that repeated most of it. They are merged here because every wizard step was
 * just a subset of these fields, and the split meant an administrator changing a
 * provider had to guess which page owned the change. What survives from the
 * wizard is the progress strip, now derived from real state rather than a stored
 * cursor, so it stays honest if something is undone later.
 */
final class SettingsPage {

	/** Set once a connection test has actually succeeded. */
	public const VERIFIED_OPTION = 'wsaisa_provider_verified';

	/** A successful, not-yet-saved provider test is bound to its administrator. */
	private const PROVIDER_TEST_TRANSIENT_PREFIX = 'wsaisa_provider_test_';

	/** A pending test is only useful while the setup form is still being completed. */
	private const PROVIDER_TEST_TTL = 15 * MINUTE_IN_SECONDS;

	/** Save feedback shown by the visible, server-validated setup flow. */
	private string $save_error = '';

	/** Why semantic search was left off although it was switched on. */
	private string $search_note = '';

	/** The saved key was just removed. */
	private bool $key_removed = false;

	/** The six services the Setup mockup lists as popular with WordPress sites. */
	private const POPULAR_PROVIDERS = array( 'openai', 'anthropic', 'gemini', 'deepseek', 'openrouter', 'groq' );

	/** Documented key prefixes, used only to explain a rejected key. */
	private const KEY_PREFIXES = array(
		'openai'     => 'sk-',
		'anthropic'  => 'sk-ant-',
		'gemini'     => 'AIza',
		'deepseek'   => 'sk-',
		'openrouter' => 'sk-or-',
		'groq'       => 'gsk_',
		'perplexity' => 'pplx-',
		'qwen'       => 'sk-',
	);

	/**
	 * Remember a successful test until the same administrator saves exactly the
	 * configuration that was tested. The raw API key is never stored in the
	 * transient: it is part of an HMAC only.
	 *
	 * A failed test deliberately leaves an existing saved verification intact.
	 * An administrator may test a new, unsaved key without invalidating the
	 * provider that is currently powering the site.
	 *
	 * @param array<string, mixed> $config Tested provider configuration.
	 */
	public static function record_provider_test( array $config, bool $successful ): void {
		$key = self::provider_test_transient_key();
		if ( '' === $key ) {
			return;
		}

		if ( ! $successful ) {
			delete_transient( $key );
			return;
		}

		$signature = self::provider_test_signature( $config );
		if ( '' === $signature ) {
			delete_transient( $key );
			return;
		}

		set_transient( $key, $signature, self::PROVIDER_TEST_TTL );
	}

	/**
	 * Promote a recent test only when its exact endpoint, model and credential
	 * have just been saved. The one-time record prevents a stale browser tab from
	 * later certifying a changed configuration.
	 *
	 * @param array<string, mixed> $config Saved provider configuration.
	 */
	public static function consume_matching_provider_test( array $config ): bool {
		if ( ! self::has_matching_provider_test( $config ) ) {
			return false;
		}

		$key = self::provider_test_transient_key();
		delete_transient( $key );
		return true;
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private static function has_matching_provider_test( array $config ): bool {
		$key       = self::provider_test_transient_key();
		$signature = self::provider_test_signature( $config );
		if ( '' === $key || '' === $signature ) {
			return false;
		}

		$tested = get_transient( $key );
		if ( ! is_string( $tested ) ) {
			return false;
		}
		if ( ! hash_equals( $tested, $signature ) ) {
			delete_transient( $key );
			return false;
		}

		return true;
	}

	/**
	 * @return array{provider:string,base_url:string,model:string,api_key:string}
	 */
	private static function saved_provider_test_config(): array {
		return array(
			'provider' => Settings::saved_provider(),
			'base_url' => (string) Settings::get( 'base_url', '' ),
			'model'    => (string) Settings::get( 'model', '' ),
			'api_key'  => WpConnectors::get_effective_api_key(),
		);
	}

	/** Whether the last check still describes the saved connection: a key kept elsewhere can disappear without a save. */
	private static function is_verified(): bool {
		return (int) get_option( self::VERIFIED_OPTION, 0 ) > 0 && ( new ProviderManager() )->is_configured();
	}

	private static function provider_test_transient_key(): string {
		$user_id = get_current_user_id();
		return $user_id > 0 ? self::PROVIDER_TEST_TRANSIENT_PREFIX . $user_id : '';
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private static function provider_test_signature( array $config ): string {
		$provider = sanitize_key( (string) ( $config['provider'] ?? '' ) );
		$base_url = esc_url_raw( (string) ( $config['base_url'] ?? '' ) );
		$model    = sanitize_text_field( (string) ( $config['model'] ?? '' ) );
		$api_key  = trim( (string) ( $config['api_key'] ?? '' ) );

		if ( '' === $provider || '' === $model ) {
			return '';
		}
		if ( ! Settings::preset_needs_key( $provider ) ) {
			// A vault key left over from another provider plays no part here.
			$api_key = '';
		} elseif ( '' === $base_url || '' === $api_key ) {
			return '';
		}

		$payload = wp_json_encode(
			array(
				'provider' => $provider,
				'base_url' => $base_url,
				'model'    => $model,
				'api_key'  => $api_key,
			),
			JSON_UNESCAPED_SLASHES
		);

		return is_string( $payload ) ? hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) ) : '';
	}

	/**
	 * The visible Setup route is the mockup's guided four-step flow. The hidden
	 * legacy Settings alias deliberately retains the detailed configuration
	 * surface so existing controls and bookmarked URLs do not disappear.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		if ( $this->is_advanced_route() ) {
			$this->render_advanced();
			return;
		}

		$this->render_wizard();
	}

	private function is_advanced_route(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing: picks which page to render and writes nothing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return AdminMenu::SLUG_SETTINGS === $page;
	}

	private function render_advanced(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$saved       = $this->maybe_save();
		$s           = Settings::all();
		$kb          = new KnowledgeBase();
		$embedded    = $kb->table_exists() ? $kb->count_with_embeddings() : 0;
		$kb_total    = $kb->table_exists() ? (int) ( $kb->get_stats()['total'] ?? 0 ) : 0;
		$has_emb_key = Settings::has_embedding_key();
		$provider    = Settings::saved_provider();
		$preset      = Settings::preset( $provider );
		$embeddings  = (array) ( $preset['embeddings'] ?? array() );
		$efb_health  = ( new EasyFormBuilderConnector() )->get_health();
		$efb_ready   = ! empty( $efb_health['available'] );
		$manager     = new ProviderManager();
		$configured  = $manager->is_configured();
		$endpoint    = (string) wp_parse_url( (string) $s['base_url'], PHP_URL_HOST );
		$search_gap  = self::idle_search_gap( $s );
		$emb_on      = ! empty( $s['embeddings_enabled'] ) && '' === $search_gap;
		$no_embeds   = Settings::lacks_embeddings( $provider ) && '' === trim( (string) ( $s['embedding_base_url'] ?? '' ) );
		$setup_url   = admin_url( 'admin.php?page=' . AdminMenu::SLUG_SETUP );
		$kb_url      = admin_url( 'admin.php?page=' . AdminMenu::SLUG_KB );
		$sections    = array(
			'sp-adv-connection' => __( 'Connection', 'whitestudio-ai-site-assistant' ),
			'sp-adv-search'     => __( 'Semantic search', 'whitestudio-ai-site-assistant' ),
			'sp-adv-voice'      => __( 'Voice', 'whitestudio-ai-site-assistant' ),
			'sp-adv-forms'      => __( 'Forms and delivery', 'whitestudio-ai-site-assistant' ),
			'sp-adv-public'     => __( 'Public site assistant', 'whitestudio-ai-site-assistant' ),
		);

		Ui::grad_defs();
		?>
		<div class="wrap sp-app" data-sp-settings data-sp-advanced-settings>
			<section class="sp-screen">
				<?php
				Ui::page_header(
					__( 'Advanced settings', 'whitestudio-ai-site-assistant' ),
					__( 'Search, voice, forms and the public assistant. The AI service itself is set up in Setup & Connection.', 'whitestudio-ai-site-assistant' ),
					array(
						'chip'   => ConnectionChip::derive(),
						'action' => array(
							'label' => __( 'Back to Setup', 'whitestudio-ai-site-assistant' ),
							'url'   => $setup_url,
						),
					)
				);
				?>
				<div class="sp-pagebody">

				<?php if ( $saved ) : ?>
					<?php Ui::alert( 'ok', 'check-circle', esc_html__( 'Settings saved.', 'whitestudio-ai-site-assistant' ) ); ?>
				<?php endif; ?>
				<?php $this->render_search_note(); ?>

				<div class="sp-adv">
					<nav class="sp-adv__nav" aria-labelledby="sp-adv-nav-title">
						<span class="sp-adv__nav-title" id="sp-adv-nav-title"><?php esc_html_e( 'On this page', 'whitestudio-ai-site-assistant' ); ?></span>
						<?php foreach ( $sections as $section_id => $section_label ) : ?>
							<a href="#<?php echo esc_attr( $section_id ); ?>"><?php echo esc_html( $section_label ); ?></a>
						<?php endforeach; ?>
					</nav>

					<form method="post" class="sp-adv__main" data-sp-advanced-form>
						<?php wp_nonce_field( 'wsaisa_settings_save', 'wsaisa_settings_nonce' ); ?>
						<input type="hidden" name="advanced_settings" value="1" />

						<section class="sp-wz-card" id="sp-adv-connection" aria-labelledby="sp-adv-connection-title">
							<div class="sp-wz-card__head sp-adv-connection__head">
								<h2 class="sp-wz-card__title" id="sp-adv-connection-title"><?php esc_html_e( 'Connection', 'whitestudio-ai-site-assistant' ); ?></h2>
								<span class="sp-adv-readonly" data-sp-adv-readonly><?php esc_html_e( 'Read-only', 'whitestudio-ai-site-assistant' ); ?></span>
								<a class="sp-adv-button" href="<?php echo esc_url( $setup_url ); ?>"><?php esc_html_e( 'Open the setup wizard', 'whitestudio-ai-site-assistant' ); ?></a>
							</div>
							<p class="sp-adv-lead"><?php esc_html_e( 'Your service, model and key are set in the setup wizard, where the connection is checked before it can be saved. They cannot be edited here.', 'whitestudio-ai-site-assistant' ); ?></p>
							<?php if ( ! $configured ) : ?>
								<p class="sp-adv-notice"><?php echo esc_html( $manager->missing_message() ); ?></p>
							<?php endif; ?>
							<dl class="sp-adv-facts">
								<div>
									<dt><?php esc_html_e( 'Service', 'whitestudio-ai-site-assistant' ); ?></dt>
									<dd><?php echo esc_html( '' !== $provider ? (string) $preset['label'] : '—' ); ?></dd>
								</div>
								<div>
									<dt><?php esc_html_e( 'Model', 'whitestudio-ai-site-assistant' ); ?></dt>
									<dd><bdi dir="ltr"><?php echo esc_html( '' !== (string) $s['model'] ? (string) $s['model'] : '—' ); ?></bdi></dd>
								</div>
								<div>
									<dt><?php esc_html_e( 'Endpoint', 'whitestudio-ai-site-assistant' ); ?></dt>
									<dd><bdi dir="ltr"><?php echo esc_html( '' !== $endpoint ? $endpoint : '—' ); ?></bdi></dd>
								</div>
								<div>
									<dt><?php esc_html_e( 'Key stored in', 'whitestudio-ai-site-assistant' ); ?></dt>
									<dd><?php echo esc_html( WpConnectors::get_key_source_label() ); ?></dd>
								</div>
								<div>
									<dt><?php esc_html_e( 'Temperature', 'whitestudio-ai-site-assistant' ); ?></dt>
									<dd><bdi dir="ltr"><?php echo esc_html( number_format_i18n( (float) $s['temperature'], 1 ) ); ?></bdi></dd>
								</div>
							</dl>
						</section>

						<section class="sp-wz-card" id="sp-adv-search" aria-labelledby="sp-adv-search-title">
							<div class="sp-wz-switch-row sp-adv-switch-head">
								<input type="hidden" name="embeddings_enabled" value="0" />
								<input type="checkbox" class="sp-wz-switch" id="sp-adv-embeddings" role="switch" name="embeddings_enabled" value="1" aria-describedby="sp-adv-search-text" data-sp-adv-toggle="search" <?php checked( $emb_on ); ?> <?php disabled( '' === $provider ); ?> />
								<div class="sp-wz-switch-row__body">
									<h2 class="sp-wz-card__title" id="sp-adv-search-title"><label for="sp-adv-embeddings"><?php esc_html_e( 'Semantic search', 'whitestudio-ai-site-assistant' ); ?></label></h2>
									<p class="sp-wz-switch-row__note" id="sp-adv-search-text"><?php esc_html_e( 'Finds answers by meaning, so a question in one language can match a page written in another. It needs a service with an embeddings endpoint.', 'whitestudio-ai-site-assistant' ); ?></p>
								</div>
							</div>
							<?php if ( $no_embeds ) : ?>
								<p class="sp-adv-notice" data-sp-adv-no-embeddings>
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: AI service name, such as DeepSeek. */
										__( '%s has no embeddings endpoint. Add a separate endpoint and key below (for example OpenAI), or keep this off to match on keywords.', 'whitestudio-ai-site-assistant' ),
										(string) ( $preset['label'] ?? $provider )
									)
								);
								?>
								</p>
							<?php elseif ( '' !== $search_gap ) : ?>
								<p class="sp-adv-notice" data-sp-adv-search-gap><?php echo esc_html( ProviderManager::semantic_search_message( $search_gap ) ); ?></p>
							<?php endif; ?>
							<div class="sp-wz-card__grid<?php echo $emb_on ? '' : ' is-muted'; ?>" data-sp-adv-fields="search">
								<label class="sp-wz-field">
									<span class="sp-wz-field__label"><?php esc_html_e( 'Embedding model', 'whitestudio-ai-site-assistant' ); ?></span>
									<input type="text" id="sp-embedding-model" name="embedding_model" class="sp-input sp-input--sm sp-mono" dir="ltr" maxlength="100" value="<?php echo esc_attr( (string) ( $s['embedding_model'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( (string) ( array_key_first( $embeddings ) ?? 'text-embedding-3-small' ) ); ?>" list="sp-embedding-models" />
									<datalist id="sp-embedding-models">
										<?php foreach ( $embeddings as $embedding_id => $embedding_label ) : ?>
											<option value="<?php echo esc_attr( (string) $embedding_id ); ?>"><?php echo esc_html( (string) $embedding_label ); ?></option>
										<?php endforeach; ?>
									</datalist>
								</label>
								<label class="sp-wz-field">
									<span class="sp-wz-field__label"><?php esc_html_e( 'Endpoint (optional)', 'whitestudio-ai-site-assistant' ); ?></span>
									<input type="url" name="embedding_base_url" class="sp-input sp-input--sm sp-mono" dir="ltr" value="<?php echo esc_attr( (string) ( $s['embedding_base_url'] ?? '' ) ); ?>" placeholder="https://api.openai.com/v1" />
									<span class="sp-wz-field__help"><?php esc_html_e( 'Leave blank to use the same endpoint as your AI service.', 'whitestudio-ai-site-assistant' ); ?></span>
								</label>
								<div class="sp-wz-field">
									<label class="sp-wz-field__label" for="sp-adv-embedding-key"><?php esc_html_e( 'Key (optional)', 'whitestudio-ai-site-assistant' ); ?></label>
									<input type="password" id="sp-adv-embedding-key" name="embedding_api_key" class="sp-input sp-input--sm" autocomplete="new-password" dir="ltr" placeholder="<?php echo $has_emb_key ? esc_attr__( 'Saved securely — enter a new key to replace it', 'whitestudio-ai-site-assistant' ) : ''; ?>" aria-describedby="sp-adv-embedding-key-help" />
									<span class="sp-wz-field__help" id="sp-adv-embedding-key-help"><?php esc_html_e( 'Leave blank to reuse your AI service key. It is sent only to your AI service: an endpoint at another address needs its own key.', 'whitestudio-ai-site-assistant' ); ?></span>
									<?php if ( Settings::embedding_key_stored() ) : ?>
										<?php if ( ! $has_emb_key ) : ?>
											<span class="sp-wz-field__help" data-sp-adv-idle-key>
												<?php
												/* translators: %s: host name, such as api.openai.com. */
												echo esc_html( sprintf( __( 'A key for %s is still saved here. It is not used with this endpoint.', 'whitestudio-ai-site-assistant' ), (string) Settings::get( 'embedding_key_host', '' ) ) );
												?>
											</span>
										<?php endif; ?>
										<label class="sp-adv-check">
											<input type="checkbox" name="clear_embedding_key" value="1" />
											<span><?php esc_html_e( 'Remove the saved embedding key', 'whitestudio-ai-site-assistant' ); ?></span>
										</label>
									<?php endif; ?>
								</div>
							</div>
							<p class="sp-wz-card__note">
								<?php
								printf(
									/* translators: 1: indexed items that have vectors, 2: all indexed items. */
									esc_html( _n( '%1$s of %2$s indexed item has vectors.', '%1$s of %2$s indexed items have vectors.', $kb_total, 'whitestudio-ai-site-assistant' ) ),
									esc_html( number_format_i18n( $embedded ) ),
									esc_html( number_format_i18n( $kb_total ) )
								);
								?>
								<?php esc_html_e( 'Re-index after turning this on to build the rest.', 'whitestudio-ai-site-assistant' ); ?>
								<a href="<?php echo esc_url( $kb_url ); ?>"><?php esc_html_e( 'Open Site Knowledge', 'whitestudio-ai-site-assistant' ); ?></a>
							</p>
						</section>

						<section class="sp-wz-card" id="sp-adv-voice" aria-labelledby="sp-adv-voice-title">
							<h2 class="sp-wz-card__title" id="sp-adv-voice-title"><?php esc_html_e( 'Voice', 'whitestudio-ai-site-assistant' ); ?></h2>
							<div class="sp-wz-card__grid">
								<label class="sp-wz-field">
									<span class="sp-wz-field__label"><?php esc_html_e( 'Speech-to-text model', 'whitestudio-ai-site-assistant' ); ?></span>
									<input type="text" name="voice_model" class="sp-input sp-input--sm sp-mono" dir="ltr" maxlength="100" value="<?php echo esc_attr( (string) $s['voice_model'] ); ?>" placeholder="whisper-1" />
									<span class="sp-wz-field__help"><?php esc_html_e( 'Audio is sent to your AI service only to transcribe it. AI Site Assistant does not store it.', 'whitestudio-ai-site-assistant' ); ?></span>
								</label>
								<div class="sp-wz-switch-row">
									<input type="hidden" name="voice_responses_enabled" value="0" />
									<input type="checkbox" class="sp-wz-switch" id="sp-adv-voice-aloud" role="switch" name="voice_responses_enabled" value="1" aria-describedby="sp-adv-voice-aloud-note" <?php checked( ! empty( $s['voice_responses_enabled'] ) ); ?> />
									<div class="sp-wz-switch-row__body">
										<label class="sp-wz-switch-row__title" for="sp-adv-voice-aloud"><?php esc_html_e( 'Read replies aloud', 'whitestudio-ai-site-assistant' ); ?></label>
										<p class="sp-wz-switch-row__note" id="sp-adv-voice-aloud-note">
											<?php esc_html_e( 'Uses the browser’s own voice in the Easy Form Builder assistant, where the browser supports it. The site assistant has its own setting.', 'whitestudio-ai-site-assistant' ); ?>
											<a href="<?php echo esc_url( AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_VOICE ) ); ?>"><?php esc_html_e( 'Open Answer Desk voice settings', 'whitestudio-ai-site-assistant' ); ?></a>
										</p>
									</div>
								</div>
							</div>
						</section>

						<section class="sp-wz-card" id="sp-adv-forms" aria-labelledby="sp-adv-forms-title">
							<h2 class="sp-wz-card__title" id="sp-adv-forms-title"><?php esc_html_e( 'Forms and delivery', 'whitestudio-ai-site-assistant' ); ?></h2>
							<div class="sp-adv-connectors">
								<div class="sp-adv-connector is-info">
									<div class="sp-adv-connector__head">
										<strong><?php esc_html_e( 'AI Site Assistant Forms', 'whitestudio-ai-site-assistant' ); ?></strong>
										<span><?php esc_html_e( 'Active', 'whitestudio-ai-site-assistant' ); ?></span>
									</div>
									<p><?php esc_html_e( 'Built in. Simple forms whose submissions are emailed to you.', 'whitestudio-ai-site-assistant' ); ?></p>
								</div>
								<div class="sp-adv-connector <?php echo $efb_ready ? 'is-ok' : 'is-warn'; ?>" data-sp-adv-efb="<?php echo $efb_ready ? 'active' : 'inactive'; ?>">
									<div class="sp-adv-connector__head">
										<strong>Easy Form Builder</strong>
										<span><?php echo esc_html( $efb_ready ? __( 'Active', 'whitestudio-ai-site-assistant' ) : __( 'Not active', 'whitestudio-ai-site-assistant' ) ); ?></span>
									</div>
									<p>
									<?php
									echo esc_html(
										$efb_ready
											? sprintf(
												/* translators: %s: Easy Form Builder version. */
												__( 'Version %s. Its forms open in its own editor.', 'whitestudio-ai-site-assistant' ),
												(string) ( $efb_health['version'] ?? '' )
											)
											: __( 'Install or activate Easy Form Builder 4.1 or newer for advanced fields, logic and multi-step forms.', 'whitestudio-ai-site-assistant' )
									);
									?>
									</p>
								</div>
							</div>
							<div class="sp-wz-card__grid">
								<label class="sp-wz-field">
									<span class="sp-wz-field__label"><?php esc_html_e( 'New forms start as', 'whitestudio-ai-site-assistant' ); ?></span>
									<select name="default_form_status" class="sp-select">
										<option value="draft" <?php selected( (string) $s['default_form_status'], 'draft' ); ?>><?php esc_html_e( 'Draft (recommended)', 'whitestudio-ai-site-assistant' ); ?></option>
										<option value="publish" <?php selected( (string) $s['default_form_status'], 'publish' ); ?>><?php esc_html_e( 'Publish immediately', 'whitestudio-ai-site-assistant' ); ?></option>
									</select>
									<span class="sp-wz-field__help"><?php esc_html_e( 'Publishing is a higher-risk action and always asks again.', 'whitestudio-ai-site-assistant' ); ?></span>
								</label>
								<label class="sp-wz-field">
									<span class="sp-wz-field__label"><?php esc_html_e( 'Send submissions to', 'whitestudio-ai-site-assistant' ); ?></span>
									<input type="email" id="sp-form-notification-email" name="form_notification_email" class="sp-input sp-input--sm" dir="ltr" value="<?php echo esc_attr( Settings::form_notification_email() ); ?>" />
									<span class="sp-wz-field__help"><?php esc_html_e( 'Submissions are delivered only to this address and are not saved in WordPress. Leave blank to use the site administration email.', 'whitestudio-ai-site-assistant' ); ?></span>
								</label>
							</div>
							<div class="sp-adv-delivery">
								<button type="button" id="sp-test-form-delivery" class="sp-btn sp-btn--ghost sp-btn--r8"><?php esc_html_e( 'Send a delivery test', 'whitestudio-ai-site-assistant' ); ?></button>
								<span id="sp-form-delivery-test-result" class="sp-status-text" role="status" aria-live="polite"></span>
							</div>
							<p class="sp-wz-card__note"><?php esc_html_e( 'The test goes to the saved address. Save first if you changed it.', 'whitestudio-ai-site-assistant' ); ?></p>
						</section>

						<section class="sp-wz-card" id="sp-adv-public" aria-labelledby="sp-adv-public-title">
							<div class="sp-wz-switch-row sp-adv-switch-head">
								<input type="hidden" name="public_assistant_enabled" value="0" />
								<input type="checkbox" class="sp-wz-switch" id="sp-adv-public-toggle" role="switch" name="public_assistant_enabled" value="1" aria-describedby="sp-adv-public-note" <?php checked( ! empty( $s['public_assistant_enabled'] ) ); ?> />
								<div class="sp-wz-switch-row__body">
									<h2 class="sp-wz-card__title" id="sp-adv-public-title"><label for="sp-adv-public-toggle"><?php esc_html_e( 'Public site assistant', 'whitestudio-ai-site-assistant' ); ?></label></h2>
									<p class="sp-wz-switch-row__note" id="sp-adv-public-note"><?php esc_html_e( 'The same switch as Answer Desk in Integrations. Visitors can only ask; the assistant never edits your site, and requests are rate-limited.', 'whitestudio-ai-site-assistant' ); ?></p>
								</div>
							</div>
						</section>

						<div class="sp-wz-actions">
							<button type="submit" class="sp-btn sp-btn--r8"><?php esc_html_e( 'Save changes', 'whitestudio-ai-site-assistant' ); ?></button>
						</div>

						<div class="sp-wz-savebar" data-sp-savebar hidden>
							<div class="sp-wz-savebar__inner" role="region" aria-label="<?php esc_attr_e( 'Unsaved changes', 'whitestudio-ai-site-assistant' ); ?>">
								<span class="sp-wz-savebar__dot" aria-hidden="true"></span>
								<span class="sp-wz-savebar__text"><?php esc_html_e( 'Unsaved changes on this page', 'whitestudio-ai-site-assistant' ); ?></span>
								<button type="button" class="sp-wz-savebar__discard" data-sp-discard><?php esc_html_e( 'Discard', 'whitestudio-ai-site-assistant' ); ?></button>
								<button type="submit" class="sp-wz-savebar__save"><?php esc_html_e( 'Save changes', 'whitestudio-ai-site-assistant' ); ?></button>
							</div>
						</div>
					</form>
				</div>
				</div>
			</section>
			<?php Ui::overlays(); ?>
		</div>
		<?php
		Ui::json_script(
			'sp-adv-i18n',
			array(
				'discardTitle' => __( 'Discard your changes?', 'whitestudio-ai-site-assistant' ),
				'discardBody'  => __( 'Advanced settings go back to their last saved values.', 'whitestudio-ai-site-assistant' ),
				'discardCta'   => __( 'Discard changes', 'whitestudio-ai-site-assistant' ),
			)
		);
	}

	/**
	 * The guided Setup & Connection surface from the canonical admin mockup.
	 *
	 * All panels stay in one form so changing a choice while moving backward
	 * never discards a value. JavaScript controls visibility; the form remains
	 * readable and has a complete server-side save contract.
	 */
	private function render_wizard(): void {
		$this->maybe_remove_key();
		$saved         = $this->maybe_save();
		$settings      = Settings::all();
		$presets       = Settings::presets();
		$provider      = Settings::saved_provider();
		$preset        = Settings::preset( $provider );
		$wp_connectors = WpConnectors::is_available();
		$key_mode      = (string) ( $settings['key_management'] ?? 'keyvault' );
		if ( ! $wp_connectors || 'wp_connectors' !== $key_mode ) {
			$key_mode = 'keyvault';
		}
		$wp_version    = (string) get_bloginfo( 'version' );
		$has_vault_key = Settings::has_api_key();
		$vault_key     = Settings::get_api_key();
		$vault_service = WpConnectors::service_of( $vault_key );
		if ( '' === $vault_service && '' !== $vault_key && WpConnectors::get_effective_api_key() === $vault_key ) {
			$vault_service = WpConnectors::service( $provider, (string) $settings['base_url'] );
		}
		$is_verified   = self::is_verified();
		$efb_ready     = ( new EasyFormBuilderConnector() )->is_available();
		$woo_available = WooCommerceConnector::is_active();
		$woo_settings  = (array) ( $settings['woocommerce'] ?? array() );
		$woo_enabled   = ! array_key_exists( 'enabled', $woo_settings ) || ! empty( $woo_settings['enabled'] );
		$saved_model   = (string) $settings['model'];
		$advanced_url  = admin_url( 'admin.php?page=' . AdminMenu::SLUG_SETTINGS );
		$budget        = ( new UsageTracker() )->get_budget();
		$cards         = $this->wizard_integrations( $settings, $efb_ready, $woo_available, $woo_enabled );
		$enabled_names = array();
		foreach ( $cards as $card ) {
			if ( ! empty( $card['on'] ) ) {
				$enabled_names[] = (string) $card['name'];
			}
		}
		$step_labels = array(
			__( 'Connection', 'whitestudio-ai-site-assistant' ),
			__( 'AI service', 'whitestudio-ai-site-assistant' ),
			__( 'Key & model', 'whitestudio-ai-site-assistant' ),
			__( 'Integrations', 'whitestudio-ai-site-assistant' ),
		);
		$temperature = (float) $settings['temperature'];
		$search_gap  = self::idle_search_gap( $settings );
		if ( in_array( $search_gap, array( 'provider', 'endpoint' ), true ) ) {
			// These two depend on the service chosen in this form; paintEmbeddings() in setup-wizard.js follows it.
			$search_gap = '';
		}

		Ui::grad_defs();
		?>
		<div
			class="wrap sp-app sp-app--tight sp-wizard"
			data-sp-setup-wizard
			data-saved="<?php echo $saved ? '1' : '0'; ?>"
			data-verified="<?php echo $is_verified ? '1' : '0'; ?>"
			data-wp-connectors="<?php echo $wp_connectors ? '1' : '0'; ?>"
			data-has-vault-key="<?php echo '' !== $vault_key ? '1' : '0'; ?>"
			data-vault-key-service="<?php echo esc_attr( $vault_service ); ?>"
			data-server-key-service="<?php echo esc_attr( WpConnectors::server_key_service() ); ?>"
			data-server-key="<?php echo esc_attr( self::server_key_cases( $provider, (string) $settings['base_url'] ) ); ?>"
			data-saved-provider="<?php echo esc_attr( $provider ); ?>"
			data-saved-base-url="<?php echo esc_attr( (string) $settings['base_url'] ); ?>"
			data-embedding-endpoint="<?php echo '' !== trim( (string) $settings['embedding_base_url'] ) ? '1' : '0'; ?>"
		>
			<hr class="wp-header-end" />
			<section class="sp-screen sp-wizard__frame">
				<header class="sp-wizard__head">
					<span class="sp-wizard__mark" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'shield-check', 21, '#fff', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
					<div class="sp-wizard__titles">
						<h1 class="sp-wizard__title"><?php esc_html_e( 'Set up AI Site Assistant', 'whitestudio-ai-site-assistant' ); ?></h1>
						<p class="sp-wizard__sub"><?php esc_html_e( 'Four short steps. Everything after this is optional.', 'whitestudio-ai-site-assistant' ); ?></p>
					</div>
					<div class="sp-wizard__counter" data-sp-setup-counter aria-live="polite">
						<?php
						/* translators: 1: current setup step, 2: number of setup steps. */
						echo esc_html( sprintf( __( 'Step %1$s of %2$s', 'whitestudio-ai-site-assistant' ), number_format_i18n( 1 ), number_format_i18n( 4 ) ) );
						?>
					</div>
				</header>

				<?php if ( '' !== $this->save_error ) : ?>
					<?php Ui::alert( 'err', 'alert-circle', $this->save_error ); ?>
				<?php endif; ?>
				<?php $this->render_search_note(); ?>
				<?php if ( 'connector_key' === ( new ProviderManager() )->missing() ) : ?>
					<?php Ui::alert( 'warn', 'warning', esc_html__( 'No key is saved in Settings → Connectors, so AI features are stopped. Save the key there and check the connection again, or let AI Site Assistant keep the key.', 'whitestudio-ai-site-assistant' ) ); ?>
				<?php endif; ?>
				<?php if ( ( new ProviderManager() )->has_lost_key() && 'connector_key' !== ( new ProviderManager() )->missing() ) : // That one has its own text above. ?>
					<?php Ui::alert( 'warn', 'warning', esc_html( ( new ProviderManager() )->missing_message() ) ); ?>
				<?php endif; ?>
				<?php if ( ! Settings::uses_wp_ai_client() && WpConnectors::has_server_key() && WpConnectors::is_connector_mode() && 'wordpress_connectors' === WpConnectors::get_effective_api_key_source() ) : ?>
					<?php Ui::alert( 'warn', 'warning', esc_html__( 'A WSAISA_API_KEY is set on your server, but AI still uses the key saved in Settings → Connectors. To use the key on your server, check the connection in step 3 and finish Setup.', 'whitestudio-ai-site-assistant' ) ); ?>
				<?php endif; ?>
				<?php if ( $this->key_removed ) : ?>
					<?php Ui::alert( 'ok', 'check-circle', esc_html__( 'The saved API key was removed.', 'whitestudio-ai-site-assistant' ) ); ?>
				<?php endif; ?>

				<form method="post" data-sp-setup-form novalidate>
					<?php wp_nonce_field( 'wsaisa_settings_save', 'wsaisa_settings_nonce' ); ?>
					<input type="hidden" name="setup_wizard" value="1" />

					<ol class="sp-wizard-steps" aria-label="<?php esc_attr_e( 'Setup progress', 'whitestudio-ai-site-assistant' ); ?>" data-sp-setup-progress>
						<?php foreach ( $step_labels as $index => $label ) : ?>
							<li class="sp-wizard-steps__item<?php echo 0 === $index ? ' is-current' : ''; ?>" data-sp-setup-progress-step="<?php echo esc_attr( (string) ( $index + 1 ) ); ?>">
								<span class="sp-wizard-steps__dot" aria-hidden="true">
									<span class="sp-wizard-steps__num"><?php echo esc_html( number_format_i18n( $index + 1 ) ); ?></span>
									<?php echo wp_kses( Ui::icon( 'tick', 13, 'currentColor', 3 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
								</span>
								<span class="sp-wizard-steps__label"><?php echo esc_html( $label ); ?></span>
								<?php if ( $index < 3 ) : ?>
									<span class="sp-wizard-steps__line" aria-hidden="true"></span>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>

					<section class="sp-wizard__panel" data-sp-setup-step="1" aria-labelledby="sp-setup-h1">
						<h2 class="sp-wizard__h2" id="sp-setup-h1"><?php esc_html_e( 'Where should your API key live?', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-wizard__lead"><?php esc_html_e( 'Both options keep the key on your own server. Pick the first one if you are not sure.', 'whitestudio-ai-site-assistant' ); ?></p>

						<div class="sp-wizard-choices" role="radiogroup" aria-labelledby="sp-setup-h1">
							<label class="sp-wizard-choice<?php echo 'keyvault' === $key_mode ? ' is-selected' : ''; ?>" data-sp-key-mode="keyvault">
								<input class="sp-sr" type="radio" name="key_management" value="keyvault" <?php checked( 'keyvault', $key_mode ); ?> />
								<span class="sp-wizard-choice__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'shield-key', 19, 'currentColor', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
								<span class="sp-wizard-choice__body">
									<span class="sp-wizard-choice__title-row">
										<span class="sp-wizard-choice__title"><?php esc_html_e( 'Managed by AI Site Assistant', 'whitestudio-ai-site-assistant' ); ?></span>
										<span class="sp-wizard-tag sp-wizard-tag--brand"><?php esc_html_e( 'Recommended', 'whitestudio-ai-site-assistant' ); ?></span>
									</span>
									<span class="sp-wizard-choice__desc"><?php esc_html_e( 'You paste an API key once. We encrypt it in your database and only this plugin can read it.', 'whitestudio-ai-site-assistant' ); ?></span>
									<span class="sp-wizard-choice__req is-ok">
										<?php echo wp_kses( Ui::icon( 'tick', 13, 'currentColor', 2.2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
										<?php
										/* translators: %s: minimum WordPress version. */
										echo esc_html( sprintf( __( 'Works on WordPress %s and up', 'whitestudio-ai-site-assistant' ), '6.2' ) );
										?>
									</span>
								</span>
								<span class="sp-wizard-radio" aria-hidden="true"></span>
							</label>

							<label class="sp-wizard-choice<?php echo 'wp_connectors' === $key_mode ? ' is-selected' : ''; ?><?php echo $wp_connectors ? '' : ' is-disabled'; ?>" data-sp-key-mode="wp_connectors">
								<input class="sp-sr" type="radio" name="key_management" value="wp_connectors" <?php checked( 'wp_connectors', $key_mode ); ?> <?php disabled( ! $wp_connectors ); ?> />
								<span class="sp-wizard-choice__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'connector', 19, 'currentColor', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
								<span class="sp-wizard-choice__body">
									<span class="sp-wizard-choice__title-row">
										<span class="sp-wizard-choice__title"><?php esc_html_e( 'WordPress Connector', 'whitestudio-ai-site-assistant' ); ?></span>
										<?php if ( $wp_connectors ) : ?>
											<span class="sp-wizard-tag"><?php esc_html_e( 'WP 7.0+', 'whitestudio-ai-site-assistant' ); ?></span>
										<?php endif; ?>
									</span>
									<span class="sp-wizard-choice__desc"><?php esc_html_e( 'The key lives in Settings → Connectors, where WordPress shares it with any plugin you allow.', 'whitestudio-ai-site-assistant' ); ?></span>
									<?php if ( ! $wp_connectors ) : ?>
										<span class="sp-wizard-choice__req is-warn">
											<?php echo wp_kses( Ui::icon( 'triangle', 13, 'currentColor', 2.2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
											<?php
											/* translators: %s: the WordPress version this site runs. */
											echo esc_html( sprintf( __( 'Needs WordPress 7.0 — this site runs %s', 'whitestudio-ai-site-assistant' ), $wp_version ) );
											?>
										</span>
									<?php elseif ( 'wordpress_connectors' === WpConnectors::get_api_key_source() ) : ?>
										<span class="sp-wizard-choice__req is-ok">
											<?php echo wp_kses( Ui::icon( 'tick', 13, 'currentColor', 2.2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
											<?php esc_html_e( 'A key is already saved in Settings → Connectors', 'whitestudio-ai-site-assistant' ); ?>
										</span>
									<?php else : ?>
										<span class="sp-wizard-choice__req is-ok">
											<?php echo wp_kses( Ui::icon( 'tick', 13, 'currentColor', 2.2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
											<?php
											/* translators: %s: the WordPress version this site runs. */
											echo esc_html( sprintf( __( 'Detected WordPress %s on this site', 'whitestudio-ai-site-assistant' ), $wp_version ) );
											?>
										</span>
									<?php endif; ?>
								</span>
								<span class="sp-wizard-radio" aria-hidden="true"></span>
							</label>
						</div>
						<?php if ( $wp_connectors ) : ?>
							<?php $server_note = WpConnectors::has_server_key(); // WordPress AI never uses that key; setup-wizard.js follows the chosen service. ?>
							<p class="sp-wizard__foot-note" data-sp-connector-note="<?php echo $server_note ? 'server' : ''; ?>" <?php echo 'wp_connectors' === $key_mode && ! ( $server_note && Settings::uses_wp_ai_client() ) ? '' : 'hidden'; ?>>
								<?php if ( $server_note ) : ?>
									<?php esc_html_e( 'A WSAISA_API_KEY is set on your server, so this choice uses it, and Settings → Connectors cannot change it. Check it in step 3.', 'whitestudio-ai-site-assistant' ); ?>
								<?php else : ?>
									<?php esc_html_e( 'Save the provider key in Settings → Connectors first, then come back and check it here.', 'whitestudio-ai-site-assistant' ); ?>
									<a href="<?php echo esc_url( admin_url( 'options-connectors.php' ) ); ?>"><?php esc_html_e( 'Open Connectors', 'whitestudio-ai-site-assistant' ); ?></a>
								<?php endif; ?>
							</p>
						<?php endif; ?>
					</section>

					<section class="sp-wizard__panel" data-sp-setup-step="2" aria-labelledby="sp-setup-h2" hidden>
						<h2 class="sp-wizard__h2" id="sp-setup-h2"><?php esc_html_e( 'Which AI service will you use?', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-wizard__lead"><?php esc_html_e( 'You need an account with one of them. Search by name, or pick a popular one below.', 'whitestudio-ai-site-assistant' ); ?></p>

						<label class="sp-wizard-search">
							<span class="sp-sr"><?php esc_html_e( 'Search AI services', 'whitestudio-ai-site-assistant' ); ?></span>
							<?php echo wp_kses( Ui::icon( 'magnify', 17, 'currentColor', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							<input
								type="search"
								id="sp-setup-provider-search"
								autocomplete="off"
								placeholder="<?php echo esc_attr( sprintf( /* translators: %s: number of AI services. */ __( 'Search %s services — OpenAI, Claude, Gemini, DeepSeek…', 'whitestudio-ai-site-assistant' ), number_format_i18n( count( $presets ) ) ) ); ?>"
							/>
						</label>

						<div class="sp-wizard-eyebrow" data-sp-provider-results aria-live="polite"><?php esc_html_e( 'Popular with WordPress sites', 'whitestudio-ai-site-assistant' ); ?></div>
						<input type="hidden" id="sp-provider" name="provider" value="<?php echo esc_attr( $provider ); ?>" />
						<div class="sp-wizard-providers" data-sp-provider-grid>
							<?php foreach ( $presets as $key => $entry ) : ?>
								<?php
								$key     = (string) $key;
								$popular = in_array( $key, self::POPULAR_PROVIDERS, true );
								$badge   = $this->provider_badge( $key );
								?>
								<button
									type="button"
									class="sp-wizard-provider<?php echo $provider === $key ? ' is-selected' : ''; ?>"
									data-sp-provider-card
									data-provider="<?php echo esc_attr( $key ); ?>"
									data-popular="<?php echo $popular ? '1' : '0'; ?>"
									aria-pressed="<?php echo $provider === $key ? 'true' : 'false'; ?>"
								>
									<span class="sp-wizard-provider__row">
										<span class="sp-wizard-provider__mark" aria-hidden="true"><?php echo wp_kses( BrandMarks::svg( $key, 17 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
										<span class="sp-wizard-provider__copy">
											<span class="sp-wizard-provider__name"><?php echo esc_html( (string) $entry['label'] ); ?></span>
											<span class="sp-wizard-provider__trait"><?php echo esc_html( $this->provider_trait( $key, $entry ) ); ?></span>
										</span>
										<span class="sp-wizard-provider__check" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'tick', 17, 'currentColor', 2.6 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
									</span>
									<?php if ( '' !== $badge ) : ?>
										<span class="sp-wizard-tag<?php echo 'openai' === $key ? ' sp-wizard-tag--ok' : ' sp-wizard-tag--brand'; ?>"><?php echo esc_html( $badge ); ?></span>
									<?php endif; ?>
								</button>
							<?php endforeach; ?>
						</div>

						<div class="sp-wizard-empty" data-sp-provider-empty hidden>
							<div class="sp-wizard-empty__title" data-sp-provider-empty-title></div>
							<p class="sp-wizard-empty__text"><?php esc_html_e( 'If it speaks the OpenAI API, add it as a custom endpoint.', 'whitestudio-ai-site-assistant' ); ?></p>
							<button type="button" class="sp-wizard-btn sp-wizard-btn--primary" data-sp-provider-custom><?php esc_html_e( 'Use a custom endpoint', 'whitestudio-ai-site-assistant' ); ?></button>
						</div>

						<button type="button" class="sp-wizard-link sp-wizard-expand" data-sp-provider-filter="all" aria-expanded="false">
							<?php echo wp_kses( Ui::icon( 'chev-down', 15, 'currentColor', 2.2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							<span data-sp-provider-toggle-label>
								<?php
								/* translators: %s: number of AI services. */
								echo esc_html( sprintf( __( 'See all %s services', 'whitestudio-ai-site-assistant' ), number_format_i18n( count( $presets ) ) ) );
								?>
							</span>
						</button>
					</section>

					<section class="sp-wizard__panel" data-sp-setup-step="3" aria-labelledby="sp-setup-h3" hidden>
						<h2 class="sp-wizard__h2" id="sp-setup-h3" data-sp-setup-key-heading><?php esc_html_e( 'Connect your key', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-wizard__lead" data-sp-setup-key-lead></p>

						<div class="sp-wizard-card sp-wizard-key">
							<div class="sp-wizard-key__label-row" data-sp-setup-key-field>
								<label class="sp-wizard-label" for="sp-api-key"><?php esc_html_e( 'API key', 'whitestudio-ai-site-assistant' ); ?></label>
								<a class="sp-wizard-key__get" id="sp-key-link" href="<?php echo esc_url( (string) $preset['key_url'] ); ?>" target="_blank" rel="noopener noreferrer" <?php echo '' === (string) $preset['key_url'] ? 'hidden' : ''; ?>>
									<?php esc_html_e( 'Get a key', 'whitestudio-ai-site-assistant' ); ?>
									<?php echo wp_kses( Ui::icon( 'external', 12, 'currentColor', 2.4 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
									<span class="sp-sr"><?php esc_html_e( '(opens in a new tab)', 'whitestudio-ai-site-assistant' ); ?></span>
								</a>
							</div>
							<div class="sp-wizard-key__row">
								<input type="password" id="sp-api-key" data-sp-setup-key-field name="api_key" class="sp-wizard-input sp-mono" autocomplete="off" spellcheck="false" dir="ltr" aria-describedby="sp-setup-key-hint" />
								<button type="button" class="sp-wizard-btn sp-wizard-btn--primary sp-wizard-check" id="sp-test" data-sp-setup-test>
									<span class="sp-wizard-check__spin" aria-hidden="true"></span>
									<span data-sp-setup-test-label><?php esc_html_e( 'Check connection', 'whitestudio-ai-site-assistant' ); ?></span>
								</button>
							</div>
							<p class="sp-wizard-hint" id="sp-setup-key-hint" data-sp-setup-key-source><?php esc_html_e( 'Nothing is saved until the check passes.', 'whitestudio-ai-site-assistant' ); ?></p>
							<?php if ( $has_vault_key ) : ?>
								<?php // A form of its own below: removing a key must not depend on a passing connection check. ?>
								<button type="submit" form="sp-setup-remove-key" class="sp-wizard-link"><?php esc_html_e( 'Remove the saved vault key', 'whitestudio-ai-site-assistant' ); ?></button>
							<?php endif; ?>

							<div class="sp-wizard-endpoint" data-sp-setup-endpoint>
								<label class="sp-wizard-label" for="sp-base-url"><?php esc_html_e( 'API base URL', 'whitestudio-ai-site-assistant' ); ?></label>
								<input type="url" id="sp-base-url" name="base_url" class="sp-wizard-input sp-mono" dir="ltr" value="<?php echo esc_attr( (string) $settings['base_url'] ); ?>" placeholder="https://api.example.com/v1" />
								<p class="sp-wizard-hint"><?php esc_html_e( 'Paste the base URL only, up to /v1 — not the full path and not a trailing slash.', 'whitestudio-ai-site-assistant' ); ?></p>
							</div>
							<button type="button" class="sp-wizard-link" data-sp-setup-endpoint-toggle aria-expanded="false"><?php esc_html_e( 'Change the endpoint', 'whitestudio-ai-site-assistant' ); ?></button>
						</div>

						<div class="sp-wizard-result sp-testbox" id="sp-setup-testbox" data-sp-setup-testbox <?php echo $is_verified ? '' : 'hidden'; ?>>
							<span class="sp-wizard-result__icon" id="sp-setup-testmark" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'tick', 17, 'currentColor', 2.2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
							<div class="sp-wizard-result__body">
								<div class="sp-wizard-result__title" id="sp-setup-testtitle"><?php echo $is_verified ? esc_html__( 'Previously verified', 'whitestudio-ai-site-assistant' ) : ''; ?></div>
								<p class="sp-wizard-result__text" id="sp-setup-testbody"><?php echo $is_verified ? esc_html__( 'The saved provider passed a previous connection check. Changing these values requires another test.', 'whitestudio-ai-site-assistant' ) : ''; ?></p>
								<ul class="sp-wizard-checklist" data-sp-setup-checklist hidden>
									<li data-stage="reach"><span class="sp-wizard-checklist__icon" aria-hidden="true"></span><span data-stage-label><?php esc_html_e( 'Reaching the provider', 'whitestudio-ai-site-assistant' ); ?></span></li>
									<li data-stage="key"><span class="sp-wizard-checklist__icon" aria-hidden="true"></span><span data-stage-label><?php esc_html_e( 'Checking the key', 'whitestudio-ai-site-assistant' ); ?></span></li>
									<li data-stage="test"><span class="sp-wizard-checklist__icon" aria-hidden="true"></span><span data-stage-label><?php esc_html_e( 'Sending a one-word test', 'whitestudio-ai-site-assistant' ); ?></span></li>
									<li data-stage="models"><span class="sp-wizard-checklist__icon" aria-hidden="true"></span><span data-stage-label><?php esc_html_e( 'Listing available models', 'whitestudio-ai-site-assistant' ); ?></span></li>
								</ul>
								<div class="sp-wizard-fix" data-sp-setup-fix hidden>
									<div class="sp-wizard-fix__label"><?php esc_html_e( 'How to fix it', 'whitestudio-ai-site-assistant' ); ?></div>
									<div class="sp-wizard-fix__text" data-sp-setup-fix-text></div>
								</div>
								<div class="sp-wizard-result__actions" data-sp-setup-actions></div>
								<div class="sp-wizard-result__meta" id="sp-setup-testmeta"></div>
							</div>
						</div>
						<span id="sp-test-result" class="sp-sr" role="status" aria-live="polite"></span>

						<div class="sp-wizard-card sp-wizard-models" data-sp-setup-models>
							<div class="sp-wizard-models__head">
								<div>
									<div class="sp-wizard-models__title"><?php esc_html_e( 'Model', 'whitestudio-ai-site-assistant' ); ?></div>
									<div class="sp-wizard-models__sub" id="sp-models-status" aria-live="polite"></div>
								</div>
								<span class="sp-wizard-pill" data-sp-model-chosen hidden><?php esc_html_e( 'Chosen for you', 'whitestudio-ai-site-assistant' ); ?></span>
							</div>
							<div class="sp-wizard-models__list" id="sp-model-select" data-sp-model-list role="radiogroup" aria-label="<?php esc_attr_e( 'Model', 'whitestudio-ai-site-assistant' ); ?>"></div>
							<button type="button" class="sp-wizard-models__more" data-sp-model-more hidden></button>
							<div class="sp-wizard-models__custom">
								<label class="sp-wizard-label" for="sp-model"><?php esc_html_e( 'Model name', 'whitestudio-ai-site-assistant' ); ?></label>
								<div class="sp-wizard-key__row">
									<input type="text" id="sp-model" name="model" class="sp-wizard-input sp-mono" dir="ltr" spellcheck="false" value="<?php echo esc_attr( $saved_model ); ?>" />
									<button type="button" id="sp-refresh-models" class="sp-wizard-btn sp-wizard-btn--ghost"><?php echo wp_kses( Ui::icon( 'refresh', 14, 'currentColor', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?><span><?php esc_html_e( 'Refresh from provider', 'whitestudio-ai-site-assistant' ); ?></span></button>
								</div>
							</div>
						</div>

						<div class="sp-wizard-card sp-wizard-accordion">
							<button type="button" class="sp-wizard-accordion__toggle" data-sp-accordion aria-expanded="false" aria-controls="sp-setup-advanced-3">
								<?php echo wp_kses( Ui::icon( 'sliders', 16, '#5b5e7d', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
								<span class="sp-wizard-accordion__title"><?php esc_html_e( 'Advanced', 'whitestudio-ai-site-assistant' ); ?></span>
								<span class="sp-wizard-accordion__meta"><?php esc_html_e( 'Temperature, semantic search', 'whitestudio-ai-site-assistant' ); ?></span>
								<span class="sp-wizard-accordion__chev" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'chev-down', 16, '#5b5e7d', 2.2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
							</button>
							<div class="sp-wizard-accordion__body" id="sp-setup-advanced-3" hidden>
								<div class="sp-wizard-adv-grid">
									<div>
										<div class="sp-wizard-adv-label">
											<label for="sp-temperature"><?php esc_html_e( 'Temperature', 'whitestudio-ai-site-assistant' ); ?></label>
											<output class="sp-mono" for="sp-temperature" data-sp-temperature-value><?php echo esc_html( number_format_i18n( $temperature, 2 ) ); ?></output>
										</div>
										<input type="range" id="sp-temperature" name="temperature" min="0" max="1" step="0.05" value="<?php echo esc_attr( (string) $temperature ); ?>" class="sp-wizard-range" />
										<div class="sp-wizard-range__ends"><span><?php esc_html_e( 'Predictable', 'whitestudio-ai-site-assistant' ); ?></span><span><?php esc_html_e( 'Creative', 'whitestudio-ai-site-assistant' ); ?></span></div>
										<p class="sp-wizard-hint" data-sp-temperature-note></p>
									</div>
								</div>
								<div class="sp-wizard-adv-row">
									<label class="sp-wizard-switch">
										<input type="hidden" name="embeddings_enabled" value="0" />
										<input type="checkbox" role="switch" name="embeddings_enabled" value="1" data-sp-embeddings <?php checked( ! empty( $settings['embeddings_enabled'] ) && '' === $search_gap ); ?> />
										<span class="sp-wizard-switch__track" aria-hidden="true"></span>
										<span class="sp-wizard-switch__copy">
											<span class="sp-wizard-switch__title"><?php esc_html_e( 'Semantic search', 'whitestudio-ai-site-assistant' ); ?></span>
											<span class="sp-wizard-switch__desc"><?php esc_html_e( 'Ranks your content by meaning instead of matching words. Needs a provider with an embeddings endpoint.', 'whitestudio-ai-site-assistant' ); ?></span>
										</span>
									</label>
									<div class="sp-wizard-warn" data-sp-embeddings-warning hidden></div>
									<?php if ( '' !== $search_gap ) : ?>
										<div class="sp-wizard-warn" data-sp-search-gap><?php echo esc_html( ProviderManager::semantic_search_message( $search_gap ) ); ?></div>
									<?php endif; ?>
								</div>
								<p class="sp-wizard-hint sp-wizard-adv-more">
									<?php esc_html_e( 'Embedding provider, voice model and form delivery live in the full settings.', 'whitestudio-ai-site-assistant' ); ?>
									<a href="<?php echo esc_url( $advanced_url ); ?>"><?php esc_html_e( 'Open advanced settings', 'whitestudio-ai-site-assistant' ); ?></a>
								</p>
							</div>
						</div>
					</section>

					<section class="sp-wizard__panel" data-sp-setup-step="4" aria-labelledby="sp-setup-h4" hidden>
						<h2 class="sp-wizard__h2" id="sp-setup-h4"><?php esc_html_e( 'Turn on what you need', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-wizard__lead"><?php esc_html_e( 'We checked your site and pre-selected what fits. Change any of it later.', 'whitestudio-ai-site-assistant' ); ?></p>

						<div class="sp-wizard-integrations" data-sp-setup-integrations>
							<?php foreach ( $cards as $card ) : ?>
								<?php $this->render_wizard_integration( $card ); ?>
							<?php endforeach; ?>
						</div>

						<div class="sp-wizard-card sp-wizard-accordion">
							<button type="button" class="sp-wizard-accordion__toggle" data-sp-accordion aria-expanded="false" aria-controls="sp-setup-advanced-4">
								<?php echo wp_kses( Ui::icon( 'cog', 16, '#5b5e7d', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
								<span class="sp-wizard-accordion__title"><?php esc_html_e( 'Advanced', 'whitestudio-ai-site-assistant' ); ?></span>
								<span class="sp-wizard-accordion__meta"><?php esc_html_e( 'Approval of AI changes, monthly token budget', 'whitestudio-ai-site-assistant' ); ?></span>
								<span class="sp-wizard-accordion__chev" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'chev-down', 16, '#5b5e7d', 2.2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
							</button>
							<div class="sp-wizard-accordion__body sp-wizard-guards" id="sp-setup-advanced-4" hidden>
								<div class="sp-wizard-guard" data-sp-guard="approval">
									<span class="sp-wizard-guard__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'shield', 16, '#202a8d', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
									<div>
										<div class="sp-wizard-switch__title"><?php esc_html_e( 'You approve every change', 'whitestudio-ai-site-assistant' ); ?></div>
										<p class="sp-wizard-switch__desc"><?php esc_html_e( 'Every AI change is shown to you as a preview and runs only after you approve it.', 'whitestudio-ai-site-assistant' ); ?></p>
									</div>
								</div>
								<div class="sp-wizard-guard" data-sp-guard="budget">
									<span class="sp-wizard-guard__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'chart', 16, '#202a8d', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
									<div>
										<div class="sp-wizard-switch__title">
											<?php esc_html_e( 'Monthly token budget', 'whitestudio-ai-site-assistant' ); ?>
											<span class="sp-wizard-guard__state" data-sp-guard-state>
												<?php
												echo esc_html(
													$budget > 0
														/* translators: %s: monthly token budget. */
														? sprintf( __( 'Set: %s tokens a month', 'whitestudio-ai-site-assistant' ), number_format_i18n( $budget ) )
														: __( 'Off', 'whitestudio-ai-site-assistant' )
												);
												?>
											</span>
										</div>
										<p class="sp-wizard-switch__desc">
											<?php
											if ( $budget > 0 ) {
												/* translators: %s: monthly token budget. */
												echo esc_html( sprintf( __( 'AI features pause once this month passes %s tokens.', 'whitestudio-ai-site-assistant' ), number_format_i18n( $budget ) ) );
											} else {
												esc_html_e( 'Optional. With no budget set, AI features keep running all month.', 'whitestudio-ai-site-assistant' );
											}
											?>
											<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG_USAGE ) ); ?>"><?php esc_html_e( 'Set it in Usage & Cost', 'whitestudio-ai-site-assistant' ); ?></a>
										</p>
									</div>
								</div>
							</div>
						</div>
					</section>

					<section class="sp-wizard-done" data-sp-setup-complete hidden>
						<span class="sp-wizard-done__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'tick', 26, 'currentColor', 2.4 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
						<h2 class="sp-wizard-done__title"><?php esc_html_e( 'AI Site Assistant is live', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-wizard-done__text">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: AI provider label, 2: model ID, 3: number of enabled features, 4: comma-separated feature names. */
									_n( '%1$s is connected on %2$s. %3$s feature is on: %4$s.', '%1$s is connected on %2$s. %3$s features are on: %4$s.', count( $enabled_names ), 'whitestudio-ai-site-assistant' ),
									(string) $preset['label'],
									'' !== $saved_model ? $saved_model : __( 'the recommended model', 'whitestudio-ai-site-assistant' ),
									number_format_i18n( count( $enabled_names ) ),
									implode( wp_get_list_item_separator(), $enabled_names )
								)
							);
							?>
						</p>
						<div class="sp-wizard-done__actions">
							<a class="sp-wizard-btn sp-wizard-btn--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG_HOME ) ); ?>"><?php esc_html_e( 'Open the dashboard', 'whitestudio-ai-site-assistant' ); ?></a>
							<a class="sp-wizard-btn sp-wizard-btn--outline" href="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG_INTEGRATIONS ) ); ?>"><?php esc_html_e( 'Review integrations', 'whitestudio-ai-site-assistant' ); ?></a>
						</div>
					</section>

					<footer class="sp-wizard__footer" data-sp-setup-footer>
						<button type="button" class="sp-wizard-btn sp-wizard-btn--ghost sp-wizard__back" data-sp-setup-back hidden>
							<?php echo wp_kses( Ui::icon( 'chev-left', 15, 'currentColor', 2.4 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							<span><?php esc_html_e( 'Back', 'whitestudio-ai-site-assistant' ); ?></span>
						</button>
						<div class="sp-wizard__footer-end">
							<span class="sp-wizard__note" data-sp-setup-block-note role="status" aria-live="polite"></span>
							<button type="button" class="sp-wizard-btn sp-wizard-btn--primary sp-wizard__next" data-sp-setup-next>
								<span><?php esc_html_e( 'Next', 'whitestudio-ai-site-assistant' ); ?></span>
								<?php echo wp_kses( Ui::icon( 'chev-right', 15, 'currentColor', 2.4 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							</button>
							<button type="submit" class="sp-wizard-btn sp-wizard-btn--primary sp-wizard__next" data-sp-setup-save hidden>
								<span><?php esc_html_e( 'Finish setup', 'whitestudio-ai-site-assistant' ); ?></span>
								<?php echo wp_kses( Ui::icon( 'chev-right', 15, 'currentColor', 2.4 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							</button>
						</div>
					</footer>
				</form>
				<?php if ( $has_vault_key ) : ?>
					<form method="post" id="sp-setup-remove-key">
						<?php wp_nonce_field( 'wsaisa_remove_key', 'wsaisa_remove_key_nonce', false ); ?>
					</form>
				<?php endif; ?>
			</section>
			<?php Ui::overlays(); ?>
		</div>
		<?php
		Ui::json_script( 'sp-provider-catalog', $this->catalog() );
	}

	/**
	 * When a blank key field means the key set on the server, as `<storage>:<saved or other endpoint>` words.
	 * setup-wizard.js then says so before anything is sent.
	 */
	private static function server_key_cases( string $provider, string $base_url ): string {
		$cases = array();
		foreach ( array( 'keyvault', 'wp_connectors' ) as $mode ) {
			if ( WpConnectors::uses_server_key( $provider, $base_url, $mode ) ) {
				$cases[] = $mode . ':saved';
			}
			if ( WpConnectors::uses_server_key( '-', '', $mode ) ) {
				$cases[] = $mode . ':other';
			}
		}

		return implode( ' ', $cases );
	}

	private function render_search_note(): void {
		if ( '' !== $this->search_note ) {
			Ui::alert( 'warn', 'warning', esc_html( $this->search_note ) );
		}
	}

	/**
	 * Why the semantic search switch is stored as on but nothing is searched, as an earlier version could save it;
	 * empty when it works or is off.
	 *
	 * @param array<string, mixed> $settings
	 */
	private static function idle_search_gap( array $settings ): string {
		return empty( $settings['embeddings_enabled'] ) ? '' : Settings::semantic_search_gap( $settings, Settings::has_embedding_key() );
	}

	/**
	 * Turns semantic search off again when it cannot work with the saved settings, and says why:
	 * a switch that stays on would claim a search that never happens.
	 */
	private function refuse_idle_semantic_search(): void {
		$gap = self::idle_search_gap( Settings::all() );
		if ( '' === $gap ) {
			return;
		}
		Settings::update( array( 'embeddings_enabled' => false ) );
		$this->search_note = ProviderManager::semantic_search_message( $gap );
	}

	/**
	 * Step 4 cards in mockup order. Each switch writes the same setting the
	 * Integrations screen toggles, so the two screens can never disagree.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<int, array<string, mixed>>
	 */
	private function wizard_integrations( array $settings, bool $efb_ready, bool $woo_available, bool $woo_enabled ): array {
		$widget = (array) ( $settings['widget'] ?? array() );

		return array(
			array(
				'id'   => 'site-knowledge',
				'name' => __( 'Site Knowledge', 'whitestudio-ai-site-assistant' ),
				'icon' => 'book-open',
				'desc' => __( 'Keeps answers grounded in your published site content and its cited sources.', 'whitestudio-ai-site-assistant' ),
				'core' => true,
				'on'   => true,
				'sub'  => array(
					'name'  => 'kb_auto_index',
					'label' => __( 'Re-read content automatically when it is published', 'whitestudio-ai-site-assistant' ),
					'on'    => ! empty( $settings['kb_auto_index'] ),
				),
			),
			array(
				'id'    => 'answer-desk',
				'name'  => __( 'Answer Desk', 'whitestudio-ai-site-assistant' ),
				'icon'  => 'bubble',
				'desc'  => __( 'Lets visitors ask grounded questions through the read-only public assistant.', 'whitestudio-ai-site-assistant' ),
				'field' => 'public_assistant_enabled',
				'on'    => ! empty( $settings['public_assistant_enabled'] ),
				'sub'   => array(
					'name'  => 'widget[enabled]',
					'label' => __( 'Show the chat launcher to visitors', 'whitestudio-ai-site-assistant' ),
					'on'    => ! empty( $widget['enabled'] ),
				),
			),
			array(
				'id'       => 'store-copilot',
				'name'     => __( 'Store Assistant', 'whitestudio-ai-site-assistant' ),
				'icon'     => 'cart-mock',
				'desc'     => $woo_available
					? __( 'Creates reviewed simple-product drafts and shows store insights and recent orders.', 'whitestudio-ai-site-assistant' )
					: __( 'WooCommerce must be installed and active before Store Assistant can be used.', 'whitestudio-ai-site-assistant' ),
				'field'    => 'woocommerce[enabled]',
				'on'       => $woo_available && $woo_enabled,
				'requires' => $woo_available ? '' : 'WooCommerce',
				'install'  => admin_url( 'plugin-install.php?s=woocommerce&tab=search&type=term' ),
			),
			array(
				'id'    => 'form-composer',
				'name'  => __( 'Form Studio', 'whitestudio-ai-site-assistant' ),
				'icon'  => 'form-lines',
				'desc'  => __( 'Creates reviewable native forms with email-only delivery and server-side validation.', 'whitestudio-ai-site-assistant' ),
				'field' => 'form_composer_enabled',
				'on'    => ! empty( $settings['form_composer_enabled'] ),
			),
			array(
				'id'       => 'efb-copilot',
				'name'     => __( 'Easy Form Builder Assistant', 'whitestudio-ai-site-assistant' ),
				'icon'     => 'layers',
				'desc'     => $efb_ready
					? __( 'Adds an approved AI helper to a compatible Easy Form Builder editor.', 'whitestudio-ai-site-assistant' )
					: __( 'A compatible Easy Form Builder installation is required before this helper can run.', 'whitestudio-ai-site-assistant' ),
				'field'    => 'efb_copilot_enabled',
				'on'       => $efb_ready && ! empty( $settings['efb_copilot_enabled'] ),
				'requires' => $efb_ready ? '' : 'Easy Form Builder',
				'install'  => admin_url( 'plugin-install.php?s=easy+form+builder&tab=search&type=term' ),
			),
			array(
				'id'    => 'content-studio',
				'name'  => __( 'Content Studio', 'whitestudio-ai-site-assistant' ),
				'icon'  => 'pencil',
				'desc'  => __( 'Creates reviewable WordPress page and post drafts; publishing always stays with you.', 'whitestudio-ai-site-assistant' ),
				'field' => 'content_studio_enabled',
				'on'    => ! empty( $settings['content_studio_enabled'] ),
			),
		);
	}

	/**
	 * @param array<string, mixed> $card One entry from wizard_integrations().
	 */
	private function render_wizard_integration( array $card ): void {
		$core     = ! empty( $card['core'] );
		$requires = (string) ( $card['requires'] ?? '' );
		$on       = ! empty( $card['on'] );
		$id       = (string) $card['id'];
		// WordPress answers a person who may not install plugins with an error page.
		$can_activate = Ui::can_activate( $requires );
		$can_install  = ! $can_activate && current_user_can( 'install_plugins' );
		if ( $core ) {
			$state = __( 'Always on', 'whitestudio-ai-site-assistant' );
		} elseif ( '' !== $requires ) {
			/* translators: %s: required plugin name. */
			$state = sprintf( __( 'Needs %s', 'whitestudio-ai-site-assistant' ), $requires );
		} else {
			$state = $on ? __( 'On', 'whitestudio-ai-site-assistant' ) : __( 'Off', 'whitestudio-ai-site-assistant' );
		}
		$tone = $core ? 'neutral' : ( '' !== $requires ? 'warn' : ( $on ? 'ok' : 'neutral' ) );
		?>
		<div class="sp-wizard-integration<?php echo $on ? ' is-on' : ''; ?>" data-sp-setup-integration="<?php echo esc_attr( $id ); ?>">
			<span class="sp-wizard-integration__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( (string) $card['icon'], 18, 'currentColor', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
			<div class="sp-wizard-integration__body">
				<div class="sp-wizard-choice__title-row">
					<span class="sp-wizard-integration__name" id="sp-setup-int-<?php echo esc_attr( $id ); ?>"><?php echo esc_html( (string) $card['name'] ); ?></span>
					<span class="sp-wizard-tag sp-wizard-tag--<?php echo esc_attr( $tone ); ?>" data-sp-integration-state><?php echo esc_html( $state ); ?></span>
				</div>
				<p class="sp-wizard-integration__desc"><?php echo esc_html( (string) $card['desc'] ); ?></p>
				<?php if ( '' !== $requires ) : ?>
					<div class="sp-wizard-choice__req is-warn">
						<?php echo wp_kses( Ui::icon( 'triangle', 13, 'currentColor', 2.2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
						<?php
						/* translators: %s: required plugin name. */
						echo esc_html( sprintf( __( '%s is not active on this site', 'whitestudio-ai-site-assistant' ), $requires ) . ( $can_install || $can_activate ? '' : '. ' . Ui::plugin_manager_note( $requires ) ) );
						?>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $card['sub'] ) && ( $core || $on || '' === $requires ) ) : ?>
					<?php $sub = (array) $card['sub']; ?>
					<label class="sp-wizard-switch sp-wizard-switch--sub">
						<input type="hidden" name="<?php echo esc_attr( (string) $sub['name'] ); ?>" value="0" />
						<input type="checkbox" role="switch" name="<?php echo esc_attr( (string) $sub['name'] ); ?>" value="1" <?php checked( ! empty( $sub['on'] ) ); ?> />
						<span class="sp-wizard-switch__track sp-wizard-switch__track--sm" aria-hidden="true"></span>
						<span class="sp-wizard-switch__desc"><?php echo esc_html( (string) $sub['label'] ); ?></span>
					</label>
				<?php endif; ?>
			</div>
			<?php if ( $can_activate ) : ?>
				<a class="sp-wizard-btn sp-wizard-btn--outline sp-wizard-btn--sm" href="<?php echo esc_url( admin_url( 'plugins.php?s=' . rawurlencode( strtolower( $requires ) ) ) ); ?>">
					<?php
					/* translators: %s: required plugin name. */
					echo esc_html( sprintf( __( 'Activate %s', 'whitestudio-ai-site-assistant' ), $requires ) );
					?>
				</a>
			<?php elseif ( '' !== $requires && $can_install ) : ?>
				<a class="sp-wizard-btn sp-wizard-btn--outline sp-wizard-btn--sm" href="<?php echo esc_url( (string) $card['install'] ); ?>">
					<?php
					/* translators: %s: required plugin name. */
					echo esc_html( sprintf( __( 'Install %s', 'whitestudio-ai-site-assistant' ), $requires ) );
					?>
				</a>
			<?php elseif ( ! $core && '' === $requires ) : ?>
				<label class="sp-wizard-switch sp-wizard-switch--main">
					<input type="hidden" name="<?php echo esc_attr( (string) $card['field'] ); ?>" value="0" />
					<input type="checkbox" role="switch" name="<?php echo esc_attr( (string) $card['field'] ); ?>" value="1" aria-labelledby="sp-setup-int-<?php echo esc_attr( $id ); ?>" data-sp-integration-switch <?php checked( $on ); ?> />
					<span class="sp-wizard-switch__track" aria-hidden="true"></span>
				</label>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The provider catalogue the Settings script drives its dropdowns from.
	 *
	 * @return array<string, mixed>
	 */
	private function catalog(): array {
		$catalog = array();

		foreach ( Settings::presets() as $key => $preset ) {
			$key             = (string) $key;
			$host            = wp_parse_url( (string) $preset['base_url'], PHP_URL_HOST );
			$catalog[ $key ] = array(
				'label'      => (string) $preset['label'],
				'baseUrl'    => (string) $preset['base_url'],
				'host'       => is_string( $host ) ? $host : '',
				'model'      => (string) $preset['model'],
				'keyUrl'     => (string) $preset['key_url'],
				'keyPrefix'  => self::KEY_PREFIXES[ $key ] ?? '',
				'api'        => (string) $preset['api'],
				'group'      => (string) $preset['group'],
				'note'       => (string) $preset['note'],
				'models'     => (array) $preset['models'],
				'embeddings' => (array) $preset['embeddings'],
				'noEmbeds'   => Settings::lacks_embeddings( $key ),
				'popular'    => in_array( $key, self::POPULAR_PROVIDERS, true ),
			);
		}

		return array(
			'providers' => $catalog,
			'total'     => count( $catalog ),
			'i18n'      => $this->wizard_strings(),
		);
	}

	/**
	 * Every string the Setup script shows. Kept server-side so the wizard is
	 * translated with the rest of the plugin.
	 *
	 * @return array<string, string>
	 */
	private function wizard_strings(): array {
		return array(
			'other'                 => __( 'Other — type a model name', 'whitestudio-ai-site-assistant' ),
			'keyLink'               => __( 'Get a key', 'whitestudio-ai-site-assistant' ),
			'loading'               => __( 'Loading models…', 'whitestudio-ai-site-assistant' ),
			'saved'                 => __( 'Saved model', 'whitestudio-ai-site-assistant' ),
			'removeKeyTitle'        => __( 'Remove the saved API key?', 'whitestudio-ai-site-assistant' ),
			'removeKeyBody'         => self::uses_vault_key()
				? __( 'AI features stop until you connect a key again.', 'whitestudio-ai-site-assistant' )
				: __( 'Your AI connection does not use this key, so it keeps working.', 'whitestudio-ai-site-assistant' ),
			'removeKeyCta'          => __( 'Remove key', 'whitestudio-ai-site-assistant' ),
			'endpoint'              => 'anthropic' === Settings::provider_api() ? 'messages' : 'chat/completions',
			/* translators: {step}: current step number. */
			'stepOf'                => __( 'Step {step} of 4', 'whitestudio-ai-site-assistant' ),
			'done'                  => __( 'Done', 'whitestudio-ai-site-assistant' ),
			'pickStorage'           => __( 'Pick one to continue', 'whitestudio-ai-site-assistant' ),
			'pickService'           => __( 'Pick a service to continue', 'whitestudio-ai-site-assistant' ),
			'needKey'               => __( 'Connect a working key to continue', 'whitestudio-ai-site-assistant' ),
			'needModel'             => __( 'Choose a model to continue', 'whitestudio-ai-site-assistant' ),
			'needRecheck'           => __( 'Check the connection with this model to continue', 'whitestudio-ai-site-assistant' ),
			'resultsPopular'        => __( 'Popular with WordPress sites', 'whitestudio-ai-site-assistant' ),
			/* translators: {count}: number of AI services. */
			'resultsAll'            => __( 'All {count} services', 'whitestudio-ai-site-assistant' ),
			/* translators: {count}: number of matching AI services. */
			'resultsMatches'        => __( '{count} matches', 'whitestudio-ai-site-assistant' ),
			'resultsMatch'          => __( '1 match', 'whitestudio-ai-site-assistant' ),
			/* translators: {count}: number of AI services. */
			'seeAll'                => __( 'See all {count} services', 'whitestudio-ai-site-assistant' ),
			'showFewer'             => __( 'Show fewer', 'whitestudio-ai-site-assistant' ),
			/* translators: {query}: what the administrator searched for. */
			'noMatch'               => __( 'No service called “{query}”', 'whitestudio-ai-site-assistant' ),
			/* translators: {provider}: AI service name. */
			'keyHeading'            => __( 'Connect your {provider} key', 'whitestudio-ai-site-assistant' ),
			'wpAiHeading'           => __( 'Use the AI connected to WordPress', 'whitestudio-ai-site-assistant' ),
			'wpAiLead'              => __( 'Requests go through the AI provider connected in Settings → Connectors. This plugin stores no key in this mode.', 'whitestudio-ai-site-assistant' ),
			/* translators: {host}: provider API host name. */
			'keyLeadVault'          => __( 'We store it encrypted on this site and never send it anywhere except {host}.', 'whitestudio-ai-site-assistant' ),
			/* translators: {host}: provider API host name. */
			'keyLeadConnector'      => __( 'The key stays in Settings → Connectors. AI Site Assistant sends it only to {host}.', 'whitestudio-ai-site-assistant' ),
			/* translators: 1: {provider} AI service name, 2: {host} provider API host name. */
			'keyLeadServerVault'    => __( 'Leave the field empty to use the WSAISA_API_KEY set on your server. It is then sent to {provider} at {host}. A key you paste here is stored encrypted on this site and used instead.', 'whitestudio-ai-site-assistant' ),
			/* translators: {provider}: AI service name; keep it as it is. */
			'keyLeadServerOther'    => __( 'The WSAISA_API_KEY set on your server was confirmed for another service, so it is not sent to {provider}, and Settings → Connectors cannot change it. To paste a key for {provider}, choose “Managed by AI Site Assistant” in step 1. Or change the WSAISA_API_KEY.', 'whitestudio-ai-site-assistant' ),
			/* translators: 1: {provider} AI service name, 2: {host} provider API host name. */
			'keyLeadServer'         => __( 'The WSAISA_API_KEY set on your server is used, not a key from Settings → Connectors. It is sent to {provider} at {host}.', 'whitestudio-ai-site-assistant' ),
			'yourEndpoint'          => __( 'your endpoint', 'whitestudio-ai-site-assistant' ),
			'keyHint'               => __( 'Nothing is saved until the check passes.', 'whitestudio-ai-site-assistant' ),
			'keySavedPlaceholder'   => __( '•••••••• saved — leave blank to keep it', 'whitestudio-ai-site-assistant' ),
			'keyPlaceholder'        => __( 'Paste your key', 'whitestudio-ai-site-assistant' ),
			'connectorKeyHint'      => __( 'This choice uses the key saved in Settings → Connectors.', 'whitestudio-ai-site-assistant' ),
			'check'                 => __( 'Check connection', 'whitestudio-ai-site-assistant' ),
			'checking'              => __( 'Checking', 'whitestudio-ai-site-assistant' ),
			'checkAgain'            => __( 'Check again', 'whitestudio-ai-site-assistant' ),
			/* translators: {label}: name of the check that failed. */
			'stageFailed'           => __( '{label} — failed', 'whitestudio-ai-site-assistant' ),
			'checkingTitle'         => __( 'Checking your key…', 'whitestudio-ai-site-assistant' ),
			/* translators: {host}: provider API host name. */
			'checkingBody'          => __( 'A short test request is on its way to {host}.', 'whitestudio-ai-site-assistant' ),
			'okTitle'               => __( 'Connected', 'whitestudio-ai-site-assistant' ),
			/* translators: {count}: number of models the key can use. */
			'okBody'                => __( 'Your key works and {count} models are available on this account.', 'whitestudio-ai-site-assistant' ),
			'okBodyNoList'          => __( 'Your key works. This provider does not publish a model list, so type the model you want below.', 'whitestudio-ai-site-assistant' ),
			'titleNoKey'            => __( 'Add an API key', 'whitestudio-ai-site-assistant' ),
			'titleUnauthorized'     => __( 'That key was rejected', 'whitestudio-ai-site-assistant' ),
			'titlePayment'          => __( 'The key is valid, the account is empty', 'whitestudio-ai-site-assistant' ),
			'titleRateLimit'        => __( 'Too many requests right now', 'whitestudio-ai-site-assistant' ),
			'titleUnreachable'      => __( 'Your server could not reach the provider', 'whitestudio-ai-site-assistant' ),
			'titleNotFound'         => __( 'Wrong endpoint or model', 'whitestudio-ai-site-assistant' ),
			'titleIncomplete'       => __( 'Connection details are incomplete', 'whitestudio-ai-site-assistant' ),
			'titleNoModels'         => __( 'The key works, but no models came back', 'whitestudio-ai-site-assistant' ),
			'titleFailed'           => __( 'The check did not pass', 'whitestudio-ai-site-assistant' ),
			'fixNoKey'              => __( 'Paste the key from your provider dashboard, then check again.', 'whitestudio-ai-site-assistant' ),
			/* translators: 1: {provider} AI service name, 2: {prefix} documented key prefix. */
			'fixUnauthorizedPrefix' => __( 'Keys for {provider} start with {prefix}. Copy the whole line, including that prefix, and make sure no space slipped in at the end.', 'whitestudio-ai-site-assistant' ),
			'fixServerKey'          => __( 'Correct the WSAISA_API_KEY in wp-config.php or in the environment of your server, then check again. Settings → Connectors cannot change it.', 'whitestudio-ai-site-assistant' ),
			/* translators: {provider}: AI service name. */
			'fixConnectorKey'       => __( 'Save or correct the {provider} key in Settings → Connectors, then check again.', 'whitestudio-ai-site-assistant' ),
			'fixUnauthorized'       => __( 'Copy the key again from the provider dashboard — a trailing space is the usual cause.', 'whitestudio-ai-site-assistant' ),
			/* translators: {provider}: AI service name. */
			'fixPayment'            => __( 'Add credit in your {provider} billing page, then check again. Nothing is wrong with your setup.', 'whitestudio-ai-site-assistant' ),
			'fixRateLimit'          => __( 'Wait a moment and check again. Your provider limits how many requests an account can send at once.', 'whitestudio-ai-site-assistant' ),
			/* translators: {host}: provider API host name. */
			'fixUnreachable'        => __( 'Usually a host firewall or WP_HTTP_BLOCK_EXTERNAL in wp-config.php. Ask your host to allow outbound HTTPS to {host}, or add it to WP_ACCESSIBLE_HOSTS.', 'whitestudio-ai-site-assistant' ),
			'fixNotFound'           => __( 'Paste the base URL only, up to /v1 — not the full path and not a trailing slash. If the endpoint is right, pick a model this account can use.', 'whitestudio-ai-site-assistant' ),
			'fixIncomplete'         => __( 'Add the base URL and a model name, then check again.', 'whitestudio-ai-site-assistant' ),
			'fixNoModels'           => __( 'Enable at least one chat model for this project in your provider dashboard, or type the model name by hand.', 'whitestudio-ai-site-assistant' ),
			'actionPasteAgain'      => __( 'Paste it again', 'whitestudio-ai-site-assistant' ),
			/* translators: {provider}: AI service name. */
			'actionOpenKeys'        => __( 'Open {provider} keys', 'whitestudio-ai-site-assistant' ),
			'actionPickAnother'     => __( 'Pick another service', 'whitestudio-ai-site-assistant' ),
			'actionRetry'           => __( 'Retry', 'whitestudio-ai-site-assistant' ),
			'actionNetworkTest'     => __( 'Run the full network test', 'whitestudio-ai-site-assistant' ),
			'actionEditEndpoint'    => __( 'Edit the endpoint', 'whitestudio-ai-site-assistant' ),
			'actionTypeModel'       => __( 'Type a model name', 'whitestudio-ai-site-assistant' ),
			'actionOpenConnectors'  => __( 'Open Connectors', 'whitestudio-ai-site-assistant' ),
			'connectorsUrl'         => admin_url( 'options-connectors.php' ),
			'healthUrl'             => admin_url( 'admin.php?page=' . AdminMenu::SLUG_CONNECTIONS ),
			/* translators: {count}: number of models. */
			'modelsFound'           => __( '{count} models available — we picked the one that fits a WordPress site', 'whitestudio-ai-site-assistant' ),
			/* translators: {count}: number of models. */
			'modelsListed'          => __( '{count} models available. Choose one below.', 'whitestudio-ai-site-assistant' ),
			'modelsPreset'          => __( 'Models this service is known to offer. Refresh to read your account’s own list.', 'whitestudio-ai-site-assistant' ),
			'modelsNone'            => __( 'This service has no fixed list. Type the model or deployment name below.', 'whitestudio-ai-site-assistant' ),
			'modelRecommended'      => __( 'Recommended', 'whitestudio-ai-site-assistant' ),
			/* translators: {count}: number of models. */
			'showAllModels'         => __( 'Show all {count} models', 'whitestudio-ai-site-assistant' ),
			'showFewerModels'       => __( 'Show fewer models', 'whitestudio-ai-site-assistant' ),
			'modelChanged'          => __( 'You picked a different model. Check the connection again to confirm this account can use it.', 'whitestudio-ai-site-assistant' ),
			'modelsUnsupported'     => __( 'This provider does not publish a model list. Type its model name above.', 'whitestudio-ai-site-assistant' ),
			'tempLow'               => __( 'Low: the same question gets almost the same answer. Best for support replies.', 'whitestudio-ai-site-assistant' ),
			'tempMid'               => __( 'Balanced: reliable for support, still varied enough for writing.', 'whitestudio-ai-site-assistant' ),
			'tempHigh'              => __( 'High: more inventive wording, and more likely to wander off.', 'whitestudio-ai-site-assistant' ),
			/* translators: {provider}: AI service name. */
			'embedWarning'          => __( '{provider} has no embeddings endpoint. Add a separate embedding key in advanced settings, or leave semantic search off and AI Site Assistant matches on keywords.', 'whitestudio-ai-site-assistant' ),
			'networkError'          => __( 'Network error. Please try again.', 'whitestudio-ai-site-assistant' ),
			'endpointChange'        => __( 'Change the endpoint', 'whitestudio-ai-site-assistant' ),
			'endpointHide'          => __( 'Hide the endpoint', 'whitestudio-ai-site-assistant' ),
			'stateOn'               => __( 'On', 'whitestudio-ai-site-assistant' ),
			'stateOff'              => __( 'Off', 'whitestudio-ai-site-assistant' ),
		);
	}

	/** A short uppercase tag some services carry in the mockup grid. */
	private function provider_badge( string $key ): string {
		if ( 'openai' === $key ) {
			return __( 'Recommended', 'whitestudio-ai-site-assistant' );
		}
		if ( 'openrouter' === $key ) {
			return __( 'One key, many models', 'whitestudio-ai-site-assistant' );
		}

		return '';
	}

	/**
	 * Short provider-card descriptors from the setup mockup. Filtered providers
	 * use a neutral, truthful description instead of inheriting a misleading
	 * trait from a preset they merely resemble.
	 *
	 * @param array<string, mixed> $entry
	 */
	private function provider_trait( string $key, array $entry ): string {
		// Mockup trait lines where they are verifiable facts; neutral wording
		// replaces marketing claims ("best", "lowest cost") nobody can check.
		$traits = array(
			'wordpress_ai' => __( 'No key stored by this plugin', 'whitestudio-ai-site-assistant' ),
			'openai'       => __( 'Most widely supported', 'whitestudio-ai-site-assistant' ),
			'anthropic'    => __( 'Claude models', 'whitestudio-ai-site-assistant' ),
			'gemini'       => __( 'Google Gemini models', 'whitestudio-ai-site-assistant' ),
			'deepseek'     => __( 'Reasoning focused', 'whitestudio-ai-site-assistant' ),
			'qwen'         => __( 'Alibaba Cloud models', 'whitestudio-ai-site-assistant' ),
			'mistral'      => __( 'EU-hosted', 'whitestudio-ai-site-assistant' ),
			'groq'         => __( 'Fast inference', 'whitestudio-ai-site-assistant' ),
			'openrouter'   => __( 'One key, every vendor', 'whitestudio-ai-site-assistant' ),
			'perplexity'   => __( 'Answers from live web', 'whitestudio-ai-site-assistant' ),
			'azure'        => __( 'Your own Azure deployments', 'whitestudio-ai-site-assistant' ),
			'aimlapi'      => __( '1000+ models, one key', 'whitestudio-ai-site-assistant' ),
			'novita'       => __( 'Open-weight models', 'whitestudio-ai-site-assistant' ),
			'edenai'       => __( 'Multi-vendor gateway', 'whitestudio-ai-site-assistant' ),
			'custom'       => __( 'Any OpenAI-compatible API', 'whitestudio-ai-site-assistant' ),
		);

		if ( isset( $traits[ $key ] ) ) {
			return $traits[ $key ];
		}

		return 'gateway' === (string) ( $entry['group'] ?? '' )
			? __( 'Provider gateway', 'whitestudio-ai-site-assistant' )
			: __( 'Direct provider endpoint', 'whitestudio-ai-site-assistant' );
	}

	/**
	 * Saves only what the advanced settings form shows. The AI service, its key, the key
	 * storage and the temperature belong to Setup and are never changed from here.
	 */
	private function save_advanced(): bool {
		// Nonce and capability were verified by maybe_save(); each value is validated below.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$update = array();

		foreach ( array( 'embeddings_enabled', 'voice_responses_enabled', 'public_assistant_enabled' ) as $switch ) {
			if ( array_key_exists( $switch, $_POST ) ) {
				$update[ $switch ] = ! empty( $_POST[ $switch ] );
			}
		}
		if ( array_key_exists( 'embedding_model', $_POST ) ) {
			$update['embedding_model'] = mb_substr( sanitize_text_field( wp_unslash( $_POST['embedding_model'] ) ), 0, 100 );
		}
		if ( array_key_exists( 'embedding_base_url', $_POST ) ) {
			$update['embedding_base_url'] = esc_url_raw( wp_unslash( $_POST['embedding_base_url'] ) );
		}
		if ( array_key_exists( 'voice_model', $_POST ) ) {
			$voice_model           = mb_substr( sanitize_text_field( wp_unslash( $_POST['voice_model'] ) ), 0, 100 );
			$update['voice_model'] = '' !== $voice_model ? $voice_model : 'whisper-1';
		}
		if ( array_key_exists( 'default_form_status', $_POST ) ) {
			$update['default_form_status'] = 'publish' === sanitize_key( wp_unslash( $_POST['default_form_status'] ) ) ? 'publish' : 'draft';
		}
		if ( array_key_exists( 'form_notification_email', $_POST ) ) {
			$email                             = sanitize_email( (string) wp_unslash( $_POST['form_notification_email'] ) );
			$update['form_notification_email'] = is_email( $email ) ? $email : '';
		}
		if ( array() !== $update ) {
			Settings::update( $update );
		}

		if ( ! empty( $_POST['clear_embedding_key'] ) ) {
			Settings::set_embedding_key( '' );
		} else {
			$embed_key = trim( sanitize_text_field( wp_unslash( $_POST['embedding_api_key'] ?? '' ) ) );
			if ( '' !== $embed_key ) {
				Settings::set_embedding_key( $embed_key );
			}
		}
		$this->refuse_idle_semantic_search();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return true;
	}

	/** Deletes the vault key. It needs no provider, so it works when the key no longer does. */
	private function maybe_remove_key(): void {
		if ( empty( $_POST['wsaisa_remove_key_nonce'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['wsaisa_remove_key_nonce'] ) ), 'wsaisa_remove_key' ) ) {
			return;
		}
		$vault             = Settings::get_api_key();
		$in_use            = self::uses_vault_key();
		$this->key_removed = true;
		Settings::set_api_key( '' );
		if ( ! $in_use ) {
			return;
		}

		// AI stops here, also when a key is set on the server. The same key there still belongs to the saved service only.
		$other = WpConnectors::get_api_key();
		WpConnectors::remember_service( $vault, Settings::saved_provider(), (string) Settings::get( 'base_url', '' ) );
		Settings::update(
			array(
				'external_key_id'      => '' === $vault ? (string) Settings::get( 'external_key_id', '' ) : ( $vault === $other ? WpConnectors::key_id( $other ) : '' ),
				'external_key_stopped' => true,
			)
		);
		delete_option( self::VERIFIED_OPTION );
		delete_transient( self::provider_test_transient_key() );
	}

	/** Whether AI requests depend on the vault key, so that removing it stops them. */
	private static function uses_vault_key(): bool {
		return ! WpConnectors::is_connector_mode() && ! Settings::uses_wp_ai_client();
	}

	private function maybe_save(): bool {
		if ( empty( $_POST['wsaisa_settings_nonce'] ) || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['wsaisa_settings_nonce'] ) ), 'wsaisa_settings_save' ) ) {
			return false;
		}
		// The advanced settings form saves only its own fields, never the AI service or its key.
		if ( ! empty( $_POST['advanced_settings'] ) && empty( $_POST['setup_wizard'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just above.
			return $this->save_advanced();
		}

		$provider = sanitize_key( wp_unslash( $_POST['provider'] ?? '' ) );
		if ( ! array_key_exists( $provider, Settings::presets() ) ) {
			// Never pick a company for the site owner.
			$this->save_error = __( 'Choose an AI service to continue.', 'whitestudio-ai-site-assistant' );
			return false;
		}

		// Nonce and capability are verified at the top of this method; each value
		// below is validated against a fixed set or sanitised on the next line.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$is_setup_wizard = ! empty( $_POST['setup_wizard'] );
		$existing        = Settings::all();
		$status          = ( 'publish' === sanitize_key( wp_unslash( $_POST['default_form_status'] ?? $existing['default_form_status'] ?? 'draft' ) ) ) ? 'publish' : 'draft';
		$email           = sanitize_email( (string) wp_unslash( $_POST['form_notification_email'] ?? $existing['form_notification_email'] ?? '' ) );
		if ( '' !== $email && ! is_email( $email ) ) {
			$email = '';
		}
		$key_mgmt = sanitize_key( wp_unslash( $_POST['key_management'] ?? 'keyvault' ) );
		if ( 'wp_connectors' !== $key_mgmt || ! WpConnectors::is_available() ) {
			$key_mgmt = 'keyvault';
		}

		$base_url                     = esc_url_raw( wp_unslash( $_POST['base_url'] ?? '' ) );
		$model                        = sanitize_text_field( wp_unslash( $_POST['model'] ?? '' ) );
		$api_key                      = trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ?? '' ) ) );
		$clear_key                    = ! empty( $_POST['clear_api_key'] );
		$previous_config              = self::saved_provider_test_config();
		$config_changed               = $previous_config['base_url'] !== $base_url
			|| $previous_config['model'] !== $model
			|| $previous_config['provider'] !== $provider
			|| (string) Settings::get( 'key_management', 'keyvault' ) !== $key_mgmt
			|| '' !== $api_key
			|| $clear_key;
		$submitted_config             = array(
			'provider' => $provider,
			'base_url' => $base_url,
			'model'    => $model,
			'api_key'  => '' !== $api_key ? $api_key : ( $clear_key ? '' : WpConnectors::saved_key_for( $provider, $base_url, $key_mgmt ) ),
		);
		$can_reuse_saved_verification = ! $config_changed && self::is_verified();
		$tested                       = self::has_matching_provider_test( $submitted_config );
		if ( $can_reuse_saved_verification && ! $tested ) {
			// A key set on the server later replaces the one in use only after a check.
			$submitted_config['api_key'] = $previous_config['api_key'];
		}
		if ( $is_setup_wizard && ! $can_reuse_saved_verification && ! $tested ) {
			$this->save_error = __( 'Test this exact provider, key and model before saving Setup.', 'whitestudio-ai-site-assistant' );
			return false;
		}
		if ( '' === $submitted_config['api_key'] && ! $clear_key && '' !== $previous_config['api_key'] && Settings::preset_needs_key( $provider ) ) {
			// Saving would send the previous provider's key to this one.
			$this->save_error = __( 'Enter the API key of the new AI service. The saved key belongs to another service.', 'whitestudio-ai-site-assistant' );
			return false;
		}

		$temperature              = ( $is_setup_wizard && ! array_key_exists( 'temperature', $_POST ) )
			? (float) ( $existing['temperature'] ?? 0.2 )
			: max( 0.0, min( 1.0, (float) sanitize_text_field( wp_unslash( $_POST['temperature'] ?? '0.2' ) ) ) );
		$embeddings_enabled       = ( $is_setup_wizard && ! array_key_exists( 'embeddings_enabled', $_POST ) )
			? ! empty( $existing['embeddings_enabled'] )
			: ! empty( $_POST['embeddings_enabled'] );
		$embedding_model          = ( $is_setup_wizard && ! array_key_exists( 'embedding_model', $_POST ) )
			? (string) ( $existing['embedding_model'] ?? '' )
			: sanitize_text_field( wp_unslash( $_POST['embedding_model'] ?? '' ) );
		$embedding_base_url       = ( $is_setup_wizard && ! array_key_exists( 'embedding_base_url', $_POST ) )
			? (string) ( $existing['embedding_base_url'] ?? '' )
			: esc_url_raw( wp_unslash( $_POST['embedding_base_url'] ?? '' ) );
		$known_embeddings         = array_map( 'strval', array_keys( (array) Settings::preset( $provider )['embeddings'] ) );
		if ( '' === $embedding_base_url && array() !== $known_embeddings && ! in_array( $embedding_model, $known_embeddings, true )
			&& ( '' === $embedding_model || $previous_config['provider'] !== $provider ) ) {
			// Setup shows no embedding model, and the one of the previous service does not exist at this one.
			$embedding_model = $known_embeddings[0];
		}
		$voice_model              = ( $is_setup_wizard && ! array_key_exists( 'voice_model', $_POST ) )
			? (string) ( $existing['voice_model'] ?? 'whisper-1' )
			: sanitize_text_field( wp_unslash( $_POST['voice_model'] ?? 'whisper-1' ) );
		$voice_responses_enabled  = ( $is_setup_wizard && ! array_key_exists( 'voice_responses_enabled', $_POST ) )
			? ! empty( $existing['voice_responses_enabled'] )
			: ! empty( $_POST['voice_responses_enabled'] );
		$public_assistant_enabled = ( $is_setup_wizard && ! array_key_exists( 'public_assistant_enabled', $_POST ) )
			? ! empty( $existing['public_assistant_enabled'] )
			: ! empty( $_POST['public_assistant_enabled'] );

		$settings_update = array(
			'provider'                 => $provider,
			'base_url'                 => $base_url,
			'model'                    => $model,
			'temperature'              => $temperature,
			'default_form_status'      => $status,
			'form_notification_email'  => $email,
			'key_management'           => $key_mgmt,
			'embeddings_enabled'       => $embeddings_enabled,
			'embedding_model'          => $embedding_model,
			'embedding_base_url'       => $embedding_base_url,
			'voice_model'              => $voice_model,
			'voice_responses_enabled'  => $voice_responses_enabled,
			'public_assistant_enabled' => $public_assistant_enabled,
		);
		if ( array_key_exists( 'kb_auto_index', $_POST ) ) {
			$settings_update['kb_auto_index'] = ! empty( $_POST['kb_auto_index'] );
		}
		// Step 4 switches share their settings with the Integrations cards. A
		// switch that was not rendered (dependency missing) keeps its value.
		foreach ( array( 'form_composer_enabled', 'content_studio_enabled' ) as $integration_flag ) {
			if ( array_key_exists( $integration_flag, $_POST ) ) {
				$settings_update[ $integration_flag ] = ! empty( $_POST[ $integration_flag ] );
			}
		}
		if ( array_key_exists( 'efb_copilot_enabled', $_POST ) && ( new EasyFormBuilderConnector() )->is_available() ) {
			$settings_update['efb_copilot_enabled'] = ! empty( $_POST['efb_copilot_enabled'] );
		}
		if ( isset( $_POST['widget'] ) && is_array( $_POST['widget'] ) && array_key_exists( 'enabled', $_POST['widget'] ) ) {
			$settings_update['widget'] = array( 'enabled' => ! empty( $_POST['widget']['enabled'] ) );
		}
		if ( WooCommerceConnector::is_active() && isset( $_POST['woocommerce'] ) && is_array( $_POST['woocommerce'] ) && array_key_exists( 'enabled', $_POST['woocommerce'] ) ) {
			// Store Assistant has a single setting; anything else in a stored row is dropped.
			$settings_update['woocommerce'] = array( 'enabled' => ! empty( $_POST['woocommerce']['enabled'] ) );
		}

		Settings::update( $settings_update );

		if ( $clear_key ) {
			Settings::set_api_key( '' );
		} else {
			if ( '' !== $api_key ) {
				Settings::set_api_key( $api_key );
			}
		}

		$in_vault = 'keyvault' === $key_mgmt && '' !== Settings::get_api_key();
		$external = $in_vault || ! Settings::preset_needs_key( $provider ) ? '' : WpConnectors::key_id( $submitted_config['api_key'] );
		$server   = '' !== $external && WpConnectors::is_server_key( $submitted_config['api_key'] );
		$known_id = (string) Settings::get( 'external_key_id', '' );
		Settings::update(
			array(
				'external_key_id'      => $external,
				'external_key_server'  => $server,
				'external_key_stopped' => false,
			)
		);

		// A test of an unsaved key cannot certify the live provider. Only promote
		// the check after the exact tested configuration has been persisted.
		if ( self::consume_matching_provider_test( self::saved_provider_test_config() ) ) {
			update_option( self::VERIFIED_OPTION, time(), false );
			if ( Settings::preset_needs_key( $provider ) ) {
				WpConnectors::remember_service( $submitted_config['api_key'], $provider, (string) Settings::get( 'base_url', '' ) );
			}
		} else {
			if ( $config_changed ) {
				delete_option( self::VERIFIED_OPTION );
			}
			if ( ! $server && $external !== $known_id && '' === WpConnectors::service_of( $submitted_config['api_key'] ) ) {
				// Replaced in Settings → Connectors and not checked since: nobody confirmed whose key it is.
				Settings::update( array( 'external_key_id' => '' ) );
			}
		}

		if ( ! empty( $_POST['clear_embedding_key'] ) ) {
			Settings::set_embedding_key( '' );
		} else {
			$embed_key = sanitize_text_field( wp_unslash( $_POST['embedding_api_key'] ?? '' ) );
			if ( '' !== trim( $embed_key ) ) {
				Settings::set_embedding_key( $embed_key );
			}
		}
		$this->refuse_idle_semantic_search();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return true;
	}
}
