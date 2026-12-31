<?php
/**
 * What is sent to the AI model for a page, what is stored, what happens after a
 * failure, and what must never empty the index or flood the activity log.
 */
declare(strict_types=1);

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Content\ContentHooks;
use WSAISA\Content\ContentIndexer;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Core\Settings;
use WSAISA\Logging\Logger;

global $wpdb;
Settings::update(
	array(
		'provider'           => 'openai',
		'base_url'           => 'https://api.openai.com/v1',
		'model'              => 'gpt-5.4-mini',
		'embeddings_enabled' => false,
		'kb_auto_index'      => false,
	)
);
Settings::set_api_key( 'sk-test-indexing' );
$kb      = new KnowledgeBase();
$indexer = new ContentIndexer( $kb );
$summary = array(
	'title'        => 'T',
	'summary'      => 'A summary.',
	'keywords'     => 'k',
	'category'     => 'c',
	'content_type' => 'page',
	'token_count'  => 3,
);

$sent         = '';
$reply        = $summary;
$status       = 200;
$t->responder = static function ( string $url, array $body ) use ( &$sent, &$reply, &$status ): array {
	unset( $url );
	$sent = trim( explode( 'Content:', (string) ( $body['messages'][1]['content'] ?? '' ), 2 )[1] ?? '' );

	return 200 === $status ? WSAISA_Integration_Harness::chat( (string) wp_json_encode( $reply ) ) : array( $status, array( 'error' => array( 'message' => 'down' ) ) );
};
$make         = static function ( string $content, array $more = array() ) use ( $t ): int {
	$id         = (int) wp_insert_post(
		$more + array(
			'post_title'   => 'Indexing check',
			'post_content' => $content,
			'post_status'  => 'publish',
			'post_type'    => 'page',
		)
	);
	$t->posts[] = $id;

	return $id;
};

// 1) The text a visitor reads.
foreach ( array( 'qa_row', 'qa_text', 'qa_members_only' ) as $tag ) {
	add_shortcode( $tag, static fn( $atts, $content = '' ): string => do_shortcode( (string) $content ) );
}
add_filter( 'wsaisa_layout_shortcodes', static fn( array $tags ): array => array_merge( $tags, array( 'qa_row', 'qa_text' ) ) );
$ran = 0;
add_shortcode(
	'qa_leaf',
	static function () use ( &$ran ): string {
		++$ran;
		return 'LEAF';
	}
);
$indexer->index_single( $make( '[qa_row width="1/2 ]"][qa_text]We are open 9 to 17.[/qa_text][/qa_row][qa_leaf id=3] Bye [qa_members_only]for paying members[/qa_members_only] [not_a_shortcode]' ) );
$t->check( 'We are open 9 to 17. Bye [not_a_shortcode]' === $sent && 0 === $ran, 'Text inside layout shortcodes is read, no shortcode runs, members-only text stays out' );
$indexer->index_single( $make( "[qa_row title=it's]" . str_repeat( 'Long text. ', 200 ) . '[/qa_row][qa_row css="' . str_repeat( 'a]', 60000 ) . '"]Last words[/qa_row]' ) );
$t->check( str_starts_with( $sent, 'Long text.' ) && str_ends_with( $sent, 'Last words' ), 'An unpaired quote or a very long attribute does not lose the text' );
$pattern = $make( '<!-- wp:paragraph --><p>Pattern text</p><!-- /wp:paragraph -->', array( 'post_type' => 'wp_block' ) );
wp_update_post(
	array(
		'ID'           => $pattern,
		'post_content' => '<!-- wp:paragraph --><p>Pattern text</p><!-- /wp:paragraph --><!-- wp:block {"ref":' . $pattern . '} /-->',
	)
);
$draft  = $make( '<p>Draft pattern</p>', array( 'post_type' => 'wp_block', 'post_status' => 'draft' ) ); // phpcs:ignore
$locked = $make( '<p>Locked pattern</p>', array( 'post_type' => 'wp_block', 'post_password' => 'x' ) ); // phpcs:ignore
$user   = $make( "<!-- wp:block {\"ref\":$pattern} /--><!-- wp:block {\"ref\":$draft} /--><!-- wp:block {\"ref\":$locked} /-->" );
$indexer->index_single( $user );
$t->check( 'Pattern text' === $sent, 'Published synced patterns are read once; drafts and password-protected ones are not' );
$wpdb->update( $wpdb->posts, array( 'post_content' => '<p>Changed pattern</p>' ), array( 'ID' => $pattern ) );
clean_post_cache( $pattern );
$indexer->index_single( $user );
$t->check( 'Changed pattern' === $sent, 'A changed pattern counts as changed content of the page that uses it' );
$indexer->index_single( $make( '<ul><li>Monday 9</li><li>Tuesday 10</li></ul><table><tr><td>Basic</td><td>10</td></tr></table>one<br>two <b>bo</b>ld' ) );
$t->check( 'Monday 9 Tuesday 10 Basic 10 one two bold' === $sent, 'List items, table cells and lines are separated, inline tags are not' );

