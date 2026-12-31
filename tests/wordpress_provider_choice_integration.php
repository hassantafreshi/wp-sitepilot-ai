<?php
/**
 * Nothing is sent to an AI provider before the site owner chose one, whatever
 * key exists; sites set up with an earlier version keep working; and the key is
 * taken only from the place that was chosen.
 */
declare(strict_types=1);

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Admin\AdminMenu;
use WSAISA\Admin\SettingsPage;
use WSAISA\Core\Settings;
use WSAISA\Core\WpConnectors;
use WSAISA\Providers\ProviderException;
use WSAISA\Providers\ProviderManager;
use WSAISA\Usage\UsageTracker;

$connector = WpConnectors::WP_OPTION_KEY;
$setup     = 'AI Site Assistant → Setup & Connection';
$deepseek  = array( 'provider' => 'deepseek', 'base_url' => 'https://api.deepseek.com/v1', 'model' => 'deepseek-v4-flash', 'key_management' => 'keyvault' );
$clean     = static function ( ?array $settings = null ) use ( $connector ): void {
	foreach ( array( Settings::OPTION, Settings::KEY_OPTION, Settings::EMBED_KEY_OPTION, $connector, 'wsaisa_provider_verified' ) as $option ) {
		delete_option( $option );
	}
	update_option( Settings::OPTION, $settings ?? Settings::defaults(), false );
	( new UsageTracker() )->reset();
};
$render    = static function ( array $post = array(), string $page = 'wsaisa-setup' ): string {
	$_GET['page'] = $page;
	$_POST        = array() === $post ? array() : wp_slash( $post + array( 'wsaisa_settings_nonce' => wp_create_nonce( 'wsaisa_settings_save' ) ) );
	ob_start();
	( new SettingsPage() )->render();
	$_POST = array();

	return (string) ob_get_clean();
};
$audio     = wp_tempnam( 'clip' );
$voice     = static function ( string $route ) use ( $audio ): array {
	file_put_contents( $audio, "\x1A\x45\xDF\xA3" . str_repeat( "\0", 200 ) );
	$request = new WP_REST_Request( 'POST', '/wsaisa/v1/' . $route );
	$request->set_body_params( array( 'duration_ms' => '1000' ) );
	$request->set_file_params( array( 'audio' => array( 'name' => 'a.webm', 'type' => 'audio/webm', 'tmp_name' => $audio, 'error' => 0, 'size' => 204 ) ) );
	$response = rest_do_request( $request );

	return array( $response->get_status(), $response->get_data() );
};

