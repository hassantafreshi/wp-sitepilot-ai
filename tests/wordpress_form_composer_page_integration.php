<?php
/** Local WordPress renderer contract for the specialist Form Studio shell (D-23; formerly "Form Composer"). */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Admin\CopilotPage;
use WSAISA\Core\Settings;

$missing           = new stdClass();
$original_settings = get_option( Settings::OPTION, $missing );
$original_key      = get_option( Settings::KEY_OPTION, $missing );
$original_user_id  = get_current_user_id();
$original_get      = $_GET;
$checks            = array();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array( 'ok' => $ok, 'name' => $name );
};
$restore_option = static function ( string $name, $value ) use ( $missing ): void {
	if ( $missing === $value ) {
		delete_option( $name );
		return;
	}
	update_option( $name, $value, false );
};
$render = static function (): string {
	ob_start();
	( new CopilotPage() )->render();
	return (string) ob_get_clean();
};

try {
	wp_set_current_user( 1 );
	$_GET = array( 'page' => 'wsaisa-form-builder', 'mode' => 'forms' );
	Settings::update(
		array(
			'form_composer_enabled' => true,
			'provider'              => 'deepseek',
			'base_url'              => 'https://form-render.test.invalid/v1',
			'model'                 => 'form-render-fixture',
			'key_management'        => 'keyvault',
		)
	);
	Settings::set_api_key( 'form-render-fixture-key' );
	$html = $render();
	$check(
		1 === substr_count( $html, 'class="sp-fc-header"' )
		&& 1 === substr_count( $html, 'data-sp-form-canvas' )
		&& 1 === substr_count( $html, 'data-sp-form-assistant' )
		&& 1 === substr_count( $html, 'data-sp-form-empty' ),
		'Form Studio renders one mockup header, canvas, assistant and truthful empty state'
	);
	$check(
		// Three canvas examples plus the same three as assistant suggestions (mockup);
		// all are plain buttons that only prefill the prompt.
		6 === substr_count( $html, 'data-example=' )
		&& 6 === substr_count( $html, '<button type="button" class="sp-chip" data-example=' )
		&& 1 === substr_count( $html, 'data-sp-fc-suggestions' )
		&& false !== strpos( $html, 'id="wsaisa-prompt"' )
		&& false !== strpos( $html, 'id="wsaisa-generate"' )
		&& false !== strpos( $html, 'id="wsaisa-voice-toggle"' )
		&& false !== strpos( $html, 'data-sp-form-delivery' ),
		'Compose keeps examples, text, voice, explicit send and the administrator-owned delivery destination'
	);
	$check(
		false === strpos( $html, 'class="sp-pagebar"' )
		&& false === strpos( $html, 'Product draft' )
		&& false === strpos( $html, 'Estimated usage' )
		&& false === strpos( $html, 'Context of this request' ),
		'Specialist shell removes the unrelated admin-page chrome and unsupported estimates from its canonical surface'
	);

	$check(
		1 === substr_count( $html, 'data-sp-your-forms' )
		&& false !== strpos( $html, 'href="' . esc_url( admin_url( 'admin.php?page=' . \WSAISA\Admin\AdminMenu::SLUG_FORMS ) ) . '"' )
		&& false !== strpos( $html, '>Your forms</a>' ),
		'Form Studio links to the Your forms list so created native forms and the delivery test are reachable'
	);

	$recipient_link = 'href="' . esc_url( admin_url( 'admin.php?page=' . \WSAISA\Admin\AdminMenu::SLUG_SETTINGS . '#sp-form-notification-email' ) ) . '"';
	add_filter( 'pre_option_admin_email', '__return_empty_string' );
	Settings::update( array( 'form_notification_email' => '' ) );
	$no_recipient = $render();
	remove_filter( 'pre_option_admin_email', '__return_empty_string' );
	$check(
		1 === substr_count( $html, $recipient_link )
		&& 1 === substr_count( $no_recipient, $recipient_link )
		&& 1 === preg_match( '/' . preg_quote( $recipient_link, '/' ) . '>Set email</', $no_recipient ),
		'The recipient link and the missing-recipient notice open the screen that has the email field'
	);

	add_filter( 'wsaisa_efb_available', '__return_true' );
	$efb_on = $render();
	remove_filter( 'wsaisa_efb_available', '__return_true' );
	add_filter( 'wsaisa_efb_available', '__return_false' );
	$efb_off = $render();
	$editor_cannot_install = static function ( array $allcaps ): array {
		$allcaps['install_plugins'] = false;
		return $allcaps;
	};
	add_filter( 'user_has_cap', $editor_cannot_install );
	$efb_off_no_install = $render();
	remove_filter( 'user_has_cap', $editor_cannot_install );
	remove_filter( 'wsaisa_efb_available', '__return_false' );
	$check(
		false !== strpos( $efb_on, 'Open EFB' )
		&& false === strpos( $efb_on, 'Edit in Easy Form Builder' )
		&& false === strpos( $efb_on, 'data-sp-efb-install' )
		&& false !== strpos( $efb_off, 'data-sp-efb-install' )
		&& false !== strpos( $efb_off, esc_url( admin_url( 'plugin-install.php?s=easy+form+builder&tab=search&type=term' ) ) )
		&& false !== strpos( $efb_off, 'Install Easy Form Builder' )
		&& false === strpos( $efb_off_no_install, 'data-sp-efb-install' )
		&& false !== strpos( $efb_off_no_install, 'Easy Form Builder is a separate plugin' )
		&& false === strpos( $efb_off . $efb_on . $efb_off_no_install, 'EFB unavailable' )
		&& false === strpos( $efb_off . $efb_on . $efb_off_no_install, '__locked' ),
		'Form Studio points to Easy Form Builder with Open, Install, or a plain note, never a locked badge'
	);

	Settings::update( array( 'form_composer_enabled' => false ) );
	$disabled = $render();
	$check(
		1 === preg_match( '/id="wsaisa-prompt"[^>]*disabled/', $disabled )
		&& 1 === preg_match( '/id="wsaisa-generate"[^>]*disabled/', $disabled )
		&& false !== strpos( $disabled, 'Form Studio is turned off' )
		&& false !== strpos( $disabled, 'Open Integrations' ),
		'Disabled integration preserves the mockup shell but prevents plan requests and offers the real recovery route'
	);
} finally {
	$restore_option( Settings::OPTION, $original_settings );
	$restore_option( Settings::KEY_OPTION, $original_key );
	$_GET = $original_get;
	wp_set_current_user( $original_user_id );
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
