<?php
/**
 * Local WordPress integration checks for the Site Knowledge mockup hub.
 *
 * The test adds one directly-seeded KB entry so it can verify the populated
 * canonical state without a provider request or a destructive table reset.
 */
declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Admin\AdminMenu;
use WSAISA\Admin\KnowledgeBasePage;
use WSAISA\Content\ContentIndexer;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Core\Settings;

wp_set_current_user( 1 );

$checks            = array();
$missing           = new stdClass();
$original_settings = get_option( Settings::OPTION, $missing );
$original_get      = $_GET;
$post_id           = 0;
$knowledge_base    = new KnowledgeBase();
$indexer           = new ContentIndexer();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'name' => $name,
		'ok'   => $ok,
	);
};

$restore_settings = static function ( $original, object $sentinel ): void {
	if ( $original === $sentinel ) {
		delete_option( Settings::OPTION );
		return;
	}

	update_option( Settings::OPTION, $original, false );
};

$render = static function ( string $tab = 'overview' ): string {
	$_GET = array(
		'page' => AdminMenu::SLUG_KB,
		'tab'  => $tab,
	);
	ob_start();
	( new KnowledgeBasePage() )->render();
	$html = (string) ob_get_clean();
	$_GET = array();

	return $html;
};

try {
	$knowledge_base->create_table();
	$post_id = wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'AI Site Assistant Site Knowledge UI fixture',
			'post_content' => 'Temporary local fixture for the Site Knowledge mockup contract.',
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		throw new RuntimeException( $post_id->get_error_message() );
	}
	$post_id = (int) $post_id;
	wp_clear_scheduled_hook( 'wsaisa_index_post', array( $post_id ) );

	$seeded = $knowledge_base->upsert(
		array(
			'post_id'      => $post_id,
			'post_type'    => 'post',
			'title'        => 'AI Site Assistant Site Knowledge UI fixture',
			'summary'      => 'Direct local fixture only; no AI provider is contacted.',
			'keywords'     => 'site knowledge, ui, fixture',
			'category'     => 'Testing',
			'content_type' => 'article',
			'content_hash' => hash( 'sha256', 'knowledge-hub-' . $post_id ),
			'token_count'  => 1,
		)
	);
	if ( ! $seeded ) {
		throw new RuntimeException( 'Could not seed the temporary Knowledge Base entry.' );
	}

	Settings::update( array( 'kb_auto_index' => false ) );
	$overview = $render();
	preg_match_all( '/data-sp-subtab="([^"]+)"/', $overview, $subtab_matches );
	$source_count = count( $indexer->get_indexable_types_with_counts() );

	$check(
		array( 'overview', 'collections', 'sources' ) === ( $subtab_matches[1] ?? array() )
		&& 3 === substr_count( $overview, 'sp-subtabs__tab' )
		&& false === strpos( $overview, 'Indexing Queue' ),
		'Site Knowledge renders exactly the three working tabs in canonical order, with no placeholder queue tab'
	);
	$check(
		false !== strpos( $overview, 'data-sp-kb-overview' )
		&& false !== strpos( $overview, 'data-sp-kb-coverage' )
		&& false !== strpos( $overview, 'data-sp-kb-sources' )
		&& false !== strpos( $overview, 'Manual sync' )
		&& $source_count === substr_count( $overview, 'data-sp-kb-source=' ),
		'Populated Overview uses actual readable source data and the persisted auto-sync state'
	);
	$check(
		false === strpos( $overview, 'id="sp-kb-rows"' )
		&& false === strpos( $overview, 'id="sp-kb-search"' )
		&& false === strpos( $overview, 'Ask your KB' )
		&& 1 === substr_count( $overview, 'id="sp-kb-progress"' )
		&& 1 === substr_count( $overview, 'id="sp-kb-resume"' )
		&& false !== strpos( $overview, 'data-sp-kb-resume' )
		&& false !== strpos( $overview, 'If your monthly token budget (set in Usage &amp; Cost) pauses it' ),
		'Canonical Overview exposes one browser-session-only resume control for a monthly token budget pause'
	);

	$collections = $render( 'collections' );
	$queue       = $render( 'queue' );
	$sources     = $render( 'sources' );
	$check(
		false !== strpos( $collections, 'data-sp-kb-collections' )
		&& false !== strpos( $collections, 'class="sp-kb-collection-row__note"' )
		&& false === strpos( $collections, '__lock' )
		&& false !== strpos( $collections, 'Managed by index scope' )
		&& false === strpos( $collections, 'Add a collection' ),
		'Collections render as truthful derived collections without an unsupported persistence control'
	);
	$check(
		false === strpos( $queue, 'data-sp-kb-queue' )
		&& false === strpos( $queue, 'No active indexing pass' )
		&& false === strpos( $queue, 'This version' )
		&& false !== strpos( $queue, 'data-sp-kb-overview' )
		&& 1 === substr_count( $queue, 'id="sp-kb-progress"' ),
		'A stale tab=queue link falls back to Overview, where indexing progress is shown'
	);
	$check(
		false !== strpos( $sources, 'data-sp-kb-sync-sources' )
		&& $source_count === substr_count( $sources, 'data-sp-kb-source=' )
		&& false !== strpos( $sources, 'The WordPress post types listed above are the sources the assistant reads.' )
		&& false === strpos( $sources, 'in this version' ),
		'Sync Sources lists only the backend-supported WordPress source types'
	);

	$ask     = $render( 'ask' );
	$entries = $render( 'entries' );
	$check(
		false !== strpos( $ask, 'Open admin chat console' )
		&& false !== strpos( $entries, 'id="sp-kb-rows"' )
		&& false !== strpos( $entries, '"listFailedBody":' )
		&& false !== strpos( $entries, '"tryAgain":' )
		&& false === strpos( $ask, 'data-sp-subtab="ask"' )
		&& false === strpos( $entries, 'data-sp-subtab="entries"' ),
		'Ask and the indexed content are screens of their own, not visible tabs'
	);
	$check(
		false !== strpos( $overview, 'href="' . esc_url( admin_url( 'admin.php?page=wsaisa-kb&tab=entries' ) ) . '"' )
		&& false !== strpos( $overview, 'href="' . esc_url( admin_url( 'admin.php?page=wsaisa-chat' ) ) . '"' )
		&& 1 === preg_match( '/href="' . preg_quote( esc_url( admin_url( 'admin.php?page=wsaisa-kb' ) ), '/' ) . '" data-sp-kb-back|data-sp-kb-back[^>]*href="' . preg_quote( esc_url( admin_url( 'admin.php?page=wsaisa-kb' ) ), '/' ) . '"/', $entries )
		&& false === strpos( $overview, 'data-sp-kb-back' ),
		'Overview links to the indexed content and the question console, and the indexed content links back'
	);

	$check(
		1 === preg_match( '/<option value="post">' . preg_quote( esc_html( get_post_type_object( 'post' )->labels->name ), '/' ) . ' \(\d+\)<\/option>/', $entries )
		&& false !== strpos( $entries, '**bold**' ) && false === strpos( $entries, 'Plain text, up to' ),
		'The type filter shows the label of a type, and the answer hint says that formatting is shown'
	);

	$count_posts  = static fn(): int => array_column( $indexer->get_indexable_types_with_counts(), 'count', 'slug' )['post'];
	$count_before = $count_posts();
	$protected_id = (int) wp_insert_post(
		array(
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_title'    => 'AI Site Assistant protected fixture',
			'post_password' => 'secret',
		)
	);
	$check( $protected_id > 0 && $count_before === $count_posts(), 'A password-protected post, which is never read, is not counted as missing' );
	wp_delete_post( $protected_id, true );

	$knowledge_base->upsert(
		array(
			'post_id'      => $post_id,
			'post_type'    => 'post',
			'title'        => 'What’s our “refund” policy – 2026…',
			'summary'      => '',
			'keywords'     => '',
			'category'     => '',
			'content_type' => 'article',
			'content_hash' => 'fixture',
			'token_count'  => 1,
		)
	);
	$found = array_map(
		static fn( string $search ): int => count( array_filter( $knowledge_base->get_all( 1, 20, $search )['items'], static fn( $item ): bool => (int) ( (array) $item )['post_id'] === $post_id ) ),
		array( 'What\'s our "refund"', 'What’s our “refund”', 'policy - 2026...', 'What is our "refund"' )
	);
	$check( array( 1, 1, 1, 0 ) === $found, 'Straight quotes, a hyphen and three dots find a title with typographic ones' );

	$finds = static function ( string $title, string $search ) use ( $knowledge_base, $post_id ): bool {
		// The title as WordPress shows it, which is what the index reads.
		$title = html_entity_decode( wptexturize( $title ), ENT_QUOTES, 'UTF-8' );
		$knowledge_base->upsert( array( 'post_id' => $post_id, 'post_type' => 'post', 'title' => $title, 'summary' => '', 'keywords' => '', 'category' => '', 'content_type' => 'article', 'content_hash' => 'fixture', 'token_count' => 1 ) );
		return in_array( $post_id, array_map( 'intval', array_column( $knowledge_base->get_all( 1, 20, $search )['items'], 'post_id' ) ), true );
	};
	$check(
		$finds( 'Zorb care -- guide', 'Zorb care -- guide' ) && $finds( 'Zorb care --- guide', 'Zorb care --- guide' )
		&& $finds( 'Zorb size 10x20 mats', '10x20 mats' ) && $finds( 'Zorb size 10x20 mats', '10×20 mats' )
		&& ! $finds( 'Zorb size 10x20 mats', '10x30 mats' ) && ! $finds( 'Zorb size 10x20 mats', 'Zorb si_e' ),
		'A title typed with two or three hyphens or with an x between digits is found the way it was typed'
	);

	Settings::update( array( 'kb_auto_index' => true ) );
	$auto_sync_overview = $render();
	$check(
		false !== strpos( $auto_sync_overview, 'Auto-sync on publish' )
		&& false === strpos( $auto_sync_overview, 'Manual sync' ),
		'Overview reflects the enabled auto-index setting without changing Site Knowledge availability'
	);
} finally {
	if ( $post_id > 0 ) {
		wp_clear_scheduled_hook( 'wsaisa_index_post', array( $post_id ) );
		$knowledge_base->delete_by_post_id( $post_id );
		wp_delete_post( $post_id, true );
	}
	$restore_settings( $original_settings, $missing );
	$_GET = $original_get;
}

$failed = array_filter( $checks, static fn( array $item ): bool => ! $item['ok'] );
foreach ( $checks as $item ) {
	echo ( $item['ok'] ? 'PASS ' : 'FAIL ' ) . $item['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
