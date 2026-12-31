<?php
/**
 * Content that visitors who are not signed in cannot read must never reach the
 * AI provider, the knowledge base or a public answer: text inside restricting
 * shortcodes and blocks, and whole pages hidden by a membership plugin.
 */
declare(strict_types=1);

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Chat\ChatEngine;
use WSAISA\Content\ContentIndexer;
use WSAISA\Content\KbCache;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Content\PostText;
use WSAISA\Content\PublicPosts;
use WSAISA\Core\Settings;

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
Settings::set_api_key( 'sk-test-private' );
$make = static function ( string $content, array $more = array() ) use ( $t ): int {
	$id         = (int) wp_insert_post(
		wp_slash(
			$more + array(
				'post_title'   => 'Private content check',
				'post_content' => $content,
				'post_status'  => 'publish',
				'post_type'    => 'page',
			)
		)
	);
	$t->posts[] = $id;

	return $id;
};
$text = static fn( string $content ): string => PostText::extract( new WP_Post( (object) array( 'ID' => 0, 'post_content' => $content ) ) ); // phpcs:ignore
$leak = static function ( array $cases ) use ( $text ): string {
	foreach ( $cases as $name => $content ) {
		$read = $text( $content );
		if ( 'A B' !== $read ) {
			return " ($name: $read)";
		}
	}
	return '';
};

// 1) Shortcodes: real names of membership plugins, first as registered shortcodes, then with the plugin switched off.
$real  = array( 'um_show_content', 'um_loggedin', 'content_control', 'passster', 'content_protector', 'groups_can', 'groups_member', 'members_access', 'membership', 'pmpro_member', 'mepr-show', 's2If', 'is_paid', 'restrict', 'pms-restrict', 'su_members', 'su_private', 'wcm_restrict', 'ld_group', 'student', 'my_own_thing', 'vc_raw_html', 'fusion_code', 'et_pb_code', 'av_codeblock' );
$cases = array();
foreach ( $real as $tag ) {
	$cases[ $tag ]              = "A [$tag role=\"x\"]SECRET [vc_row]SECRET[/vc_row][/$tag] B";
	$cases[ $tag . ' nested' ]  = "[vc_row][vc_column]A [$tag]SECRET[/$tag] B[/vc_column][/vc_row]";
	$cases[ $tag . ' bracket' ] = "A [$tag password=\"a]b\"]SECRET[/$tag] B";
}
$unregistered = $leak( $cases );
$added        = array_diff( array_merge( $real, array( 'vc_row', 'vc_column' ) ), array_keys( $GLOBALS['shortcode_tags'] ) );
foreach ( $added as $tag ) {
	add_shortcode( $tag, '__return_empty_string' );
}
$registered = $leak( $cases );
foreach ( $added as $tag ) {
	remove_shortcode( $tag );
}
$t->check( '' === $registered, 'What a restricting shortcode encloses is not read, also inside a layout shortcode' . $registered );
$t->check( '' === $unregistered, 'It is not read either while the plugin of that shortcode is switched off' . $unregistered );
$layout = $leak(
	array(
		'WPBakery'  => '[vc_row][vc_column width="1/2"]A[/vc_column][vc_column]B[/vc_column][/vc_row]',
		'Divi'      => '[et_pb_section][et_pb_text disabled_on="on|off|off" display_conditions="W10="]A[/et_pb_text][et_pb_team_member name="x"]B[/et_pb_team_member][/et_pb_section]',
		'Avada'     => '[fusion_builder_container status="published" render_logics=""][fusion_text]A[/fusion_text] B[/fusion_builder_container]',
		'Enfold'    => '[av_one_half first][av_textblock]A[/av_textblock][/av_one_half] B',
		'Ultimate'  => '[su_row][su_column size="1/2"]A[/su_column][su_column]B[/su_column][/su_row]',
		'columns'   => '[one_half]A[/one_half][one_half_last]B[/one_half_last]',
		'caption'   => '[caption width="10"]<img src="x.jpg" /> A[/caption] B',
		'switched'  => 'A [vc_row disable_element="yes"][vc_row_inner]SECRET[/vc_row_inner][/vc_row][et_pb_text disabled_on="on|on|on"]SECRET[/et_pb_text] B',
		'condition' => 'A [et_pb_text display_conditions="W3siaWQiOjF9XQ=="]SECRET[/et_pb_text][fusion_text render_logics="W3siZmllbGQiOiJ1c2VyIn1d"]SECRET[/fusion_text] B',
		'same name' => 'A [vc_section user_role="editor"]SECRET[vc_section]SECRET[/vc_section]SECRET[/vc_section] B',
	)
);
$t->check( '' === $layout, 'Text in layout shortcodes is read, unless the element itself is switched off or restricted' . $layout );
$allow = static fn( array $tags ): array => array_merge( $tags, array( 'my_own_thing' ) );
add_filter( 'wsaisa_layout_shortcodes', $allow );
$t->check( 'A B' === $text( '[my_own_thing]A[/my_own_thing] B' ), 'wsaisa_layout_shortcodes adds a layout shortcode' );
remove_filter( 'wsaisa_layout_shortcodes', $allow );

