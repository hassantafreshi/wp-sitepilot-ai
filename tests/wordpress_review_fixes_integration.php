<?php
/**
 * Local WordPress contracts for the fixes made after the WordPress.org plugin
 * review (rename, trialware, sanitization, escaping, password-protected posts,
 * bundled fonts, WordPress AI Client).
 *
 * Fixture posts carry a marker and are deleted by ID in finally; the settings
 * option, knowledge-base rows written here, the active user and $_POST are
 * restored in finally. Outbound HTTP and mail are blocked for the whole run,
 * and every attempt is counted.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use WSAISA\Admin\AdminMenu;
use WSAISA\Content\ContentIndexer;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Core\Settings;
use WSAISA\Frontend\ChatWidget;
use WSAISA\Frontend\ChatWidgetSettings;
use WSAISA\Providers\ProviderManager;
use WSAISA\Providers\WordPressAiClientProvider;
use WSAISA\Security\Kses;

$missing       = new stdClass();
$original      = get_option( Settings::OPTION, $missing );
$original_user = get_current_user_id();
$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- snapshot for restore.
$checks        = array();
$outbound      = array();
$created_posts = array();
$marker        = 'wsaisa-review-fixture-' . wp_generate_password( 6, false );
$kb            = new KnowledgeBase();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

$block_http = static function ( $pre, $args, $url ) use ( &$outbound ) {
	unset( $pre, $args );
	$outbound[] = (string) $url;
	return new WP_Error( 'wsaisa_test_blocked', 'Outbound HTTP is blocked in this test.' );
};
$block_mail = static function () use ( &$outbound ) {
	$outbound[] = 'mail';
	return false;
};
add_filter( 'pre_http_request', $block_http, 1, 3 );
add_filter( 'pre_wp_mail', $block_mail, 1 );

/**
 * Element-by-element fingerprint of an HTML fragment: tag name plus every
 * attribute name and value. Used to prove wp_kses() with Kses::rules() keeps
 * the plugin's own markup intact.
 *
 * @return string[]
 */
$fingerprint = static function ( string $html ): array {
	$doc      = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?><div id="wsaisa-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	$out = array();
	foreach ( $doc->getElementsByTagName( '*' ) as $node ) {
		$attrs = array();
		foreach ( $node->attributes as $attr ) {
			// safecss_filter_attr() drops a trailing semicolon; the declarations are unchanged.
			$value   = 'style' === strtolower( $attr->name ) ? rtrim( trim( $attr->value ), ';' ) : $attr->value;
			$attrs[] = strtolower( $attr->name ) . '=' . $value;
		}
		sort( $attrs );
		$out[] = strtolower( $node->nodeName ) . '[' . implode( '|', $attrs ) . ']';
	}
	return $out;
};

