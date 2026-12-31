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
use WSAISA\Content\PageProbe;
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
		'Divi rule' => 'A [et_pb_section fb_built="1" cvdb_content_visibility_check="is_user_logged_in()"][et_pb_row]SECRET[/et_pb_row][/et_pb_section] B',
		'no end'    => 'A [vc_empty_space user_role="x"] B',
		'same name' => 'A [vc_section user_role="editor"]SECRET[vc_section]SECRET[/vc_section]SECRET[/vc_section] B',
	)
);
$t->check( '' === $layout, 'Text in layout shortcodes is read, unless the element itself is switched off or restricted' . $layout );
add_shortcode( 'my_own_list', '__return_empty_string' );
$t->check( 'A B' === $text( 'A [my_own_list roles="administrator,editor" status="x" limit=4] B' ), 'A shortcode that encloses nothing takes no other text with it, whatever its attributes are' );
remove_shortcode( 'my_own_list' );
$allow = static fn( array $tags ): array => array_merge( $tags, array( 'my_own_thing' ) );
add_filter( 'wsaisa_layout_shortcodes', $allow );
$t->check( 'A B' === $text( '[my_own_thing]A[/my_own_thing] B' ), 'wsaisa_layout_shortcodes adds a layout shortcode' );
remove_filter( 'wsaisa_layout_shortcodes', $allow );

