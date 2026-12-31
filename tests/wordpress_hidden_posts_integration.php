<?php
/**
 * What the index remembers of a post that visitors cannot read: a site that shows everybody the same
 * page decides nothing, a post whose page did not show it is never sent without that check, and neither
 * Health nor Site Knowledge waits for the entry of such a post.
 */
declare(strict_types=1);

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Admin\HealthDiagnostics;
use WSAISA\Admin\KnowledgeBasePage;
use WSAISA\Content\ContentHooks;
use WSAISA\Content\ContentIndexer;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Content\PageProbe;
use WSAISA\Core\Settings;

global $wpdb;
Settings::update( array( 'provider' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-5.4-mini', 'embeddings_enabled' => false, 'kb_auto_index' => false, 'kb_post_types' => array( 'wsaisa_qa_type' ) ) ); // phpcs:ignore
Settings::set_api_key( 'sk-test-hidden' );
register_post_type( 'wsaisa_qa_type', array( 'public' => true, 'label' => 'QA type' ) );
$make = static function ( string $title, string $content ) use ( $t ): int {
	$id         = (int) wp_insert_post( array( 'post_title' => $title, 'post_content' => $content, 'post_status' => 'publish', 'post_type' => 'wsaisa_qa_type' ) ); // phpcs:ignore
	$t->posts[] = $id;
	return $id;
};
$sent         = '';
$t->responder = static function ( string $url, array $body ) use ( &$sent ): array {
	unset( $url );
	$sent .= (string) wp_json_encode( $body );
	return WSAISA_Integration_Harness::chat( '{"title":"T","summary":"S","keywords":"k","category":"c","content_type":"page","token_count":1}' );
};

// The site: every page prints its post inside the theme, except where $instead has another page for that post, or $cover one for all.
$cover    = '';
$code     = 200;
$lost_as  = 0; // What the cover answers at an address that does not exist, when it leaves WordPress that code.
$instead  = array();
$opened   = array();
$too_slow = false; // The front page takes longer than the request may.
$fails    = 0; // How many requests for a page to compare with get no useful answer.
$lost_goes_home = false; // As with a plugin that redirects every unknown address to the front page.
$words_at = new ReflectionProperty( PageProbe::class, 'words_at' );
$blocked  = new ReflectionProperty( PageProbe::class, 'unreachable' );
$site     = static function ( string $url, string $key ) use ( &$cover, &$code, &$lost_as, &$instead, &$opened, &$fails, &$lost_goes_home, &$too_slow ): array|WP_Error {
	$id       = (int) $key;
	$opened[] = $id;
	if ( 0 === $id && $too_slow ) {
		return new WP_Error( 'http_request_failed', 'Operation timed out' );
	}
	if ( 0 === $id && $fails-- > 0 ) {
		return array( 'headers' => array( 'X-Wsaisa-Page-Check' => substr( $key, 0, (int) strrpos( $key, '.' ) ) ), 'body' => 'Busy', 'response' => array( 'code' => 503, 'message' => '' ), 'cookies' => array(), 'filename' => null ); // phpcs:ignore
	}
	if ( $lost_goes_home && 0 === $id && str_contains( $url, 'p=2147483647' ) ) {
		return array( 'headers' => array( 'X-Wsaisa-Page-Check' => substr( $key, 0, (int) strrpos( $key, '.' ) ), 'location' => home_url( '/' ) ), 'body' => '', 'response' => array( 'code' => 301, 'message' => '' ), 'cookies' => array(), 'filename' => null ); // phpcs:ignore
	}
	$lost     = 0 === $id && str_contains( $url, 'p=2147483647' );
	$post     = get_post( $id > 0 ? $id : null );
	$page     = '' !== $cover ? $cover : '<header>My shop. Menu.</header>' . ( $instead[ $id ] ?? ( $lost ? 'Not found' : ( 0 === $id ? 'Latest news of the shop' : $post->post_content ) ) );
	return array( 'headers' => array( 'X-Wsaisa-Page-Check' => substr( $key, 0, (int) strrpos( $key, '.' ) ) ), 'body' => $page, 'response' => array( 'code' => '' !== $cover ? ( $lost && $lost_as ? $lost_as : $code ) : ( $lost ? 404 : 200 ), 'message' => '' ), 'cookies' => array(), 'filename' => null ); // phpcs:ignore
};
$next = static function () use ( $words_at, $blocked ): void { // What a new request forgets.
	$words_at->setValue( null, array() );
	$blocked->setValue( null, false );
	delete_transient( 'wsaisa_page_check_unreachable' );
};
$t->page_responder = $site;

$kb      = new KnowledgeBase();
$indexer = new ContentIndexer( $kb );
$only    = array( 'post_types' => array( 'wsaisa_qa_type' ) );
$about   = $make( 'About us', 'We are open from nine to five and repair every bike within two days, whatever its age is.' );
$bare    = $make( 'Basket', '' );
$club    = $make( 'Club room', 'The door code of the club room is SECRET 4711 for all members of our club.' );
$pass    = static function () use ( $indexer, $only, $next ): array {
	$items  = array();
	$offset = 0;
	do {
		$next();
		$batch  = $indexer->process_batch( $offset, $only );
		$items += array_column( $batch['items'], null, 'post_id' );
		$offset = $batch['offset'];
	} while ( ! $batch['done'] );
	return $items;
};

// 1) "Coming soon" with the code 200, or 500 from wp_die(), at every address.
$instead[ $club ] = 'Please sign in to read on.';
$first            = $pass();
$kb->delete_by_post_id( $bare ); // A page without words of its own would get a first entry here.
$t->check( 'indexed' === $first[ $about ]['status'] && 'skipped' === $first[ $club ]['status'] && 'page' === get_post_meta( $club, PageProbe::HIDDEN_META, true ) && '' === get_post_meta( $about, PageProbe::HIDDEN_META, true ) && ! str_contains( $sent, 'SECRET' ), 'A normal pass indexes the open page, skips the other one and remembers that' );
$bad   = '';
$seen  = 0;
$sent  = '';
$pages = array(
	'plain'     => array( 200, '<h1>Coming soon</h1><p>We open in 12 days 3 hours.</p>' ),
	'wp_die'    => array( 500, '<p>Our site is being maintained. Please come back later.</p>' ),
	'same line' => array( 200, '<h1>Coming soon</h1><p>We are open from nine to five from next week on.</p>' ), // Shares some words with the page.
);
foreach ( $pages as $name => list( $code, $cover ) ) {
	$next();
	wp_update_post( array( 'ID' => $about, 'post_content' => get_post( $about )->post_content . ' New ' . $name . '.' ) ); // phpcs:ignore
	$one    = $indexer->index_single( $about );
	$before = $kb->get_by_post_id( $about );
	$all    = $pass();
	$bad   .= 'error' === $one['status'] && PageProbe::SITE_COVERED === ( $one['code'] ?? '' ) && null !== $before && null !== $kb->get_by_post_id( $about ) && 'error' === $all[ $about ]['status'] && str_contains( $all[ $about ]['message'], 'Coming soon' ) && 'error' === $all[ $bare ]['status'] ? '' : " $name";
}
$t->check( '' === $bad && '' === $sent, 'While every address shows the same page, entries stay and nothing is sent' . $bad );
$t->check( 'page' === get_post_meta( $club, PageProbe::HIDDEN_META, true ), 'That does not make a hidden post readable' );

// The job waits as long as it takes, without counting this as a failure.
$jobs = static function () use ( $about ): array {
	$found = array();
	foreach ( (array) _get_cron_array() as $time => $hooks ) {
		foreach ( $hooks[ ContentHooks::CRON_ACTION ] ?? array() as $event ) {
			if ( $about === (int) $event['args'][0] ) {
				$found[] = array( (int) $time, $event['args'] );
			}
		}
	}
	return $found;
};
$hooks = new ContentHooks();
$left  = array();
foreach ( array( array( $about ), array( $about, 4 ) ) as $args ) {
	wp_clear_scheduled_hook( ContentHooks::CRON_ACTION, $args );
	$next();
	$hooks->run_deferred_index( ...$args );
	$job    = $jobs();
	$left[] = 1 === count( $job ) && $args === $job[0][1] && $job[0][0] > time() + HOUR_IN_SECONDS;
	wp_clear_scheduled_hook( ContentHooks::CRON_ACTION, $args );
}
$logged = array_filter( ( new WSAISA\Logging\Logger() )->recent( 200 ), static fn( array $entry ): bool => str_contains( $entry['message'], "index post $about:" ) );
$t->check( array( true, true ) === $left && array() === $logged, 'The job of an edited post is put off again, even after its last retry, and does not fill the log every time' );
$cover = '';
wp_delete_post( $bare, true );
$next();
$hooks->run_deferred_index( $about );
$t->check( str_contains( $sent, 'New same line' ) && array() === $jobs() && array() === $kb->outdated_post_ids( array( $about ) ), 'Once the site is open, it brings the entry up to date' );

// The front page itself is compared with an address that does not exist.
$show = array( get_option( 'show_on_front' ), get_option( 'page_on_front' ) );
$home = (int) wp_insert_post( array( 'post_title' => 'Home', 'post_content' => 'Welcome to the bike shop on the corner of our street.', 'post_status' => 'publish', 'post_type' => 'page' ) ); // phpcs:ignore
$t->posts[] = $home;
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $home );
$wait = array();
$code = 200;
$indexer->index_single( $home );
foreach ( array( 0, 404 ) as $lost_as ) { // Elementor, CMP and Nifty Coming Soon keep the 404.
	$next();
	$cover  = $pages['plain'][1];
	$one    = $indexer->index_single( $home );
	$wait[] = ( $one['code'] ?? '' ) . ( null !== $kb->get_by_post_id( $home ) ? '' : ' no entry' ) . get_post_meta( $home, PageProbe::HIDDEN_META, true );
	$cover  = '';
}
$lost_as = 0;
$next();
$instead[ $home ] = 'Please sign in to read on.';
$gone             = $indexer->index_single( $home );
update_option( 'show_on_front', $show[0] );
update_option( 'page_on_front', $show[1] );
$t->check( array( PageProbe::SITE_COVERED, PageProbe::SITE_COVERED ) === $wait && 'skipped' === $gone['status'], 'A cover on the front page is one, also where an unknown address keeps the code 404; a front page for members is hidden' );

// A front page without words, in a theme that prints nothing else on it nor on its "Not found", is no cover; with a real one it still is.
wp_update_post( array( 'ID' => $home, 'post_content' => '<img src="/front.png">' ) ); // phpcs:ignore
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $home );
$instead = array( 0 => '' ) + $instead; // The front page and every address that does not exist.
unset( $instead[ $home ] );
$next();
$bare_one = $indexer->index_single( $home );
$next();
$cover    = $pages['plain'][1];
$bare_two = $indexer->index_single( $home );
$cover    = '';
unset( $instead[0] );
update_option( 'show_on_front', $show[0] );
update_option( 'page_on_front', $show[1] );
$t->check( 'indexed' === $bare_one['status'] && PageProbe::SITE_COVERED === ( $bare_two['code'] ?? '' ) && null !== $kb->get_by_post_id( $home ), 'A front page without words is not taken for a cover because the "Not found" page has none either' );
$next();
wp_delete_post( $home, true );