// ── No provider chosen: a key on its own sends nothing, on any path ──────────
$t->responder = static fn( string $url ) => str_contains( $url, '/audio/' ) ? array( 200, array( 'text' => 'hello' ) ) : WSAISA_Integration_Harness::chat( '{"summary":"s","keywords":["k"],"category":"c","type":"post"}' );
$post_id      = (int) wp_insert_post( array( 'post_title' => 'Opening hours', 'post_content' => 'The shop opens at nine in the morning.', 'post_status' => 'publish' ) );
$t->posts[]   = $post_id;
foreach ( array( 'the Connectors screen', 'the server environment' ) as $place ) {
	$clean();
	Settings::update( array( 'public_assistant_enabled' => true, 'embeddings_enabled' => true, 'embedding_model' => 'text-embedding-3-small', 'embedding_base_url' => 'https://api.openai.com/v1', 'widget' => array( 'enabled' => true, 'voice_enabled' => true ) + (array) Settings::get( 'widget', array() ) ) );
	Settings::set_embedding_key( 'embed-key-0123456789' );
	'the Connectors screen' === $place ? update_option( $connector, 'sk-someone-0123456789', false ) : putenv( 'WSAISA_API_KEY=sk-someone-0123456789' );
	$t->requests = array();
	$answers     = array();
	wp_set_current_user( 1 );
	do_action( 'wsaisa_index_post', $post_id );
	$answers['test']   = $t->rest( 'POST', 'provider/test' );
	$answers['models'] = $t->rest( 'POST', 'provider/models' );
	$answers['plan']   = $t->rest( 'POST', 'forms/plan', array( 'prompt' => 'contact form' ) );
	$answers['voice']  = $voice( 'chat/voice/transcribe' );
	$others            = array(
		$t->rest( 'POST', 'kb/index/batch', array( 'offset' => 0, 'batch_size' => 2 ) ),
		$t->rest( 'POST', 'content/plan', array( 'prompt' => 'a post about hours' ) ),
	);
	$chat              = $t->rest( 'POST', 'chat/ask', array( 'question' => 'When do you open?' ) );
	$t->rest( 'GET', 'health/diagnostics' );
	$t->rest( 'POST', 'health/diagnostics' );
	wp_set_current_user( 0 );
	$others[] = $t->rest( 'POST', 'widget/ask', array( 'question' => 'When do you open?' ) );
	$others[] = $voice( 'public/voice' );
	wp_set_current_user( 1 );
	$t->check( array() === $t->requests, 'With only a key in ' . $place . ', indexing, batch, chat, widget, voice, Health and connection check send nothing' );
	$t->check( array( 400 ) === array_values( array_unique( array_column( $answers, 0 ) ) ) && min( array_column( $others, 0 ) ) >= 400 && 'not_configured' === $chat[1]['status'], 'Each of them answers with an error: ' . implode( ' ', array_column( array_merge( array_values( $answers ), $others ), 0 ) ) );
	$t->check( str_contains( (string) $answers['test'][1]['message'], 'No AI provider is chosen yet' ) && str_contains( (string) $answers['plan'][1]['message'], $setup ), 'The administrator is told to choose a provider, not that the key is missing' );
	try {
		( new ProviderManager() )->make();
		$t->check( false, 'make() refuses to build a provider nobody chose' );
	} catch ( ProviderException $e ) {
		$t->check( 'provider_not_configured' === $e->error_code(), 'make() refuses to build a provider nobody chose' );
	}
	putenv( 'WSAISA_API_KEY' );
}
$html = $render();
$t->check( str_contains( $html, 'data-saved-provider=""' ) && ! preg_match( '/name="provider"[^>]*checked/', $html ), 'Setup marks no service as chosen' );
$render( array( 'setup_wizard' => '1', 'provider' => '', 'base_url' => 'https://api.deepseek.com/v1', 'model' => 'x', 'api_key' => 'k-0123456789' ) );
$t->check( '' === Settings::saved_provider() && ! Settings::has_api_key(), 'A Setup form without a service is not saved as DeepSeek' );

