<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

use WSAISA\Security\PlainText;

/**
 * Opens a page of this site the way a visitor does and keeps only the text that
 * is really on it. This finds what cannot be asked from inside another request:
 * plugins that hide or replace a page, or a part of it, only while it is
 * displayed, and plugins that remember the administrator who started the request.
 *
 * "Hidden" removes the entry of a post, so it needs evidence from this site: its own answer sends
 * the visitor elsewhere, refuses the page, or is a page with other words on it. Every other answer,
 * such as a page without a single word, decides nothing: the entry stays and nothing is sent. So
 * neither a broken theme nor a cache can empty the index, and no text gets out unseen. The same goes
 * for a site that shows one page to everybody, such as "Coming soon". Only where this site cannot open
 * even its front page, the text is sent without this check, unless an earlier check found it, or a part of it, hidden.
 */
final class PageProbe {

	/** Reasons for an answer other than a text. */
	public const OTHER_SITE   = 'other_site';
	public const NO_WORDS     = 'no_words';
	public const SITE_COVERED = 'site_covered';

	/**
	 * Post meta of a post that visitors cannot read, as long as it is so: ON_PAGE when its opened page showed that,
	 * otherwise NOT_PUBLIC. IN_PART when they get the post, but not all of its text.
	 */
	public const HIDDEN_META = '_wsaisa_hidden';
	public const IN_PART     = 'part';
	private const ON_PAGE    = 'page';
	private const NOT_PUBLIC = 'post';

	/** The key is sent both ways: no page cache knows the address, and a proxy may remove one of them. */
	private const QUERY_VAR = 'wsaisa_page_check';
	private const HEADER    = 'X-Wsaisa-Page-Check'; // Of the answer too.

	private const KEY_LIFETIME = 5 * MINUTE_IN_SECONDS;

	/** Option: 0 when the site could open its page the last time, otherwise the time of the first failure after that. */
	private const FAILING_SINCE = 'wsaisa_page_check_failing_since';

	/** Seconds a failure counts as a passing one on a site that could open its pages before; the last retry of a job comes later. */
	private const PATIENCE = 12 * HOUR_IN_SECONDS;

	/** Addresses change on their way to the page: into a player, or into a form robots cannot read. */
	private const LINKS = '~https?://\S+|(?<![^\s@])[^\s@]++@(?=\.?[^\s@.]++\.[^\s@])[^\s@]++~';

	/** Settings of Elementor and Beaver Builder extensions that show an element to some visitors only. */
	private const BUILDER_CONDITIONS = array(
		'_elementor_data'  => '/"(?:enabled_visibility|stax_visibility_enabled|ecl_enabled|eael_cl_enable|eael_ext_content_protection|pa_display_conditions_switcher)":"yes"|"e_display_conditions":(?!\[\]|""|"\[\]"|null)/',
		'_fl_builder_data' => '/"visibility_display";s:(?!0:)/',
	);

	/** Transient: how many requests in a row did not get through; a pass over many posts must not wait for each. */
	private const UNREACHABLE = 'wsaisa_page_check_unreachable';

	/** Shorter than the time until the first retry of a job. */
	private const UNREACHABLE_SECONDS = 4 * MINUTE_IN_SECONDS;

	/** The same within one request. */
	private static bool $unreachable = false;

	/** @var array<string, array{string, bool}> The words on the pages that is_covered() opened, and whether that was an error page, by address. */
	private static array $words_at = array();