// 2) Blocks.
$p       = static fn( string $words ): string => "<!-- wp:paragraph --><p>$words</p><!-- /wp:paragraph -->";
$cases   = array();
$blocks  = array( 'groups/groups-group', 'groups/groups-member', 'pmpro/membership', 'passster/content-lock', 'woocommerce-memberships/member-content', 'premium-content/container', 'sensei-lms/conditional-content', 'user-registration/content-restriction-enhanced', 'learndash/ld-student', 'armember/armember-block-restriction' );
$filters = array( '{"contentControls":{"enabled":true,"rules":{"user":{"userStatus":"logged_in"}}}}', '{"um_is_restrict":true}', '{"blockPermissionsCondition":"=","blockPermissionsType":"role"}', '{"visibilityBlockEnabled":true}', '{"metadata":{"blockVisibility":false}}', '{"blockVisibility":{"controlSets":[{"id":1}]}}', '{"rcpMembership":true}', '{"editorskit":{"desktop":true,"loggedin":true,"loggedout":false}}', '{"editorskit":{"loggedout":true,"acf_field":"field_1"}}', '{"blockOpts":{"state":"in"}}', '{"box":{"access":{"membership":[3]}}}', '{"otterConditions":[[{"type":"loggedInUser"}]]}', '{"blockLogic":"is_user_logged_in()"}', '{"advgbBlockControls":[{"control":"schedule","enabled":false},{"control":"user_role","enabled":true,"roles":[],"approach":"login"}]}', '{"contentVisibility":"shown","contentVisibilityRules":{"contentVisibilityRulesEnabled":true,"userAuthenticated":"logged-in"}}', '{"extended_widget_opts_block":{"id_base":-1,"roles":{"state":"in"}}}', '{"extended_widget_opts":{"id_base":-1,"class":{"logic":"is_user_logged_in()"}}}' );
foreach ( $blocks as $name ) {
	$cases[ $name ] = '<!-- wp:group --><div class="wp-block-group">' . $p( 'A' ) . "<!-- wp:$name --><div>" . $p( 'SECRET' ) . "</div><!-- /wp:$name -->" . $p( 'B' ) . '</div><!-- /wp:group -->';
}
foreach ( $filters as $attributes ) {
	$cases[ $attributes ] = $p( 'A' ) . "<!-- wp:group $attributes --><div class=\"wp-block-group\">" . $p( 'SECRET' ) . '</div><!-- /wp:group -->' . $p( 'B' );
}
$cases['pms pair'] = $p( 'A' ) . '<!-- wp:pms/content-restriction-start {"pmsContentRestriction":{"display_to":"logged_in"}} --><div>[pms-restrict]</div><!-- /wp:pms/content-restriction-start -->' . $p( 'SECRET' ) . '<!-- wp:pms/content-restriction-end --><div>[/pms-restrict]</div><!-- /wp:pms/content-restriction-end -->' . $p( 'B' );
$cases['paywall']  = $p( 'A' ) . $p( 'B' ) . '<!-- wp:jetpack/paywall /-->' . $p( 'SECRET' );
$cases['paywall in group'] = '<!-- wp:group --><div>' . $p( 'A' ) . $p( 'B' ) . '<!-- wp:jetpack/paywall /-->' . $p( 'SECRET' ) . '</div><!-- /wp:group -->' . $p( 'SECRET' );
$pattern           = $make( $p( 'SECRET' ), array( 'post_type' => 'wp_block' ) );
$cases['pattern']  = $p( 'A' ) . "<!-- wp:block {\"ref\":$pattern,\"um_is_restrict\":true} /-->" . $p( 'B' );
$bad               = $leak( $cases );
$t->check( '' === $bad, 'What a restricting block encloses is not read' . $bad );
$bad = $leak(
	array(
		'layout' => '<!-- wp:kadence/rowlayout {"uniqueID":"1"} --><!-- wp:kadence/column --><div>' . $p( 'A' ) . '</div><!-- /wp:kadence/column --><!-- /wp:kadence/rowlayout --><!-- wp:essential-blocks/team-member --><p>B</p><!-- /wp:essential-blocks/team-member -->',
		'kit'    => '<!-- wp:paragraph {"editorskit":{"devices":false,"desktop":true,"loggedin":true,"loggedout":true,"acf_visibility":"","acf_field":"","acf_condition":""}} --><p>A</p><!-- /wp:paragraph --><!-- wp:paragraph {"blockOpts":{"state":"","visibility":"hide"},"style":{"color":{"text":"#000"}}} --><p>B</p><!-- /wp:paragraph -->',
		'off'    => '<!-- wp:paragraph {"blockLogic":"","advgbBlockControls":[{"control":"user_role","enabled":false,"roles":["editor"]}],"contentVisibilityRules":{"contentVisibilityRulesEnabled":false,"userAuthenticated":"logged-in"}} --><p>A</p><!-- /wp:paragraph --><!-- wp:paragraph {"extended_widget_opts_block":{"id_base":-1,"roles":{"state":""},"class":{"logic":"","title":"1"}}} --><p>B</p><!-- /wp:paragraph -->',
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
$cached = static function ( array $posts ) use ( $open ): array { // Like User Access Manager: the first answer stays for the whole request.
	foreach ( $posts as $post ) {
		$post->post_content = $open === $post->ID ? 'Please sign in.' : $post->post_content;
	}
	return $posts;
};
add_filter( 'the_posts', $cached );
$t->check( array() === PublicPosts::filter( array( $open ) ), 'Nor when the plugin then gives the administrator the same replacement' );
remove_filter( 'the_posts', $cached );
$many = $make( '[:en]Open today[:de]Heute offen[:]' );
$one  = static function ( array $posts ) use ( $many ): array {
	foreach ( $posts as $post ) {
		$post->post_content = $many === $post->ID ? 'Heute offen' : $post->post_content;
	}
	return $posts;
};
add_filter( 'the_posts', $one );
$t->check( array( $many ) === PublicPosts::filter( array( $many ) ), 'A page of which a language plugin shows one language is public' );
remove_filter( 'the_posts', $one );
wp_delete_post( $many, true );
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

// 4) The site opens the page itself: both sides of that check. The fixture prints a page the way WordPress does.
$template = 'page.php';
$around   = '';
$answer   = static function ( string $url, string $key ) use ( &$template, &$around ): array { // What a visitor gets at this address.
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
	$_SERVER['HTTP_X_WSAISA_PAGE_CHECK'] = $key;
	$globals = array( $GLOBALS['wp_query'], $GLOBALS['wp_the_query'], $GLOBALS['post'] ?? null, get_current_user_id() );
	wp_set_current_user( 0 );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query( array( 'p' => (int) $key, 'post_type' => array( 'page', 'post' ) ) ); // phpcs:ignore
	$code     = have_posts() ? 200 : 404;
	$shutdown = $GLOBALS['wp_filter']['shutdown'] ?? null;
	$paged    = $GLOBALS['wp_filter']['content_pagination'] ?? null;
	unset( $GLOBALS['wp_filter']['shutdown'] );
	( new PageProbe() )->register();
	ob_start();
	echo '<html><head><title>x</title><meta name="description" content="SECRET"></head><body>' . $around; // phpcs:ignore
	if ( 'page.php' === apply_filters( 'template_include', $template ) ) {
		while ( have_posts() ) {
			the_post();
			the_content();
		}
	} else {
		echo 'Members only';
	}
	echo '</body></html>';
	do_action( 'shutdown' );
	$body = (string) ob_get_clean();
	unset( $GLOBALS['wp_filter']['shutdown'], $GLOBALS['wp_filter']['content_pagination'] );
	$GLOBALS['wp_filter'] += array_filter( array( 'shutdown' => $shutdown, 'content_pagination' => $paged ) ); // phpcs:ignore
	list( $GLOBALS['wp_query'], $GLOBALS['wp_the_query'], $GLOBALS['post'], $user ) = $globals; // phpcs:ignore
	wp_set_current_user( $user );
	$_GET = array();
	unset( $_SERVER['HTTP_X_WSAISA_PAGE_CHECK'] );
	return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null ); // phpcs:ignore
};
$reason   = '';
$visible  = static function ( int $id ) use ( &$reason ): string|false|null {
	$reason = '';
	delete_post_meta( $id, PageProbe::HIDDEN_META ); // What an earlier check found; see wordpress_hidden_posts_integration.php.
	return PageProbe::visible_text( get_post( $id ), $reason );
};
$failing  = 'wsaisa_page_check_failing_since';
$long     = $make( "It's \"open\" -- see https://www.youtube.com/watch?v=abcdefghijk now.\n\nWe repair bikes in two days, and the last words of this page are these.", array( 'post_type' => 'post' ) );
$t->page_responder = $answer;
$t->check( 'Open zebra page' === $visible( $open ) && '0' === get_option( $failing ), 'The text on the page is kept, and the site remembers that it can open its pages' );
$t->check( false === $visible( $closed ), 'A page restricted for visitors is not, although an administrator started the request' );
$samples = array(
	'sizes'       => 'Photo print 10x15',
	'more sizes'  => 'Steel plates cut to order. Stock: 100x200 mm, 100x300 mm, 150x300 mm.',
	'typography'  => "It's \"fine\" -- we don't close... Acme(TM) & co :) :lol: caf\u{e9}",
	'next page'   => "First part of it.\n<!--nextpage-->\nSecond part, long enough to matter.",
	'link'        => 'Write to info@example.com or see https://example.com/a?b=1&c=2.',
	'fa'          => "\u{633}\u{644}\u{627}\u{645} \u{62f}\u{646}\u{6cc}\u{627}. \u{645}\u{6cc}\u{200c}\u{6a9}\u{646}\u{6cc}\u{645} \u{6f2}\u{6f0}\u{66a}",
	'one address' => 'https://example.com/file.zip',
);
$bad = '';
foreach ( $samples as $name => $content ) {
	$id   = $make( $content );
	$want = PostText::extract( get_post( $id ) );
	$got  = $visible( $id );
	$bad .= $want === $got ? '' : " ($name: " . wp_json_encode( $got ) . ')';
	wp_delete_post( $id, true );
}
$t->check( '' === $bad, 'A page that prints its text keeps all of it, however WordPress formats it' . $bad );

$secret = $make( "Welcome to our bike shop.\n\nDealer code SECRET 4711 at https://example.com/secret\n\nWe repair bikes in two days, and the last words of this page are these. The shop on Main Street is open on every weekday from nine to five." );
$hide   = static fn( string $html ): string => (string) preg_replace( '~<p>Dealer.*?</p>~s', '<p>Dealer area: please sign in.</p>', $html );
add_filter( 'the_content', $hide, 99 );
$read = (string) $visible( $secret );
$t->check( str_starts_with( $read, 'Welcome to our bike shop. We repair' ) && str_ends_with( $read, 'nine to five.' ), 'A part in the middle that visitors do not get is left out: ' . $read );
remove_filter( 'the_content', $hide, 99 );
$teaser = static fn(): string => '<p>Welcome to our bike shop. Sign in to read on.</p>';
add_filter( 'the_content', $teaser );
$t->check( 'Welcome to our bike shop.' === $visible( $secret ), 'Of a teaser only the teaser is kept' );
remove_filter( 'the_content', $teaser );
foreach ( array( 'Please sign in.', "It's \"open\" -- see more. Please sign in to read on." ) as $instead ) {
	$message = static fn(): string => $instead;
	add_filter( 'the_content', $message );
	$t->check( false === $visible( $long ), 'A page that prints something else is hidden: ' . $instead );
	remove_filter( 'the_content', $message );
}
$template = 'members-only.php';
$t->check( false === $visible( $long ), 'So is a page for which a plugin loads another template' );
$template = 'page.php';
$bad      = '';
$sloppy   = array( "\xEF\xBB\xBF", '<br /><b>Warning</b>: Undefined array key "x" in x.php', "<p>caf\xE9</p>", '<!-- cached -->', '<div class="bar"">Big sale</div>', "<div title='Bob's shop'>x</div>", '<img alt="27" screen">', '<p>We <3 you, Laptops <$500</p>', '<svg><title/></svg>', str_repeat( '<a href="#">x</a> - ', 50000 ) );
foreach ( $sloppy as $around ) {
	$bad .= 'Open zebra page' !== $visible( $open ) ? ' ' . rawurlencode( substr( $around, 0, 60 ) ) : '';
}
$around = '';
$t->check( '' === $bad, 'A PHP warning, a wrong byte, a stray quote or < and a huge page change nothing' . $bad );

$other = static function ( int $code, array $headers = array(), bool $marked = true, string $body = '<html></html>' ) use ( $t, $visible, $long ): string|false|null {
	$t->page_responder = static function ( string $url, string $key ) use ( $code, $headers, $marked, $body ): array {
		unset( $url );
		$body     = 0 === (int) $key && $marked ? '<p>The front page has other words.</p>' : $body; // Not the same page for everybody.
		$headers += $marked ? array( 'X-Wsaisa-Page-Check' => substr( $key, 0, (int) strrpos( $key, '.' ) ) ) : array();
		return array( 'headers' => $headers, 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null ); // phpcs:ignore
	};
	return $visible( $long );
};
$t->check( false === $other( 302, array( 'location' => '/wp-login.php' ) ) && false === $other( 302, array( 'location' => '/wp-login.php?redirect_to=%2Fpage%2F%3Fwsaisa_page_check%3D1' ) ) && false === $other( 403 ) && false === $other( 404 ) && false === $other( 200, array(), true, '<p>Please sign in.</p>' ), 'A redirect to a sign-in page, an error page or a form in place of the page means hidden' );
$t->check( null === $other( 401, array(), false ) && null === $other( 403, array(), false ) && null === $other( 200, array(), false ) && null === $other( 503 ) && null === $other( 429 ) && null === $other( 503, array(), true, '<p>Back soon</p>' ) && '' === $reason, 'A server password, a firewall, a cached page or maintenance decides nothing' );
$t->check( null === $other( 200 ) && PageProbe::NO_WORDS === $reason && null === $other( 200, array(), true, '<head><title>Shop</title></head><script>render("app")</script><!-- x -->' ) && PageProbe::NO_WORDS === $reason, 'Neither does a page without a word' );
$t->check( false === $other( 500, array(), true, '<p>For members only.</p>' ) && null === $other( 500 ) && null === $other( 500, array(), true, get_post( $long )->post_content ) && null === $other( 500, array(), false, '<p>For members only.</p>' ) && null === $other( 502, array(), true, '<p>Bad gateway</p>' ), 'The page of wp_die(), which has the code 500, means hidden; without words, with the text of the post or without the mark it does not' );
$here = (string) wp_parse_url( get_permalink( $long ), PHP_URL_PATH ) . '?' . wp_parse_url( get_permalink( $long ), PHP_URL_QUERY );
$bad  = '';
foreach ( array(
	'<script>window.location.href="/wp-login.php"</script>'                                          => false,
	"<html><head><title>x</title><script type='text/javascript'>\nwindow.location = 'login/';</script>" => false,
	'<script>setTimeout(function(){ document.location.replace("https:\/\/example.org\/") }, 0)</script>' => false,
	'<script src="/a.js"></script><script>top.location.assign("/wp-login.php?to=" + location.href)</script>' => false,
	'<meta http-equiv="refresh" content="0; url=/wp-login.php">'                                     => false,
	"<META content='3;URL=\"/join/\"' HTTP-EQUIV=Refresh />"                                         => false,
	'<div id="app"></div><script src="/app.js"></script><script>b.onclick=function(){location.href="/cart"}</script>' => null,
	'<noscript><meta http-equiv="refresh" content="0;url=/no-script"></noscript><script src="/app.js"></script>' => null,
	'<!--<script>location.href="/x"</script>--><template><script>location.href="/x"</script></template>' => null,
	'<meta http-equiv="refresh" content="300"><meta name="x" content="0;url=/x">'                     => null,
	'<meta http-equiv="refresh" content="0;url=' . esc_attr( $here ) . '&amp;age=18">'                => null,
	'<script>document.cookie="a=1";location.href="' . $here . '"</script>'                            => null,
	'<script>location.href="' . $here . '&a=1#top"</script>'                                          => null,
	'<script>location.reload();location.href="https://" + location.host;x.location="/y"</script>'     => null,
	'<script>location.href=location.href.replace("http:","https:");if(location=="/a")location="#a"</script>' => null,
	'<script>location.href="/" + slug</script>'                                                       => null,
) as $page => $want ) {
	$bad .= $want === $other( 200, array(), true, $page ) && ( null === $want ? PageProbe::NO_WORDS : '' ) === $reason ? '' : ' ' . $page;
}
$t->check( '' === $bad, 'A page without words that sends the visitor elsewhere by script or meta refresh means hidden, other scripts decide nothing' . $bad );
$t->page_responder = static function ( string $url, string $key ) use ( $answer ): array {
	return str_contains( $url, 'lang=en' ) ? $answer( $url, $key ) : array( 'headers' => array( 'location' => $url . '&lang=en' ), 'body' => '', 'response' => array( 'code' => 301, 'message' => '' ), 'cookies' => array(), 'filename' => null ); // phpcs:ignore
};
$t->check( str_contains( (string) $visible( $long ), 'last words of this page are these' ), 'A redirect that only corrects the address is followed' );
$forged            = '';
$seen              = array();
$t->page_responder = static function ( string $url, string $key ) use ( $answer, &$forged, &$seen ): array {
	$forged = $answer( $url . 'x', $key . 'x' )['body'];
	$seen[] = array( $url, $key );
	return $answer( $url, $key );
};
$visible( $long );
$t->check( str_contains( $forged, 'last words' ) && ! str_contains( $forged, 'wsaisa_page_check' ), 'An address with a wrong signature prints the page as usual' );

// The key: in the address and in a header, for one post, for some minutes, for this site only.
list( $url, $key ) = $seen[0];
$t->check( str_contains( $url, 'wsaisa_page_check=' . $key ) && $long === (int) $key, 'The key is in the address and in a header' );
$sign = new ReflectionMethod( PageProbe::class, 'signature' );
$old  = $long . '.' . ( time() - 6 * MINUTE_IN_SECONDS ) . '.1';
$t->check( ! str_contains( $answer( $url, $old . '.' . $sign->invoke( null, $old ) )['body'], 'wsaisa_page_check' ), 'It works for some minutes only' );
$opens = static function ( int $displayed, int $post_id ) use ( $sign ): bool { // Whether the key of $post_id opens the page of $displayed in a shop that is not open yet.
	$mark                                = $post_id . '.' . time() . '.1';
	$_SERVER['HTTP_X_WSAISA_PAGE_CHECK'] = $mark . '.' . $sign->invoke( null, $mark );
	$kept                                = array( $GLOBALS['wp_filter'], $GLOBALS['wp_query'] );
	( new PageProbe() )->register();
	$GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $displayed ) ); // phpcs:ignore
	$excluded            = apply_filters( 'woocommerce_coming_soon_exclude', false ); // phpcs:ignore
	$pages               = apply_filters( 'content_pagination', array( 'a', 'b' ), get_post( $displayed ) ); // phpcs:ignore
	list( $GLOBALS['wp_filter'], $GLOBALS['wp_query'] ) = $kept; // phpcs:ignore
	unset( $_SERVER['HTTP_X_WSAISA_PAGE_CHECK'] );
	return $excluded && 1 === count( $pages );
};
$t->check( $opens( $open, $open ) && ! $opens( $open, $tail_id = $make( 'Another page' ) ), 'It opens only the page of its own post' );
wp_delete_post( $tail_id, true );
$stripped          = 0;
$t->page_responder = static function ( string $url, string $key ) use ( $answer, &$stripped ): array {
	if ( ! str_contains( $url, 'wsaisa_page_check' ) ) {
		return $answer( $url, $key );
	}
	++$stripped;
	return array( 'headers' => array( 'location' => trailingslashit( remove_query_arg( 'wsaisa_page_check', $url ) ) ), 'body' => '', 'response' => array( 'code' => 301, 'message' => '' ), 'cookies' => array(), 'filename' => null ); // phpcs:ignore
};
$t->check( str_contains( (string) $visible( $long ), 'last words of this page are these' ) && 1 === $stripped, 'Where the parameter is removed from the address, the header still opens the page' );
$t->check( null === $other( 301, array( 'location' => get_permalink( $long ) ) ), 'A redirect to the same address again and again decides nothing' );
$_GET = array( 'wsaisa_page_check' => $key );
( new PageProbe() )->register();
$t->check( array() === $_GET && defined( 'DONOTCACHEPAGE' ), 'SEO plugins do not see the parameter, and page caches do not keep the answer' );
remove_all_filters( 'content_pagination' );
remove_all_filters( 'woocommerce_coming_soon_exclude' );
$t->check( null === $other( 200, array(), false, '<p>The header</p>' ), 'A page without the mark of this site decides nothing' );
$t->page_responder = static fn( string $url, string $key ): array => array( 'headers' => array(), 'body' => '<p>The header</p><!--wsaisa_page_check:' . substr( $key, 0, (int) strrpos( $key, '.' ) ) . ':broken-->', 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => null ); // phpcs:ignore
delete_option( $failing );
$t->check( null === $visible( $long ) && '0' === get_option( $failing ), 'Nor does a page cut off by a PHP error, and its text is not sent unchecked although no page was opened before' );

