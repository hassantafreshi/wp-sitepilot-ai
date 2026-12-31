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

// ── The key set on the server: used only while it is the one saved in Setup ─
$anthropic = array( 'provider' => 'anthropic', 'base_url' => 'https://api.anthropic.com/v1', 'model' => 'claude-opus-5', 'key_management' => 'keyvault' );
$server    = static fn( string $key = '' ) => putenv( 'WSAISA_API_KEY' . ( '' !== $key ? '=' . $key : '' ) );
$keys      = static fn(): array => array_map( static fn( array $r ): string => str_replace( 'Bearer ', '', (string) ( $r['headers']['Authorization'] ?? $r['headers']['x-api-key'] ?? '' ) ), $t->requests );
$cases     = static fn( string $html ): string => preg_match( '/data-server-key="([^"]*)"/', $html, $m ) ? $m[1] : 'absent';
$missing   = static fn(): string => ( new WSAISA\Providers\ProviderManager() )->missing();
$remove    = static fn(): string => $render( array( 'wsaisa_remove_key_nonce' => wp_create_nonce( 'wsaisa_remove_key' ) ) );
$connect   = static function ( array $config ) use ( $t, $save ): bool {
	$answer = $t->rest( 'POST', 'provider/test', $config );
	$save( $config );
	return 200 === $answer[0] && $config['provider'] === Settings::get( 'provider' );
};
$begin     = static function () use ( $t ): void {
	foreach ( array( Settings::OPTION, Settings::KEY_OPTION, WpConnectors::WP_OPTION_KEY, SettingsPage::VERIFIED_OPTION ) as $option ) {
		delete_option( $option );
	}
	wp_cache_delete( 'alloptions', 'options' ); // Before WordPress 6.4 it keeps a deleted option that was autoloaded earlier.
	Settings::update( array() );
	$t->requests = array();
};
$chat      = static function (): void {
	$manager = new WSAISA\Providers\ProviderManager();
	if ( $manager->is_configured() ) {
		$manager->make()->generate_text( 's', 'q' );
	}
};

$begin();
$server( 'sk-deepseek-server' );
$t->check( 'keyvault:saved keyvault:other wp_connectors:saved wp_connectors:other' === $cases( $render() ) || ! WpConnectors::is_available(), 'Setup says that a new server key will be used, for any service' );
$t->check( $connect( $deepseek ) && 'environment' === WpConnectors::get_effective_api_key_source() && '' === $missing(), 'A server key is in use after the check and the save' );
$t->check( str_starts_with( $cases( $render() ), 'keyvault:saved' ) && ! str_contains( $cases( $render() ), 'other' ), 'Setup names it for the saved service only' );
$t->requests = array();
$t->check( ! $connect( $openai ) && array() === $t->requests, 'It is not sent to another service' );

$connect( array( 'api_key' => 'sk-openai-vault' ) + $openai );
$t->check( '' === $cases( $render() ) || ! str_contains( $cases( $render() ), 'keyvault' ), 'With a vault key Setup announces no server key' );
$html        = $remove();
$t->requests = array();
$chat();
$t->rest( 'POST', 'provider/test' );
$t->check( array() === $t->requests && 'none' === WpConnectors::get_effective_api_key_source() && 'none' === WpConnectors::get_active_mode() && '' === WpConnectors::get_effective_api_key(), 'After the vault key is removed nothing is sent with the server key' );
$t->check( 'server_key' === $missing() && str_contains( $html, 'was confirmed for another AI service' ) && ! $connect( $openai ) && array() === $t->requests, 'It still belongs to the service it was confirmed for, and Setup says so' );
$server( 'sk-openai-server' );
$html = $render();
$t->check( 'server_key' === $missing() && str_contains( $html, 'WSAISA_API_KEY is set on your server, but it is not confirmed' ) && str_contains( $cases( $html ), 'keyvault:saved' ), 'Setup says that a new server key is not used until it is checked and saved' );
$t->check( $connect( $openai ) && array( 'sk-openai-server' ) === array_values( array_unique( $keys() ) ) && '' === $missing(), 'The owner can take it into use there' );