$next();
$opened = array();
foreach ( array( $club, $club, $club ) as $id ) {
	$indexer->index_single( $id );
}
$t->check( 1 === count( array_keys( $opened, 0, true ) ), 'The front page is opened once in a request, however many posts are hidden' );

// 2) The page check stops working for longer than all retries take.
$failing           = 'wsaisa_page_check_failing_since';
$sent              = '';
$t->page_responder = null;
$bad               = '';
foreach ( array( false, (string) ( time() - DAY_IN_SECONDS ) ) as $state ) {
	false === $state ? delete_option( $failing ) : update_option( $failing, $state );
	$next();
	$one  = $indexer->index_single( $club );
	$bad .= 'error' === $one['status'] && null === $kb->get_by_post_id( $club ) ? '' : ' alone';
	$all  = $pass();
	$bad .= 'error' === $all[ $club ]['status'] && null === $kb->get_by_post_id( $club ) ? '' : ' in a pass';
}
$t->check( '' === $bad && ! str_contains( $sent, 'SECRET' ), 'A post whose page did not show it is not sent while its page cannot be opened, however long that lasts' . $bad );
wp_update_post( array( 'ID' => $about, 'post_content' => 'We moved to another street and are open on Sundays too, from ten to four.' ) ); // phpcs:ignore
$next();
$one = $indexer->index_single( $about );
$t->check( 'indexed' === $one['status'] && str_contains( $sent, 'open on Sundays' ), 'Other posts are, as on every server that cannot open its own pages' );
$veto = static fn( bool $can, WP_Post $post ): bool => $can && $about !== $post->ID;
add_filter( 'wsaisa_can_index_post', $veto, 10, 2 );
$indexer->index_single( $about );
$indexer->index_single( $club );
remove_filter( 'wsaisa_can_index_post', $veto );
$mark = get_post_meta( $about, PageProbe::HIDDEN_META, true );
$next();
$one = $indexer->index_single( $about );
$t->check( 'post' === $mark && 'indexed' === $one['status'] && '' === get_post_meta( $about, PageProbe::HIDDEN_META, true ), 'A post hidden by a plugin that can be asked comes back without a page check' );
wp_update_post( array( 'ID' => $club, 'post_status' => 'draft' ) ); // phpcs:ignore
$indexer->index_single( $club );
wp_update_post( array( 'ID' => $club, 'post_status' => 'publish' ) ); // phpcs:ignore
$t->check( 'page' === get_post_meta( $club, PageProbe::HIDDEN_META, true ), 'Unpublishing does not clear what the page showed' );