// 2) Blocks.
$p       = static fn( string $words ): string => "<!-- wp:paragraph --><p>$words</p><!-- /wp:paragraph -->";
$cases   = array();
$blocks  = array( 'groups/groups-group', 'groups/groups-member', 'pmpro/membership', 'passster/content-lock', 'woocommerce-memberships/member-content', 'premium-content/container', 'sensei-lms/conditional-content', 'user-registration/content-restriction-enhanced', 'learndash/ld-student' );
$filters = array( '{"contentControls":{"enabled":true,"rules":{"user":{"userStatus":"logged_in"}}}}', '{"um_is_restrict":true}', '{"blockPermissionsCondition":"=","blockPermissionsType":"role"}', '{"visibilityBlockEnabled":true}', '{"metadata":{"blockVisibility":false}}', '{"blockVisibility":{"controlSets":[{"id":1}]}}', '{"rcpMembership":true}', '{"otterConditions":[[{"type":"loggedInUser"}]]}' );
foreach ( $blocks as $name ) {
	$cases[ $name ] = '<!-- wp:group --><div class="wp-block-group">' . $p( 'A' ) . "<!-- wp:$name --><div>" . $p( 'SECRET' ) . "</div><!-- /wp:$name -->" . $p( 'B' ) . '</div><!-- /wp:group -->';
}
foreach ( $filters as $attributes ) {
	$cases[ $attributes ] = $p( 'A' ) . "<!-- wp:group $attributes --><div class=\"wp-block-group\">" . $p( 'SECRET' ) . '</div><!-- /wp:group -->' . $p( 'B' );
}
$cases['pms pair'] = $p( 'A' ) . '<!-- wp:pms/content-restriction-start {"pmsContentRestriction":{"display_to":"logged_in"}} --><div>[pms-restrict]</div><!-- /wp:pms/content-restriction-start -->' . $p( 'SECRET' ) . '<!-- wp:pms/content-restriction-end --><div>[/pms-restrict]</div><!-- /wp:pms/content-restriction-end -->' . $p( 'B' );
$cases['paywall']  = $p( 'A' ) . $p( 'B' ) . '<!-- wp:jetpack/paywall /-->' . $p( 'SECRET' );
$pattern           = $make( $p( 'SECRET' ), array( 'post_type' => 'wp_block' ) );
$cases['pattern']  = $p( 'A' ) . "<!-- wp:block {\"ref\":$pattern,\"um_is_restrict\":true} /-->" . $p( 'B' );
$bad               = $leak( $cases );
$t->check( '' === $bad, 'What a restricting block encloses is not read' . $bad );
$bad = $leak(
	array(
		'layout' => '<!-- wp:kadence/rowlayout {"uniqueID":"1"} --><!-- wp:kadence/column --><div>' . $p( 'A' ) . '</div><!-- /wp:kadence/column --><!-- /wp:kadence/rowlayout --><!-- wp:essential-blocks/team-member --><p>B</p><!-- /wp:essential-blocks/team-member -->',
		'unused' => '<!-- wp:paragraph {"contentControls":{"enabled":false,"rules":{"user":{"userStatus":"logged_in"}}}} --><p>A</p><!-- /wp:paragraph --><!-- wp:paragraph {"pmsContentRestriction":{"display_to":"all","subscription_plans":[]},"metadata":{"blockVisibility":{"viewport":{"mobile":false}}}} --><p>B</p><!-- /wp:paragraph -->',
	)
);
$t->check( '' === $bad, 'Layout blocks of other plugins and unused restriction settings change nothing' . $bad );
$mine = static fn( bool $restricted, array $block ): bool => $restricted || 'mine/box' === $block['blockName'];
add_filter( 'wsaisa_is_restricted_block', $mine, 10, 2 );
$t->check( 'A' === $text( $p( 'A' ) . '<!-- wp:mine/box --><p>B</p><!-- /wp:mine/box -->' ), 'wsaisa_is_restricted_block adds a restricting block' );
remove_filter( 'wsaisa_is_restricted_block', $mine );