// The same key moved from the vault to the server belongs to the saved service.
$begin();
$server();
$connect( array( 'api_key' => 'sk-openai-mine' ) + $openai );
$server( 'sk-openai-mine' );
$html        = $remove();
$t->requests = array();
$chat();
$t->check( array() === $t->requests && 'server_key' === $missing(), 'A key moved to the server also waits for the owner' );
$t->check( ! $connect( $anthropic ) && array() === $t->requests && ! str_contains( $cases( $html ), 'keyvault:other' ), 'It is not sent to another service' );
$t->check( $connect( $openai ) && '' === $missing(), 'It works again for its own service after a save' );

// A replaced server key.
$notice = static function (): string {
	set_current_screen( 'dashboard' );
	ob_start();
	do_action( 'admin_notices' );
	return (string) ob_get_clean();
};
$t->check( ! str_contains( $notice(), 'AI features are stopped' ), 'A working site shows no notice' );
$server( 'sk-replaced' );
$t->requests = array();
$chat();
$t->check( array() === $t->requests && 'server_key' === $missing() && str_contains( $notice(), 'AI features are stopped' ), 'A replaced server key is not used and the Dashboard tells the owner' );
$t->check( ! str_contains( $save( $openai ), 'data-saved="1"' ) && 'server_key' === $missing(), 'Saving without a new check does not take it into use' );
$t->check( str_contains( $cases( $render() ), 'keyvault:other' ) && $connect( $deepseek ) && array( 'sk-replaced' ) === array_values( array_unique( $keys() ) ), 'It can be used for a new service, as Setup announces' );

// New salts make the vault unreadable, but the server key is still the one of the last save.
$t->check( '' === $missing(), 'The replaced key works' );
$salt = static fn( string $salt ): string => 'new' . $salt;
add_filter( 'salt', $salt );
$t->check( '' === $missing(), 'New WordPress salts do not stop a site that works with the server key' );
remove_filter( 'salt', $salt );

// An unreadable vault key does not bring in the server key.
$begin();
$server();
$connect( array( 'api_key' => 'sk-openai-mine' ) + $openai );
update_option( Settings::KEY_OPTION, 'unreadable' );
$server( 'sk-deepseek-server' );
$t->requests = array();
$chat();
$t->check( array() === $t->requests && 'server_key' === $missing(), 'A server key does not replace an unreadable vault key by itself' );

