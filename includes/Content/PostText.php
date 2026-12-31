<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

/**
 * The text of a post as a visitor reads it, without running its shortcodes or
 * dynamic blocks: those may query, send or count something.
 */
final class PostText {

	/** Tags that start a new line on the page, so the words on both sides of them do not belong together. */
	private const BLOCK_TAGS = 'address|article|aside|blockquote|br|button|caption|dd|details|div|dl|dt|figcaption|figure|footer|form|h[1-6]|header|hr|li|main|nav|ol|option|p|pre|section|summary|table|td|th|tr|ul';

	/**
	 * Shortcodes whose content not every visitor sees (membership and paywall
	 * plugins), or whose content is encoded (WPBakery's raw HTML element).
	 */
	private const HIDDEN_SHORTCODES = '/member|restrict|protect|private|logged|login|premium|paywall|subscri|password|^vc_raw_/i';

	public static function extract( \WP_Post $post ): string {
		$content = self::with_patterns( $post->post_content, array( (int) $post->ID ) );
		$content = self::without_shortcode_tags( $content );

		// Remove block comments.
		$content = (string) preg_replace( '/<!--\s*\/?wp:[^>]*-->/s', '', $content );
		$content = (string) preg_replace( '#</?(?:' . self::BLOCK_TAGS . ')\b[^>]*>#i', ' $0 ', $content );
		$content = wp_strip_all_tags( $content, true );

		return trim( (string) preg_replace( '/\s+/', ' ', $content ) );
	}

	/** Whether the text of this post also depends on a synced pattern stored in another post. */
	public static function uses_patterns( \WP_Post $post ): bool {
		return 1 === preg_match( '/<!--\s+wp:block\s/', $post->post_content );
	}

	/**
	 * Put the content of synced patterns in the place of their references.
	 *
	 * @param int[] $parents Posts being resolved now; a pattern may contain itself.
	 */
	private static function with_patterns( string $content, array $parents ): string {
		return (string) preg_replace_callback(
			'/<!--\s+wp:block\s+(\{.*?\})\s+\/-->/s',
			static function ( array $found ) use ( $parents ): string {
				$attributes = json_decode( $found[1], true );
				$id         = is_array( $attributes ) ? absint( $attributes['ref'] ?? 0 ) : 0;
				$pattern    = $id > 0 && ! in_array( $id, $parents, true ) ? get_post( $id ) : null;
				if ( ! $pattern || 'wp_block' !== $pattern->post_type || 'publish' !== $pattern->post_status || '' !== (string) $pattern->post_password ) {
					return '';
				}
				$text = self::with_patterns( $pattern->post_content, array_merge( $parents, array( $id ) ) );

				// This page's own texts for the editable parts of the pattern.
				foreach ( is_array( $attributes['content'] ?? null ) ? $attributes['content'] : array() as $override ) {
					if ( is_array( $override ) && is_string( $override['content'] ?? null ) ) {
						$text .= '<p>' . $override['content'] . '</p>';
					}
				}

				return $text;
			},
			$content
		);
	}

	/** Remove the tags of registered shortcodes and keep what they enclose. */
	private static function without_shortcode_tags( string $content ): string {
		global $shortcode_tags;
		$tags = is_array( $shortcode_tags ) ? array_map( 'strval', array_keys( $shortcode_tags ) ) : array();
		if ( array() === $tags || ! str_contains( $content, '[' ) ) {
			return $content;
		}

		$hidden = array_values( preg_grep( self::HIDDEN_SHORTCODES, $tags ) );
		if ( array() !== $hidden ) {
			$content = (string) preg_replace( '/' . get_shortcode_regex( $hidden ) . '/s', ' ', $content ); // On a regex error nothing is read, rather than hidden text.
		}
		$names = implode( '|', array_map( static fn( string $tag ): string => preg_quote( $tag, '/' ), $tags ) );

		// A quoted value may contain a closing bracket; the second pattern takes tags with an unpaired quote.
		$tag     = '/\[\/?(?:' . $names . ')(?![\w-])';
		$content = preg_replace( $tag . '(?:[^\]"\']++|"[^"]*+"|\'[^\']*+\')*+\]/', ' ', $content ) ?? $content;

		return preg_replace( $tag . '[^\]]*+\]/', ' ', $content ) ?? $content;
	}
}