$asked             = array();
$t->page_responder = static function ( string $url ) use ( &$asked ): WP_Error {
	$asked[] = $url;
	return new WP_Error( 'x', 'x' );
};
$link              = 'https://example.org/landing';
$linked            = static function () use ( &$link ): string {
	return $link;
};
add_filter( 'post_link', $linked );
$is_other = false === $visible( $long ) && PageProbe::OTHER_SITE === $reason;
$link     = 'https://front.example.org/blog/' . get_post( $long )->post_name . '/';
$is_front = str_contains( (string) $visible( $long ), 'last words' );
$t->check( $is_other && $is_front && array() === $asked, 'A page that links to another site has no text here, one on another domain of this site has; neither gets the key' );
$hosts = static fn( array $hosts ): array => array_merge( $hosts, array( 'front.example.org' ) );
add_filter( 'allowed_redirect_hosts', $hosts );
$visible( $long );
$t->check( 1 === count( $asked ), 'The domain of a language belongs to this site' );
remove_filter( 'allowed_redirect_hosts', $hosts );
remove_filter( 'post_link', $linked );

// Requests that do not get through are not repeated for every post.
$unreachable = new ReflectionProperty( PageProbe::class, 'unreachable' );
$count       = static function () use ( &$asked, $visible, $long, $unreachable ): int {
	$asked = array();
	for ( $request = 0; $request < 5; $request++ ) {
		$unreachable->setValue( null, false );
		$visible( $long );
	}
	return count( $asked );
};
delete_transient( 'wsaisa_page_check_unreachable' );
update_option( $failing, '0', false );
$worked_before = $count();
delete_transient( 'wsaisa_page_check_unreachable' );
delete_option( $failing );
$never  = $count();
$expiry = (int) get_option( '_transient_timeout_wsaisa_page_check_unreachable' );
$unreachable->setValue( null, false );
delete_transient( 'wsaisa_page_check_unreachable' ); // What happens to it after that time.
$t->page_responder = $answer;
$again             = $visible( $long );
$t->check( 2 === $worked_before && 2 === $never && ( wp_using_ext_object_cache() || ( $expiry > time() && $expiry <= time() + 5 * MINUTE_IN_SECONDS ) ) && is_string( $again ) && '0' === get_option( $failing ), 'After two failures, the second at the front page if no page was opened before, the site is not asked for some minutes, then it is' );