if ( WpConnectors::is_available() ) {
	$begin();
	$server();
	update_option( WpConnectors::WP_OPTION_KEY, 'sk-connectors' );
	Settings::set_api_key( 'sk-left-over' );
	$connect( $connector + $openai );
	$server( 'sk-deepseek-server' );
	$t->requests = array();
	$chat();
	$t->check( array( 'sk-connectors' ) === $keys() && 'wordpress_connectors' === WpConnectors::get_effective_api_key_source() && 'wp_connectors' === WpConnectors::get_active_mode(), 'A server key added later does not replace the key of Settings → Connectors' );
	$t->check( in_array( 'sk-connectors', Settings::configured_secrets(), true ) && in_array( 'sk-deepseek-server', Settings::configured_secrets(), true ), 'The log hides both' );
	$told = static fn(): bool => str_contains( $render(), 'but AI still uses the key saved in Settings → Connectors.' );
	$t->check( str_contains( $cases( $render() ), 'wp_connectors:saved' ) && $told() && ! str_contains( $render(), 'Save the provider key in Settings → Connectors first' ), 'Setup says that another key is in use and that a check takes the server key' );
	$t->check( str_contains( $save( $connector + $openai ), 'data-saved="1"' ) && 'sk-connectors' === WpConnectors::get_effective_api_key() && $told(), 'Saving Setup without a check keeps the key in use' );
	$t->responder = static fn() => array( 401, '{}' );
	$t->requests  = array();
	$t->rest( 'POST', 'provider/test', $connector + $openai );
	$save( $connector + $openai, false );
	$t->check( array( 'sk-deepseek-server' ) === array_values( array_unique( $keys() ) ) && 'sk-connectors' === WpConnectors::get_effective_api_key(), 'A refused server key does not replace it either' );
	$t->responder = static fn() => WSAISA_Integration_Harness::chat( 'pong' );
	$t->check( str_contains( $render(), 'Your AI connection does not use this key, so it keeps working.' ), 'The question before removing an unused vault key says that AI keeps working' );
	$remove();
	$t->requests = array();
	$chat();
	$t->check( ! Settings::has_api_key() && array( 'sk-connectors' ) === $keys() && (int) get_option( SettingsPage::VERIFIED_OPTION, 0 ) > 0, 'That is true' );
	delete_option( WpConnectors::WP_OPTION_KEY );
	$t->requests = array();
	$chat();
	$t->check( array() === $t->requests && 'server_key' === $missing(), 'Removing the key of Settings → Connectors stops requests too' );

	// A server key added after Setup is taken into use by a check and a save.
	$begin();
	$server();
	update_option( WpConnectors::WP_OPTION_KEY, 'sk-openai-old' );
	$connect( $connector + $openai );
	$server( 'sk-openai-new' );
	$t->requests = array();
	$t->check( $connect( $connector + $openai ) && 'environment' === WpConnectors::get_effective_api_key_source() && ! $told(), 'A server key added after Setup is in use after a check and a save' );
	$chat();
	$t->check( array( 'sk-openai-new' ) === array_values( array_unique( $keys() ) ), 'Only that key is sent' );

	// The key left in Settings → Connectors never takes the place of a server key.
	$t->check( $connect( $openai ) && '' === $missing(), 'The storage can be changed while the server key is in use' );
	foreach ( array( 'server_key' => 'sk-deepseek-2', 'stored_key' => '' ) as $gap => $next ) {
		$begin();
		$server();
		update_option( WpConnectors::WP_OPTION_KEY, 'sk-openai-conn' );
		$connect( $connector + $openai );
		$server( 'sk-deepseek-1' );
		$connect( $connector + $deepseek );
		$works = 'sk-deepseek-1' === WpConnectors::get_effective_api_key();
		$server( $next );
		$t->requests = array();
		$chat();
		$t->rest( 'POST', 'provider/test' );
		$t->check( $works && array() === $t->requests && 'none' === WpConnectors::get_effective_api_key_source() && 'none' === WpConnectors::get_active_mode(), 'A ' . ( $next ? 'replaced' : 'removed' ) . ' server key does not bring back the older Connectors key' );
		$message = ( new WSAISA\Providers\ProviderManager() )->missing_message();
		$t->check( $gap === $missing() && str_contains( $notice(), 'AI features are stopped' ) && str_contains( $notice(), esc_html( $message ) ) && str_contains( $render(), esc_html( $message ) ), 'The Dashboard and Setup tell the owner' );
	}
	update_option( WpConnectors::WP_OPTION_KEY, 'sk-deepseek-conn' );
	$t->check( 'stored_key' === $missing() && $connect( $connector + $deepseek ) && 'sk-deepseek-conn' === WpConnectors::get_effective_api_key(), 'A key saved there now is used after a check and a save' );
	update_option( WpConnectors::WP_OPTION_KEY, 'sk-deepseek-conn-2' );
	$t->check( 'sk-deepseek-conn-2' === WpConnectors::get_effective_api_key(), 'From then on that screen replaces the key at once' );

	// WordPress holds the connection, so the server key belongs to nobody yet.
	$begin();
	update_option( SettingsPage::VERIFIED_OPTION, time() );
	Settings::update( array( 'provider' => 'wordpress_ai', 'base_url' => '', 'model' => 'default' ) );
	$save( array( 'provider' => 'wordpress_ai', 'base_url' => '', 'model' => 'default', 'key_management' => 'keyvault' ), false );
	$t->check( '' === Settings::get( 'external_key_id' ), 'A save with WordPress AI claims no key' );

	// A service without a key of this plugin, or with a vault key, in between does not free the key for a third one.
	$connected = array( 'key_management' => 'wp_connectors' );
	foreach ( array( 'Settings → Connectors', 'WSAISA_API_KEY' ) as $place ) {
		$begin();
		$server( 'WSAISA_API_KEY' === $place ? 'sk-openai-ours' : '' );
		update_option( WpConnectors::WP_OPTION_KEY, 'WSAISA_API_KEY' === $place ? '' : 'sk-openai-ours' );
		$first = $connect( $connected + $openai );
		Settings::update( array( 'provider' => 'wordpress_ai', 'base_url' => '', 'model' => 'default' ) );
		update_option( SettingsPage::VERIFIED_OPTION, time() );
		$save( array( 'provider' => 'wordpress_ai', 'base_url' => '', 'model' => 'default', 'key_management' => 'wp_connectors' ), false );
		$t->requests = array();
		$refused     = ! $connect( $connected + $anthropic ) && array() === $t->requests;
		$back        = $connect( $connected + $openai );
		$vault       = $connect( array( 'api_key' => 'sk-deepseek-own' ) + $deepseek );
		$t->requests = array();
		$t->check( $first && $refused && $back && $vault && ! $connect( $connected + $anthropic ) && array() === $t->requests, 'After WordPress AI or a vault key, the OpenAI key in ' . $place . ' still goes to OpenAI only' );
	}

	// A vault key keeps its service while the Connector storage is used for another one.
	$service = static fn( string $html ): string => preg_match( '/data-vault-key-service="([^"]*)"/', $html, $m ) ? $m[1] : 'absent';
	$begin();
	$server();
	$first = $connect( array( 'api_key' => 'sk-openai-vault' ) + $openai );
	update_option( WpConnectors::WP_OPTION_KEY, 'sk-deepseek-conn' );
	$second = $connect( $connected + $deepseek );
	delete_option( WpConnectors::WP_OPTION_KEY );
	$t->requests = array();
	$t->check( $first && $second && ! $connect( $deepseek ) && array() === $t->requests && 'openai|api.openai.com' === $service( $render() ), 'The vault key of OpenAI is not sent to the service that the Connector storage was used for, and Setup knows whose it is' );
	$t->check( $connect( $openai ) && array( 'sk-openai-vault' ) === array_values( array_unique( $keys() ) ), 'It can be used for OpenAI again without typing it' );

	// The same for two keys outside the vault.
	$begin();
	update_option( WpConnectors::WP_OPTION_KEY, 'sk-openai-conn' );
	$first = $connect( $connected + $openai );
	$server( 'sk-deepseek-server' );
	$second = $connect( $connected + $deepseek );
	$server();
	$lost        = str_contains( $notice(), 'AI features are stopped' );
	$t->requests = array();
	$t->check( $first && $second && $lost && ! $connect( $connected + $deepseek ) && ! $connect( $connected + $anthropic ) && array() === $t->requests && $connect( $connected + $openai ), 'A Connectors key keeps its service while a server key was used for another one' );

	// A new Connectors key that Setup was only saved with, not checked, belongs to nobody yet.
	$begin();
	$server();
	update_option( WpConnectors::WP_OPTION_KEY, 'sk-openai-conn' );
	$first = $connect( $connected + $openai );
	update_option( WpConnectors::WP_OPTION_KEY, 'sk-deepseek-conn' );
	$save( $connected + $openai );
	$t->check( $first && $connect( $connected + $deepseek ) && 'sk-deepseek-conn' === WpConnectors::get_effective_api_key(), 'A replaced Connectors key can be used for its own service after a save without a check' );

	// The first key comes back while the second service is in use.
	update_option( WpConnectors::WP_OPTION_KEY, 'sk-openai-conn' );
	$t->requests = array();
	$chat();
	$t->check( array() === $t->requests && 'stored_key' === $missing() && str_contains( $notice(), 'was confirmed for another AI service' ), 'A Connectors key confirmed for another service is not sent in the background, and the owner is told' );
	$t->check( $connect( $connected + $openai ) && '' === $missing(), 'It works for its own service again' );

	// It never uses a key of this plugin either, so there is none to take into use.
	$begin();
	$server();
	update_option( WpConnectors::WP_OPTION_KEY, 'sk-openai-old' );
	$connect( $connector + $openai );
	$server( 'sk-openai-new' );
	$told_before = $told();
	Settings::update( array( 'provider' => 'wordpress_ai', 'base_url' => '', 'model' => 'default' ) );
	$t->check( $told_before && ! $told() && 'wp_connectors' === Settings::get( 'key_management' ), 'With WordPress AI Setup does not ask to take the server key into use' );
	$note = static fn(): bool => 1 === preg_match( '/data-sp-connector-note="server"\s*>/', $render() );
	$hides = ! $note();
	Settings::update( $connector + $openai );
	$t->check( $hides && $note(), 'Step 1 says that the server key is used only for a service that needs a key' );
}

