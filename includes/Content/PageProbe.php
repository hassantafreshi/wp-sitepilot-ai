<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

/**
 * Opens a page of this site the way a visitor does and checks that its text is
 * there. This finds what cannot be asked from inside another request: plugins
 * that hide or redirect a page only while it is displayed, and plugins that
 * remember the administrator who started the request.
 */
final class PageProbe {

	private const QUERY_VAR = 'wsaisa_page_check';
	private const HEADER    = 'X-Wsaisa-Page-Check';

	/** Set when the site could not open its own page, so a pass does not wait for that again. */
	private static bool $unreachable = false;

	/** In the opened page. */
	public function register(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Signed instead; a nonce would belong to a signed-in user.
		$key = is_string( $_GET[ self::QUERY_VAR ] ?? null ) ? explode( '.', sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) ) : array();
		if ( 3 !== count( $key ) || ! hash_equals( self::signature( $key[0] . '.' . $key[1] ), $key[2] ) ) {
			return;
		}
		add_filter( 'woocommerce_coming_soon_exclude', '__return_true' ); // A shop that is not open yet is not a restricted one.
		if ( ! headers_sent() ) {
			header( self::HEADER . ': 1' ); // Without it the answer came from a firewall or the web server.
		}
		// The last filter before a page is printed: plugins that redirect or replace the page come before it.
		add_action(
			'template_redirect',
			static function () use ( $key ): void {
				add_filter(
					'template_include',
					static function ( $template ) use ( $key ) {
						self::answer( absint( $key[0] ) );
						return $template;
					},
					PHP_INT_MAX
				);
			},
			PHP_INT_MAX
		);
	}

	/** Whether a visitor sees the text of this post; null when the site cannot open the page itself. */
	public static function shows( \WP_Post $post ): ?bool {
		if ( self::$unreachable || ! is_post_publicly_viewable( $post ) ) {
			return null;
		}
		$key      = $post->ID . '.' . wp_rand(); // Never the same address twice, so that no page cache answers.
		$response = wp_remote_get(
			add_query_arg( self::QUERY_VAR, $key . '.' . self::signature( $key ), (string) get_permalink( $post ) ),
			array(
				'timeout'     => 5,
				'redirection' => 0,
				// Documented core filter: a site may allow a self-signed certificate for requests to itself.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			)
		);
		if ( is_wp_error( $response ) ) {
			self::$unreachable = true;
			return null;
		}
		$answer = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( is_array( $answer ) && array_key_exists( self::QUERY_VAR, $answer ) ) {
			return is_bool( $answer[ self::QUERY_VAR ] ) ? $answer[ self::QUERY_VAR ] : null;
		}
		if ( '' === wp_remote_retrieve_header( $response, self::HEADER ) || (int) wp_remote_retrieve_response_code( $response ) >= 500 ) {
			return null;
		}

		// The visitor gets something else, such as a sign-in page. A redirect that keeps the question only corrects the address.
		return str_contains( (string) wp_json_encode( wp_remote_retrieve_header( $response, 'location' ) ), self::QUERY_VAR ) ? null : false;
	}

	/** Print the answer in place of the page. */
	private static function answer( int $post_id ): void {
		$post   = get_post( $post_id );
		$answer = null; // Another page has this address, such as an archive.
		if ( is_404() ) {
			$answer = false;
		} elseif ( $post instanceof \WP_Post && is_singular() && get_queried_object_id() === $post->ID ) {
			$answer = PublicPosts::is_public( $post ) && self::prints_text( $post );
		}
		nocache_headers();
		wp_send_json( array( self::QUERY_VAR => $answer ) );
	}

	private static function signature( string $key ): string {
		return wp_hash( self::QUERY_VAR . $key, 'nonce' );
	}

	/** Whether the end of the text is still there after all plugins had their turn; teasers show only the beginning. */
	private static function prints_text( \WP_Post $post ): bool {
		$text = self::reversed_letters( PostText::extract( $post ) );
		if ( '' === $text || PublicPosts::has_languages( $post->post_content ) ) {
			return true;
		}
		if ( have_posts() ) {
			the_post();
		}
		ob_start();
		/** This filter is documented in wp-includes/post-template.php */
		$page = (string) apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		ob_end_clean();
		$page = self::reversed_letters( wp_strip_all_tags( $page ) );

		// The second half, or 80 bytes, in short parts from the end: a dynamic block may stand between two words.
		$parts = str_split( substr( $text, 0, max( 80, intdiv( strlen( $text ), 2 ) ) ), 16 );
		$found = array_filter( $parts, static fn( string $part ): bool => str_contains( $page, $part ) );

		return 2 * count( $found ) >= count( $parts ) && ( isset( $found[0] ) || isset( $found[1] ) );
	}

	/** Letters and digits only, from the end: spaces, quotes and dashes change on their way to the page, and an address may become a player. */
	private static function reversed_letters( string $text ): string {
		$text = (string) preg_replace( '~https?://\S+~', ' ', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );

		return strrev( strtolower( (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', $text ) ) );
	}
}
