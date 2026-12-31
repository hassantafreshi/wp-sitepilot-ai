<?php
declare(strict_types=1);

namespace WSAISA\Efb;

defined( 'ABSPATH' ) || exit;

/**
 * Makes text safe to store in an Easy Form Builder form.
 *
 * When the owner presses Save, EFB turns every \" in the form JSON back into ".
 * One straight double quote, or a backslash at the end of a text, therefore
 * makes the JSON invalid and EFB stores the whole form as "null". EFB's own
 * editor refuses " < and > for that reason, and its public page prints option
 * values into HTML attributes. Here the characters are replaced with
 * typographic ones, so the text still reads the same.
 *
 * efbText() in assets/admin/efb-copilot.js applies the same replacements.
 */
final class EfbText {

	/**
	 * One line of text for a label, option, placeholder, title or message.
	 *
	 * @param int $max Longest length in characters, 0 for no limit.
	 */
	public static function plain( string $text, int $max = 0 ): string {
		$text = trim( (string) preg_replace( '/\s+/', ' ', self::safe( $text ) ) );
		if ( $max > 0 ) {
			$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
		}

		// Cutting the text can leave a backslash at its end again.
		return trim( rtrim( $text, '\\' ) );
	}

	/**
	 * Make every text of a form structure safe. The last step before storage, so
	 * no path can put a character into the form that EFB's Save cannot handle.
	 *
	 * @param array<int|string,mixed> $structure
	 * @return array<int|string,mixed>
	 */
	public static function structure( array $structure ): array {
		$is_html = 'html' === ( $structure['type'] ?? '' );
		foreach ( $structure as $key => $value ) {
			if ( is_array( $value ) ) {
				$structure[ $key ] = self::structure( $value );
			} elseif ( is_string( $value ) ) {
				// Only EFB's own HTML field holds markup; its editor also swaps " for '.
				$structure[ $key ] = $is_html && 'value' === $key
					? rtrim( str_replace( '"', "'", $value ), '\\' )
					: self::safe( $value );
			}
		}

		return $structure;
	}

	private static function safe( string $text ): string {
		$text = (string) preg_replace( '/&(?:quot|#0*34|#x0*22);/i', '"', $text );
		// A < that does not start a tag is text ("5 < 6", "<18"); strip_tags() would
		// drop everything after it.
		$text = str_replace( '<=', '≤', $text );
		$text = (string) preg_replace( '/<(?![a-z\/!?][^<]*>)/i', '‹', $text );
		$text = wp_strip_all_tags( $text );
		$text = (string) preg_replace( array( '/&(?:lt|#0*60|#x0*3c);/i', '/&(?:gt|#0*62|#x0*3e);/i' ), array( '<', '>' ), $text );
		$text = str_replace( array( '<=', '>=', '->', '<', '>' ), array( '≤', '≥', '→', '‹', '›' ), $text );

		return rtrim( self::curl_quotes( $text ), '\\' );
	}

	/** Pair straight double quotes; one that follows a digit is an inch mark, unless it closes a pair. */
	private static function curl_quotes( string $text ): string {
		$parts = explode( '"', $text );
		$left  = count( $parts ) - 1;
		$out   = (string) array_shift( $parts );
		$open  = false;
		foreach ( $parts as $part ) {
			--$left;
			if ( ( ! $open || 1 === $left % 2 ) && 1 === preg_match( '/\p{Nd}$/u', $out ) ) {
				$mark = '″';
			} elseif ( ! $open && 1 !== preg_match( '/[\p{L}\p{M}\p{N}]$/u', $out ) ) {
				$mark = '“';
				$open = true;
			} else {
				$mark = '”';
				$open = false;
			}
			$out .= $mark . $part;
		}

		return $out;
	}
}