try {
	$admin = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	wp_set_current_user( (int) ( $admin[0] ?? 1 ) );

	// --- Identity --------------------------------------------------------
	$data = get_plugin_data( WSAISA_FILE, false, false );
	$check( 'WhiteStudio AI Site Assistant' === $data['Name'], 'Plugin header name is WhiteStudio AI Site Assistant' );
	$check( 'whitestudio-ai-site-assistant' === $data['TextDomain'], 'Text domain matches the new slug' );
	$check( 'https://aiss.whitestudio.team' === $data['PluginURI'], 'Plugin URI is aiss.whitestudio.team' );
	$check( 'WhiteStudio' === $data['AuthorName'] || 'WhiteStudio' === wp_strip_all_tags( $data['Author'] ), 'Author is WhiteStudio' );
	$readme = (string) file_get_contents( WSAISA_DIR . 'readme.txt' );
	$check( 0 === strpos( $readme, '=== WhiteStudio AI Site Assistant ===' ), 'readme.txt title matches the plugin name' );
	$check( false !== strpos( $readme, 'Contributors: hassantafreshi, whitestudio' ), 'readme.txt lists the WordPress.org contributors' );

	$sources = '';
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( WSAISA_DIR . 'includes', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( in_array( $file->getExtension(), array( 'php', 'json' ), true ) ) {
			$sources .= file_get_contents( $file->getPathname() );
		}
	}
	foreach ( glob( WSAISA_DIR . 'assets/*/*.{js,css}', GLOB_BRACE ) as $asset ) {
		$sources .= file_get_contents( $asset );
	}
	$sources .= $readme . file_get_contents( WSAISA_FILE );
	$check( 0 === preg_match( '/auto ?pilot/i', $sources ), 'No "AutoPilot" remains in shipped code, assets or readme' );
	$check( 0 === preg_match( '/\bCopilot\b/', strip_tags( $readme ) ), 'readme.txt does not use the Copilot trademark' );

	// --- Trialware ---------------------------------------------------------
	$check( ! class_exists( '\\WSAISA\\Efb\\EfbLicense' ), 'The Easy Form Builder licence reader is gone' );
	$check( 0 === preg_match( '/Free Plus|upgrade_required|upgrade_url|pro_show_efb|#price|emsfb_pro/', $sources ), 'No licence check, upgrade prompt or pricing link remains' );

	// --- Bundled fonts, no remote assets ------------------------------------
	$_GET['page'] = AdminMenu::SLUG_HOME;
	( new AdminMenu() )->enqueue_assets( 'toplevel_page_' . AdminMenu::SLUG_HOME );
	$remote = array();
	foreach ( wp_styles()->registered as $handle => $style ) {
		if ( 0 === strpos( (string) $handle, 'wsaisa' ) && is_string( $style->src ) && false === strpos( $style->src, (string) WSAISA_URL ) ) {
			$remote[] = $style->src;
		}
	}
	foreach ( wp_scripts()->registered as $handle => $script ) {
		if ( 0 === strpos( (string) $handle, 'wsaisa' ) && is_string( $script->src ) && false === strpos( $script->src, (string) WSAISA_URL ) ) {
			$remote[] = $script->src;
		}
	}
	unset( $_GET['page'] );
	$check( array() === $remote, 'Every plugin style and script is served from the plugin folder' . ( array() === $remote ? '' : ': ' . implode( ', ', $remote ) ) );
	$check( wp_style_is( 'wsaisa-fonts', 'enqueued' ), 'The bundled webfont stylesheet is enqueued on plugin screens' );
	$check( is_readable( WSAISA_DIR . 'assets/fonts/plus-jakarta-sans-latin.woff2' ) && is_readable( WSAISA_DIR . 'assets/fonts/OFL-PlusJakartaSans.txt' ), 'Font files and their OFL licence ship with the plugin' );

	// --- Escaping keeps the plugin's own markup intact -----------------------
	update_option(
		Settings::OPTION,
		array(
			'public_assistant_enabled' => true,
			'widget'                   => array( 'enabled' => true ),
		),
		false
	);
	$widget_html = ( new ChatWidget() )->render();
	$check( '' !== $widget_html, 'Chat widget renders for the kses comparison' );
	$kept = wp_kses( $widget_html, Kses::rules(), Kses::protocols() );
	$check( $fingerprint( $widget_html ) === $fingerprint( $kept ), 'wp_kses() with Kses::rules() keeps every chat widget element and attribute' );
	$check( false === stripos( wp_kses( '<img src="x" onerror="alert(1)"><script>alert(1)</script>', Kses::rules(), Kses::protocols() ), 'onerror' ), 'Kses::rules() strips event handlers and scripts' );

	$form_id = wp_insert_post(
		array(
			'post_type'   => \WSAISA\Connectors\NativeFormConnector::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => 'Form ' . $marker,
		)
	);
	if ( $form_id > 0 ) {
		$created_posts[] = (int) $form_id;
		update_post_meta(
			(int) $form_id,
			\WSAISA\Connectors\NativeFormConnector::META_KEY,
			array(
				'title'  => 'Form ' . $marker,
				'fields' => array(
					array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ),
					array( 'key' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true ),
					array( 'key' => 'topic', 'type' => 'select', 'label' => 'Topic', 'options' => array( 'A', 'B' ) ),
					array( 'key' => 'msg', 'type' => 'textarea', 'label' => 'Message' ),
					array( 'key' => 'ok', 'type' => 'checkbox', 'label' => 'Agree', 'options' => array( 'Yes' ) ),
				),
			)
		);
		$form_html = ( new \WSAISA\Frontend\FormShortcode() )->render( array( 'id' => (string) $form_id ) );
		$check( false !== strpos( $form_html, '<form' ), 'Native form renders for the kses comparison' );
		$check( $fingerprint( $form_html ) === $fingerprint( wp_kses( $form_html, Kses::rules(), Kses::protocols() ) ), 'wp_kses() with Kses::rules() keeps every form control and attribute' );
	}

	// --- Widget icon upload: raster only -------------------------------------
	$settings_page = new ChatWidgetSettings();
	$sanitize      = new ReflectionMethod( ChatWidgetSettings::class, 'sanitize_icons' );
	$sanitize->setAccessible( true );
	$png  = 'data:image/png;base64,' . base64_encode( base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ) );
	$svg  = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>' );
	$fake = 'data:image/png;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>' );
	$keys = Settings::WIDGET_ICON_KEYS;
	$out  = $sanitize->invoke(
		$settings_page,
		array(
			$keys[0] => $png,
			$keys[1] => $svg,
			$keys[2] => $fake,
		),
		array()
	);
	$check( ( $out[ $keys[0] ] ?? '' ) === $png, 'A real PNG icon is accepted' );
	$check( ! isset( $out[ $keys[1] ] ), 'An SVG icon is refused' );
	$check( ! isset( $out[ $keys[2] ] ), 'An SVG disguised as a PNG is refused' );

	// --- Password-protected posts never reach the public knowledge base ------
	$public_id = wp_insert_post(
		array(
			'post_status'  => 'publish',
			'post_title'   => 'Public ' . $marker,
			'post_content' => 'Public body.',
		)
	);
	$locked_id = wp_insert_post(
		array(
			'post_status'   => 'publish',
			'post_title'    => 'Locked ' . $marker,
			'post_content'  => 'Secret body.',
			'post_password' => 'hunter2',
		)
	);
	$created_posts[] = (int) $public_id;
	$created_posts[] = (int) $locked_id;
	foreach ( array( $public_id => 'public summary', $locked_id => 'secret summary' ) as $id => $summary ) {
		$kb->upsert(
			array(
				'post_id'      => (int) $id,
				'post_type'    => 'post',
				'title'        => get_the_title( (int) $id ),
				'summary'      => $summary . ' ' . $marker,
				'keywords'     => $marker,
				'category'     => '',
				'content_type' => 'post',
				'content_hash' => md5( (string) $id ),
				'token_count'  => 1,
			)
		);
	}
	$found = wp_list_pluck( $kb->search( $marker, 10 ), 'post_id' );
	$check( in_array( (string) $public_id, array_map( 'strval', $found ), true ), 'Knowledge-base search still returns a public post' );
	$check( ! in_array( (string) $locked_id, array_map( 'strval', $found ), true ), 'Knowledge-base search never returns a password-protected post' );
	$context = $kb->get_context_with_refs( 200, 200000 );
	$check( false === strpos( $context['context'], 'secret summary' ), 'Chat context never includes a password-protected summary' );
	$check( false === strpos( $kb->get_context_for_ai( 200, 200000 ), 'secret summary' ), 'AI context never includes a password-protected summary' );

	$indexer = new ContentIndexer();
	$result  = $indexer->index_single( (int) $locked_id );
	$check( 'skipped' === $result['status'], 'Indexing a password-protected post is skipped' );
	$check( null === $kb->get_by_post_id( (int) $locked_id ), 'Indexing a password-protected post removes its existing entry' );
	$check( 1 >= 0 && $indexer->get_total_posts( array( 'post_types' => array( 'post' ) ) ) === (int) ( new WP_Query( array( 'post_type' => 'post', 'post_status' => 'publish', 'has_password' => false, 'fields' => 'ids', 'posts_per_page' => 1 ) ) )->found_posts, 'The indexable count leaves password-protected posts out' );

	// Adding a password to an indexed post removes it straight away.
	wp_update_post(
		array(
			'ID'            => (int) $public_id,
			'post_password' => 'later',
		)
	);
	$check( null === $kb->get_by_post_id( (int) $public_id ), 'Adding a password to a published post removes it from the knowledge base at once' );

	// --- WordPress AI Client --------------------------------------------------
	$check( WordPressAiClientProvider::is_available() === function_exists( 'wp_ai_client_prompt' ), 'AI Client availability follows wp_ai_client_prompt()' );
	if ( WordPressAiClientProvider::is_available() ) {
		$presets = Settings::presets();
		$check( array_key_first( $presets ) === WordPressAiClientProvider::PRESET, 'WordPress AI is offered first in the provider list on WordPress 7+' );
		$check( ! Settings::preset_needs_key( WordPressAiClientProvider::PRESET ), 'The WordPress AI preset needs no plugin-held key' );

		update_option(
			Settings::OPTION,
			array(
				'provider' => WordPressAiClientProvider::PRESET,
				'base_url' => '',
				'model'    => WordPressAiClientProvider::SITE_DEFAULT_MODEL,
			),
			false
		);
		$manager = new ProviderManager();
		$check( $manager->is_configured(), 'Choosing WordPress AI counts as a configured provider' );
		$health = $manager->make()->health_check();
		$ready  = WordPressAiClientProvider::is_ready();
		$check( $ready || ( ! $health['ok'] && 'wp_ai_not_configured' === $health['code'] ), 'With no connector set up, the health check says so instead of failing silently' );

		$sent_before = count( $outbound );
		$test        = rest_do_request( new WP_REST_Request( 'POST', '/wsaisa/v1/provider/test' ) );
		$check( in_array( $test->get_status(), array( 200, 400 ), true ), 'Setup "Check connection" answers for WordPress AI' );
		$check( count( $outbound ) === $sent_before, 'Checking WordPress AI with no connector sends no request' );
	}

	$check( array() === $outbound, 'Nothing was sent anywhere during the run' . ( array() === $outbound ? '' : ': ' . implode( ', ', $outbound ) ) );
} catch ( Throwable $error ) {
	$check( false, 'Review-fix contracts complete without a fatal error: ' . $error->getMessage() . ' @ ' . $error->getFile() . ':' . $error->getLine() );
} finally {
	foreach ( $created_posts as $created_id ) {
		wp_clear_scheduled_hook( \WSAISA\Content\ContentHooks::CRON_ACTION, array( $created_id ) );
		$kb->delete_by_post_id( (int) $created_id );
		$entry = get_post( $created_id );
		if ( $entry instanceof WP_Post && false !== strpos( $entry->post_title, $marker ) ) {
			wp_delete_post( $created_id, true );
		}
	}
	if ( $original === $missing ) {
		delete_option( Settings::OPTION );
	} else {
		update_option( Settings::OPTION, $original, false );
	}
	$_POST = $original_post;
	wp_set_current_user( $original_user );
	remove_filter( 'pre_http_request', $block_http, 1 );
	remove_filter( 'pre_wp_mail', $block_mail, 1 );
}

$failed = array_filter( $checks, static fn( array $item ): bool => ! $item['ok'] );
foreach ( $checks as $item ) {
	echo ( $item['ok'] ? 'PASS ' : 'FAIL ' ) . $item['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