// The site cannot open its pages: at once a passing failure, later a fact.
$other( 503, array(), false );
$since = (int) get_option( $failing );
$now   = $visible( $long );
update_option( $failing, time() - DAY_IN_SECONDS );
$later = $visible( $long );
$t->check( $since > time() - 60 && null === $now && is_string( $later ) && str_contains( $later, 'last words' ), 'After a failure nothing is decided for some hours; if it stays, only the other checks count' );
// But no text goes out unseen where the site answers for itself, or opens its front page.
$unseen = '';
foreach ( array( false, '0', (string) ( time() - DAY_IN_SECONDS ) ) as $state ) {
	foreach ( array( 503, 429, 502 ) as $code ) {
		false === $state ? delete_option( $failing ) : update_option( $failing, $state );
		$unseen .= null === $other( $code, array(), true, '<p>Back soon</p>' ) && '0' === get_option( $failing ) ? '' : " $code after " . wp_json_encode( $state );
	}
}
$refused           = new WP_Error( 'x', 'x' );
$t->page_responder = static function ( string $url, string $key ) use ( $answer, &$refused ) {
	return 0 === (int) $key ? $answer( $url, $key ) : $refused;
};
foreach ( array( $refused, array( 'headers' => array(), 'body' => 'Forbidden', 'response' => array( 'code' => 403, 'message' => '' ), 'cookies' => array(), 'filename' => null ) ) as $refused ) { // phpcs:ignore
	foreach ( array( false, (string) ( time() - DAY_IN_SECONDS ) ) as $state ) {
		false === $state ? delete_option( $failing ) : update_option( $failing, $state );
		$unreachable->setValue( null, false );
		delete_transient( 'wsaisa_page_check_unreachable' );
		$unseen .= null === $visible( $long ) && '0' === get_option( $failing ) ? '' : ' only this page after ' . wp_json_encode( $state );
	}
}
$t->check( '' === $unseen, 'An answer of the site itself never leads to unchecked text, nor does one page that cannot be opened' . $unseen );
delete_transient( 'wsaisa_page_check_unreachable' );
$unreachable->setValue( null, false );
update_option( $failing, time() - DAY_IN_SECONDS );
$t->page_responder = null;
$bad = '';
foreach ( array( '"enabled_visibility":"yes"', '"stax_visibility_enabled":"yes"', '"e_display_conditions":["[{}]"]' ) as $setting ) {
	update_post_meta( $long, '_elementor_data', wp_slash( '[{"id":"a","settings":{' . $setting . '}}]' ) );
	$bad .= false === $visible( $long ) ? '' : " $setting";
}
update_post_meta( $long, '_elementor_data', '[{"id":"a","settings":{"enabled_visibility":"","e_display_conditions":[]}}]' );
$t->check( '' === $bad && is_string( $visible( $long ) ), 'Then an Elementor page with hidden sections is left out as a whole' . $bad );
delete_post_meta( $long, '_elementor_data' );
delete_option( $failing );
$t->page_responder = null;