// 3) Whole pages.
$open   = $make( 'Open zebra page' );
$closed = $make( 'SECRET zebra page' );
$locked = array();
$where  = static function ( string $sql ) use ( &$locked, $wpdb ): string { // Like Groups: hidden from users without the right.
	return array() === $locked || current_user_can( 'manage_options' ) ? $sql : $sql . " AND {$wpdb->posts}.ID NOT IN (" . implode( ',', $locked ) . ')';
};
add_filter( 'posts_where', $where );
$locked = array( $closed );
$seen   = array();
foreach ( array( 1, 0 ) as $user ) {
	wp_set_current_user( $user );
	$seen[] = array( PublicPosts::filter( array( $closed, $open ) ), get_current_user_id() );
}
wp_set_current_user( 1 );
$t->check( array( array( array( $open ), 1 ), array( array( $open ), 0 ) ) === $seen, 'A page only members get is not public for any caller, and the current user stays the same' );
$language = static fn( string $sql ): string => $sql . " AND {$wpdb->posts}.ID <> $open"; // Hides a page from everybody.
add_filter( 'posts_where', $language );
$t->check( array( $open ) === PublicPosts::filter( array( $open, $closed ) ), 'A page that a language plugin leaves out of the query still counts as public' );
remove_filter( 'posts_where', $language );
$replace = static function ( array $posts ) use ( $open ): array {
	foreach ( $posts as $post ) {
		if ( $open === $post->ID && ! is_user_logged_in() ) {
			$post->post_content = 'Please sign in.';
		}
	}
	return $posts;
};
add_filter( 'the_posts', $replace );
$t->check( array() === PublicPosts::filter( array( $open ) ), 'A page whose text is replaced for visitors is not public' );
remove_filter( 'the_posts', $replace );
$ask = static fn( bool $required, $post ): bool => $required || ( $open === (int) $post->ID && ! is_user_logged_in() );
add_filter( 'post_password_required', $ask, 10, 2 );
$t->check( array() === PublicPosts::filter( array( $open ) ), 'A page locked through post_password_required() is not public' );
remove_filter( 'post_password_required', $ask );
$veto = static fn( bool $can, WP_Post $post ): bool => $can && $open !== $post->ID;
add_filter( 'wsaisa_can_index_post', $veto, 10, 2 );
$t->check( array() === PublicPosts::filter( array( $open ) ), 'wsaisa_can_index_post excludes a page' );
remove_filter( 'wsaisa_can_index_post', $veto );
$throw = static function (): bool {
	throw new RuntimeException( 'x' );
};
add_filter( 'wsaisa_can_index_post', $throw );
try {
	PublicPosts::filter( array( $open ) );
} catch ( RuntimeException $e ) {
	unset( $e );
}
remove_filter( 'wsaisa_can_index_post', $throw );
$t->check( 1 === get_current_user_id(), 'The current user is restored after an error too' );

