<?php
/**
 * Local WordPress contracts for the Easy Form Builder assistant details page.
 *
 * Proves the page lists exactly the operations the customise skill executes, every area the
 * capability catalog refuses, catalog-derived counts and the last applied change from the
 * activity log. The log option, the user and the locale are restored in finally.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Admin\EasyFormBuilderPage;
use WSAISA\Connectors\EasyFormBuilderConnector;
use WSAISA\Core\Settings;
use WSAISA\Efb\EfbCustomizeSkill;
use WSAISA\Efb\EfbEdition;
use WSAISA\Logging\Logger;

const EFB_DETAILS_LOG_OPTION = 'wsaisa_logs';

$original_settings = get_option( Settings::OPTION, null );

$missing       = new stdClass();
$original_logs = get_option( EFB_DETAILS_LOG_OPTION, $missing );
$original_user = get_current_user_id();
$checks        = array();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

$render = static function (): string {
	ob_start();
	( new EasyFormBuilderPage() )->render();
	return (string) ob_get_clean();
};

try {
	wp_set_current_user( 1 );
	switch_to_locale( 'en_US' );

	$ready   = ! empty( ( new EasyFormBuilderConnector() )->get_health()['available'] );
	$catalog = json_decode( (string) file_get_contents( WSAISA_DIR . 'includes/Efb/efb-capability-catalog.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled plugin asset.
	$blocked = count( (array) ( $catalog['safe_ai_contract']['blocked'] ?? array() ) );
	$writable = 0;
	foreach ( array( 'field_properties', 'form_properties' ) as $section ) {
		foreach ( (array) ( $catalog[ $section ] ?? array() ) as $key => $entry ) {
			if ( is_array( $entry ) && true === ( $entry['ai_writable'] ?? false ) && ! in_array( $key, EfbEdition::limits()['properties'], true ) ) {
				++$writable;
			}
		}
	}

	update_option( EFB_DETAILS_LOG_OPTION, array(), false );
	$html = $render();
	$check( false !== strpos( $html, 'data-sp-efb-state="' . ( $ready ? 'available' : 'unavailable' ) . '"' ), 'The page states the real Easy Form Builder connection' );
	$check( count( EfbCustomizeSkill::OPS ) === substr_count( $html, 'data-sp-efb-op="' ), 'Every operation the assistant executes is listed, and nothing more' );
	foreach ( EfbCustomizeSkill::OPS as $op ) {
		if ( false === strpos( $html, 'data-sp-efb-op="' . $op . '"' ) ) {
			$check( false, 'Operation ' . $op . ' is listed' );
		}
	}
	$check( $blocked > 0 && $blocked === substr_count( $html, 'data-sp-efb-blocked' ), 'Every area the catalog refuses is listed as never' );
	$check( false !== strpos( $html, 'Nothing applied yet.' ), 'Without an applied change the page says so honestly' );
	if ( $ready ) {
		$check(
			false !== strpos( $html, 'data-sp-efb-writable="' . $writable . '"' ) && false !== strpos( $html, 'page=Emsfb' ),
			'A connected page shows the catalog AI-writable count and links to the Easy Form Builder forms'
		);
	} else {
		$check(
			false !== strpos( $html, 'plugin-install.php' ) || false !== strpos( $html, 'plugins.php?s=easy+form+builder' ),
			'An unavailable connection offers to install, activate or update Easy Form Builder'
		);
	}

	// WordPress answers a person without the capability with an error page, so there is a sentence instead of a link.
	$no_plugins = static fn( array $caps ): array => array_merge( $caps, array( 'install_plugins' => false, 'activate_plugins' => false ) );
	add_filter( 'wsaisa_efb_available', '__return_false' );
	$may_install = $render();
	add_filter( 'user_has_cap', $no_plugins );
	$may_not = $render();
	remove_filter( 'user_has_cap', $no_plugins );
	remove_filter( 'wsaisa_efb_available', '__return_false' );
	$check(
		1 === preg_match( '/plugin-install\.php|plugins\.php/', $may_install ) && ! str_contains( $may_install, 'data-sp-efb-no-install' )
		&& 0 === preg_match( '/plugin-install\.php|plugins\.php/', $may_not ) && str_contains( $may_not, 'data-sp-efb-no-install' ) && str_contains( $may_not, 'Ask the person who manages the plugins of this site' ),
		'Only a person who may install or activate plugins gets the button for it; anybody else reads who can do it'
	);

	if ( $ready ) {
		Settings::update( array( 'efb_copilot_enabled' => false ) );
		$off = $render();
		Settings::update( array( 'efb_copilot_enabled' => true ) );
		$check(
			false !== strpos( $off, 'data-sp-efb-state="off"' ) && false !== strpos( $off, 'is turned off' ) && false !== strpos( $off, 'page=wsaisa-integrations' ) && false === strpos( $off, 'Connected to Easy Form Builder' ),
			'With the integration off the page says so and links to Integrations'
		);
	}

	// Reported the way the editor does it, through the REST route.
	$report = static function ( string $event, string $trace, array $context ): void {
		$request = new WP_REST_Request( 'POST', '/wsaisa/v1/efb/log' );
		$request->set_body_params( array( 'event' => $event, 'message' => 'Report from the editor.', 'trace_id' => $trace, 'context' => $context ) );
		rest_do_request( $request );
	};
	$report( 'apply_failed', 'trace-qa-none', array( 'failed' => array( array( 'reason' => 'field_not_found' ) ) ) );
	$report( 'apply_render_failed', 'trace-qa-lost', array( 'applied' => array( 'Lost' ) ) );
	$check( false !== strpos( $render(), 'Nothing applied yet.' ), 'A change the editor could not keep is not shown as applied' );
	$report( 'apply_completed', 'trace-qa-7f3a', array( 'applied' => array( 'Made “Message” required.', 'Added “Extra”' ), 'failed' => array( array( 'reason' => 'field_not_found' ) ) ) );
	for ( $i = 0; $i < 110; $i++ ) {
		( new Logger() )->info( 'efb.chat.turn', 'Chat turn decided.' );
	}
	$applied = $render();
	$check(
		false !== strpos( $applied, 'Made “Message” required. · Added “Extra”' ) && false !== strpos( $applied, 'trace-qa-7f3a' ) && false === strpos( $applied, 'Nothing applied yet.' ),
		'The last applied change shows its message and trace from the activity log'
	);

	if ( switch_to_locale( 'fa_IR' ) ) {
		$fa = $render();
		restore_previous_locale();
		$check( 1 === preg_match( '/<h2 class="sp-efbx-card__title" id="sp-efbx-ops-title">[^<]*[\x{0600}-\x{06FF}]/u', $fa ), 'fa_IR renders the details page in Persian' );
	} else {
		$check( false, 'fa_IR is available for the details page copy check' );
	}
} catch ( Throwable $error ) {
	$check( false, 'Easy Form Builder details contracts complete without a fatal error: ' . $error->getMessage() );
} finally {
	if ( null === $original_settings ) {
		delete_option( Settings::OPTION );
	} else {
		update_option( Settings::OPTION, $original_settings );
	}
	if ( $original_logs === $missing ) {
		delete_option( EFB_DETAILS_LOG_OPTION );
	} else {
		update_option( EFB_DETAILS_LOG_OPTION, $original_logs, false );
	}
	while ( is_locale_switched() ) {
		restore_previous_locale();
	}
	wp_set_current_user( $original_user );
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
