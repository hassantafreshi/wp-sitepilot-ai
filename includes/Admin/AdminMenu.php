<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Api\RestRoutes;
use WSAISA\Connectors\EasyFormBuilderConnector;
use WSAISA\Core\Schema;
use WSAISA\Core\Settings;
use WSAISA\Core\WpConnectors;
use WSAISA\Frontend\ChatWidgetSettings;
use WSAISA\Providers\ProviderManager;
use WSAISA\Support\HandoffInbox;
use WSAISA\Usage\UsageTracker;

final class AdminMenu {


	public const SLUG_SETUP         = 'wsaisa-setup';
	public const SLUG_HOME          = 'wsaisa-home';
	public const SLUG_FORM_BUILDER  = 'wsaisa-form-builder';
	public const SLUG_FORMS         = 'wsaisa-forms';
	public const SLUG_HISTORY       = 'wsaisa-history';
	public const SLUG_EFB           = 'wsaisa-efb';
	public const SLUG_CONNECTIONS   = 'wsaisa-connections';
	public const SLUG_CHAT          = 'wsaisa-chat';
	public const SLUG_KB            = 'wsaisa-kb';
	public const SLUG_USAGE         = 'wsaisa-usage';
	public const SLUG_SETTINGS      = 'wsaisa-settings';
	public const SLUG_LOGS          = 'wsaisa-logs';
	public const SLUG_WIDGET        = 'wsaisa-widget';
	public const SLUG_WC            = 'wsaisa-woocommerce';
	public const SLUG_WC_DASHBOARD  = 'wsaisa-wc-dashboard';
	public const SLUG_INTEGRATIONS  = 'wsaisa-integrations';
	public const SLUG_HANDOFFS      = 'wsaisa-handoffs';
	public const SLUG_CONVERSATIONS = 'wsaisa-conversations';
	/**
	 * "Form Studio" (D-23, 2026-09-17; formerly the "Form Composer" deep link
	 * under Content Studio). The slug is new; the page callback is the same
	 * `CopilotPage::render_forms()` body Content Studio's `mode=forms` used.
	 */
	public const SLUG_FORM_STUDIO = 'wsaisa-form-studio';

	/** The admin-post.php action and nonce of the link that dismisses provider_notice(). */
	public const DISMISS_PROVIDER_ACTION = 'wsaisa_dismiss_provider_notice';

