<?php
/**
 * What the providers send: parameters per vendor and model, the single retry
 * after a refused parameter, key headers per endpoint, usage of replies without
 * text, and no key in an error message.
 */
declare(strict_types=1);

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Core\Settings;
use WSAISA\Providers\ProviderException;
use WSAISA\Providers\ProviderManager;
use WSAISA\Usage\UsageTracker;

$build = static fn( string $provider, string $base, string $model, array $more = array() ) => ProviderManager::build(
	array(
		'provider' => $provider,
		'base_url' => $base,
		'model'    => $model,
		'api_key'  => 'vendor-key-0123456789',
	) + $more
);
$json  = '{"ok":true}';

// An OpenAI reasoning model: refuses both parameters and answers nothing below a useful ceiling.
$reasoning = static function ( string $url, array $body ) use ( $json ): array {
	unset( $url );
	if ( isset( $body['max_tokens'] ) ) {
		return array( 400, array( 'error' => array( 'message' => "Unsupported parameter: 'max_tokens' is not supported with this model. Use 'max_completion_tokens' instead.", 'param' => 'max_tokens', 'code' => 'unsupported_parameter' ), 'usage' => array( 'prompt_tokens' => 3, 'completion_tokens' => 0, 'total_tokens' => 3 ) ) );
	}
	if ( isset( $body['temperature'] ) ) {
		return array( 400, array( 'error' => array( 'message' => "Unsupported value: 'temperature' does not support 0.2 with this model.", 'param' => 'temperature' ), 'usage' => array( 'prompt_tokens' => 3, 'completion_tokens' => 0, 'total_tokens' => 3 ) ) );
	}
	return WSAISA_Integration_Harness::chat( ( $body['max_completion_tokens'] ?? 9999 ) < 200 ? '' : $json );
};
$t->responder = $reasoning;

$openai = $build( 'openai', 'https://api.openai.com/v1', 'gpt-5.6-luna' );
$t->check( true === $openai->health_check()['ok'] && 1 === count( $t->requests ), 'The connection check passes for an OpenAI reasoning model with one request' );
$openai->generate_structured_output( 'json', 'q' );
$t->check( 2 === count( $t->requests ) && ! isset( $t->requests[1]['body']['temperature'] ), 'An OpenAI reasoning model gets no temperature' );

$t->responder = static fn() => WSAISA_Integration_Harness::chat( $json );
$build( 'openai', 'https://api.openai.com/v1', 'gpt-4.1-mini' )->generate_text( 's', 'q' );
$t->check( 0.2 === $t->requests[2]['body']['temperature'], 'A saved older OpenAI model still gets the temperature' );
$build( 'mistral', 'https://api.mistral.ai/v1', 'mistral-small' )->health_check();
$t->check( isset( $t->requests[3]['body']['max_tokens'] ) && ! isset( $t->requests[3]['body']['max_completion_tokens'] ), 'Other providers keep max_tokens' );

$t->requests  = array();
$t->responder = $reasoning;
$tracker      = new UsageTracker();
$tracker->reset();
$custom = $build( 'custom', 'https://llm.example.com/v1', 'thinker' );
$t->check( true === $custom->health_check()['ok'] && 2 === count( $t->requests ), 'A compatible endpoint that refuses max_tokens is asked once more with the new name' );
$custom->generate_text( 's', 'q' );
$t->check( 4 === count( $t->requests ) && ! isset( $t->requests[3]['body']['temperature'] ), 'A refused temperature is removed and the request sent once more' );
$t->check( 23 === (int) ( new UsageTracker() )->get_totals()['total_tokens'], 'Tokens of both attempts are counted' );
$custom->generate_text( 's', 'q' );
$t->check( isset( $t->requests[4]['body']['temperature'] ), 'The next request starts from the full parameters again' );

$t->requests  = array();
$t->responder = static fn() => array( 400, array( 'error' => array( 'message' => "Unsupported parameter: 'temperature' for key vendor-key-0123456789", 'param' => 'temperature' ) ) );
$status       = 0;
$message      = '';
try {
	$custom->generate_text( 's', 'q' );
} catch ( ProviderException $e ) {
	$status  = $e->provider_status();
	$message = $e->getMessage();
}
$t->check( 2 === count( $t->requests ) && 400 === $status, 'A second refusal is reported and not retried again' );
$t->check( ! str_contains( $message, 'vendor-key-0123456789' ) && ! str_contains( $custom->health_check()['message'], 'vendor-key-0123456789' ), 'An error message never contains the key, whatever its shape' );

