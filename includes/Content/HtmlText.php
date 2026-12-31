<?php
declare(strict_types=1);

namespace WSAISA\Content;

defined( 'ABSPATH' ) || exit;

/**
 * The text in some HTML, taken apart the way a browser does it (WHATWG tokenizer rules).
 *
 * strip_tags() drops everything after "<3" or after an unpaired quote, where a browser reads on, and
 * would show what a browser takes for a comment or a script. The DOM extension is optional in PHP,
 * and a pattern for whole documents can exceed the limits of PCRE, so this walks through the text.
 */
final class HtmlText {

	/** Tags that start a new line on the page, so the words on both sides of them do not belong together. */
	private const BLOCK_TAGS = ' address article aside blockquote br button caption dd details div dl dt figcaption figure footer form h1 h2 h3 h4 h5 h6 header hr li main nav ol option p pre section summary table td textarea th tr ul xmp ';

	/** Elements that hold no markup, only text up to their end tag, and whether a page shows it. */
	private const RAW_ELEMENTS = array(
		'iframe'   => false,
		'noembed'  => false,
		'noframes' => false,
		'noscript' => false,
		'script'   => false,
		'style'    => false,
		'title'    => false,
		'textarea' => true,
		'xmp'      => true,
	);

	/** Elements of an SVG image that are not drawn. */
	private const SVG_HIDDEN = ' desc metadata script style title ';

	/** Tags that end an SVG image in which they stand, because it was not closed. */
	private const NOT_IN_SVG = ' b big blockquote body br center code dd div dl dt em embed h1 h2 h3 h4 h5 h6 head hr i img li listing menu meta nobr ol p pre ruby s small span strike strong sub sup table tt u ul var ';

	private const SPACE   = " \t\n\f";
	private const LETTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

	/** @return string[] The text without empty lines; what stands apart on the page is a line of its own. Entities stay. */
	public static function lines( string $html ): array {
		$lines = array_map( static fn( string $line ): string => trim( (string) preg_replace( '/\s+/', ' ', $line ) ), explode( "\n", self::text( $html ) ) );

		return array_values( array_filter( $lines, static fn( string $line ): bool => '' !== $line ) );
	}

	/** @return array<int, array{0:string, 1:string}> The scripts and the meta tags that a browser with scripts obeys: the tag and what is in it. */
	public static function scripts( string $html ): array {
		$scripts = array();
		self::text( $html, $scripts );

		return $scripts;
	}

	/** @param array<int, array{0:string, 1:string}> $scripts Filled for scripts(). */
	private static function text( string $html, array &$scripts = array() ): string {
		$html      = str_replace( "\r", "\n", $html );
		$length    = strlen( $html );
		$text      = '';
		$at        = 0;
		$svg       = 0; // Open <svg> and <math> elements.
		$templates = 0; // Open <template> elements; the page does not show what is in them.
		while ( $at < $length ) {
			$tag   = strpos( $html, '<', $at );
			$tag   = false === $tag ? $length : $tag;
			$text .= 0 === $templates ? substr( $html, $at, $tag - $at ) : '';
			$close = '/' === ( $html[ $tag + 1 ] ?? '' );
			$start = $tag + ( $close ? 2 : 1 );
			$first = $html[ $start ] ?? '';
			if ( '' === $first || ( ! $close && ! str_contains( self::LETTERS . '!?', $first ) ) ) {
				$text .= 0 === $templates ? substr( $html, $tag, $start - $tag ) : ''; // Not a tag: "<3", "a < b".
				$at    = $start;
				continue;
			}
			if ( ! str_contains( self::LETTERS, $first ) ) {
				if ( $svg > 0 && 0 === substr_compare( $html, '<![CDATA[', $tag, 9 ) ) {
					$at    = self::after( $html, ']]>', $tag + 9 );
					$text .= 0 === $templates ? preg_replace( '/]]>$/D', '', substr( $html, $tag + 9, $at - $tag - 9 ) ) : '';
				} else {
					$at = self::after_comment( $html, $tag );
				}
				continue;
			}

			$name = strtolower( substr( $html, $start, strcspn( $html, self::SPACE . '/>', $start ) ) );
			list( $at, $empty ) = self::after_tag( $html, $start + strlen( $name ) );
			if ( str_contains( self::BLOCK_TAGS, " $name " ) ) {
				$text .= "\n";
			}
			if ( 'svg' === $name || 'math' === $name ) {
				$svg = max( 0, $svg + ( $close ? -1 : (int) ! $empty ) );
			} elseif ( $close ) {
				$templates -= 'template' === $name && $templates > 0 ? 1 : 0;
				$svg        = 'foreignobject' === $name ? 1 : $svg; // The HTML in it is over, the image is not.
			} elseif ( $svg > 0 && str_contains( self::SVG_HIDDEN, " $name " ) ) {
				$end = $empty ? $at : self::raw_end( $html, $name, $at );
				$at  = $end < $length ? $end : $at;
			} else {
				$svg        = str_contains( self::NOT_IN_SVG, " $name " ) ? 0 : $svg;
				$templates += 'template' === $name ? 1 : 0;
				if ( 0 === $templates && ( 'script' === $name || 'meta' === $name ) ) {
					$scripts[] = array( substr( $html, $tag, $at - $tag ), 'script' === $name ? substr( $html, $at, self::script_end( $html, $at ) - $at ) : '' );
				}
				if ( 0 === $svg && ( 'plaintext' === $name || isset( self::RAW_ELEMENTS[ $name ] ) ) ) {
					$end = 'plaintext' === $name ? $length : ( 'script' === $name ? self::script_end( $html, $at ) : self::raw_end( $html, $name, $at ) );
					if ( 0 === $templates && ( self::RAW_ELEMENTS[ $name ] ?? true ) ) {
						$text .= substr( $html, $at, $end - $at );
					}
					$at = $end;
				}
			}
		}

		return str_replace( "\0", '', $text );
	}

