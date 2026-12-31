<?php
declare(strict_types=1);

namespace WSAISA\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Reads single values from decoded AI output.
 *
 * A model can return a list or an object where text was asked for. Casting that
 * to string gives the word "Array" and a PHP warning, so every AI value is read
 * through this class and a value of the wrong type counts as missing. Where a list
 * makes sense, such as notes or an answer, Support\Text::from_ai() joins its items.
 */
final class AiValue {

	/**
	 * The value as text; an empty string for anything that is not text or a number.
	 *
	 * @param mixed $value
	 */
	public static function text( $value ): string {
		return is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : '';
	}

	/**
	 * Whether the value means yes. The text "false" is not a yes.
	 *
	 * @param mixed $value
	 */
	public static function flag( $value ): bool {
		return is_bool( $value ) ? $value : in_array( strtolower( trim( self::text( $value ) ) ), array( '1', 'true', 'yes', 'required' ), true );
	}
}
