<?php
declare(strict_types=1);

namespace WSAISA\Security;

defined( 'ABSPATH' ) || exit;

/** Text a visitor or administrator typed, kept the way it was typed. */
final class PlainText {

	/**
	 * Valid UTF-8 with \n line breaks and no control characters, trimmed and cut to a length.
	 *
	 * sanitize_textarea_field() is made for text that ends up in HTML: it turns "3<4" into "3&lt;4" and drops
	 * "%20". The AI provider, the inbox and the records need the original, so every output has to escape it.
	 *
	 * @param mixed $value Anything but a string or a number reads as an empty text.
	 * @param int   $max   Most characters to keep; 0 keeps all.
	 */
	public static function clean( $value, int $max = 0 ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return '';
		}
		$text = str_replace( array( "\r\n", "\r" ), "\n", self::valid_utf8( (string) $value ) );
		$text = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text ) );
		return $max > 0 ? mb_substr( $text, 0, $max ) : $text;
	}

	/**
	 * The text without the bytes that are not valid UTF-8. Before WordPress 6.9 wp_check_invalid_utf8()
	 * may return false for a text with one such byte.
	 */
	public static function valid_utf8( string $text ): string {
		return htmlspecialchars_decode( htmlspecialchars( $text, ENT_NOQUOTES | ENT_IGNORE, 'UTF-8' ), ENT_NOQUOTES );
	}
}