	/**
	 * Skip the attributes of a tag. A quote counts only right after "=": anywhere else it is part of a name.
	 *
	 * @return array{0:int, 1:bool} Where the text goes on, and whether the tag ended with "/>".
	 */
	private static function after_tag( string $html, int $at ): array {
		$length = strlen( $html );
		while ( $at < $length ) {
			$skip = strspn( $html, self::SPACE . '/', $at );
			$at  += $skip;
			if ( '>' === ( $html[ $at ] ?? '' ) ) {
				return array( $at + 1, $skip > 0 && '/' === $html[ $at - 1 ] );
			}
			$at   += min( 1, $length - $at ); // A name may start with "=".
			$at   += strcspn( $html, self::SPACE . '/>=', $at );
			$equal = $at + strspn( $html, self::SPACE, $at );
			if ( '=' !== ( $html[ $equal ] ?? '' ) ) {
				continue;
			}
			$at    = $equal + 1;
			$at   += strspn( $html, self::SPACE, $at );
			$quote = $html[ $at ] ?? '';
			$at    = '"' === $quote || "'" === $quote ? self::after( $html, $quote, $at + 1 ) : $at + strcspn( $html, self::SPACE . '>', $at );
		}

		return array( $length, false );
	}

	/** Where the text goes on after a comment, a doctype or "<?xml". */
	private static function after_comment( string $html, int $tag ): int {
		if ( 0 !== substr_compare( $html, '<!--', $tag, 4 ) ) {
			return self::after( $html, '>', $tag + 2 );
		}
		if ( 1 === preg_match( '/\G-?>|--!?>/', $html, $end, PREG_OFFSET_CAPTURE, $tag + 4 ) ) {
			return $end[0][1] + strlen( $end[0][0] );
		}

		return strlen( $html );
	}

	/** Where the end tag of an element starts that holds no markup. */
	private static function raw_end( string $html, string $name, int $at ): int {
		return 1 === preg_match( '~</' . $name . '(?=[ \t\n\f/>])~i', $html, $end, PREG_OFFSET_CAPTURE, $at ) ? $end[0][1] : strlen( $html );
	}

	/** The same for a script: an end tag does not count for a script that is written inside "<!--" in it. */
	private static function script_end( string $html, int $at ): int {
		$comment = false;
		$nested  = false;
		while ( 1 === preg_match( '~<!--|-->|</?script(?=[ \t\n\f/>])~i', $html, $found, PREG_OFFSET_CAPTURE, $at ) ) {
			$at = $found[0][1] + strlen( $found[0][0] );
			switch ( strtolower( $found[0][0] ) ) {
				case '<!--':
					$comment = true;
					$at     -= 2; // "<!-->" is both.
					break;
				case '-->':
					$comment = false;
					$nested  = false;
					break;
				case '<script':
					$nested = $comment;
					break;
				default:
					if ( ! $nested ) {
						return $found[0][1];
					}
					$nested = false;
			}
		}

		return strlen( $html );
	}

	/** The position after the next occurrence, or the end when there is none. */
	private static function after( string $html, string $what, int $at ): int {
		$found = $at < strlen( $html ) ? strpos( $html, $what, $at ) : false;

		return false === $found ? strlen( $html ) : $found + strlen( $what );
	}
}