	/**
	 * The menu order mirrors the redesign sidebar. Old routes are registered as
	 * hidden aliases so bookmarks keep resolving while the visible IA stays calm.
	 *
	 * Setup and Settings are one screen. The old settings slug stays registered
	 * so existing bookmarks and links keep resolving, but it is removed from the
	 * menu so the same page is not offered twice.
	 */
	public function register(): void {
		$cap          = 'manage_options';
		$settings     = new SettingsPage();
		$home         = new HomePage();
		$integrations = new IntegrationsPage();
		$parent       = self::SLUG_HOME;
		add_menu_page( __( 'AI Site Assistant', 'whitestudio-ai-site-assistant' ), __( 'AI Site Assistant', 'whitestudio-ai-site-assistant' ), $cap, $parent, array( $home, 'render' ), 'dashicons-superhero', 58 );

		$pages = array(
			array( __( 'Overview', 'whitestudio-ai-site-assistant' ), self::SLUG_HOME, $home ),
			array( __( 'Setup & Connection', 'whitestudio-ai-site-assistant' ), self::SLUG_SETUP, $settings ),
			array( __( 'Integrations', 'whitestudio-ai-site-assistant' ), self::SLUG_INTEGRATIONS, $integrations ),
			array( __( 'Site Knowledge', 'whitestudio-ai-site-assistant' ), self::SLUG_KB, new KnowledgeBasePage() ),
			array( __( 'Answer Desk', 'whitestudio-ai-site-assistant' ), self::SLUG_CONVERSATIONS, new AnswerConversationsPage(), self::answer_desk_menu_label() ),
		);

		// Store Assistant remains visible when WooCommerce is unavailable so the
		// sidebar always mirrors the D-23 information architecture. Its page
		// renders an honest unavailable state and never exposes a store-write
		// control until Woo is active; administrators may still save the two
		// non-destructive preferences.
		$pages[]        = array( __( 'Store Assistant', 'whitestudio-ai-site-assistant' ), self::SLUG_WC_DASHBOARD, new StoreCopilotPage() );
		$content_studio = new CopilotPage();
		$pages[]        = array( __( 'Content Studio', 'whitestudio-ai-site-assistant' ), self::SLUG_FORM_BUILDER, $content_studio );
		// Form Studio (D-23): the AI form composer, promoted from a Content
		// Studio deep link to its own top-level page. Same renderer, same
		// object, a different entry method — `mode=forms` under Content Studio
		// keeps working unchanged for old bookmarks and generated links.
		$pages[] = array( __( 'Form Studio', 'whitestudio-ai-site-assistant' ), self::SLUG_FORM_STUDIO, $content_studio, null, 'render_forms' );

		foreach ( $pages as $page ) {
			// The page title stays plain; an optional 4th entry is the sidebar label (e.g. with a count bubble).
			$method = $page[4] ?? 'render';
			add_submenu_page( $parent, $page[0], $page[3] ?? $page[0], $cap, $page[1], array( $page[2], $method ) );
		}

		// Legacy aliases deliberately use WordPress's empty-parent pattern. This
		// keeps them out of the visible sidebar while registering the `admin.php`
		// hook WordPress resolves for bookmarked direct URLs.
		$aliases = array(
			array( self::SLUG_SETTINGS, $settings ),
			array( self::SLUG_FORMS, new NativeFormsPage() ),
			array( self::SLUG_HISTORY, new HistoryPage() ),
			array( self::SLUG_CHAT, new ChatPage() ),
			array( self::SLUG_EFB, new EasyFormBuilderPage() ),
			array( self::SLUG_WC, new WooCommerceSettings() ),
			// These are Answer Desk sub-surfaces, not top-level navigation items.
			array( self::SLUG_WIDGET, new ChatWidgetSettings() ),
			array( self::SLUG_HANDOFFS, new HandoffInboxPage() ),
			// Overview tabs (D-23, 2026-09-17): Usage & Cost, Health and Activity
			// Log used to be top-level pages; they are now hidden aliases owned by
			// Overview, exactly like every other slug in this list. Their own URL,
			// slug constant and page class are unchanged, so old bookmarks and
			// enqueue mappings keep working.
			array( self::SLUG_USAGE, new UsagePage() ),
			array( self::SLUG_CONNECTIONS, new ConnectionsPage() ),
			array( self::SLUG_LOGS, new LogsPage() ),
		);
		foreach ( $aliases as $alias ) {
			$hook = add_submenu_page( '', __( 'AI Site Assistant', 'whitestudio-ai-site-assistant' ), __( 'AI Site Assistant', 'whitestudio-ai-site-assistant' ), $cap, $alias[0], array( $alias[1], 'render' ) );
			add_action( "load-{$hook}", array( self::class, 'set_alias_title' ) );
		}

		add_filter( 'parent_file', array( $this, 'parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'submenu_file' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
	}

	/**
	 * WordPress finds no title for a page without a menu parent and then passes null to
	 * strip_tags() in admin-header.php, which PHP 8.1 and later report as deprecated.
	 */
	public static function set_alias_title(): void {
		global $title;
		$title = __( 'AI Site Assistant', 'whitestudio-ai-site-assistant' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- title of this plugin's own screen, which core leaves empty.
	}

	/**
	 * "Answer Desk" with WordPress's standard count bubble while real visitor
	 * handoffs still wait for a person (inbox status "new"). No bubble at zero.
	 */
	private static function answer_desk_menu_label(): string {
		$label   = __( 'Answer Desk', 'whitestudio-ai-site-assistant' );
		$waiting = ( new HandoffInbox() )->count_new();
		if ( $waiting < 1 ) {
			return $label;
		}
		$spoken = sprintf(
			/* translators: %s: number of visitors whose handoff has not been picked up yet. */
			_n( '%s visitor waiting for a person', '%s visitors waiting for a person', $waiting, 'whitestudio-ai-site-assistant' ),
			number_format_i18n( $waiting )
		);

		return $label . ' <span class="awaiting-mod count-' . absint( $waiting ) . '"><span class="pending-count" aria-hidden="true">'
			. esc_html( number_format_i18n( $waiting ) ) . '</span><span class="screen-reader-text">' . esc_html( $spoken ) . '</span></span>';
	}

	/**
	 * Visible menu item that owns each hidden alias, so the sidebar stays open
	 * on the right section instead of collapsing the whole AI Site Assistant menu.
	 */
	private const ALIAS_OWNERS = array(
		self::SLUG_SETTINGS    => self::SLUG_SETUP,
		self::SLUG_FORMS       => self::SLUG_FORM_STUDIO,
		self::SLUG_HISTORY     => self::SLUG_FORM_BUILDER,
		self::SLUG_CHAT        => self::SLUG_KB,
		self::SLUG_EFB         => self::SLUG_INTEGRATIONS,
		self::SLUG_WC          => self::SLUG_WC_DASHBOARD,
		self::SLUG_WIDGET      => self::SLUG_CONVERSATIONS,
		self::SLUG_HANDOFFS    => self::SLUG_CONVERSATIONS,
		// Overview tabs (D-23): highlight "Overview" in the sidebar while the
		// tab bar on the page itself shows which of the four is active.
		self::SLUG_USAGE       => self::SLUG_HOME,
		self::SLUG_CONNECTIONS => self::SLUG_HOME,
		self::SLUG_LOGS        => self::SLUG_HOME,
	);

	/** Keep the AI Site Assistant top-level menu expanded on every plugin screen. */
	public function parent_file( $parent_file ) {
		$slug = $this->current_screen_slug();
		if ( null === $slug ) {
			return $parent_file;
		}
		if ( isset( self::ALIAS_OWNERS[ $slug ] ) ) {
			// Core re-resolves the parent right after this filter (get_admin_page_parent()
			// in menu-header.php) and finds hidden aliases under the empty parent, which
			// collapses the menu. On our own alias screens only, map that empty parent
			// to the AI Site Assistant menu for this request.
			global $_wp_real_parent_file;
			$_wp_real_parent_file[''] = self::SLUG_HOME; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- request-scoped menu parent for a hidden alias of this plugin.
		}
		return self::SLUG_HOME;
	}

	/** Highlight the visible item a hidden alias belongs to. */
	public function submenu_file( $submenu_file ) {
		$slug = $this->current_screen_slug();
		if ( null === $slug ) {
			return $submenu_file;
		}

		return self::ALIAS_OWNERS[ $slug ] ?? $slug;
	}

	/**
	 * Explains a table the database refused, on the Plugins screen and on this plugin's own screens.
	 * It disappears by itself as soon as every table exists.
	 */
	public function tables_notice(): void {
		$screen = get_current_screen();
		if ( null === $this->current_screen_slug() && ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) ) {
			return;
		}
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$missing = Schema::missing_tables();
		if ( array() === $missing ) {
			return;
		}
		?>
		<div class="notice notice-error">
			<p>
				<strong>
					<?php
					/* translators: %s: comma-separated list of database table names. */
					echo esc_html( sprintf( __( 'WhiteStudio AI Site Assistant could not create or update these database tables: %s', 'whitestudio-ai-site-assistant' ), implode( ', ', $missing ) ) );
					?>
				</strong>
			</p>
			<p><?php esc_html_e( 'The features that store data in them stay empty until this is fixed. Ask your hosting provider to let the WordPress database user create, alter and drop tables. The plugin tries again every five minutes; to try right away, deactivate it and activate it again.', 'whitestudio-ai-site-assistant' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Tells the owner on the Dashboard, Plugins and Updates screens that AI features stopped with the update;
	 * see Settings::migrate_default_provider(). It disappears by itself as soon as a provider is chosen or no
	 * key is left, and an owner who does not want AI can dismiss it.
	 */
	public function provider_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'update-core' ), true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$manager = new ProviderManager();
		if ( in_array( $manager->missing(), array( 'server_key', 'stored_key' ), true ) && (int) get_option( SettingsPage::VERIFIED_OPTION, 0 ) > 0 ) {
			// A saved connection stopped without a decision of the owner, usually because the key on the server was replaced or removed.
			?>
			<div class="notice notice-warning">
				<p><strong><?php esc_html_e( 'WhiteStudio AI Site Assistant: AI features are stopped.', 'whitestudio-ai-site-assistant' ); ?></strong></p>
				<p>
					<?php echo esc_html( $manager->missing_message() ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG_SETUP ) ); ?>"><?php esc_html_e( 'Open Setup', 'whitestudio-ai-site-assistant' ); ?></a>
				</p>
			</div>
			<?php
			return;
		}
		if ( ! Settings::get( 'provider_cleared', false ) || '' !== Settings::saved_provider() || ! WpConnectors::has_api_key() ) {
			return;
		}
		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_PROVIDER_ACTION ), self::DISMISS_PROVIDER_ACTION );
		?>
		<div class="notice notice-warning">
			<p><strong><?php esc_html_e( 'WhiteStudio AI Site Assistant: AI features are stopped until you choose an AI provider.', 'whitestudio-ai-site-assistant' ); ?></strong></p>
			<p>
				<?php esc_html_e( 'An API key exists, but no saved choice of a provider was found. Nothing is sent before you choose one in Setup.', 'whitestudio-ai-site-assistant' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG_SETUP ) ); ?>"><?php esc_html_e( 'Open Setup', 'whitestudio-ai-site-assistant' ); ?></a>
				|
				<a href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Do not show this again', 'whitestudio-ai-site-assistant' ); ?></a>
			</p>
		</div>
		<?php
	}

	/** Handles the link in provider_notice(), then returns to the screen it was on. */
	public function dismiss_provider_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'whitestudio-ai-site-assistant' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DISMISS_PROVIDER_ACTION );
		Settings::update( array( 'provider_cleared' => false ) );
		$referer = wp_get_referer();
		wp_safe_redirect( false !== $referer ? $referer : admin_url() );
		exit;
	}

	/** Lets the stylesheet paint the mockup canvas colour behind plugin screens. */
	public function body_class( $classes ): string {
		$classes = (string) $classes;
		return null === $this->current_screen_slug() ? $classes : trim( $classes . ' wsaisa-admin' );
	}

	/**
	 * Per-screen scripts. key = page slug, value = list of [filename, localized-object-name].
	 */
	private const SCREEN_SCRIPTS = array(
		self::SLUG_SETUP         => array( array( 'setup-wizard.js', 'WSAISAAI' ) ),
		self::SLUG_INTEGRATIONS  => array( array( 'integrations.js', 'WSAISAAI' ) ),
		self::SLUG_FORM_BUILDER  => array(),
		self::SLUG_HISTORY       => array(),
		self::SLUG_FORMS         => array( array( 'native-forms.js', 'WSAISAAI' ) ),
		self::SLUG_LOGS          => array(),
		self::SLUG_CHAT          => array( array( 'chat.js', 'WSAISAChat' ), array( 'voice.js', 'WSAISAAI' ) ),
		self::SLUG_KB            => array( array( 'knowledge-base.js', 'WSAISAKB' ) ),
		self::SLUG_USAGE         => array( array( 'usage.js', 'WSAISAAI' ) ),
		self::SLUG_SETTINGS      => array( array( 'settings.js', 'WSAISAAI' ) ),
		self::SLUG_CONNECTIONS   => array( array( 'connections.js', 'WSAISAAI' ) ),
		self::SLUG_WC            => array( array( 'woocommerce.js', 'WSAISAAI' ) ),
		self::SLUG_WC_DASHBOARD  => array( array( 'woocommerce.js', 'WSAISAAI' ) ),
		self::SLUG_CONVERSATIONS => array(
			array( 'answer-widget.js', 'WSAISAAI' ),
			array( 'answer-handoff.js', 'WSAISAAI' ),
			array( 'answer-voice.js', 'WSAISAAI' ),
		),
		self::SLUG_WIDGET        => array( array( 'widget-settings.js', 'WSAISAAI' ) ),
		self::SLUG_HANDOFFS      => array( array( 'handoff-inbox.js', 'WSAISAAI' ) ),
		self::SLUG_FORM_STUDIO   => array( array( 'form-builder.js', 'WSAISAAI' ) ),
	);

	/** Shared helpers (toast, banner dismissal, confirm dialog, expired session) for every screen, and for the assistant in the Easy Form Builder editor. */
	public static function enqueue_shell(): void {
		wp_enqueue_script( 'wsaisa-shell', WSAISA_URL . 'assets/admin/shell.js', array(), WSAISA_VERSION, true );
		wp_localize_script(
			'wsaisa-shell',
			'WSAISAShellConfig',
			array(
				'dismiss'        => __( 'Dismiss', 'whitestudio-ai-site-assistant' ),
				'cancel'         => __( 'Cancel', 'whitestudio-ai-site-assistant' ),
				'sessionExpired' => __( 'Your session on this page has expired. Copy the text you typed, then reload the page and sign in again if WordPress asks you to.', 'whitestudio-ai-site-assistant' ),
			)
		);
	}

	public function enqueue_assets( string $hook ): void {
		unset( $hook ); // Slug is resolved from the request, not the hook suffix (which is ambiguous across our slugs).
		$slug = $this->current_screen_slug();
		if ( null === $slug ) {
			return;
		}

		// One stylesheet for every screen: the wireframe's design system.
		// The webfonts ship inside the plugin, so no request leaves the site.
		wp_enqueue_style( 'wsaisa-fonts', WSAISA_URL . 'assets/fonts/fonts.css', array(), WSAISA_VERSION );
		wp_enqueue_style( 'wsaisa-ui', WSAISA_URL . 'assets/admin/wsaisa-ui.css', array( 'wsaisa-fonts' ), WSAISA_VERSION );

		self::enqueue_shell();

		$conf = array(
			'restUrl' => rest_url( RestRoutes::NAMESPACE . '/' ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'usage'   => ( new UsageTracker() )->get_threshold_warning(),
			'i18n'    => $this->script_strings(),
		);

		$scripts = self::SCREEN_SCRIPTS[ $slug ] ?? array();
		if ( self::SLUG_FORM_BUILDER === $slug ) {
			$view = ContentStudioNavigation::current_view();
			if ( ContentStudioNavigation::VIEW_FORMS === $view ) {
				$scripts = array( array( 'form-builder.js', 'WSAISAAI' ) );
			} elseif ( ContentStudioNavigation::TAB_HISTORY === $view ) {
				$scripts = array();
			} else {
				$scripts = array( array( 'content-studio.js', 'WSAISAAI' ) );
			}
		}

		foreach ( $scripts as $script ) {
			list($file, $object) = $script;
			$handle              = 'wsaisa-' . pathinfo( $file, PATHINFO_FILENAME );
			wp_enqueue_script( $handle, WSAISA_URL . 'assets/admin/' . $file, array( 'wsaisa-shell' ), WSAISA_VERSION, true );
			wp_localize_script( $handle, $object, $conf );
		}
	}

	/**
	 * Strings the shared scripts need. Kept here so every screen's JS reads the
	 * translated copy rather than hard-coded English.
	 *
	 * @return array<string, string>
	 */
	private function script_strings(): array {
		return array(
			'dismiss'                    => __( 'Dismiss', 'whitestudio-ai-site-assistant' ),
			'testing'                    => __( 'Testing…', 'whitestudio-ai-site-assistant' ),
			'testingBody'                => __( 'A short request was sent to the provider.', 'whitestudio-ai-site-assistant' ),
			'testOk'                     => __( 'Connection works', 'whitestudio-ai-site-assistant' ),
			'testOkBody'                 => __( 'Valid response received. You can continue.', 'whitestudio-ai-site-assistant' ),
			'testFail'                   => __( 'Key or endpoint was rejected', 'whitestudio-ai-site-assistant' ),
			'testFailBody'               => __( 'Replace the key or check the custom endpoint.', 'whitestudio-ai-site-assistant' ),
			'networkError'               => __( 'Network error. Please try again.', 'whitestudio-ai-site-assistant' ),
			'sending'                    => __( 'Sending test…', 'whitestudio-ai-site-assistant' ),
			'deliveryOk'                 => __( 'Test accepted.', 'whitestudio-ai-site-assistant' ),
			'deliveryFail'               => __( 'Test failed.', 'whitestudio-ai-site-assistant' ),
			'copy'                       => __( 'Copy', 'whitestudio-ai-site-assistant' ),
			'copied'                     => __( 'Copied', 'whitestudio-ai-site-assistant' ),
			'shortcodeCopied'            => __( 'Shortcode copied. Paste it into any page or post.', 'whitestudio-ai-site-assistant' ),
			'copyFailed'                 => __( 'Could not copy. Select the shortcode and copy it yourself.', 'whitestudio-ai-site-assistant' ),
			'noChannels'                 => __( 'No channel is enabled, so the handoff button stays hidden from visitors.', 'whitestudio-ai-site-assistant' ),
			'iconTooLarge'               => __( 'That image is too large. Please use a PNG under 200 KB.', 'whitestudio-ai-site-assistant' ),
			'widgetSaving'               => __( 'Saving...', 'whitestudio-ai-site-assistant' ),
			'widgetSaved'                => __( 'Saved.', 'whitestudio-ai-site-assistant' ),
			'widgetSaveFailed'           => __( 'Could not save the Widget setting. Please try again.', 'whitestudio-ai-site-assistant' ),
			'handoffSaving'              => __( 'Saving...', 'whitestudio-ai-site-assistant' ),
			'handoffSaved'               => __( 'Saved.', 'whitestudio-ai-site-assistant' ),
			'handoffSaveFailed'          => __( 'Could not save the handoff channel. Please try again.', 'whitestudio-ai-site-assistant' ),
			'handoffConnectionPrompt'    => __( 'This contacts the provider to validate the saved credential. Continue?', 'whitestudio-ai-site-assistant' ),
			'handoffConnectionFailed'    => __( 'Could not check the connection. Please try again.', 'whitestudio-ai-site-assistant' ),
			'handoffReady'               => __( 'Ready', 'whitestudio-ai-site-assistant' ),
			'handoffNeedsSetup'          => __( 'Needs setup', 'whitestudio-ai-site-assistant' ),
			'handoffPaused'              => __( 'Paused', 'whitestudio-ai-site-assistant' ),
			'handoffNotConfigured'       => __( 'Not configured', 'whitestudio-ai-site-assistant' ),
			'handoffEdit'                => __( 'Edit', 'whitestudio-ai-site-assistant' ),
			'handoffConnect'             => __( 'Connect', 'whitestudio-ai-site-assistant' ),
			'handoffClose'               => __( 'Close', 'whitestudio-ai-site-assistant' ),
			'handoffNotSetUp'            => __( 'Not set up yet', 'whitestudio-ai-site-assistant' ),
			'handoffEmailAdmin'          => sprintf(
				/* translators: %s: WordPress administration email address. */
				__( 'Uses the WordPress administration email: %s', 'whitestudio-ai-site-assistant' ),
				sanitize_email( (string) get_option( 'admin_email', '' ) )
			),
			/* translators: %s: configured Telegram chat identifier. */
			'handoffTelegramSummary'     => __( 'Credential stored securely; chat %s', 'whitestudio-ai-site-assistant' ),
			/* translators: %s: configured recipient phone number. */
			'handoffTwilioSummary'       => __( 'Credentials stored securely; sends to %s', 'whitestudio-ai-site-assistant' ),
			'handoffChecking'            => __( 'Checking connection...', 'whitestudio-ai-site-assistant' ),
			'handoffVerified'            => __( 'Connection verified.', 'whitestudio-ai-site-assistant' ),
			'handoffDetailsSaved'        => __( 'Saved. The handoff card asks for these details from now on.', 'whitestudio-ai-site-assistant' ),
			'handoffDetailsFailed'       => __( 'Could not save the details. Please try again.', 'whitestudio-ai-site-assistant' ),
			'voiceSaving'                => __( 'Saving...', 'whitestudio-ai-site-assistant' ),
			'voiceSaved'                 => __( 'Saved.', 'whitestudio-ai-site-assistant' ),
			'voiceSaveFailed'            => __( 'Could not save the voice settings. Please try again.', 'whitestudio-ai-site-assistant' ),
			'voiceEnableFirst'           => __( 'Turn on transcribe + speak before playing a test phrase.', 'whitestudio-ai-site-assistant' ),
			'voiceTestPlaying'           => __( 'Playing a test phrase locally...', 'whitestudio-ai-site-assistant' ),
			'voiceTestDone'              => __( 'Test phrase finished in this browser.', 'whitestudio-ai-site-assistant' ),
			'voiceTestUnavailable'       => __( 'Speech output is not available in this browser.', 'whitestudio-ai-site-assistant' ),
			'voiceTestFailed'            => __( 'This browser could not play the test phrase.', 'whitestudio-ai-site-assistant' ),
			// T16: the voice tab rewrites these after a save, so they must arrive translated too.
			'voiceOn'                    => __( 'On', 'whitestudio-ai-site-assistant' ),
			'voicePaused'                => __( 'Paused', 'whitestudio-ai-site-assistant' ),
			'voiceAutoNoteOn'            => __( 'Uses the visitor’s browser speech engine. Off keeps voice input but shows the answer as text only.', 'whitestudio-ai-site-assistant' ),
			'voiceAutoNoteOff'           => __( 'Turn on transcribe + speak first to have replies read aloud.', 'whitestudio-ai-site-assistant' ),
			'voiceTestPhrase'            => __( 'This is a local AI Site Assistant voice test.', 'whitestudio-ai-site-assistant' ),
			'contentBriefRequired'       => __( 'Describe the draft first.', 'whitestudio-ai-site-assistant' ),
			'contentPlanning'            => __( 'Building a reviewable draft…', 'whitestudio-ai-site-assistant' ),
			'contentWriteDraft'          => __( 'Write a draft', 'whitestudio-ai-site-assistant' ),
			'contentWriting'             => __( 'Writing…', 'whitestudio-ai-site-assistant' ),
			'contentCreating'            => __( 'Creating your WordPress draft…', 'whitestudio-ai-site-assistant' ),
			'contentCreated'             => __( 'Draft created. Review and publish it from WordPress when you are ready.', 'whitestudio-ai-site-assistant' ),
			'contentOpenDraft'           => __( 'Open draft in WordPress', 'whitestudio-ai-site-assistant' ),
			'contentDraftSaved'          => __( 'Draft saved', 'whitestudio-ai-site-assistant' ),
			'contentJustNow'             => __( 'Just now', 'whitestudio-ai-site-assistant' ),
			'contentPost'                => __( 'Post', 'whitestudio-ai-site-assistant' ),
			'contentPage'                => __( 'Page', 'whitestudio-ai-site-assistant' ),
			'contentUntitledDraft'       => __( 'Untitled draft', 'whitestudio-ai-site-assistant' ),
			'contentRisk_low'            => __( 'Low', 'whitestudio-ai-site-assistant' ),
			'contentRisk_medium'         => __( 'Medium', 'whitestudio-ai-site-assistant' ),
			'contentRisk_high'           => __( 'High', 'whitestudio-ai-site-assistant' ),
			'setupSelectStorage'         => __( 'Choose a key-storage option to continue.', 'whitestudio-ai-site-assistant' ),
			'setupSelectProvider'        => __( 'Choose an AI service to continue.', 'whitestudio-ai-site-assistant' ),
			'setupTestRequired'          => __( 'Test a working provider key and model before continuing.', 'whitestudio-ai-site-assistant' ),
			'setupModelRequired'         => __( 'Enter or choose a model before continuing.', 'whitestudio-ai-site-assistant' ),
			'setupUntested'              => __( 'Not tested yet', 'whitestudio-ai-site-assistant' ),
			'setupUntestedBody'          => __( 'Run a short connection test before continuing.', 'whitestudio-ai-site-assistant' ),
			'setupNoKey'                 => __( 'Add an API key', 'whitestudio-ai-site-assistant' ),
			'setupUnauthorized'          => __( 'That key was rejected', 'whitestudio-ai-site-assistant' ),
			'setupPayment'               => __( 'Billing action required', 'whitestudio-ai-site-assistant' ),
			'setupRateLimit'             => __( 'Provider is rate limiting', 'whitestudio-ai-site-assistant' ),
			'setupUnreachable'           => __( 'Your server could not reach the provider', 'whitestudio-ai-site-assistant' ),
			'setupNotFound'              => __( 'Wrong endpoint or model', 'whitestudio-ai-site-assistant' ),
			'setupIncomplete'            => __( 'Connection details are incomplete', 'whitestudio-ai-site-assistant' ),
			'setupModelsEmpty'           => __( 'The key works, but no models came back. Type a model name or enable model access with the provider.', 'whitestudio-ai-site-assistant' ),
			'setupModelsUnsupported'     => __( 'This provider does not publish a model list. Type its model name above.', 'whitestudio-ai-site-assistant' ),
			'setupConnectorKey'          => __( 'This choice uses the key saved in WordPress Connectors.', 'whitestudio-ai-site-assistant' ),
			'setupGetKeyFrom'            => __( 'Get a key from {provider}.', 'whitestudio-ai-site-assistant' ),
			'setupEmbeddingsSupported'   => __( 'This provider supports embeddings. ', 'whitestudio-ai-site-assistant' ),
			'setupEmbeddingsUnsupported' => __( 'This provider does not publish an embeddings endpoint. ', 'whitestudio-ai-site-assistant' ),
		);
	}

	/**
	 * Resolve the exact AI Site Assistant admin page slug from the request, or null if not one of ours.
	 */
	private function current_screen_slug(): ?string {
		$page  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only asset routing, no state change.
		$known = array(
			self::SLUG_SETUP,
			self::SLUG_HOME,
			self::SLUG_FORM_BUILDER,
			self::SLUG_FORMS,
			self::SLUG_HISTORY,
			self::SLUG_EFB,
			self::SLUG_CONNECTIONS,
			self::SLUG_CHAT,
			self::SLUG_KB,
			self::SLUG_USAGE,
			self::SLUG_WIDGET,
			self::SLUG_WC,
			self::SLUG_WC_DASHBOARD,
			self::SLUG_SETTINGS,
			self::SLUG_LOGS,
			self::SLUG_INTEGRATIONS,
			self::SLUG_HANDOFFS,
			self::SLUG_CONVERSATIONS,
			self::SLUG_FORM_STUDIO,
		);

		return in_array( $page, $known, true ) ? $page : null;
	}

	public function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}
}