// ── Updated sites that work with a key outside the vault ────────────────────
$update = static function ( array $settings, string $stored = '', int $verified = 1 ) use ( $begin ): void {
	$begin();
	update_option( Settings::OPTION, array_diff_key( array_merge( Settings::defaults(), $settings ), array( 'provider_revision' => 1, 'external_key_id' => 1, 'external_key_stopped' => 1, 'key_revision' => 1 ) ) );
	update_option( WpConnectors::WP_OPTION_KEY, $stored );
	update_option( SettingsPage::VERIFIED_OPTION, $verified );
	Settings::migrate_default_provider();
	Settings::migrate_key_records();
};
if ( WpConnectors::is_available() ) {
	foreach ( array( 1, 0 ) as $verified ) {
		$server( 'sk-server' );
		$update( array( 'key_management' => 'wp_connectors' ) + $openai, 'sk-connectors', $verified );
		$before = WpConnectors::get_effective_api_key();
		$server( 'sk-changed' );
		$t->check( ( $verified ? 'sk-server' : '' ) === $before && '' === WpConnectors::get_effective_api_key(), 'An updated site with both keys never changes over to the Connectors key (' . $verified . ')' );
	}
	$server();
	$update( array( 'key_management' => 'wp_connectors' ) + $openai, 'sk-connectors' );
	$before = WpConnectors::get_effective_api_key();
	$server( 'sk-web-server-only' );
	Settings::migrate_key_records();
	$t->check( 'sk-connectors' === $before && 'sk-web-server-only' === WpConnectors::get_effective_api_key(), 'WP-CLI without the variable does not record the Connectors key for a site that uses the variable' );
}
$server( 'sk-server' );
foreach ( array( $openai, $deepseek, array( 'key_management' => 'wp_connectors' ) + $openai ) as $config ) {
	$update( $config );
	$t->requests = array();
	$chat();
	$works = array( 'sk-server' ) === $keys() && '' === $missing();
	$t->requests = array();
	$t->check( $works && ! $connect( array( 'key_management' => $config['key_management'] ) + $anthropic ) && array() === $t->requests, 'An updated ' . $config['provider'] . ' site (' . $config['key_management'] . ') keeps working with the server key, which goes to no other service' );
}
$server( 'sk-changed' );
Settings::migrate_key_records();
$t->check( 'server_key' === $missing(), 'The update records the key once' );
$update( $openai );
Settings::set_api_key( 'sk-vault' );
$settings = array_diff_key( get_option( Settings::OPTION ), array( 'key_revision' => 1, 'external_key_id' => 1 ) );
update_option( Settings::OPTION, $settings );
Settings::migrate_key_records();
$t->check( '' === Settings::get( 'external_key_id' ), 'An updated site with a vault key records no server key' );
$server();
$update( $openai );
Settings::update( array( 'temperature' => 0.3 ) );
$waits = 0 === get_option( Settings::OPTION )['key_revision'];
$server( 'sk-web-server-only' );
Settings::migrate_key_records();
$t->check( $waits && '' === $missing() && 1 === get_option( Settings::OPTION )['key_revision'], 'An update run by WP-CLI without the variable leaves the record to a request that has it' );
$server();
$update( $openai, '', 0 );
$server( 'sk-later' );
Settings::migrate_key_records();
$t->check( 'server_key' === $missing(), 'A site that never worked does not take up a later server key' );
$server( 'sk-deepseek-server' );
$update( $openai, '', 0 );
$t->requests = array();
$chat();
$t->check( array() === $t->requests && 'server_key' === $missing(), 'A server key that took over after the vault key was removed in an earlier version stops with the update' );
$server();
$update( $openai, 'sk-connectors' );
$t->requests = array();
$chat();
$t->check( array( 'sk-connectors' ) === $keys() && ! $connect( array( 'key_management' => 'wp_connectors' ) + $anthropic ), 'The same for a key borrowed from Settings → Connectors' );