$t->requests  = array();
$t->responder = static fn() => array( 400, array( 'error' => array( 'message' => 'Context is too long.' ) ) );
try {
	$custom->generate_text( 's', 'q' );
} catch ( ProviderException $e ) {
	unset( $e );
}
$t->check( 1 === count( $t->requests ), 'An unrelated 400 is not retried' );
$t->requests  = array();
$t->responder = static fn( string $url, array $body ) => isset( $body['temperature'] ) ? array( 400, array( 'error' => array( 'message' => 'Temperature must be 1' ) ) ) : WSAISA_Integration_Harness::chat( 'ok' );
$t->check( 'ok' === $custom->generate_text( 's', 'q' )['content'] && 2 === count( $t->requests ), 'A parameter is recognised in capital letters too' );

// Embeddings on another host than the chat model.
$t->requests  = array();
$t->responder = static fn() => array( 200, array( 'data' => array( array( 'embedding' => array( 0.1, 0.2 ) ) ), 'usage' => array( 'prompt_tokens' => 5, 'total_tokens' => 5 ) ) );
$embedding    = array( 'embedding_base_url' => 'https://api.openai.com/v1', 'embedding_model' => 'text-embedding-3-small', 'embedding_api_key' => 'embed-key' );
$tracker->reset();
$build( 'azure', 'https://res.openai.azure.com/openai/v1', 'deployment', $embedding )->generate_embedding( 'x' );
$t->check( 'Bearer embed-key' === ( $t->requests[0]['headers']['Authorization'] ?? '' ) && ! isset( $t->requests[0]['headers']['api-key'] ), 'Azure chat with OpenAI embeddings authenticates with a bearer header' );
$t->check( array( 'text-embedding-3-small' ) === array_keys( ( new UsageTracker() )->get_report()['by_model'] ), 'Embedding tokens are listed under the embedding model' );
$azure = array( 'embedding_base_url' => 'https://res.openai.azure.com/openai/v1' ) + $embedding;
$build( 'openai', 'https://api.openai.com/v1', 'gpt-5.6-luna', $azure )->generate_embedding( 'x' );
$build( 'anthropic', 'https://api.anthropic.com/v1', 'claude-opus-5', $azure )->generate_embedding( 'x' );
$build( 'azure', 'https://res.openai.azure.com/openai/v1', 'deployment' )->generate_embedding( 'x' );
$t->check( array( 'embed-key', 'embed-key', 'vendor-key-0123456789' ) === array_map( static fn( $r ) => $r['headers']['api-key'] ?? '', array_slice( $t->requests, 1 ) ), 'An Azure embedding endpoint always gets the api-key header' );

// The chat key belongs to its own provider: another embedding host never gets it.
$t->requests = array();
$no_key      = array( 'embedding_api_key' => '' ) + $embedding;
$build( 'deepseek', 'https://api.deepseek.com/v1', 'deepseek-chat', $no_key )->generate_embedding( 'x' );
$build( 'openai', 'https://API.openai.com/v1', 'gpt-5.6-luna', $no_key )->generate_embedding( 'x' );
$t->check( ! str_contains( (string) wp_json_encode( $t->requests[0]['headers'] ), 'vendor-key' ) && ! isset( $t->requests[0]['headers']['Authorization'] ), 'An embedding endpoint at another host does not get the chat key' );
$t->check( 'Bearer vendor-key-0123456789' === ( $t->requests[1]['headers']['Authorization'] ?? '' ), 'An embedding endpoint at the host of the chat provider still reuses its key' );
Settings::update( array( 'provider' => 'deepseek', 'base_url' => 'https://api.deepseek.com/v1', 'model' => 'deepseek-chat', 'key_management' => 'keyvault', 'embedding_base_url' => 'https://api.openai.com/v1' ) );
Settings::set_api_key( 'sk-main-0123456789' );
foreach ( array( '', 'cannot-be-decrypted' ) as $stored ) {
	update_option( 'wsaisa_embedding_key', $stored );
	$t->requests = array();
	( new ProviderManager() )->make()->generate_embedding( 'x' );
	$t->check( 1 === count( $t->requests ) && ! str_contains( (string) wp_json_encode( $t->requests[0]['headers'] ), 'sk-main' ), 'The same holds for the saved settings, with ' . ( '' === $stored ? 'no embedding key' : 'an embedding key that cannot be read' ) );
}

