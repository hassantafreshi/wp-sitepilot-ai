<?php
/**
 * The stored API key: it goes only to the provider and host it was saved for,
 * and it can be removed without a passing connection check.
 */
declare(strict_types=1);

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Admin\SettingsPage;
use WSAISA\Core\Settings;
use WSAISA\Core\WpConnectors;

$t->responder = static fn() => WSAISA_Integration_Harness::chat( 'pong' );
$openai       = array( 'provider' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-5.6-luna', 'key_management' => 'keyvault' );
$deepseek     = array( 'provider' => 'deepseek', 'base_url' => 'https://api.deepseek.com/v1', 'model' => 'deepseek-v4-flash', 'key_management' => 'keyvault' );
$render       = static function ( array $post = array() ): string {
	$_POST = wp_slash( $post );
	ob_start();
	( new SettingsPage() )->render();
	$_POST = array();
	return (string) ob_get_clean();
};
$save         = static fn( array $config, bool $wizard = true ): string => $render( $config + array( 'wsaisa_settings_nonce' => wp_create_nonce( 'wsaisa_settings_save' ) ) + ( $wizard ? array( 'setup_wizard' => '1' ) : array() ) );
$sent         = static fn(): array => array_map( static fn( array $r ): string => (string) ( $r['headers']['Authorization'] ?? '' ), $t->requests );

delete_option( WpConnectors::WP_OPTION_KEY );
Settings::update( $openai );
Settings::set_api_key( 'openai-key-1' );
update_option( SettingsPage::VERIFIED_OPTION, time() );

$t->check( 200 === $t->rest( 'POST', 'provider/test', $openai )[0] && array( 'Bearer openai-key-1' ) === $sent(), 'The saved key is reused for the saved provider and host' );
$t->requests = array();
$other       = $t->rest( 'POST', 'provider/test', $deepseek );
$t->rest( 'POST', 'provider/models', $deepseek );
$t->rest( 'POST', 'provider/test', array( 'base_url' => 'https://proxy.example.com/v1' ) + $openai );
$t->rest( 'POST', 'provider/test', array( 'provider' => 'custom' ) + $openai );
$t->check( 400 === $other[0] && 'no_api_key' === $other[1]['diagnostic'], 'Another provider with a blank key answers no_api_key' );
$t->check( ! in_array( 'Bearer openai-key-1', $sent(), true ), 'The saved key never leaves for another provider or another host' );
$html = $save( $deepseek, false );
$t->check( 'openai' === Settings::get( 'provider' ) && str_contains( $html, 'sp-alert--err' ), 'Saving another provider with a blank key is refused, so the old key cannot be used for it later' );
$t->rest( 'POST', 'provider/test', array( 'api_key' => 'deepseek-key' ) + $deepseek );
$save( array( 'api_key' => 'deepseek-key' ) + $deepseek );
$t->check( 'deepseek' === Settings::get( 'provider' ) && 'deepseek-key' === Settings::get_api_key(), 'A new provider with its own key is saved' );

// Keys kept in Settings → Connectors.
if ( WpConnectors::is_available() ) {
	update_option( WpConnectors::WP_OPTION_KEY, 'connector-openai' );
	$connector = array( 'key_management' => 'wp_connectors' );
	$t->check( 200 === $t->rest( 'POST', 'provider/test', $connector + $openai )[0], 'A connector key that was never in use here can be checked with any provider' );
	$save( $connector + $openai );
	$t->check( 'openai' === Settings::get( 'provider' ) && 'connector-openai' === WpConnectors::get_effective_api_key(), 'The connector key is taken into use while a vault key exists' );
	$t->requests = array();
	$t->rest( 'POST', 'provider/test', $connector + $deepseek );
	$t->check( array() === $t->requests, 'The connector key in use is not sent to another provider' );
	update_option( WpConnectors::WP_OPTION_KEY, 'connector-deepseek' );
	$t->rest( 'POST', 'provider/test', $connector + $deepseek );
	$t->check( array( 'Bearer connector-deepseek' ) === $sent(), 'A replaced connector key can be checked with the new provider' );
	delete_option( WpConnectors::WP_OPTION_KEY );
}

// Removing the key.
Settings::update( $openai );
Settings::set_api_key( 'openai-key-1' );
update_option( SettingsPage::VERIFIED_OPTION, time() );
$t->requests = array();
$html        = $render();
$t->check( str_contains( $html, 'form="sp-setup-remove-key"' ) && str_contains( $html, 'id="sp-setup-remove-key"' ), 'Setup offers to remove the key in a form of its own' );
$render( array( 'wsaisa_remove_key_nonce' => 'wrong' ) );
$t->check( Settings::has_api_key(), 'A wrong nonce removes nothing' );
wp_set_current_user( 0 );
$nonce = wp_create_nonce( 'wsaisa_remove_key' );
$_POST = array( 'wsaisa_remove_key_nonce' => $nonce );
$page  = new SettingsPage();
( new ReflectionMethod( $page, 'maybe_remove_key' ) )->invoke( $page );
$_POST = array();
wp_set_current_user( 1 );
$t->check( Settings::has_api_key(), 'A visitor without the capability removes nothing' );
$html = $render( array( 'wsaisa_remove_key_nonce' => wp_create_nonce( 'wsaisa_remove_key' ) ) );
$t->check( ! Settings::has_api_key() && false === get_option( SettingsPage::VERIFIED_OPTION, false ) && array() === $t->requests && str_contains( $html, 'sp-alert--ok' ), 'The key and its verification are removed without a connection check' );
$t->check( 'openai' === Settings::get( 'provider' ) && ! str_contains( $html, 'form="sp-setup-remove-key"' ), 'The other settings stay and the button is gone' );