$host = static fn() => get_option( Settings::OPTION )['embedding_key_host'] ?? null;
$update( array( 'embedding_base_url' => 'https://api.openai.com/v1', 'embeddings_enabled' => true ) + $deepseek );
Settings::set_embedding_key( 'sk-embedding' );
update_option( Settings::OPTION, array_diff_key( get_option( Settings::OPTION ), array( 'embedding_key_host' => 1, 'key_revision' => 1 ) ) );
Settings::migrate_key_records();
$saved_host = $host();
$works      = 'sk-embedding' === Settings::get_embedding_key();
Settings::update( array( 'embedding_base_url' => 'https://api.mistral.ai/v1' ) );
$t->check( 'api.openai.com' === $saved_host && $works && '' === Settings::get_embedding_key(), 'The update records the host of the embedding key, so it goes to no other host' );

// A server key that is removed stops AI without the owner; removing the vault key is the owner's own decision.
$begin();
$server( 'sk-server' );
$works = $connect( $openai );
$told  = static function (): array {
	set_current_screen( 'dashboard' );
	ob_start();
	( new WSAISA\Admin\AdminMenu() )->provider_notice();
	$text = (string) ob_get_clean();
	set_current_screen( 'front' );
	return array( str_contains( $text, 'AI features are stopped' ), str_contains( $text, 'The API key of your AI provider is missing' ) );
};
$quiet = $told();
$server();
$gone = $told();
$t->check( $works && array( false, false ) === $quiet && array( true, true ) === $gone && str_contains( $render(), 'The API key of your AI provider is missing' ), 'The Dashboard and Setup say that the server key is gone, also with the vault storage' );
$connect( array( 'api_key' => 'sk-vault' ) + $openai );
$remove();
$t->check( array( false, false ) === $told(), 'They do not after the owner removed the vault key' );

