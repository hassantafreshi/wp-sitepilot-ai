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
	 * The text of a value in an AI reply. Models sometimes return a list or an
	 * object where text was asked for, and casting those would print "Array".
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