// 5) Indexing.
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
PublicPosts::filter( array( $open ) );
$unreachable->setValue( null, false );
delete_transient( 'wsaisa_page_check_unreachable' );
$other( 302, array( 'location' => '/wp-login.php' ) );
$entry( $tail );
$one   = $indexer->index_single( $tail );
$batch = $indexer->process_batch( 0, array( 'post_types' => array( 'page' ) ) );
$t->check( 'skipped' === $one['status'] && null === $kb->get_by_post_id( $tail ) && array( 'skipped' ) === array_values( array_unique( array_column( $batch['items'], 'status' ) ) ) && '' === $sent, 'A page that sends visitors to a sign-in form is not sent, alone or in a pass, and its entry is removed' );
$other( 503 );
$entry( $tail );
$one   = $indexer->index_single( $tail );
$batch = $indexer->process_batch( 0, array( 'post_types' => array( 'page' ) ) );
$t->check( 'error' === $one['status'] && null !== $kb->get_by_post_id( $tail ) && array( 'error' ) === array_values( array_unique( array_diff( array_column( $batch['items'], 'status' ), array( 'skipped' ) ) ) ) && '' === $sent, 'While the page cannot be opened nothing is sent and an entry stays' );
$other( 200, array(), true, '<div id="app"></div>' );
$one   = $indexer->index_single( $tail );
$batch = $indexer->process_batch( 0, array( 'post_types' => array( 'page' ) ) );
$t->check( 'error' === $one['status'] && str_contains( $one['message'], 'without any text' ) && null !== $kb->get_by_post_id( $tail ) && ! in_array( 'indexed', array_column( $batch['items'], 'status' ), true ) && '' === $sent, 'A page without a word is not taken for a hidden one: its entry stays and the message says why' );
$t->page_responder = $answer;
$one               = $indexer->index_single( $secret );
$again             = $indexer->index_single( $secret );
$first             = str_contains( $sent, 'SECRET' );
$sent              = '';
add_filter( 'the_content', $hide, 99 );
$hidden = $indexer->index_single( $secret );
remove_filter( 'the_content', $hide, 99 );
$t->check( $first && 'indexed' === $one['status'] && 'skipped' === $again['status'] && 'indexed' === $hidden['status'] && str_contains( $sent, 'We repair bikes' ) && ! str_contains( $sent, 'SECRET' ) && ! str_contains( $sent, '4711' ), 'Once a part of a page is hidden from visitors it is indexed again without that part' );
wp_delete_post( $secret, true );
delete_option( $failing );
delete_post_meta_by_key( PageProbe::HIDDEN_META ); // On a site with few pages, the batches above reached these ones too.
$sent              = '';
$t->page_responder = null;
$entry( $closed );
$offset = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_password = '' AND ID < %d", $open ) ); // phpcs:ignore
wp_set_current_user( 0 ); // The total must not depend on what the current user gets.
$batch = $indexer->process_batch( $offset, array( 'post_types' => array( 'page' ) ) );
$last  = $indexer->process_batch( $batch['offset'], array( 'post_types' => array( 'page' ) ) );
wp_set_current_user( 1 );
$t->check( array( 'indexed', 'skipped', 'indexed' ) === array_column( $batch['items'], 'status' ) && ! $batch['done'] && $offset + 3 === $batch['offset'], 'A pass over all pages counts the restricted page and goes on' );
$t->check( array( $tail ) === array_column( $last['items'], 'post_id' ) && $last['done'] && $offset + 4 === $last['total'] && 100 === $last['percent'], 'It ends with the last page, although the query for the total leaves a page out' );
$t->check( null === $kb->get_by_post_id( $closed ) && ! str_contains( $sent, 'SECRET' ) && str_contains( $sent, 'Open zebra page' ), 'A pass does not send it and removes its entry' );