// 4) Indexing.
$sent         = '';
$t->responder = static function ( string $url, array $body ) use ( &$sent ): array {
	unset( $url );
	$sent .= (string) wp_json_encode( $body );
	return WSAISA_Integration_Harness::chat( '{"title":"T","summary":"zebra","keywords":"k","category":"c","content_type":"page","token_count":1}' );
};
$kb           = new KnowledgeBase();
$indexer      = new ContentIndexer( $kb );
$entry        = static function ( int $post_id ) use ( $kb ): void {
	$kb->upsert( array( 'post_id' => $post_id, 'post_type' => 'page', 'title' => 'zebra ' . $post_id, 'summary' => 'zebra', 'keywords' => '', 'category' => '', 'content_hash' => 'old', 'token_count' => 1 ) ); // phpcs:ignore
};
$make( 'Third page' );
$tail = $make( 'Last page' );
$entry( $closed );
$one = $indexer->index_single( $closed );
$t->check( 'skipped' === $one['status'] && '' === $sent && null === $kb->get_by_post_id( $closed ), 'A restricted page is not sent and its entry is removed' );
$entry( $closed );
$offset = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_password = '' AND ID < %d", $open ) ); // phpcs:ignore
wp_set_current_user( 0 ); // The total must not depend on what the current user gets.
$batch = $indexer->process_batch( $offset, array( 'post_types' => array( 'page' ) ) );
$last  = $indexer->process_batch( $batch['offset'], array( 'post_types' => array( 'page' ) ) );
wp_set_current_user( 1 );
$t->check( array( 'indexed', 'skipped', 'indexed' ) === array_column( $batch['items'], 'status' ) && ! $batch['done'] && $offset + 3 === $batch['offset'], 'A pass over all pages counts the restricted page and goes on' );
$t->check( array( $tail ) === array_column( $last['items'], 'post_id' ) && $last['done'] && $offset + 4 === $last['total'] && 100 === $last['percent'], 'It ends with the last page, although the query for the total leaves a page out' );
$t->check( null === $kb->get_by_post_id( $closed ) && ! str_contains( $sent, 'SECRET' ) && str_contains( $sent, 'Open zebra page' ), 'A pass does not send it and removes its entry' );

// 5) Answers: an entry may be older than the restriction.
$entry( $open );
$entry( $closed );
$found = array_map( 'intval', array_column( $kb->search( 'zebra', 50 ), 'post_id' ) );
$t->check( in_array( $open, $found, true ) && ! in_array( $closed, $found, true ) && array( $open ) === array_map( 'intval', array_column( $kb->get_by_post_ids( array( $closed, $open ) ), 'post_id' ) ), 'Search leaves out an entry whose page was restricted later' );
$context = $kb->get_context_for_ai( 200, 100000, 'zebra' );
$t->check( str_contains( $context, "zebra $open" ) && ! str_contains( $context, "zebra $closed" ), 'The context for the model leaves it out too' );
$locked       = array();
$asked        = 0;
$t->responder = static function () use ( &$asked ): array {
	++$asked;
	return WSAISA_Integration_Harness::chat( '{"status":"answered","answer":"Stripes.","sources":[]}' );
};
( new KbCache() )->clear();
$engine = new ChatEngine( $kb );
$engine->ask( 'What about the zebra?' );
$again  = $engine->ask( 'What about the zebra?' );
$locked = array( $closed );
$later  = $engine->ask( 'What about the zebra?' );
$t->check( true === $again['cached'] && false === $later['cached'] && 2 === $asked && ! in_array( $closed, array_column( $later['sources'], 'post_id' ), true ), 'A cached answer is not reused once a page it was based on is restricted' );
remove_filter( 'posts_where', $where );