	/** In the opened page: mark it as an answer of this site, so that a firewall or a cache is not taken for the page. */
	public function register(): void {
		// Signed instead of a nonce, which would belong to a signed-in user; cleaned in the line after.
		$sent = $_SERVER['HTTP_X_WSAISA_PAGE_CHECK'] ?? $_GET[ self::QUERY_VAR ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		$key  = is_string( $sent ) ? explode( '.', sanitize_text_field( wp_unslash( $sent ) ) ) : array();
		if ( 4 !== count( $key ) || abs( time() - (int) $key[1] ) > self::KEY_LIFETIME || ! hash_equals( self::signature( implode( '.', array_slice( $key, 0, 3 ) ) ), $key[3] ) ) {
			return;
		}
		$post_id = (int) $key[0];
		$mark    = implode( '.', array_slice( $key, 0, 3 ) );
		unset( $_GET[ self::QUERY_VAR ] ); // Yoast SEO and All in One SEO can redirect or log every address with an unknown parameter.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name page cache plugins look for.
		}
		if ( ! headers_sent() ) {
			header( self::HEADER . ': ' . $mark );
		}
		// The same in the page, for sites where some output comes before the headers.
		add_action(
			'shutdown',
			static function () use ( $mark ): void {
				$error  = error_get_last();
				$broken = null !== $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true );
				$broken = $broken || ( (int) http_response_code() >= 500 && ! did_action( 'wp' ) ); // The database failed before the post was found.
				echo '<!--' . esc_html( self::QUERY_VAR . ':' . $mark . ( $broken ? ':broken' : '' ) ) . '-->';
			},
			PHP_INT_MAX
		);
		add_action( 'send_headers', 'nocache_headers' );
		// A shop that is not open yet is not a restricted one.
		add_filter( 'woocommerce_coming_soon_exclude', static fn( mixed $excluded ): bool => $excluded || self::is_on_display( $post_id ) );
		// A post split with <!--nextpage--> on one page.
		add_filter( 'content_pagination', static fn( array $pages, mixed $post = null ): array => $post instanceof \WP_Post && $post_id === $post->ID ? array( implode( "\n\n", $pages ) ) : $pages, PHP_INT_MAX, 2 );
	}

	/** Whether the opened page is that of this post. */
	private static function is_on_display( int $post_id ): bool {
		return get_queried_object_id() === $post_id || ( function_exists( 'is_shop' ) && is_shop() && function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) === $post_id );
	}

	/**
	 * The text of this post without the parts a visitor does not get.
	 *
	 * @param string $reason Set to OTHER_SITE with false, or to NO_WORDS or SITE_COVERED with null, when that is why.
	 * @return string|false|null False when a visitor does not get the post at all; null when that cannot be told now.
	 */
	public static function visible_text( \WP_Post $post, string &$reason = '' ): string|false|null {
		$lines = PostText::lines( $post );
		if ( ! is_post_publicly_viewable( $post ) ) {
			return implode( ' ', $lines ); // Has no page of its own.
		}
		$url = (string) get_permalink( $post );
		if ( ! self::is_own_address( $url ) ) {
			// Either the front end of this site has a domain of its own, or a plugin made this page a link to another site.
			if ( self::ends_with_name( $url, $post ) ) {
				return self::without_page_check( $post, $lines );
			}
			$reason = self::OTHER_SITE;
			return false;
		}
		$known = self::is_unreachable();
		$body  = '';
		$html  = $known ? null : self::open( $post->ID, $url, $lines, $body );
		if ( null === $html ) {
			$since = get_option( self::FAILING_SINCE );
			if ( false !== $since && 0 === (int) $since ) {
				$since = time();
				update_option( self::FAILING_SINCE, $since, false );
			}
			if ( false !== $since && (int) $since > time() - self::PATIENCE ) {
				return null;
			}
			if ( $known || null === self::open( 0, home_url( '/' ) ) ) {
				return self::without_page_check( $post, $lines ); // This server does not let the site open its own pages.
			}
			return null; // It does, so something is wrong with this page only.
		}
		if ( is_string( $html ) ) {
			$text = self::on_page( $lines, $html, $reason );
			if ( self::NO_WORDS === $reason && self::sends_away( $html, $url ) ) {
				$reason = '';
				$text   = false;
			}
		} else {
			$text = $html ? null : false;
		}
		// A page for everybody may share an address or a name with this post, or this post has no words of its own.
		if ( ( false === $text || ( is_string( $text ) && 2 * strlen( $text ) <= strlen( implode( ' ', $lines ) ) ) ) && self::is_covered( $body, $url, $lines ) ) {
			$reason = self::SITE_COVERED;
			return null;
		}
		if ( false === $text ) {
			self::remember( $post->ID, self::ON_PAGE );
		} elseif ( null !== $text ) {
			// Less than that may be a matter of the theme.
			self::remember( $post->ID, strlen( self::words( implode( ' ', $lines ) ) ) - strlen( self::words( $text ) ) > 30 ? self::IN_PART : '' );
		}

		return $text;
	}

	/** Remember that visitors cannot read this post. What its page showed counts more than what a plugin says about it. */
	public static function remember_hidden( int $post_id ): void {
		self::remember( $post_id, in_array( self::remembered( $post_id ), array( self::ON_PAGE, self::IN_PART ), true ) ? self::ON_PAGE : self::NOT_PUBLIC );
	}

	/** Visitors can read this post again, all of it or a part. */
	public static function forget_hidden( int $post_id ): void {
		if ( self::IN_PART !== self::remembered( $post_id ) ) {
			self::remember( $post_id, '' );
		}
	}

	private static function remembered( int $post_id ): string {
		$known = get_post_meta( $post_id, self::HIDDEN_META, true );

		return is_string( $known ) ? $known : '';
	}

	private static function remember( int $post_id, string $what ): void {
		if ( self::remembered( $post_id ) === $what ) {
			return;
		}
		if ( '' === $what ) {
			delete_post_meta( $post_id, self::HIDDEN_META );
		} else {
			update_post_meta( $post_id, self::HIDDEN_META, $what );
		}
	}

	/**
	 * @param string[] $lines
	 * @return string|false|null Null for a post whose page did not show all of it: only that page can tell that this is over.
	 */
	private static function without_page_check( \WP_Post $post, array $lines ): string|false|null {
		if ( in_array( self::remembered( $post->ID ), array( self::ON_PAGE, self::IN_PART ), true ) ) {
			return null;
		}

		return self::has_builder_conditions( $post ) ? false : implode( ' ', $lines );
	}

	/**
	 * Whether every visitor gets this same page at every address, as while the site is being built.
	 *
	 * @param string   $html  The page that came instead of the one at $url.
	 * @param string[] $lines The text of the post. Without any of its own, its page may look like a "Not found" of the same theme.
	 */
	private static function is_covered( string $html, string $url, array $lines ): bool {
		$words = self::words_without_numbers( $html );
		if ( '' === $words ) {
			return false;
		}
		$own      = 1 === preg_match( '/[\p{L}\p{N}]/u', implode( ' ', $lines ) );
		$front    = home_url( '/' );
		$is_front = self::is_same_address( $url, $front );
		// The front page is not enough alone: a membership plugin may show it in place of some posts. No post has this
		// number, so without a cover its address is a "Not found".
		foreach ( array_merge( $is_front ? array() : array( $front ), array( add_query_arg( 'p', '2147483647', $front ) ) ) as $other ) {
			if ( ! isset( self::$words_at[ $other ] ) ) {
				$body   = '';
				$answer = self::open( 0, $other, array(), $body );
				if ( '' === $body && ( null === $answer || true === $answer ) ) {
					// One slow or refused request decides nothing. A page that never comes must not keep the text of a hidden post either.
					$answer = self::open( 0, $other, array(), $body );
				}
				// The page of the post did open, so a slow front page must not stop the check of the other posts.
				self::$unreachable = false;
				delete_transient( self::UNREACHABLE );
				self::$words_at[ $other ] = array( self::words_without_numbers( $body ), false === $answer );
			}
			list( $same, $refused ) = self::$words_at[ $other ];
			if ( '' === $same && ! $is_front && $other !== $front ) {
				continue; // Some plugins send every unknown address to the front page, which says nothing about a cover.
			}
			if ( $same !== $words || ( $refused && ! $own ) ) {
				return false;
			}
		}

		return true;
	}

	/** The words on a page. Numbers may count down to the opening. */
	private static function words_without_numbers( string $html ): string {
		return implode( ' ', (array) preg_grep( '/\p{N}/u', explode( ' ', self::words( implode( ' ', HtmlText::lines( $html ) ) ) ), PREG_GREP_INVERT ) );
	}

	/**
	 * @param string[] $lines The text of the post.
	 * @param string   $shown Set to the page that came, unless it was a redirect or, for a post, an error page.
	 * @return string|bool|null The HTML a visitor gets; false for a refusal or a redirect to another page; true when this
	 *                          site answered without deciding that; null when no answer of this site came.
	 */
	private static function open( int $post_id, string $url, array $lines = array(), string &$shown = '' ): string|bool|null {
		$mark = $post_id . '.' . time() . '.' . wp_rand(); // Never the same address twice, so that no page cache answers.
		$key  = $mark . '.' . self::signature( $mark );
		$url  = add_query_arg( self::QUERY_VAR, $key, $url );
		$own  = null;
		for ( $hop = 0; $hop < 4; $hop++ ) {
			$response = self::request( $url, $key );
			if ( is_wp_error( $response ) ) {
				self::$unreachable = true;
				set_transient( self::UNREACHABLE, (int) get_transient( self::UNREACHABLE ) + 1, self::UNREACHABLE_SECONDS );
				return $own;
			}
			if ( false !== get_transient( self::UNREACHABLE ) ) {
				delete_transient( self::UNREACHABLE );
			}
			self::$unreachable = false;
			$code     = (int) wp_remote_retrieve_response_code( $response );
			$body     = wp_remote_retrieve_body( $response );
			$location = implode( '', array_slice( (array) wp_remote_retrieve_header( $response, 'location' ), -1 ) );
			$broken   = str_contains( $body, self::QUERY_VAR . ':' . $mark . ':broken-->' );
			$marked   = $broken || in_array( $mark, (array) wp_remote_retrieve_header( $response, self::HEADER ), true ) || str_contains( $body, self::QUERY_VAR . ':' . $mark . '-->' );
			if ( $marked ) {
				$own = true;
				update_option( self::FAILING_SINCE, '0', false ); // This server lets the site open its pages, so nothing is sent without that check.
			}
			if ( $code >= 300 && $code < 400 && '' !== $location ) {
				$location = \WP_Http::make_absolute_url( $location, $url );
				// Only corrects the address, or removes the key from it. A sign-in page has the question inside another value.
				if ( self::is_own_address( $location ) && ( ( self::query( $location )[ self::QUERY_VAR ] ?? '' ) === $key || self::is_same_address( $location, $url ) ) ) {
					$url = $location;
					continue;
				}
			}
			if ( $marked && 500 === $code && ! $broken ) {
				$shown  = $body;
				$reason = '';
				return false !== self::on_page( $lines, $body, $reason ); // The code of wp_die(), with which plugins refuse a page.
			}
			if ( ! $marked || $code >= 500 || 429 === $code || $broken ) {
				return $own;
			}

			if ( $code >= 300 ) {
				if ( 0 === $post_id && $code >= 400 ) {
					$shown = $body; // A cover may leave the address that does not exist its code.
				}
				return false;
			}
			$shown = $body;

			return $body;
		}

		return $own;
	}

	/** @return array<string, mixed>|\WP_Error */
	private static function request( string $url, string $key ): array|\WP_Error {
		$connect_soon = static function ( mixed &$url, mixed &$headers, mixed &$data, mixed &$type, array &$options ): void {
			$options['connect_timeout'] = 3; // WordPress has no argument for this; without it, a blocked port takes the whole timeout.
		};
		add_action( 'requests-requests.before_request', $connect_soon, 10, 5 );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					self::HEADER    => $key,
					'Cache-Control' => 'no-cache',
				),
				// Documented core filter: a site may allow a self-signed certificate for requests to itself.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			)
		);
		remove_action( 'requests-requests.before_request', $connect_soon );

		return $response;
	}

	/** Whether requests did not get through a moment ago. Where they did before, one alone may be a slow page. */
	private static function is_unreachable(): bool {
		return self::$unreachable || (int) get_transient( self::UNREACHABLE ) >= ( false === get_option( self::FAILING_SINCE ) ? 1 : 2 );
	}

	/** Whether this address is on this site; only then it may get the key. */
	private static function is_own_address( string $url ): bool {
		$host = self::host( $url );
		$own  = array( self::host( home_url() ), self::host( site_url() ) );
		if ( in_array( $host, $own, true ) ) {
			return true;
		}

		// Documented core filter: Polylang and WPML add the domains of the languages.
		return '' !== $host && in_array( $host, (array) apply_filters( 'allowed_redirect_hosts', $own, $host ), true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/** Whether a page without words only sends the visitor to another address, by a script or by its head. */
	private static function sends_away( string $html, string $url ): bool {
		$tags = HtmlText::scripts( $html );
		$app  = array() !== preg_grep( '/^<script\b.*\ssrc\s*=/is', array_column( $tags, 0 ) ); // Its files may fill the page later.
		foreach ( $tags as list( $tag, $script ) ) {
			$to = array();
			if ( 0 === stripos( $tag, '<meta' ) ) {
				$found = 1 === preg_match( '/\shttp-equiv\s*=\s*["\']?\s*refresh\b/i', $tag ) && 1 === preg_match( '/\scontent\s*=\s*(?:"([^"]*)|\'([^\']*)|([^\s>]*))/i', $tag, $value )
					&& 1 === preg_match( '/^[\s\d.]*[;,\s]\s*(?:url\s*=\s*)?["\']?([^"\']+)/i', implode( '', array_slice( $value, 1 ) ), $to );
			} else {
				// Beside such files, what is inside a function may wait for a click.
				$script = $app ? strstr( $script . '{', '{', true ) : $script;
				$found  = 1 === preg_match( '/(?<![\w$.])(?:(?:window|document|self|top|parent)\s*\.\s*)*location\s*(?:(?:\.\s*href\s*)?=|\.\s*(?:replace|assign)\s*\()\s*["\']([^"\']+)["\']\s*(\+?)/', $script, $to );
			}
			if ( ! $found ) {
				continue;
			}
			$address = trim( html_entity_decode( str_replace( array( '\\/', '\u0026', '\x26' ), array( '/', '&', '&' ), $to[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' === $address || '#' === $address[0] || false === wp_parse_url( $address ) ) {
				continue;
			}
			$address = \WP_Http::make_absolute_url( $address, $url );
			// Back to the same page, for example with an answer about cookies, says nothing. Nor does the beginning of an address that may become this page.
			$is_here = self::is_same_address( $address, $url, true ) || ( '' !== ( $to[2] ?? '' ) && str_starts_with( self::path( $url ), self::path( $address ) ) );
			if ( ! $is_here || ! self::is_own_address( $address ) ) {
				return true;
			}
		}

		return false;
	}

	/** Host and, when the address has one, port. */
	private static function host( string $url ): string {
		$port = wp_parse_url( $url, PHP_URL_PORT );

		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) . ( $port ? ':' . $port : '' );
	}

	/** @return array<int|string, mixed> */
	private static function query( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return $query;
	}

	private static function path( string $url ): string {
		return untrailingslashit( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
	}

	/**
	 * Whether two addresses of this site are the same, apart from the key, the protocol, the host name and a slash at the end.
	 *
	 * @param bool $more The first one may have more parameters.
	 */
	private static function is_same_address( string $one, string $other, bool $more = false ): bool {
		$drop  = array( self::QUERY_VAR => '' );
		$query = array_diff_key( self::query( $other ), $drop );
		$has   = array_diff_key( self::query( $one ), $drop );

		return self::path( $one ) === self::path( $other ) && ( $more ? array_intersect_key( $has, $query ) : $has ) == $query; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual, WordPress.PHP.StrictComparisons.LooseComparison -- in any order.
	}

	/** Whether an address ends with the name or the number of this post, as those that WordPress makes do. */
	private static function ends_with_name( string $url, \WP_Post $post ): bool {
		$path  = explode( '/', untrailingslashit( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) );
		$query = self::query( $url );

		return in_array( end( $path ), array( rawurldecode( $post->post_name ), (string) $post->ID ), true ) || in_array( (string) $post->ID, array( $query['p'] ?? '', $query['page_id'] ?? '' ), true );
	}

	private static function signature( string $key ): string {
		return wp_hash( self::QUERY_VAR . get_current_blog_id() . '.' . $key, 'nonce' );
	}

	/** Whether a page builder hides a part of this post from some visitors; its text does not say which. */
	private static function has_builder_conditions( \WP_Post $post ): bool {
		foreach ( self::BUILDER_CONDITIONS as $meta => $pattern ) {
			$data = get_post_meta( $post->ID, $meta, true );
			if ( '' !== $data && array() !== $data && 1 === preg_match( $pattern, (string) maybe_serialize( $data ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Of these lines of text, what is on the page.
	 *
	 * @param string[] $lines
	 * @return string|false|null False when that is next to nothing; null when there are no words on the page.
	 */
	private static function on_page( array $lines, string $html, string &$reason ): string|false|null {
		$shown = implode( ' ', HtmlText::lines( $html ) );
		$page  = ' ' . self::words( $shown ) . ' ';
		if ( '  ' === $page && 1 !== preg_match( self::LINKS, $shown ) ) {
			$reason = self::NO_WORDS;
			return null;
		}
		$rows   = self::rows( trim( $page ) );
		$shows  = static function ( string $row ) use ( $page, $rows ): bool {
			// Look it up first: searching a huge page for every word of a long text takes minutes.
			$words = explode( ' ', $row, 5 );
			$known = isset( $words[3] ) ? implode( ' ', array_slice( $words, 0, 4 ) ) : $words[0];
			if ( ( isset( $words[3] ) || strlen( $known ) > 30 ) && ( $known === $row || ! isset( $rows[ $known ] ) ) ) {
				return isset( $rows[ $known ] );
			}
			return str_contains( $page, ' ' . $row . ' ' );
		};
		$source = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text   = array();
		$total  = 0;
		$seen   = 0;
		$passed = false;
		foreach ( $lines as $line ) {
			$tokens = explode( ' ', $line );
			$words  = array_filter( array_map( array( self::class, 'words' ), $tokens ), static fn( string $word ): bool => '' !== $word );
			$found  = array();
			if ( array() !== $words && $shows( implode( ' ', $words ) ) ) {
				$found = $tokens;
			} else {
				// Something else may stand inside the line, or only a part of it is shown: keep what has four words in a row there.
				$at = array_keys( $words );
				foreach ( $at as $i => $token ) {
					$row = array_slice( $at, $i, strlen( $words[ $token ] ) > 30 ? 1 : 4 ); // Not all languages put spaces between words.
					if ( ( 4 === count( $row ) || strlen( $words[ $token ] ) > 30 ) && $shows( implode( ' ', array_intersect_key( $words, array_flip( $row ) ) ) ) ) {
						$found += array_intersect_key( $tokens, array_flip( $row ) );
					}
				}
			}
			$count  = count( array_intersect_key( $words, $found ) );
			$total += count( $words );
			$seen  += $count;
			$passed = $passed || $count >= 4 || strlen( implode( ' ', array_intersect_key( $words, $found ) ) ) > 30;

			// An address says nothing about the words around it, so it has to be in the page itself.
			foreach ( $tokens as $i => $token ) {
				if ( 1 === preg_match( self::LINKS, html_entity_decode( $token, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $link ) ) {
					if ( ! str_contains( $source, trim( $link[0], '.,;:!?()[]"\'' ) ) ) {
						unset( $found[ $i ] );
					} elseif ( ! isset( $words[ $i ] ) ) {
						$found[ $i ] = $token;
					}
				}
			}
			ksort( $found );
			$text[] = implode( ' ', $found );
		}

		// Single words of a hidden post are on most pages, for example in the menu.
		return $total > 0 && ! $passed && 2 * $seen < $total ? false : trim( implode( ' ', array_filter( $text, static fn( string $line ): bool => '' !== $line ) ) );
	}

	/** @return array<int|string, true> Every four words in a row on the page, and its very long words. */
	private static function rows( string $page ): array {
		$rows = array();
		$last = array();
		foreach ( explode( ' ', $page ) as $word ) {
			$last[] = $word;
			if ( count( $last ) > 4 ) {
				array_shift( $last );
			}
			if ( 4 === count( $last ) ) {
				$rows[ implode( ' ', $last ) ] = true;
			}
			if ( strlen( $word ) > 30 ) {
				$rows[ $word ] = true;
			}
		}

		return $rows;
	}

	/**
	 * Letters and digits only, one space between words: quotes, dashes, sizes such as 10x15, smilies,
	 * hyphenation, Persian digits and addresses change on their way from the editor to the page.
	 */
	private static function words( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = PlainText::valid_utf8( $text ); // One wrong byte would make the patterns below fail for the whole page.
		$text = str_replace(
			array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', 'ي', 'ى', 'ك', '™' ),
			array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', 'ی', 'ی', 'ک', ' tm ' ),
			$text
		);
		$text = (string) preg_replace( array( self::LINKS, '/(?<!\S)[:;]-?(?:[dpox]|[a-z]+:)(?!\S)/i', '/(?<=\d)x(?=\d)/i' ), ' ', $text );
		$text = (string) preg_replace( array( '/[\p{Cf}\p{M}]+/u', '/[^\p{L}\p{N}]+/u' ), array( '', ' ' ), $text );

		return trim( strtr( $text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' ) );
	}
}