// 2) What is stored.
$reply = array(
	'title'    => str_repeat( 'ت', 600 ),
	'keywords' => array( 'one', 'two' ),
	'category' => str_repeat( 'د', 300 ),
) + $summary;
$id    = $make( 'long' );
$done  = $indexer->index_single( $id );
$row   = $kb->get_by_post_id( $id );
$t->check( 'indexed' === $done['status'] && 500 === mb_strlen( $row['title'] ) && 200 === mb_strlen( $row['category'] ) && 'one, two' === $row['keywords'], 'Values longer than their column are cut and a keyword list is joined' );
$reply = new stdClass();
$id    = $make( 'nothing' );
$t->check( 'error' === $indexer->index_single( $id )['status'] && null === $kb->get_by_post_id( $id ), 'A reply without a summary is a failure, not an empty entry' );
$reply  = $summary;
$refuse = static fn( string $query ): string => preg_match( '/^\s*INSERT INTO `[^`]*wsaisa_kb`/i', $query ) ? 'INSERT INTO `wsaisa_no_such_table` VALUES (1)' : $query;
add_filter( 'query', $refuse );
$wpdb->suppress_errors( true );
$done = $indexer->index_single( $make( 'refused' ) );
$wpdb->suppress_errors( false );
remove_filter( 'query', $refuse );
$t->check( 'error' === $done['status'], 'An entry the database refused is not reported as indexed' );

// 3) A failed background job is tried again and the change stays visible.
$jobs = static function ( int $post_id ): array {
	$found = array();
	foreach ( _get_cron_array() as $time => $hooks ) {
		foreach ( $hooks[ ContentHooks::CRON_ACTION ] ?? array() as $event ) {
			if ( $post_id === $event['args'][0] ) {
				$found[] = array( $event['args'][1] ?? 0, (int) round( ( $time - time() ) / 60 ) );
			}
		}
	}
	return $found;
};
$id   = $make( 'old text' );
$indexer->index_single( $id );
$wpdb->update( $kb->table(), array( 'indexed_at' => '2020-01-01 00:00:00' ), array( 'post_id' => $id ) );
$item = static function () use ( $t, $id ): array {
	foreach ( $t->rest( 'GET', 'kb/list', array( 'search' => '', 'post_type' => 'page' ) )[1]['items'] as $entry ) { // phpcs:ignore
		if ( $id === (int) $entry['post_id'] ) {
			return $entry;
		}
	}
	return array();
};
wp_update_post(
	array(
		'ID'           => $id,
		'post_content' => 'new text',
	)
);
$status = 500;
$seen   = array();
for ( $attempt = 0; $attempt < 6; $attempt++ ) {
	wp_unschedule_hook( ContentHooks::CRON_ACTION );
	do_action_ref_array( ContentHooks::CRON_ACTION, 0 === $attempt ? array( $id ) : array( $id, $attempt ) );
	$seen[] = $jobs( $id )[0] ?? null;
}
$t->check( array( array( 1, 5 ), array( 2, 30 ), array( 3, 120 ), array( 4, 720 ), null, null ) === $seen, 'A failed job is repeated after growing delays, at most four times' );
$t->check( 'pending' === ( $item()['status'] ?? '' ) && $kb->get_stats()['pending'] >= 1, 'Content that changed after its last indexing is shown as pending' );
$status = 200;
do_action( ContentHooks::CRON_ACTION, $id );
$row = $kb->get_by_post_id( $id );
$t->check( '2020' !== substr( $row['indexed_at'], 0, 4 ) && 'indexed' === $item()['status'] && KnowledgeBase::time_label( $row['indexed_at'] ) === $item()['indexed_label'], 'A later success updates the last-read time and clears the pending mark' );
$zone = static fn(): string => 'Asia/Tehran';
add_filter( 'pre_option_timezone_string', $zone );
$t->check( str_contains( KnowledgeBase::time_label( '2026-07-01 22:35:00' ), wp_date( get_option( 'time_format' ), strtotime( '2026-07-02 02:05:00 +0330' ) ) ), 'The last-read time is shown in the time zone of the site' );
remove_filter( 'pre_option_timezone_string', $zone );
wp_unschedule_hook( ContentHooks::CRON_ACTION );
$usage = new WSAISA\Usage\UsageTracker();
$usage->set_budget( 1 );
wp_update_post( array( 'ID' => $id, 'post_content' => 'newer text' ) ); // phpcs:ignore
do_action( ContentHooks::CRON_ACTION, $id );
$t->check( array( array( 0, 1440 ) ) === $jobs( $id ), 'A job paused by the token budget waits a day' );
Settings::update( array( 'kb_auto_index' => true ) );
wp_update_post( array( 'ID' => $id, 'post_content' => 'newest text' ) ); // phpcs:ignore
$t->check( array( array( 0, 0 ) ) === $jobs( $id ), 'New content does not wait for the postponed job' );
wp_unschedule_hook( ContentHooks::CRON_ACTION );
$usage->set_budget( 0 );