// The update runs before the theme adds its services and before translations may load.
$begin();
$server();
$own_service = static fn( array $presets ): array => $presets + array( 'gw1' => array( 'label' => 'Gateway', 'baseUrl' => 'https://gw1.example.com/v1', 'model' => 'm' ) );
$gateway     = array( 'provider' => 'gw1', 'base_url' => 'https://gw1.example.com/v1', 'model' => 'm' );
update_option( Settings::OPTION, array_diff_key( array_merge( Settings::defaults(), $gateway ), array( 'key_revision' => 1 ) ) );
Settings::set_api_key( 'sk-gw1' );
$read  = 0;
$count = static function ( array $presets ) use ( &$read ): array {
	++$read;
	return $presets;
};
add_filter( 'wsaisa_provider_presets', $count );
Settings::migrate_key_records();
remove_filter( 'wsaisa_provider_presets', $count );
add_filter( 'wsaisa_provider_presets', $own_service );
$with = WpConnectors::saved_key_for( 'gw1', 'https://gw1.example.com/v1', 'keyvault' );
remove_filter( 'wsaisa_provider_presets', $own_service );
$without = WpConnectors::saved_key_for( 'custom', 'https://gw1.example.com/v1', 'keyvault' );
$t->check( 0 === $read && 'sk-gw1' === $with && 'sk-gw1' === $without && '' === WpConnectors::saved_key_for( 'custom', 'https://other.example.com/v1', 'keyvault' ), 'The key of a service added by the theme keeps it after the update, also once the theme is gone' );