// Entries of posts that were deleted, unpublished or locked while the plugin was off.
$gone = array();
foreach ( array( 'deleted', 'draft', 'locked', 'single' ) as $name ) {
	$gone[ $name ] = $make( "Gone $name" );
}
$wpdb->delete( $wpdb->posts, array( 'ID' => $gone['deleted'] ) ); // Without the hooks of this plugin.
$wpdb->delete( $wpdb->posts, array( 'ID' => $gone['single'] ) );
$wpdb->update( $wpdb->posts, array( 'post_status' => 'private' ), array( 'ID' => $gone['draft'] ) );
$wpdb->update( $wpdb->posts, array( 'post_password' => 'x' ), array( 'ID' => $gone['locked'] ) );
foreach ( $gone + array( 'open' => $open ) as $id ) {
	clean_post_cache( $id );
	$entry( $id );
}
$left = static fn(): array => array_keys( array_filter( $gone, static fn( int $id ): bool => null !== $kb->get_by_post_id( $id ) ) );
$one  = $indexer->index_single( $gone['single'] );
$t->check( 'skipped' === $one['status'] && array( 'deleted', 'draft', 'locked' ) === $left(), 'Indexing a post that is gone removes its entry' );
$batch = $indexer->process_batch( 0, array( 'post_types' => array( 'page' ) ) );
$kept  = $left();
while ( ! $batch['done'] ) {
	$batch = $indexer->process_batch( $batch['offset'], array( 'post_types' => array( 'page' ) ) );
}
$t->check( array( 'deleted', 'draft', 'locked' ) === $kept && array() === $left() && null !== $kb->get_by_post_id( $open ), 'The end of a pass removes the entries of all posts that are gone, and no others' );