// A page that shows a part of its post: the other part is not sent either, and the post counts as readable.
$t->page_responder = $site;
$part              = $make( 'Price list', "<p>A repair costs twenty euros for everybody who comes to our shop.</p>\n<p>Members enter SECRET 4712 at the checkout to pay only half of that.</p>" );
$instead[ $part ]  = '<p>A repair costs twenty euros for everybody who comes to our shop.</p><p>Sign in to read on.</p>';
$next();
$one  = $indexer->index_single( $part );
$mark = get_post_meta( $part, PageProbe::HIDDEN_META, true );
$many = $indexer->get_hidden_posts( $only );
$t->page_responder = null;
$next();
wp_update_post( array( 'ID' => $part, 'post_content' => get_post( $part )->post_content . '<p>New.</p>' ) ); // phpcs:ignore
update_option( $failing, (string) ( time() - DAY_IN_SECONDS ) );
$late = $indexer->index_single( $part );
$t->check( 'indexed' === $one['status'] && 'part' === $mark && 1 === $many && 'error' === $late['status'] && null !== $kb->get_by_post_id( $part ) && str_contains( $sent, 'twenty euros' ) && ! str_contains( $sent, 'SECRET' ), 'Without the page check, a post of which visitors get a part is not sent as a whole' );
add_filter( 'wsaisa_can_index_post', '__return_false' );
$indexer->index_single( $part );
remove_filter( 'wsaisa_can_index_post', '__return_false' );
$t->check( 'page' === get_post_meta( $part, PageProbe::HIDDEN_META, true ) && 2 === $indexer->get_hidden_posts( $only ), 'Hidden completely, it counts as hidden' );
unset( $instead[ $part ] );
$t->page_responder = $site;
$next();
$indexer->index_single( $part );
$t->check( str_contains( $sent, 'SECRET 4712' ) && '' === get_post_meta( $part, PageProbe::HIDDEN_META, true ), 'Shown completely, nothing is remembered' );
$sent = '';
$kb->delete_by_post_id( $part );
wp_delete_post( $part, true );

