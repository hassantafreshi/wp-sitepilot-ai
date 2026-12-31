<?php
/**
 * The entry that answers a question must reach the AI model although 60 newer
 * entries exist: without semantic search, while its vectors are still being
 * created, and with a full set of vectors in a bounded amount of memory.
 */
declare(strict_types=1);

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Chat\ChatEngine;
use WSAISA\Content\KbCache;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Content\VectorSearch;
use WSAISA\Core\Settings;

global $wpdb;
$model = 'text-embedding-3-small';
Settings::update(
	array(
		'provider'           => 'openai',
		'base_url'           => 'https://api.openai.com/v1',
		'model'              => 'gpt-5.4-mini',
		'embeddings_enabled' => false,
		'embedding_model'    => $model,
		'kb_auto_index'      => false,
	)
);
Settings::set_api_key( 'sk-test-retrieval' );

$prompt       = '';
$t->responder = static function ( string $url, array $body ) use ( &$prompt ): array {
	if ( str_contains( $url, '/embeddings' ) ) {
		return array( 200, array( 'data' => array( array( 'embedding' => array_pad( array( 1.0 ), 1536, 0.0 ) ) ) ) );
	}
	$prompt = implode( "\n", array_column( $body['messages'], 'content' ) );

	return WSAISA_Integration_Harness::chat( '{"status":"answered","answer":"ok","sources":[1]}' );
};

$kb  = new KnowledgeBase();
$add = static function ( string $title, string $summary, string $updated ) use ( $t, $kb, $wpdb ): int {
	$id         = (int) wp_insert_post(
		array(
			'post_title'   => $title,
			'post_content' => $summary,
			'post_status'  => 'publish',
		)
	);
	$t->posts[] = $id;
	$kb->upsert(
		array(
			'post_id'      => $id,
			'post_type'    => 'post',
			'title'        => $title,
			'summary'      => $summary,
			'keywords'     => '',
			'category'     => '',
			'content_type' => 'article',
			'content_hash' => 'h' . $id,
			'token_count'  => 1,
		)
	);
	$wpdb->update( $kb->table(), array( 'updated_at' => $updated ), array( 'post_id' => $id ) );

	return $id;
};
$old     = $add( 'Zorbit permit rules', 'A zorbit permit costs 47 euro per month.', '2020-01-01 00:00:00' );
$persian = $add( 'شرایط مرجوعی کالا', 'مشتری می‌تواند کالا را تا ۷ روز مرجوع کند.', '2020-01-01 00:00:00' );
$filler  = array();
for ( $i = 0; $i < 60; $i++ ) {
	$filler[] = $add( "News $i about how the town does things", str_repeat( 'متن فارسی ', 25 ), '2037-01-01 00:00:' . str_pad( (string) ( $i % 60 ), 2, '0', STR_PAD_LEFT ) );
}

$ask = static function ( string $question ) use ( &$prompt ): array {
	( new KbCache() )->clear();
	$prompt = '';

	return ( new ChatEngine() )->ask( $question );
};

$ask( 'How much does a zorbit permit cost?' );
$t->check( str_contains( $prompt, '47 euro' ), 'An old entry that matches the words of the question reaches the model' );
$t->check( str_contains( $prompt, '[1] (article) Zorbit permit rules' ), 'The best match comes first' );
$t->check( str_contains( $prompt, 'News 59' ), 'Recent entries fill the rest of the context' );
$ask( 'تا چند روز می‌توانم کالا را مرجوع کنم؟' );
$t->check( str_contains( $prompt, '۷ روز' ), 'A Persian question finds its entry' );
$t->check( str_contains( $kb->get_context_for_ai( 50, 12000, 'zorbit permit' ), '47 euro' ), 'The admin knowledge chat uses the question too' );

$ascii  = $kb->build_context_refs( array_fill( 0, 50, array( 'post_id' => 1, 'title' => 't', 'summary' => str_repeat( 'a', 200 ), 'keywords' => '' ) ), 3000 ); // phpcs:ignore
$letter = $kb->build_context_refs( array_fill( 0, 50, array( 'post_id' => 1, 'title' => 't', 'summary' => str_repeat( 'م', 200 ), 'keywords' => '' ) ), 3000 ); // phpcs:ignore
$t->check( count( $ascii['map'] ) === count( $letter['map'] ) && count( $ascii['map'] ) > 5, 'The context limit counts characters, so Persian text gets as many entries as English' );

Settings::update( array( 'embeddings_enabled' => true ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$kb->table()} SET embedding_model = %s", 'older-model' ) ); // phpcs:ignore
$near = wp_json_encode( array_pad( array( 0.123456789, 0.0123456789 ), 1536, 0.0000123456789 ) );
$kb->update_embedding( $filler[0], json_decode( $near, true ), $model );
$ask( 'How much does a zorbit permit cost?' );
$t->check( str_contains( $prompt, '47 euro' ) && str_contains( $prompt, 'News 0 ' ), 'While most entries have no vector yet, keyword matches are added to the semantic results' );

foreach ( $filler as $id ) {
	$kb->update_embedding( $id, array_pad( array( 0.001, 0.02 ), 1536, 0.0123456789 ), $model );
}
$kb->update_embedding( $old, json_decode( $near, true ), $model );
$found  = ( new VectorSearch( $kb ) )->search( 'permit', 3 );
$t->check( 3 === count( $found ) && $old === (int) $found[0]['post_id'] && 'Zorbit permit rules' === $found[0]['title'] && $found[0]['score'] > 0.9, 'Semantic search returns the closest entries with their texts, best first' );
$t->check( ! isset( $found[0]['embedding'] ), 'Search results carry no vector' );
$first = $kb->get_vectors( $model, 0, 10 );
$next  = $kb->get_vectors( $model, (int) $first[9]['id'], 10 );
$t->check( 10 === count( $first ) && 10 === count( $next ) && (int) $next[0]['id'] > (int) $first[9]['id'], 'Vectors are read in batches that follow each other' );
$t->check( 0 < $kb->count_without_embeddings( $model ), 'Entries without a vector for the current model are counted' );
