<?php
/**
 * Read-only local WordPress smoke test for AI Site Assistant admin asset routing.
 *
 * Each known slug must receive the shared shell and UI stylesheet, while only
 * its declared page script(s) are queued. This catches a missing enqueue before
 * browser/visual QA turns it into a blank or non-functional screen.
 *
 * Run: C:\xampp\php\php.exe tests\local_admin_assets_smoke.php
 */
declare(strict_types=1);

define( 'WP_ADMIN', true );
require ( getenv( 'WSAISA_WP_ROOT' ) ?: 'C:/xampp/htdocs/wp' ) . '/wp-load.php';

use WSAISA\Admin\AdminMenu;

wp_set_current_user( 1 );

$routes = array(
	AdminMenu::SLUG_SETUP        => array( 'setup-wizard.js' ),
	AdminMenu::SLUG_HOME         => array(),
	// Bare Content Studio opens the canonical Write tab; the retained legacy
	// `mode=forms` deep link is checked by the Content Studio navigation
	// integration. Form Studio (D-23) is its own top-level page below and
	// renders the form composer, which is driven by form-builder.js.
	AdminMenu::SLUG_FORM_BUILDER => array( 'content-studio.js' ),
	AdminMenu::SLUG_FORM_STUDIO  => array( 'form-builder.js' ),
	AdminMenu::SLUG_FORMS        => array( 'native-forms.js' ),
	AdminMenu::SLUG_HISTORY      => array(),
	AdminMenu::SLUG_EFB          => array(),
	AdminMenu::SLUG_CONNECTIONS  => array( 'connections.js' ),
	AdminMenu::SLUG_CHAT         => array( 'chat.js', 'voice.js' ),
	AdminMenu::SLUG_KB           => array( 'knowledge-base.js' ),
	AdminMenu::SLUG_USAGE        => array( 'usage.js' ),
	// The advanced widget page no longer embeds the handoff inbox; that lives on its own page.
	AdminMenu::SLUG_WIDGET       => array( 'widget-settings.js' ),
	AdminMenu::SLUG_WC           => array( 'woocommerce.js' ),
	AdminMenu::SLUG_WC_DASHBOARD => array( 'woocommerce.js' ),
	AdminMenu::SLUG_SETTINGS     => array( 'settings.js' ),
	AdminMenu::SLUG_LOGS         => array(),
	AdminMenu::SLUG_INTEGRATIONS => array( 'integrations.js' ),
	AdminMenu::SLUG_HANDOFFS     => array( 'handoff-inbox.js' ),
	AdminMenu::SLUG_CONVERSATIONS => array( 'answer-widget.js', 'answer-handoff.js', 'answer-voice.js' ),
);

$menu     = new AdminMenu();
$failures = array();

foreach ( $routes as $slug => $files ) {
	$_GET = array( 'page' => $slug );
	wp_styles()->queue  = array();
	wp_scripts()->queue = array();
	$menu->enqueue_assets( 'test_page_wsaisa' );

	$styles  = wp_styles();
	$scripts = wp_scripts();
	$expected_script_handles = array( 'wsaisa-shell' );
	foreach ( $files as $file ) {
		$expected_script_handles[] = 'wsaisa-' . pathinfo( $file, PATHINFO_FILENAME );
	}

	$has_common_assets = in_array( 'wsaisa-fonts', $styles->queue, true )
		&& in_array( 'wsaisa-ui', $styles->queue, true )
		&& in_array( 'wsaisa-shell', $scripts->queue, true );
	$has_expected_scripts = array() === array_diff( $expected_script_handles, $scripts->queue );
	// Only the declared page scripts may be queued: a wrong script on a page
	// (for example the Content Studio writer on Form Studio) is a dead screen.
	$queued_plugin_scripts = array_values(
		array_filter(
			$scripts->queue,
			static function ( string $handle ): bool {
				return 0 === strpos( $handle, 'wsaisa-' );
			}
		)
	);
	$has_expected_scripts = $has_expected_scripts && array() === array_diff( $queued_plugin_scripts, $expected_script_handles );
	$has_local_files = array_reduce(
		$files,
		static function ( bool $carry, string $file ): bool {
			return $carry && is_readable( dirname( __DIR__ ) . '/assets/admin/' . $file );
		},
		true
	);
	$has_shell_config = false !== strpos( (string) ( $scripts->get_data( 'wsaisa-shell', 'data' ) ?? '' ), 'WSAISAShellConfig' );

	$passed = $has_common_assets && $has_expected_scripts && $has_local_files && $has_shell_config;
	echo ( $passed ? 'PASS ' : 'FAIL ' ) . $slug . ' asset contract' . PHP_EOL;
	if ( ! $passed ) {
		$failures[] = $slug;
		echo '  common=' . ( $has_common_assets ? 'yes' : 'no' ) . ' expected_scripts=' . ( $has_expected_scripts ? 'yes' : 'no' ) . ' files=' . ( $has_local_files ? 'yes' : 'no' ) . ' shell_config=' . ( $has_shell_config ? 'yes' : 'no' ) . PHP_EOL;
	}
}

$font_src = (string) ( wp_styles()->registered['wsaisa-fonts']->src ?? '' );
$font_css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/fonts/fonts.css' );
$font_ok  = 0 === strpos( $font_src, (string) WSAISA_URL )
	&& false !== strpos( $font_css, "font-family: 'Plus Jakarta Sans'" )
	&& false !== strpos( $font_css, "font-family: 'JetBrains Mono'" )
	&& false === strpos( $font_css, '//' . 'fonts.' );
echo ( $font_ok ? 'PASS ' : 'FAIL ' ) . 'bundled font stylesheet serves sans and mono families from the plugin folder' . PHP_EOL;
if ( ! $font_ok ) {
	$failures[] = 'font';
}

$_GET = array();
exit( array() === $failures ? 0 : 1 );