// A separate embedding key belongs to the host it was saved for, also when a blank endpoint follows the AI service.
$keys = static function ( array $settings ) use ( $t ): string {
	Settings::update( $settings );
	$t->requests = array();
	( new ProviderManager() )->make()->generate_embedding( 'x' );
	return $t->requests[0]['url'] . ' ' . ( $t->requests[0]['headers']['Authorization'] ?? '' );
};
Settings::update( array( 'provider' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'embedding_base_url' => '' ) );
Settings::set_embedding_key( 'sk-embed' );
$openai   = $keys( array() );
$deepseek = $keys( array( 'provider' => 'deepseek', 'base_url' => 'https://api.deepseek.com/v1' ) );
$t->check( 'https://api.openai.com/v1/embeddings Bearer sk-embed' === $openai && 'https://api.deepseek.com/v1/embeddings Bearer sk-main-0123456789' === $deepseek && ! Settings::has_embedding_key(), 'After a change of the AI service the old embedding key is not sent to the new one' );
$t->check( 'https://api.openai.com/v1/embeddings Bearer sk-embed' === $keys( array( 'embedding_base_url' => 'https://api.openai.com/v1' ) ), 'It is used again for its own host' );
Settings::set_embedding_key( '' );
Settings::update( array( 'embedding_base_url' => '' ) );

// Replies without text.
foreach ( array(
	'openai'    => array( 'https://api.openai.com/v1', array( 'choices' => array( array( 'message' => array( 'content' => '' ) ) ), 'usage' => array( 'prompt_tokens' => 400, 'completion_tokens' => 600, 'total_tokens' => 1000 ) ) ),
	'anthropic' => array( 'https://api.anthropic.com/v1', array( 'content' => array(), 'stop_reason' => 'refusal', 'usage' => array( 'input_tokens' => 400, 'output_tokens' => 600 ) ) ),
) as $provider => $case ) {
	$t->responder = static fn() => array( 200, $case[1] );
	$tracker->reset();
	try {
		$build( $provider, $case[0], 'claude-opus-5' )->generate_text( 's', 'q' );
	} catch ( ProviderException $e ) {
		unset( $e );
	}
	$t->check( 1000 === (int) ( new UsageTracker() )->get_totals()['total_tokens'], 'Tokens of a reply without text are counted: ' . $provider );
}

// Retired presets.
$presets = Settings::presets();
$ids     = implode( ' ', array_map( static fn( $p ) => $p['model'] . ' ' . implode( ' ', array_keys( (array) $p['models'] ) ), $presets ) );
$t->check( ! preg_match( '#llama-|groq/compound|gpt-4|gpt-5\.3-chat|gpt-5\.5-pro|mistral-large-3(?:\s|$)#', $ids ), 'No preset offers a retired model' );
$t->check( 'openai/gpt-oss-20b' === $presets['groq']['model'] && ! isset( $presets['clusy'] ), 'Groq defaults to a served model and the Clusy preset is gone' );
foreach ( $presets as $key => $preset ) {
	if ( '' !== $preset['model'] && array() !== $preset['models'] && ! isset( $preset['models'][ $preset['model'] ] ) ) {
		$t->check( false, 'The default model is in the list: ' . $key );
	}
}

// A site that saved the removed preset, or a removed model, goes on working.
Settings::update( array( 'provider' => 'clusy', 'base_url' => 'https://llm.example.com/v1', 'model' => 'clusy-chat', 'key_management' => 'keyvault' ) );
Settings::set_api_key( 'vendor-key-0123456789' );
update_option( 'wsaisa_monthly_budget', 0 );
$t->requests  = array();
$t->responder = static fn() => WSAISA_Integration_Harness::chat( 'fine' );
$t->check( 'fine' === ( new ProviderManager() )->make()->generate_text( 's', 'q' )['content'] && 'https://llm.example.com/v1/chat/completions' === $t->requests[0]['url'], 'A saved Clusy configuration still works through its saved URL' );
ob_start();
( new WSAISA\Admin\SettingsPage() )->render();
$html = (string) ob_get_clean();
$t->check( str_contains( $html, 'name="provider" value="custom"' ) && str_contains( $html, 'https://llm.example.com/v1' ) && str_contains( $html, 'clusy-chat' ), 'Setup shows it as the custom provider with its URL and model' );