// ── Update from an earlier version, which stored DeepSeek on activation ─────
$old       = array_diff_key( array_merge( Settings::defaults(), $deepseek ), array( 'provider_revision' => 1, 'key_revision' => 1 ) );
$migrated  = static function ( array $change, ?callable $more = null ) use ( $clean, $old ): array {
	$clean( array_merge( $old, $change ) );
	if ( null !== $more ) {
		$more();
	}
	Settings::migrate_default_provider();
	Settings::migrate_key_records();
	$manager = new ProviderManager();

	return array( Settings::saved_provider(), (string) Settings::get( 'key_management' ), $manager->missing() );
};
$connected = static fn() => update_option( $connector, 'sk-someone-0123456789', false );
$verified  = static fn() => update_option( 'wsaisa_provider_verified', time(), false );
$t->check( array( '', 'keyvault', 'provider' ) === $migrated( array( 'kb_auto_index' => true ), $connected ), 'A site that was never set up loses the DeepSeek default, also when a key is in Connectors' );
$t->check( ! array_key_exists( 'provider', get_option( Settings::OPTION ) ) && 1 === get_option( Settings::OPTION )['provider_revision'], 'The clean-up runs once and stores its mark' );
$t->check( array( 'deepseek', 'keyvault', '' ) === $migrated( array(), static fn() => Settings::set_api_key( 'sk-vault-0123456789' ) ), 'DeepSeek with a vault key keeps working' );
$t->check( array( 'deepseek', 'wp_connectors', '' ) === $migrated( array(), static fn() => array( $connected(), $verified() ) ), 'Verified DeepSeek that borrowed the Connectors key keeps working and names that place' );
$t->check( array( 'deepseek', 'wp_connectors', '' ) === $migrated( array( 'key_management' => 'wp_connectors' ), $connected ), 'DeepSeek in Connector mode keeps working' );
$notice = static function ( string $screen = 'plugins' ): string {
	set_current_screen( $screen );
	ob_start();
	do_action( 'admin_notices' );

	return (string) ob_get_clean();
};
$told   = 'AI features are stopped until you choose an AI provider';
$migrated( array() );
$t->check( ! str_contains( $notice(), $told ), 'Without any key nothing stopped, so no notice appears' );
putenv( 'WSAISA_API_KEY=sk-server-0123456789' );
$migrated( array() );
$t->check( str_contains( $notice(), $told ) && str_contains( $notice( 'dashboard' ), 'page=wsaisa-setup' ) && ! str_contains( $notice( 'edit-post' ), $told ), 'When the clean-up stops a site that has a key, the owner is told on Plugins and Dashboard' );
Settings::update( array( 'kb_auto_index' => false ) );
$t->check( str_contains( $notice(), $told ), 'Saving another setting keeps the notice' );
wp_set_current_user( 0 );
$t->check( ! str_contains( $notice(), $told ), 'Only somebody who can open Setup sees it' );
wp_set_current_user( 1 );
putenv( 'WSAISA_API_KEY' );
$t->check( ! str_contains( $notice(), $told ), 'It disappears when the owner removes the key' );
$connected();
$html = $notice();
$t->check( str_contains( $html, $told ), 'A key in Connectors brings it back, because AI is still stopped' );
$dismiss = static function ( string $nonce, int $user = 1 ): string {
	wp_set_current_user( $user );
	$_REQUEST = array( '_wpnonce' => $nonce, '_wp_http_referer' => '/wp-admin/plugins.php' );
	$end      = static function ( string $to ) {
		throw new RuntimeException( $to );
	};
	$handler  = static fn() => static fn() => $end( 'refused' );
	add_filter( 'wp_redirect', $end );
	add_filter( 'wp_die_handler', $handler );
	try {
		do_action( 'admin_post_' . AdminMenu::DISMISS_PROVIDER_ACTION );
		$result = 'nothing';
	} catch ( RuntimeException $e ) {
		$result = $e->getMessage();
	}
	remove_filter( 'wp_redirect', $end );
	remove_filter( 'wp_die_handler', $handler );
	$_REQUEST = array();
	wp_set_current_user( 1 );

	return $result;
};
preg_match( '/' . AdminMenu::DISMISS_PROVIDER_ACTION . '[^"]*_wpnonce=(\w+)/', $html, $link );
$t->check( isset( $link[1] ) && 'refused' === $dismiss( 'wrong' ) && 'refused' === $dismiss( $link[1], 0 ) && str_contains( $notice(), $told ), 'A wrong nonce or a visitor cannot dismiss it' );
$t->check( '/wp-admin/plugins.php' === $dismiss( $link[1] ) && ! str_contains( $notice(), $told ) && '' === Settings::saved_provider(), 'The owner can dismiss it and returns to the same screen; still no provider is chosen' );
delete_option( $connector );
putenv( 'WSAISA_API_KEY=sk-server-0123456789' );
$migrated( array() );
$t->check( str_contains( $notice(), $told ), 'The server key alone shows it again on another updated site' );
Settings::update( $deepseek );
$t->check( ! str_contains( $notice(), $told ), 'It disappears when a provider is chosen' );
$t->check( array( 'deepseek', 'keyvault', '' ) === $migrated( array(), $verified ), 'Verified DeepSeek with the key on the server keeps working' );
$t->check( array( '', 'keyvault', 'provider' ) === $migrated( array() ), 'A key on the server alone is no choice' );
$t->check( array( 'openai', 'keyvault', 'server_key' ) === $migrated( array( 'provider' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-5.6-luna' ) ), 'Another provider is always a choice, but a server key that never worked with it waits for Setup' );
putenv( 'WSAISA_API_KEY' );
$clean( $deepseek + array( 'provider_revision' => 1 ) );
Settings::migrate_default_provider();
$t->check( 'deepseek' === Settings::saved_provider(), 'DeepSeek chosen after the update is never cleared' );
$t->check( ! str_contains( $notice(), $told ), 'A site that kept its provider sees no notice' );

// ── A site of a network that never stored settings ──────────────────────────
$schema  = (string) get_option( 'wsaisa_handoff_inbox_schema' );
$unsaved = static function ( bool $ran, ?callable $more = null ) use ( $clean, $schema ): void {
	$clean();
	delete_option( Settings::OPTION );
	$ran ? update_option( 'wsaisa_handoff_inbox_schema', $schema, true ) : delete_option( 'wsaisa_handoff_inbox_schema' );
	if ( null !== $more ) {
		$more();
	}
	Settings::migrate_default_provider();
	update_option( 'wsaisa_handoff_inbox_schema', $schema, true );
	Settings::migrate_default_provider();
};
$unsaved( true, $connected );
$t->check( 'provider' === ( new ProviderManager() )->missing() && str_contains( $notice(), $told ), 'Where an earlier version ran with a key, the owner is told too' );
$unsaved( true );
$t->check( ! str_contains( $notice(), $told ), 'Without a key there is nothing to tell' );
$unsaved( false, $connected );
$t->check( array( 'provider_revision' => 1 ) === get_option( Settings::OPTION ) && ! str_contains( $notice(), $told ), 'On a new site nothing stopped, so no notice appears, also on later requests' );
$unsaved( true, static fn() => update_option( 'sitepilot_ai_settings', array( 'provider' => 'openai' ), false ) );
delete_option( 'sitepilot_ai_settings' );
$t->check( false === get_option( Settings::OPTION ), 'Settings that still wait under the old name are not blocked' );

// ── The key comes only from the chosen place ────────────────────────────────
$clean( array_merge( Settings::defaults(), $deepseek ) );
$connected();
$t->check( 'key' === ( new ProviderManager() )->missing() && '' === WpConnectors::get_effective_api_key(), 'In vault mode a key in Connectors is not used' );
Settings::update( array( 'key_management' => 'wp_connectors' ) );
Settings::set_api_key( 'sk-old-vault-0123456789' );
$t->check( 'sk-someone-0123456789' === WpConnectors::get_effective_api_key() && ( new ProviderManager() )->is_configured(), 'In Connector mode the Connectors key is used' );
$verified();
delete_option( $connector );
$t->requests = array();
$plan        = $t->rest( 'POST', 'forms/plan', array( 'prompt' => 'contact form' ) );
$t->check( array() === $t->requests && 'connector_key' === ( new ProviderManager() )->missing() && 'none' === WpConnectors::get_effective_api_key_source(), 'Removing it there stops requests although the vault still holds a key' );
$t->check( str_contains( (string) $plan[1]['message'], 'missing in Settings → Connectors' ) && str_contains( $render(), 'No key is saved in Settings → Connectors, so AI features are stopped.' ), 'The message and Setup say that the Connectors key is missing' );
$t->check( '' === WpConnectors::saved_key_for( 'deepseek', 'https://api.deepseek.com/v1', 'wp_connectors' ), 'The connection check does not borrow the vault key either' );

// ── Semantic search is never saved in a state in which it does nothing ──────
$openai   = array( 'provider' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-5.6-luna', 'key_management' => 'keyvault' );
$advanced = static fn( array $post ) => $render( $post + array( 'advanced_settings' => '1', 'embeddings_enabled' => '1', 'voice_model' => 'whisper-1' ), 'wsaisa-settings' );
$clean( array_merge( Settings::defaults(), $openai ) );
Settings::set_api_key( 'sk-main-0123456789' );
$html = $advanced( array( 'embedding_model' => '' ) );
$t->check( false === Settings::get( 'embeddings_enabled' ) && str_contains( $html, 'Semantic search needs an embedding model.' ), 'Semantic search without a model stays off and the page says why' );
$html = $advanced( array( 'embedding_model' => 'text-embedding-3-small' ) );
$t->check( true === Settings::get( 'embeddings_enabled' ) && ( new ProviderManager() )->embeddings_enabled() && ! str_contains( $html, 'Semantic search needs an' ), 'With a model it is saved' );
Settings::update( $deepseek + array( 'embeddings_enabled' => false ) );
$html = $advanced( array( 'embedding_model' => 'text-embedding-3-small' ) );
$t->check( false === Settings::get( 'embeddings_enabled' ) && str_contains( $html, 'DeepSeek has none' ), 'A service without embeddings needs a separate endpoint' );

// ── An endpoint that is never called is refused too ─────────────────────────
Settings::update( $openai );
$save = static fn( string $url ): string => $advanced( array( 'embedding_model' => 'nomic-embed-text', 'embedding_base_url' => $url ) );
foreach ( array( 'http://embeddings.example.com/v1', 'http://localhost:11434/v1', 'https://localhost:11434/v1', 'https://192.168.1.5/v1', 'https://user:pass@embeddings.example.com/v1' ) as $url ) {
	$html = $save( $url );
	$t->check( false === Settings::get( 'embeddings_enabled' ) && str_contains( $html, 'Semantic search cannot use this embedding endpoint.' ), 'Semantic search stays off with ' . $url . ' and the page says why' );
}
Settings::update( array( 'embeddings_enabled' => true, 'embedding_base_url' => 'http://localhost:11434/v1' ) );
$t->check( ! ( new ProviderManager() )->embeddings_enabled(), 'A switch saved by an earlier version is treated as off' );
$switch = static fn( string $html ): bool => 1 === preg_match( '/name="embeddings_enabled" value="1"[^>]*checked/', $html );
foreach ( array( 'wsaisa-settings', 'wsaisa-setup' ) as $page ) {
	$html = $render( array(), $page );
	$t->check( ! $switch( $html ) && 1 === substr_count( $html, 'Semantic search cannot use this embedding endpoint.' ), $page . ' shows that switch as off and gives the reason once' );
}
Settings::update( array( 'embedding_base_url' => '', 'embedding_model' => '' ) );
$t->check( ! $switch( $render( array(), 'wsaisa-settings' ) ) && str_contains( $render(), 'Semantic search needs an embedding model.' ), 'The same for a saved empty model' );
Settings::update( array( 'embedding_model' => 'text-embedding-3-small' ) );
$t->check( $switch( $render( array(), 'wsaisa-settings' ) ) && $switch( $render() ) && ! str_contains( $render(), 'data-sp-search-gap' ), 'A working configuration is still shown as on, without a reason' );
Settings::update( array( 'embedding_base_url' => 'http://localhost:11434/v1' ) );
$t->check( str_contains( (string) wp_json_encode( $t->rest( 'POST', 'health/diagnostics' )[1] ), 'Semantic search cannot use this embedding endpoint.' ), 'Health gives the reason' );
$html = $save( 'https://embeddings.example.com/v1?api-version=1' );
$t->check( true === Settings::get( 'embeddings_enabled' ) && ! str_contains( $html, 'Semantic search cannot use' ), 'An ordinary https:// address is saved' );
$asked    = '';
$insecure = static function ( bool $allow, string $endpoint ) use ( &$asked ): bool {
	$asked = $endpoint;
	return true;
};
$ports    = static fn(): array => array( 11434 );
add_filter( 'wsaisa_allow_insecure_provider_url', $insecure, 10, 2 );
$save( 'http://localhost:11434/v1' );
$t->check( false === Settings::get( 'embeddings_enabled' ) && 'http://localhost:11434/v1/embeddings' === $asked, 'Allowing http:// alone is not enough for an address WordPress refuses' );
add_filter( 'http_request_host_is_external', '__return_true' );
add_filter( 'http_allowed_safe_ports', $ports );
$save( 'http://localhost:11434/v1' );
$t->check( true === Settings::get( 'embeddings_enabled' ) && ( new ProviderManager() )->embeddings_enabled(), 'A site that allows its private network can use it' );
remove_filter( 'wsaisa_allow_insecure_provider_url', $insecure, 10 );
remove_filter( 'http_request_host_is_external', '__return_true' );
remove_filter( 'http_allowed_safe_ports', $ports );
Settings::update( $deepseek + array( 'embeddings_enabled' => false ) );

// ── Another company's embedding service needs its own key ───────────────────
$html = $advanced( array( 'embedding_model' => 'text-embedding-3-small', 'embedding_base_url' => 'https://api.openai.com/v1' ) );
$t->check( false === Settings::get( 'embeddings_enabled' ) && str_contains( $html, 'Semantic search needs a key for the separate embedding endpoint.' ), 'Semantic search stays off without the key of a known service' );
$advanced( array( 'embedding_model' => 'text-embedding-3-small', 'embedding_base_url' => 'https://embeddings.example.com/v1' ) );
$t->check( true === Settings::get( 'embeddings_enabled' ), 'An unknown server may work without a key' );

// ── The embedding key can always be removed ─────────────────────────────────
$advanced( array( 'embedding_model' => 'text-embedding-3-small', 'embedding_base_url' => 'https://api.openai.com/v1', 'embedding_api_key' => 'embed-key-0123456789' ) );
$t->check( true === Settings::get( 'embeddings_enabled' ) && Settings::has_embedding_key(), 'A separate endpoint with its key is saved' );
$html = $advanced( array( 'embeddings_enabled' => '0', 'embedding_model' => 'text-embedding-3-small', 'embedding_base_url' => '' ) );
$t->check( Settings::embedding_key_stored() && ! Settings::has_embedding_key() && str_contains( $html, 'name="clear_embedding_key"' ) && str_contains( $html, 'A key for api.openai.com is still saved here.' ), 'After the endpoint is cleared the page still offers to remove the key' );
$html = $advanced( array( 'embeddings_enabled' => '0', 'embedding_base_url' => '', 'clear_embedding_key' => '1' ) );
$t->check( ! Settings::embedding_key_stored() && ! str_contains( $html, 'name="clear_embedding_key"' ), 'The checkbox removes it' );

// ── Voice uses the URL and the key header of the chat ───────────────────────
$clean( array_merge( Settings::defaults(), array( 'provider' => 'azure', 'base_url' => 'https://acme.openai.azure.com/openai/deployments/gpt?api-version=2024-10-21', 'model' => 'gpt', 'public_assistant_enabled' => true ) ) );
Settings::set_api_key( 'sk-azure-0123456789' );
$t->requests = array();
$result      = $voice( 'chat/voice/transcribe' );
( new ProviderManager() )->make()->generate_text( 's', 'q' );
$sent = $t->requests;
$t->check( 200 === $result[0] && 'https://acme.openai.azure.com/openai/deployments/gpt/audio/transcriptions?api-version=2024-10-21' === $sent[0]['url'] && 'https://acme.openai.azure.com/openai/deployments/gpt/chat/completions?api-version=2024-10-21' === $sent[1]['url'], 'An Azure address keeps its query behind the path for voice and chat' );
$t->check( 'sk-azure-0123456789' === ( $sent[0]['headers']['api-key'] ?? '' ) && 'sk-azure-0123456789' === ( $sent[1]['headers']['api-key'] ?? '' ) && ! isset( $sent[0]['headers']['Authorization'] ), 'Both send the key as api-key' );
$log          = static fn(): int => count( (array) get_option( 'wsaisa_voice_usage_log', array() ) );
$before       = $log();
$t->responder = static fn() => array( 200, array( 'text' => ' ' ) );
$result       = $voice( 'chat/voice/transcribe' );
$t->check( 'no_speech' === $result[1]['code'] && 'No speech was heard. Please try again.' === $result[1]['message'], 'A silent recording is not reported as a provider failure' );
$t->check( $before + 1 === $log(), 'It counts as voice usage, because the service was paid for it' );
wp_set_current_user( 0 );
Settings::update( array( 'widget' => array( 'enabled' => true, 'voice_enabled' => true ) + (array) Settings::get( 'widget', array() ) ) );
$result = $voice( 'public/voice' );
wp_set_current_user( 1 );
$t->check( 400 === $result[0] && 'no_speech' === $result[1]['code'], 'A visitor is asked to try again, not told that voice input is unavailable' );

// ── Provider errors ─────────────────────────────────────────────────────────
$provider     = ProviderManager::build( $openai + array( 'api_key' => 'sk-main-0123456789', 'embedding_model' => 'text-embedding-3-small' ) );
$t->responder = static fn() => array( 429, array( 'error' => array( 'message' => 'You exceeded your current quota', 'type' => 'insufficient_quota', 'code' => 'insufficient_quota' ) ) );
$codes        = array( $provider->health_check()['code'] );
try {
	$provider->generate_embedding( 'x' );
} catch ( ProviderException $e ) {
	$codes[] = $e->error_code();
}
$t->check( array( 'provider_payment_required', 'provider_payment_required' ) === $codes, 'An account without credit is reported as that, for chat and embeddings' );
$t->responder = static fn() => array( 429, array( 'error' => array( 'message' => 'Slow down', 'code' => 'rate_limit_exceeded' ) ) );
$t->check( 'provider_rate_limited' === $provider->health_check()['code'], 'Too many requests are still reported as too many requests' );
$t->responder = static fn() => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
$t->check( 1 === substr_count( strtolower( $provider->health_check()['message'] ), 'could not reach' ), 'A timeout is described once' );
wp_delete_file( $audio );
