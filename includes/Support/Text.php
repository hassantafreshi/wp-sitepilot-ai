<?php
declare(strict_types=1);

namespace WSAISA\Support;

defined( 'ABSPATH' ) || exit;

/** Text helpers that work without the mbstring extension and with any value an AI model may return. */
final class Text {

	/**
	 * Lower case. WordPress supplies mb_substr() and mb_strlen() when mbstring is missing, but not
	 * mb_strtolower(): without the extension only the letters A to Z change.
	 */
	public static function lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtr( $text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
	}

	/**
	 * Text without HTML tags. A < that does not start a tag is an ordinary character ("<18", "I <3 it"):
	 * strip_tags() alone would drop everything after it.
	 *
	 * Entities stay as they are, and nothing in the result can start a tag: a < before a letter gets a space.
	 */
	public static function without_tags( string $text ): string {
		$text = str_replace( "\x01", '', $text );
		$text = (string) preg_replace( array( '/<!--.*?-->/s', '~<(?![a-z/!?][^<>]*>)~i' ), array( '', "\x01" ), $text );

		return str_replace( "\x01", '<', (string) preg_replace( '~\x01(?=[a-z/!?])~i', '< ', wp_strip_all_tags( $text ) ) );
	}

	/**
	 * An answer without its Markdown markers, for places that show it as plain text. Like the widget, it leaves
	 * a marker inside a word or a calculation alone: "order_id_7", "2*3*4".
	 */
	public static function without_markdown( string $text ): string {
		$bold   = '(?![\s*])((?:[^*\n]|\*(?!\*))*[^*\s])';
		$italic = '(?![\s*])([^*\n]*[^*\s])';
		$plain  = preg_replace(
			array(
				'/`([^`\n]+)`/',
				'/\[([^\]\n]+)\]\([^)\s]+\)/',
				'/(?|(?<!\p{N})\*\*' . $bold . '\*\*|\*\*' . $bold . '\*\*(?!\p{N}))/u',
				'/(?|(?<![a-z\p{N}*])\*' . $italic . '\*(?!\*)|(?<!\*)\*' . $italic . '\*(?![a-z\p{N}*]))/iu',
				'/(?<![\p{L}\p{M}\p{N}_])__(?!\s)([^_\n]*[^_\s])__(?![\p{L}\p{M}\p{N}_])/u',
				'/(?<![\p{L}\p{M}\p{N}_])_(?!\s)([^_\n]*[^_\s])_(?![\p{L}\p{M}\p{N}_])/u',
				'/^[ \t]*#{1,6}[ \t]+/m',
				'/^([ \t]*)[*+](?=[ \t])/m',
			),
			array( '$1', '$1', '$1', '$1', '$1', '$1', '', '$1-' ),
			$text
		);

		return $plain ?? $text;
	}

	/** HTML that a post may hold, with every < that does not start a tag kept as text. */
	public static function post_html( string $html ): string {
		return wp_kses_post( (string) preg_replace( '~<(?![a-z/!?])~i', '&lt;', $html ) );
	}

	/**
	 * A JSON document without halves of a surrogate pair, such as "\ud83d" from an emoji a script cut in
	 * two. PHP refuses the whole document for one of them.
	 */
	public static function without_lone_surrogates( string $json ): string {
		return preg_replace( '/(?:\\\\\\\\|\\\\u[dD][89abAB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2})(*SKIP)(*FAIL)|\\\\u[dD][89a-fA-F][0-9a-fA-F]{2}/', '', $json ) ?? $json;
	}

	/**
	 * The text of a value in an AI reply that may be a list, such as notes. A title or a price is one
	 * value: Skills\AiValue::text() reads those, and there a list counts as missing. Models sometimes
	 * return a list or an object where text was asked for, and casting those would print "Array".
	 *
	 * @param string $glue Put between the items of a list.
	 * @return string An empty string when the value holds no text.
	 */
	public static function from_ai( mixed $value, string $glue = "\n\n" ): string {
		if ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) {
			return trim( (string) $value );
		}
		if ( ! is_array( $value ) ) {
			return '';
		}
		if ( array_values( $value ) === $value ) { // A list. Plugin Check reads array_is_list() as a WordPress 6.5 function.
			return implode( $glue, array_filter( array_map( static fn( mixed $item ): string => self::from_ai( $item, $glue ), $value ), static fn( string $item ): bool => '' !== $item ) );
		}
		foreach ( array( 'text', 'label', 'content', 'title' ) as $key ) {
			if ( isset( $value[ $key ] ) && is_scalar( $value[ $key ] ) ) {
				return self::from_ai( $value[ $key ], $glue );
			}
		}

		return '';
	}
}