// The form post type is not public, so it has no addresses.
flush_rewrite_rules( false );
$t->check( ! str_contains( (string) wp_json_encode( get_option( 'rewrite_rules' ) ), 'wsaisa' ), 'The rewrite rules of the site hold none of this plugin' );

// 6) Answers: an entry may be older than the restriction.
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

// 7) Membership plugins that can be asked: their real function names, answering for the page $open.
require __DIR__ . '/fixtures/fake-membership-plugins.php';
WSAISA_Fake_Membership::$post = $open;
$missed = array();
foreach ( WSAISA_Fake_Membership::PLUGINS as $plugin ) {
	WSAISA_Fake_Membership::$active = $plugin;
	if ( array() !== PublicPosts::filter( array( $open ) ) ) {
		$missed[] = $plugin;
	}
}
WSAISA_Fake_Membership::$active = '';
$t->check( array() === $missed && array( $open ) === PublicPosts::filter( array( $open ) ), 'A page restricted by one of these plugins is not public; without a restriction it is: ' . implode( ', ', $missed ) );
// WP Private Content Plus: one password for the whole site.
$GLOBALS['wppcp'] = (object) array( 'private_posts_pages' => new stdClass() );
$public           = static function ( array $change ) use ( $open ): bool {
	$site  = $change + array( 'global_password_protect' => 'enabled_guest_users', 'global_protect_password' => 'x', 'allowed_urls' => '' ); // phpcs:ignore
	$value = static fn(): array => array( 'general' => array( 'private_content_module_status' => '1' ), 'password_global' => $site ); // phpcs:ignore
	add_filter( 'pre_option_wppcp_options', $value, 20 );
	$is_public = array( $open ) === PublicPosts::filter( array( $open ) );
	remove_filter( 'pre_option_wppcp_options', $value, 20 );
	return $is_public;
};
$t->check( ! $public( array() ) && $public( array( 'global_password_protect' => 'disabled' ) ) && $public( array( 'global_protect_password' => '' ) ) && $public( array( 'allowed_urls' => "x\r\n" . get_permalink( $open ) ) ), 'A password for the whole site restricts every page but the listed ones' );
unset( $GLOBALS['wppcp'] );
$t->check( 1 === get_current_user_id() && ! isset( $GLOBALS['post'] ), 'Asking them leaves the current user and post alone' );
