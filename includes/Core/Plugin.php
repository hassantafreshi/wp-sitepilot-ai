<?php
declare(strict_types=1);

namespace WSAISA\Core;

defined( 'ABSPATH' ) || exit;

use WSAISA\Admin\AdminMenu;
use WSAISA\Api\RestRoutes;
use WSAISA\Connectors\ConnectorRegistry;
use WSAISA\Connectors\EasyFormBuilderConnector;
use WSAISA\Connectors\NativeFormConnector;
use WSAISA\Connectors\WooCommerceAnalyticsSkill;
use WSAISA\Content\ContentHooks;
use WSAISA\Content\PageProbe;
use WSAISA\Efb\EfbBuilderButton;
use WSAISA\Frontend\ChatWidget;
use WSAISA\Frontend\FormShortcode;
use WSAISA\Admin\LogExport;
use WSAISA\Admin\ContentStudioHistoryExport;

final class Plugin {
	private static ?Plugin $instance = null;
	private Container $container;
	private bool $booted = false;

	private function __construct() {
		$this->container = new Container();
	}

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function container(): Container {
		return $this->container;
	}

	public function boot(): void {
		$this->load_translations();
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;
		Settings::migrate_legacy_handoff_secrets();
		Settings::migrate_widget_defaults();
		Settings::migrate_default_provider();
		Settings::migrate_key_records();

		$this->register_services();
		add_action( 'init', array( $this, 'on_init' ) );
		add_action( 'admin_menu', array( $this->container->get( AdminMenu::class ), 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this->container->get( AdminMenu::class ), 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this->container->get( AdminMenu::class ), 'tables_notice' ) );
		add_action( 'admin_notices', array( $this->container->get( AdminMenu::class ), 'provider_notice' ) );
		add_action( 'admin_post_' . AdminMenu::DISMISS_PROVIDER_ACTION, array( $this->container->get( AdminMenu::class ), 'dismiss_provider_notice' ) );
		add_action( 'network_admin_notices', array( $this->container->get( AdminMenu::class ), 'tables_notice' ) );
		add_filter( 'wpmu_drop_tables', array( Schema::class, 'drop_with_site' ) );
		add_action( 'rest_api_init', array( $this->container->get( RestRoutes::class ), 'register' ) );
		( new LogExport() )->register();
		( new ContentStudioHistoryExport() )->register();
		WooCommerceAnalyticsSkill::register_cache_hooks();

		/*
		 * Answer Desk has one visitor-facing implementation: the configurable
		 * widget. Both the Integration gate and the Widget visibility toggle are
		 * checked by the renderer, controller and shortcode. Registering these
		 * hooks unconditionally makes a later settings change take effect without
		 * a plugin reload and prevents a second, incompatible public widget.
		 */
		add_shortcode( 'wsaisa_chat', array( ChatWidget::class, 'render_standalone' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_widget_assets' ) );
		add_action( 'wp_footer', array( $this, 'render_widget' ) );

		if ( is_admin() ) {
			( new EfbBuilderButton() )->register();
		}
		/*
		 * ContentHooks owns both optional publish/update indexing and mandatory
		 * lifecycle cleanup. The handler itself checks kb_auto_index before it
		 * schedules work, but it must always be registered so unpublished,
		 * trashed, and deleted content is removed from the Knowledge Base.
		 */
		( new ContentHooks() )->register();
		( new PageProbe() )->register();
		WpConnectors::register();
	}

	private function register_services(): void {
		$registry = new ConnectorRegistry();
		$registry->register( new EasyFormBuilderConnector() );
		$registry->register( new NativeFormConnector() );
		$this->container->set( ConnectorRegistry::class, $registry );
	}

	/**
	 * Load the plugin's bundled translations.
	 *
	 * WordPress.org language packs load on their own since 4.6, so there is no
	 * load_plugin_textdomain() call here. The release ZIP ships no catalogues;
	 * the explicit load_textdomain() below only picks up a development copy in
	 * languages/ (kept in the repository for local testing) and is a no-op when
	 * that folder is absent.
	 */
	private function load_translations(): void {
		$domain = 'whitestudio-ai-site-assistant';
		$locale = determine_locale();
		$mofile = plugin_dir_path( WSAISA_FILE ) . 'languages/' . $domain . '-' . $locale . '.mo';

		if ( is_readable( $mofile ) ) {
			load_textdomain( $domain, $mofile );
		}
	}

	/**
	 * Register post types, shortcodes, and front-end widget hooks.
	 */
	public function on_init(): void {
		NativeFormConnector::register_post_types();
		// Does nothing once every table is verified at its current version. Until then it
		// creates or upgrades them without requiring a deactivate/reactivate cycle.
		Schema::ensure_all();
		$form = new FormShortcode();
		$form->register();
		if ( RebrandMigrator::ran_here() ) {
			// The names under which the content of this site shows the forms and the chat of the former plugin.
			add_shortcode( 'sitepilot_form', array( $form, 'render' ) );
			add_shortcode( 'sitepilot_chat', array( ChatWidget::class, 'render_standalone' ) );
		}
	}

	public function enqueue_widget_assets(): void {

		// The same rule as the markup in the footer, so a page without the widget loads none of its files.
		if ( ! ( new ChatWidget() )->should_render_widget() ) {
			return;
		}

		$settings = Settings::all();
		$copy     = Settings::widget_copy( (array) $settings['widget'] );
		wp_enqueue_style( 'wsaisa-widget', WSAISA_URL . 'assets/frontend/widget.css', array(), WSAISA_VERSION );
		wp_enqueue_script( 'wsaisa-widget', WSAISA_URL . 'assets/frontend/widget.js', array(), WSAISA_VERSION, true );
		wp_localize_script(
			'wsaisa-widget',
			'WSAISAWidget',
			array(
				'restUrl'      => rest_url( RestRoutes::NAMESPACE . '/' ),
				// Only a signed-in visitor gets a nonce. The widget's routes are public, and on a page kept in a
				// cache for longer than a nonce lives, an expired one would make WordPress refuse every request.
				'nonce'        => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'greeting'     => $copy['greeting'],
				// The widget reads its voice settings here instead of asking the REST API on
				// every page view (F-15): the panel is rendered from the same values.
				'voiceEnabled' => ! empty( $settings['widget']['voice_enabled'] ),
				'voiceAuto'    => ! empty( $settings['widget']['voice_auto'] ),
				// The handoff label and hook are rendered into the markup by ChatWidget and the
				// card's two status strings live in i18n, so nothing else about the handoff is
				// pushed to every page view.
				'i18n'         => self::widget_strings(),
			)
		);
	}

	/**
	 * Strings the visitor widget renders at runtime.
	 *
	 * @return array<string, string>
	 */
	private static function widget_strings(): array {
		return array(
			'sources'          => __( 'Sources', 'whitestudio-ai-site-assistant' ),
			'retry'            => __( 'Try again', 'whitestudio-ai-site-assistant' ),
			'send'             => __( 'Send', 'whitestudio-ai-site-assistant' ),
			// Honest about what the button does: the question has already reached the site.
			'stopWaiting'      => __( 'Stop waiting for the reply', 'whitestudio-ai-site-assistant' ),
			'stoppedWaiting'   => __( 'You stopped waiting. The site may still finish this answer, but it will not appear here.', 'whitestudio-ai-site-assistant' ),
			'clarifyLabel'     => __( 'Choose what you mean', 'whitestudio-ai-site-assistant' ),
			'sending'          => __( 'Sending…', 'whitestudio-ai-site-assistant' ),
			'sent'             => __( 'Sent — we will be in touch.', 'whitestudio-ai-site-assistant' ),
			'sendFailed'       => __( 'Could not send. Please try again.', 'whitestudio-ai-site-assistant' ),
			'errorGeneric'     => __( 'Sorry, I could not answer that.', 'whitestudio-ai-site-assistant' ),
			'errorNetwork'     => __( 'Connection problem. Please try again.', 'whitestudio-ai-site-assistant' ),
			'fullScreen'       => __( 'Full screen', 'whitestudio-ai-site-assistant' ),
			'exitFullScreen'   => __( 'Exit full screen', 'whitestudio-ai-site-assistant' ),
			'voiceInput'       => __( 'Voice input', 'whitestudio-ai-site-assistant' ),
			'stopRecording'    => __( 'Stop recording', 'whitestudio-ai-site-assistant' ),
			'voiceUnsupported' => __( 'Voice recording is not supported in this browser.', 'whitestudio-ai-site-assistant' ),
			'micDenied'        => __( 'Microphone access was denied.', 'whitestudio-ai-site-assistant' ),
			'noAudio'          => __( 'No audio was captured. Please try again.', 'whitestudio-ai-site-assistant' ),
			'transcribeFailed' => __( 'Could not transcribe that. Please try again.', 'whitestudio-ai-site-assistant' ),
			// Voice phases announced in the widget's status region: recording is the full
			// sentence below, and these two cover the rest of the transcript-first flow.
			'transcribing'     => __( 'Transcribing your recording…', 'whitestudio-ai-site-assistant' ),
			'transcriptReady'  => __( 'Your words are in the message box. Check them, then press Send. Nothing was sent yet.', 'whitestudio-ai-site-assistant' ),
			'from'             => __( 'From', 'whitestudio-ai-site-assistant' ),
			'typing'           => __( 'The assistant is writing a reply', 'whitestudio-ai-site-assistant' ),
			'recording'        => __( 'Listening… tap the mic again to stop', 'whitestudio-ai-site-assistant' ),
			// The placeholder while recording stays one line on a phone; the mic shows a stop square.
			'listening'        => __( 'Listening…', 'whitestudio-ai-site-assistant' ),
			'handoffNoMessage' => __( 'Please write your message in the box below, then press this button again.', 'whitestudio-ai-site-assistant' ),
			'fieldRequired'    => __( 'Please fill this in.', 'whitestudio-ai-site-assistant' ),
			'emailInvalid'     => __( 'Please provide a valid email address.', 'whitestudio-ai-site-assistant' ),
			'phoneInvalid'     => __( 'Please enter a valid mobile number.', 'whitestudio-ai-site-assistant' ),
			'websiteInvalid'   => __( 'Please enter a valid website address.', 'whitestudio-ai-site-assistant' ),
		);
	}

	public function render_widget(): void {

		$widget = new ChatWidget();
		if ( ! Settings::answer_desk_enabled() || ! $widget->should_render_widget() ) {
			return;
		}
		echo wp_kses( $widget->render(), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() );
	}
}
