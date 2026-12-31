<?php
/** How often a question is sent when the provider fails, and what a visitor sees when the reply has the wrong types. */
declare(strict_types=1);

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Chat\ChatEngine;
use WSAISA\Content\KbCache;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Core\Settings;

Settings::update(
	array(
		'provider'           => 'openai',
		'base_url'           => 'https://api.openai.com/v1',
		'model'              => 'gpt-5.4-mini',
		'embeddings_enabled' => false,
		'kb_auto_index'      => false,
	)
);
Settings::set_api_key( 'sk-test-replies' );
$id         = (int) wp_insert_post( array( 'post_title' => 'Zorbit shipping', 'post_content' => 'x', 'post_status' => 'publish' ) ); // phpcs:ignore
$t->posts[] = $id;
( new KnowledgeBase() )->upsert( array( 'post_id' => $id, 'post_type' => 'post', 'title' => 'Zorbit shipping', 'summary' => 'We ship a zorbit in 3 days.', 'keywords' => '', 'category' => '', 'content_type' => 'article', 'content_hash' => 'h', 'token_count' => 1 ) ); // phpcs:ignore

$ask = static function ( callable $reply ) use ( $t ): array {
	$t->responder = static fn( string $url, array $body ) => $reply( isset( $body['response_format'] ) );
	$t->requests  = array();
	( new KbCache() )->clear();

	return ( new ChatEngine() )->ask( 'zorbit shipping?' );
};
$json = static fn( array $reply ): array => WSAISA_Integration_Harness::chat( (string) wp_json_encode( $reply ) );
$text = WSAISA_Integration_Harness::chat( "Plain answer\nSOURCES: 1" );

foreach ( array( 401, 402, 404, 429, 500, 503 ) as $code ) {
	$result = $ask( static fn(): array => array( $code, array( 'error' => array( 'message' => 'no' ) ) ) );
	$t->check( 'error' === $result['status'] && 1 === count( $t->requests ), "HTTP $code is not asked again as plain text" );
}
$ask( static fn(): WP_Error => new WP_Error( 'http_request_failed', 'timed out' ) );
$t->check( 1 === count( $t->requests ), 'A timeout is not waited for twice' );
$result = $ask( static fn( bool $is_json ): array => $is_json ? array( 400, array( 'error' => array( 'message' => 'response_format is not supported' ) ) ) : $text );
$t->check( 'Plain answer' === $result['answer'], 'A provider without JSON mode still answers in plain text' );
$result = $ask( static fn( bool $is_json ): array => $is_json ? WSAISA_Integration_Harness::chat( 'not json' ) : $text );
$t->check( 'Plain answer' === $result['answer'], 'A reply that is no JSON is asked for as plain text' );

$result = $ask( static fn(): array => $json( array( 'status' => 'answered', 'answer' => array( 'one', 'two' ), 'sources' => array( array( 5 ), 1 ) ) ) ); // phpcs:ignore
$t->check( "one\n\ntwo" === $result['answer'] && 1 === count( $result['sources'] ), 'A list becomes paragraphs' );
$result = $ask( static fn(): array => $json( array( 'status' => 'clarify', 'answer' => 'Which?', 'clarify_options' => array( array( 'label' => 'Shipping' ), 'Returns', array( 'x' => 1 ) ) ) ) ); // phpcs:ignore
$t->check( array( 'Shipping', 'Returns' ) === $result['clarify_options'], 'Choices given as objects show their labels' );
$result = $ask( static fn( bool $is_json ): array => $is_json ? $json( array( 'status' => array( 1 ), 'answer' => array( 'x' => array( 'y' => 1 ) ) ) ) : $text ); // phpcs:ignore
$t->check( 'Plain answer' === $result['answer'], 'An answer without any text is asked for as plain text' );

$usage = new WSAISA\Usage\UsageTracker();
$usage->set_budget( 1 );
$usage->record( 'gpt-5.4-mini', 5, 5, 'chat' );
( new KbCache() )->clear();
$list   = static fn(): int => (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM " . ( new WSAISA\Chat\ConversationManager() )->table() ); // phpcs:ignore
$before = $list();
$denied = $t->rest( 'POST', 'chat/ask', array( 'question' => 'zorbit price?' ) );
$t->check( 429 === $denied[0] && $before === $list(), 'A question refused by the token budget leaves no empty conversation' );
$usage->set_budget( 0 );
$t->responder = static fn(): array => $text;
$answered     = $t->rest( 'POST', 'chat/ask', array( 'question' => 'zorbit price?' ) );
$t->check( 200 === $answered[0] && $answered[1]['conversation_id'] > 0 && $before + 1 === $list(), 'An answered question starts a conversation' );
$t->rest( 'POST', 'chat/delete', array( 'id' => $answered[1]['conversation_id'] ) );
