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
 */
final class PageProbe {

	private const QUERY_VAR = 'wsaisa_page_check';
	private const HEADER    = 'X-Wsaisa-Page-Check';

	/** Option: 0 when the site could open its page the last time, otherwise the time of the first failure after that. */
	private const FAILING_SINCE = 'wsaisa_page_check_failing_since';

	/** Seconds a failure counts as a passing one on a site that could open its pages before; the last retry of a job comes later. */
	private const PATIENCE = 12 * HOUR_IN_SECONDS;

	/** Addresses change on their way to the page: into a player, or into a form robots cannot read. */
	private const LINKS = '~https?://\S+|[^\s@]+@[^\s@]+\.[^\s@]+~';

	/** Settings of Elementor and Beaver Builder extensions that show an element to some visitors only. */
	private const BUILDER_CONDITIONS = array(
		'_elementor_data'  => '/"(?:enabled_visibility|stax_visibility_enabled|ecl_enabled|eael_cl_enable|eael_ext_content_protection|pa_display_conditions_switcher)":"yes"|"e_display_conditions":(?!\[\]|""|"\[\]"|null)/',
		'_fl_builder_data' => '/"visibility_display";s:(?!0:)/',
	);

	/** Set when the site could not open its own page, so a pass does not wait for that again. */
	private static bool $unreachable = false;

	/** In the opened page: mark it as an answer of this site, so that a firewall or a cache is not taken for the page. */
	public function register(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Signed instead; a nonce would belong to a signed-in user.
		$key = is_string( $_GET[ self::QUERY_VAR ] ?? null ) ? explode( '.', sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) ) : array();
		if ( 3 !== count( $key ) || ! hash_equals( self::signature( $key[0] . '.' . $key[1] ), $key[2] ) ) {
			return;
		}
		$mark = $key[0] . '.' . $key[1];
		if ( ! headers_sent() ) {
			header( self::HEADER . ': ' . $mark );
		}
		// The same in the page, for sites where some output comes before the headers.
		add_action(
			'shutdown',
			static function () use ( $mark ): void {
				echo '<!--' . esc_html( self::QUERY_VAR . ':' . $mark ) . '-->';
			},
			PHP_INT_MAX
		);
		add_action( 'send_headers', 'nocache_headers' );
		add_filter( 'woocommerce_coming_soon_exclude', '__return_true' ); // A shop that is not open yet is not a restricted one.
		add_filter( 'content_pagination', static fn( array $pages ): array => array( implode( "\n\n", $pages ) ), PHP_INT_MAX ); // A post split with <!--nextpage--> on one page.
	}

	/**
	 * The text of this post without the parts a visitor does not get.
	 *
	 * @return string|false|null False when a visitor does not get the post at all; null when that cannot be told now.
	 */
	public static function visible_text( \WP_Post $post ): string|false|null {
		$lines = PostText::lines( $post );
		if ( ! is_post_publicly_viewable( $post ) ) {
			return implode( ' ', $lines ); // Has no page of its own.
		}
		$html = self::$unreachable ? null : self::open( $post );
		if ( null === $html ) {
			$since = get_option( self::FAILING_SINCE );
			if ( false !== $since && 0 === (int) $since ) {
				$since = time();
				update_option( self::FAILING_SINCE, $since, false );
			}
			if ( false !== $since && (int) $since > time() - self::PATIENCE ) {
				return null;
			}
			// This server does not let the site open its own pages.
			return self::has_builder_conditions( $post ) ? false : implode( ' ', $lines );
		}
		update_option( self::FAILING_SINCE, '0', false );

		return false === $html ? false : self::on_page( $lines, $html );
	}

	/** @return string|false|null The HTML a visitor gets; false for an error or a redirect to another page; null when this site did not answer. */
	private static function open( \WP_Post $post ): string|false|null {
		$mark = $post->ID . '.' . wp_rand(); // Never the same address twice, so that no page cache answers.
		$key  = $mark . '.' . self::signature( $mark );
		$url  = add_query_arg( self::QUERY_VAR, $key, (string) get_permalink( $post ) );
		for ( $hop = 0; $hop < 4; $hop++ ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 10,
					'redirection' => 0,
					// Documented core filter: a site may allow a self-signed certificate for requests to itself.
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				)
			);
			if ( is_wp_error( $response ) ) {
				self::$unreachable = true;
				return null;
			}
			$code     = (int) wp_remote_retrieve_response_code( $response );
			$body     = wp_remote_retrieve_body( $response );
			$location = implode( '', array_slice( (array) wp_remote_retrieve_header( $response, 'location' ), -1 ) );
			if ( $code >= 300 && $code < 400 && '' !== $location ) {
				$location = \WP_Http::make_absolute_url( $location, $url );
				parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
				if ( ( $query[ self::QUERY_VAR ] ?? '' ) === $key ) {
					$url = $location; // Only corrects the address. A sign-in page has the question inside another value.
					continue;
				}
			}
			if ( $code >= 500 || ( ! in_array( $mark, (array) wp_remote_retrieve_header( $response, self::HEADER ), true ) && ! str_contains( $body, self::QUERY_VAR . ':' . $mark . '-->' ) ) ) {
				return null;
			}

			return $code >= 300 ? false : $body;
		}

		return null;
	}

	private static function signature( string $key ): string {
		return wp_hash( self::QUERY_VAR . $key, 'nonce' );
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
	 * @return string|false|null False when that is next to nothing; null when the page cannot be read.
	 */
	private static function on_page( array $lines, string $html ): string|false|null {
		$body = preg_replace( '~<(head|script|style|template)\b(?:[^<]++|<(?!/\1\s*>))*+</\1\s*>~i', ' ', $html );
		if ( null === $body ) {
			return null;
		}
		$page   = ' ' . self::words( implode( ' ', PostText::to_lines( $body ) ) ) . ' ';
		$source = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text   = array();
		$total  = 0;
		$seen   = 0;
		$passed = false;
		foreach ( $lines as $line ) {
			$tokens = explode( ' ', $line );
			$words  = array_filter( array_map( array( self::class, 'words' ), $tokens ), static fn( string $word ): bool => '' !== $word );
			$found  = array();
			if ( array() !== $words && str_contains( $page, ' ' . implode( ' ', $words ) . ' ' ) ) {
				$found = $tokens;
			} else {
				// Something else may stand inside the line, or only a part of it is shown: keep what has four words in a row there.
				$at = array_keys( $words );
				foreach ( $at as $i => $token ) {
					$row = array_slice( $at, $i, strlen( $words[ $token ] ) > 30 ? 1 : 4 ); // Not all languages put spaces between words.
					if ( ( 4 === count( $row ) || strlen( $words[ $token ] ) > 30 ) && str_contains( $page, ' ' . implode( ' ', array_intersect_key( $words, array_flip( $row ) ) ) . ' ' ) ) {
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