// 3) The counts.
$t->page_responder = $site;
$pass();
$others = $indexer->get_total_posts() - $indexer->get_total_posts( $only );
$hidden = $indexer->get_hidden_posts() - $indexer->get_hidden_posts( $only );
$ids    = array();
$stored = (int) $kb->get_stats()['indexed'];
for ( $i = $others - $hidden + 1; $i > $stored; $i-- ) { // Entries for the other content of this site.
	$ids[] = 900000000 + $i;
	$kb->upsert( array( 'post_id' => 900000000 + $i, 'post_type' => 'page', 'title' => 'x', 'summary' => 'x', 'keywords' => '', 'category' => '', 'content_hash' => 'x', 'token_count' => 1 ) ); // phpcs:ignore
}
$row   = static fn(): array => array_column( ( new HealthDiagnostics() )->report()['checks'], null, 'id' )['index_freshness'];
$ready = $row();
$t->check( 'Good' === $ready['state'] && str_contains( $ready['detail'], 'visitors could not read' ), 'Health is good although a post was skipped, and says so: ' . $ready['detail'] );
$marked = array();
foreach ( get_posts( array( 'post_type' => array_column( $indexer->get_indexable_types_with_counts(), 'slug' ), 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) { // phpcs:ignore
	if ( add_post_meta( $id, PageProbe::HIDDEN_META, 'page', true ) ) {
		$marked[] = $id;
	}
}
$none = $row();
foreach ( $marked as $id ) {
	delete_post_meta( $id, PageProbe::HIDDEN_META );
}
$t->check( 0 !== count( $marked ) && 'warn' === $none['tone'] && 'Needs attention' === $none['state'] && str_contains( $none['detail'], 'index it again' ), 'With every post hidden, as after a pass behind a password for the whole site, Health does not say that all is good' );
$types = array_column( $indexer->get_indexable_types_with_counts(), null, 'slug' )['wsaisa_qa_type'];
$t->check( 2 === $types['count'] && 1 === $types['hidden'], 'A type counts what a pass looks at, and how much of it is hidden' );
$html = static function ( string $tab ): string {
	$_GET['tab'] = $tab;
	ob_start();
	( new KnowledgeBasePage() )->render();
	unset( $_GET['tab'] );
	return (string) ob_get_clean();
};
$t->check( 1 === preg_match( '/data-sp-kb-coverage-row="wsaisa_qa_type".*?1 of 1.*?width:100%/s', $html( 'overview' ) ) && str_contains( $html( 'sources' ), '2 published · 1 indexed · 1 not readable by visitors' ) && str_contains( $html( 'collections' ), '1 not readable by visitors' ), 'Site Knowledge leaves it out of the coverage and names it' );
unset( $instead[ $club ] );
$pass();
$t->check( str_contains( $sent, 'SECRET' ) && '' === get_post_meta( $club, PageProbe::HIDDEN_META, true ) && 0 === $indexer->get_hidden_posts( $only ) && null !== $kb->get_by_post_id( $club ), 'When its page shows it again, the post is indexed and nothing is remembered' );
$new = $make( 'New page', 'This page is new and has no entry yet, so the index is not complete.' );
$t->check( 'Good' !== $row()['state'], 'A post without an entry still counts as missing' );
wp_delete_post( $new, true );
foreach ( $ids as $id ) {
	$kb->delete_by_post_id( $id );
}

// A membership plugin that shows the front page in place of a post: the "Not found" page of the site still differs, so this is no cover.
$indexer->index_single( $club );
$had              = null !== $kb->get_by_post_id( $club );
$instead[ $club ] = 'Latest news of the shop';
$next();
$one = $indexer->index_single( $club );
$t->check( $had && 'skipped' === $one['status'] && null === $kb->get_by_post_id( $club ) && 'page' === get_post_meta( $club, PageProbe::HIDDEN_META, true ), 'A post in whose place visitors get the front page loses its entry' );
unset( $instead[ $club ] );
$next();

// Under a cover: unknown addresses sent to the front page, a page with nothing but an address, and one request without an answer keep the entries.
$contact = $make( 'Contact', '<a href="mailto:hello@bikes.example">hello@bikes.example</a>' );
$indexer->index_single( $contact );
$indexer->index_single( $about );
$had   = null !== $kb->get_by_post_id( $contact ) && null !== $kb->get_by_post_id( $about );
$sent  = '';
$bad   = '';
$cover = $pages['plain'][1];
$code  = 200;
foreach ( array( 'redirect' => array( true, 0, 0 ), 'code 404' => array( false, 404, 0 ), 'no answer' => array( false, 0, 1 ) ) as $name => list( $lost_goes_home, $lost_as, $failing_now ) ) {
	foreach ( array( $about, $contact ) as $id ) {
		$next();
		$fails = $failing_now;
		wp_update_post( array( 'ID' => $id, 'post_excerpt' => $name ) ); // phpcs:ignore
		$one  = $indexer->index_single( $id );
		$bad .= 'error' === $one['status'] && PageProbe::SITE_COVERED === ( $one['code'] ?? '' ) && null !== $kb->get_by_post_id( $id ) && '' === get_post_meta( $id, PageProbe::HIDDEN_META, true ) ? '' : " $name $id";
	}
}
$cover          = '';
$fails          = 0;
$lost_as        = 0;
$lost_goes_home = false;
$next();
$t->check( $had && '' === $bad && '' === $sent, 'A cover is recognised with redirected unknown addresses, for a page with only an address, and one unanswered comparison decides nothing' . $bad );

// A front page that never opens does not keep the text of a post that became private.
$indexer->index_single( $club );
$had              = null !== $kb->get_by_post_id( $club );
$instead[ $club ] = 'Please sign in to read on.';
$fails            = PHP_INT_MAX;
$next();
$one   = $indexer->index_single( $club );
$fails = 0;
$t->check( $had && 'skipped' === $one['status'] && null === $kb->get_by_post_id( $club ), 'A post that became private loses its entry also while the front page answers 503' );
unset( $instead[ $club ] );
$next();
$indexer->index_single( $club );
$had              = null !== $kb->get_by_post_id( $club );
$instead[ $club ] = 'Please sign in to read on.';
$too_slow         = true;
$next();
$one      = $indexer->index_single( $club );
$two      = $indexer->index_single( $contact );
$too_slow = false;
$t->check( $had && 'skipped' === $one['status'] && 'error' !== $two['status'] && '0' === (string) get_option( 'wsaisa_page_check_failing_since' ) && false === get_transient( 'wsaisa_page_check_unreachable' ), 'A front page that is too slow stops neither that nor the check of the next posts' );
unset( $instead[ $club ] );
$indexer->index_single( $club );
$next();

// 4) A membership plugin that is off for a while: only the owner's own pass or an edit of the post sends its text.
$make( 'Tour', 'This tour leads along the river to the old mill and back to our shop.' );
$instead[ $club ] = 'Please sign in to read on.';
$pass();
$instead = array();
$next();
$new = $make( 'Opening', 'We have opened our site today and look forward to your visit in the shop.' );
Settings::update( array( 'kb_auto_index' => true ) );
$cron = get_option( 'cron' );
wp_unschedule_hook( ContentHooks::CRON_ACTION );
$hooks->run_deferred_index( $new );
$t->check( null === ContentHooks::next_job() && 'page' === get_post_meta( $club, PageProbe::HIDDEN_META, true ) && null !== $kb->get_by_post_id( $new ) && null === $kb->get_by_post_id( $club ), 'Indexing a public post does not send a page that was found hidden before' );
$pass();
$t->check( '' === get_post_meta( $club, PageProbe::HIDDEN_META, true ) && null !== $kb->get_by_post_id( $club ), 'A pass started by the owner does, once visitors can read it' );
update_option( 'cron', $cron );