// Deactivation and activation: nothing stays in WP-Cron meanwhile, and nothing that waited is lost.
$other   = $make( 'waits for a retry' );
$changed = $make( 'indexed before' );
$indexer->index_single( $changed );
wp_unschedule_hook( ContentHooks::CRON_ACTION );
wp_schedule_single_event( time() + 5, ContentHooks::CRON_ACTION, array( $id ) );
wp_schedule_single_event( time() + HOUR_IN_SECONDS, ContentHooks::CRON_ACTION, array( $other, 2 ) );
WSAISA\Core\Deactivator::deactivate();
$off = array( $jobs( $id ), $jobs( $other ) );
$wpdb->update( $kb->table(), array( 'indexed_at' => '2020-01-01 00:00:00' ), array( 'post_id' => $changed ) ); // Changed while the plugin was off.
WSAISA\Core\Activator::activate();
$t->check( array( array(), array() ) === $off && array( array( 0, 0 ) ) === $jobs( $id ) && array( array( 2, 60 ) ) === $jobs( $other ), 'Waiting jobs leave WP-Cron on deactivation and return with their time and attempt on activation' );
$t->check( array( array( 0, 0 ) ) === $jobs( $changed ) && false === get_option( 'wsaisa_index_queue' ), 'A post changed while the plugin was off is queued, and the kept list is gone' );
wp_unschedule_hook( ContentHooks::CRON_ACTION );
WSAISA\Core\Deactivator::deactivate();
$t->check( false === get_option( 'wsaisa_index_queue' ), 'Deactivation without waiting jobs stores nothing' );

// 4) Routine deletions leave the activity log and the answer cache alone.
$logger = new Logger();
$logger->clear();
$logger->info( 'plan_approved', 'Approved: created draft' );
$version = get_option( 'wsaisa_kb_version' );
$trash   = (int) wp_insert_post( array( 'post_title' => 'Never indexed', 'post_content' => 'a', 'post_status' => 'draft' ) ); // phpcs:ignore
wp_update_post( array( 'ID' => $trash, 'post_content' => 'b' ) ); // phpcs:ignore
wp_trash_post( $trash );
wp_delete_post( $trash, true );
$menu = (int) wp_insert_post( array( 'post_title' => 'Menu', 'post_status' => 'publish', 'post_type' => 'nav_menu_item' ) ); // phpcs:ignore
$t->check( array() === $jobs( $menu ), 'Publishing a menu item queues no index job' );
wp_delete_post( $menu, true );
$t->check( 1 === count( $logger->recent( 200 ) ) && get_option( 'wsaisa_kb_version' ) === $version, 'Deleting drafts, revisions and menu items logs nothing and keeps cached answers' );
wp_trash_post( $id );
$t->check( null === $kb->get_by_post_id( $id ) && 'kb_remove' === ( $logger->recent( 1 )[0]['event'] ?? '' ), 'Removing an indexed page is still logged' );

// 5) The index is emptied only when it can be built again.
$count = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$kb->table()}" ); // phpcs:ignore
$had   = $count();
$list  = $t->rest( 'GET', 'kb/list', array( 'page' => 99 ) )[1];
$t->check( $list['page'] === $list['pages'] && array() !== $list['items'], 'A page after the last one shows the last page' );
$status = 401;
$denied = $t->rest( 'POST', 'kb/truncate' );
$t->check( 502 === $denied[0] && $had === $count(), 'A provider that rejects the key does not cost the site its index' );
Settings::set_api_key( '' );
$denied = $t->rest( 'POST', 'kb/truncate' );
$t->check( 400 === $denied[0] && 'not_configured' === $denied[1]['code'] && $had === $count() && $had > 0, 'Without a provider the index is kept' );
