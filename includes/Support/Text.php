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
}
