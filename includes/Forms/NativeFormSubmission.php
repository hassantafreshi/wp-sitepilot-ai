<?php
declare(strict_types=1);

namespace WSAISA\Forms;

defined( 'ABSPATH' ) || exit;

use WSAISA\Skills\FormPlanSchema;

/**
 * Validates a public submission against the immutable, approved form plan.
 *
 * The class is deliberately WordPress-free: it never writes data and can be
 * tested without a WordPress installation. The caller may use the returned
 * values only for a one-time delivery email.
 */
final class NativeFormSubmission {

	/**
	 * Longest accepted values in characters, also printed as maxlength. The email is the only
	 * copy of a submission, so a longer value is refused with a message and never cut.
	 */
	private const MAX_LINE     = 500;
	private const MAX_TEXTAREA = 10000;

	private const CHOICE_TYPES = array( 'select', 'radio', 'checkbox' );

	/**
	 * @param array<int, array<string,mixed>> $fields
	 * @param array<string,mixed>             $input Unslashed request values.
	 * @return array{ok:bool,values:array<string,string>,errors:array<int,string>,fields:array<string,string>}
	 *         `fields` maps the key of each refused field to required, invalid or too_long.
	 */
	public function validate( array $fields, array $input ): array {
		$values  = array();
		$errors  = array();
		$refused = array();

		foreach ( $fields as $field ) {
			$key      = $this->key( (string) ( $field['key'] ?? '' ) );
			$type     = (string) ( $field['type'] ?? '' );
			$label    = self::line( (string) ( $field['label'] ?? '' ) );
			$required = ! empty( $field['required'] );

			if ( '' === $key || '' === $label || ! in_array( $type, FormPlanSchema::ALLOWED_FIELD_TYPES, true ) ) {
				$errors[] = 'invalid_form_definition';
				continue;
			}

			$raw   = $input[ 'sp_field_' . $key ] ?? null;
			$value = $this->field_value( $type, $raw, (array) ( $field['options'] ?? array() ) );

			if ( null === $value ) {
				$errors[]        = 'invalid_' . $key;
				$refused[ $key ] = 'invalid';
				continue;
			}
			if ( $required && '' === $value ) {
				$errors[]        = 'required_' . $key;
				$refused[ $key ] = 'required';
				continue;
			}
			if ( ! in_array( $type, self::CHOICE_TYPES, true ) && self::length( $value ) > self::max_length( $type ) ) {
				$errors[]        = 'too_long_' . $key;
				$refused[ $key ] = 'too_long';
				continue;
			}
			if ( '' !== $value ) {
				$values[ $key ] = $value;
			}
		}

		return array(
			'ok'     => array() === $errors,
			'values' => $values,
			'errors' => $errors,
			'fields' => $refused,
		);
	}

	/**
	 * What the visitor typed, unvalidated, so a refused form can be shown again filled in.
	 * Choice fields give the list of ticked options.
	 *
	 * @param array<int, array<string,mixed>> $fields
	 * @param array<string,mixed>             $input Unslashed request values.
	 * @return array<string,string|array<int,string>>
	 */
	public function typed_values( array $fields, array $input ): array {
		$typed = array();
		foreach ( $fields as $field ) {
			$key  = $this->key( (string) ( $field['key'] ?? '' ) );
			$type = (string) ( $field['type'] ?? '' );
			$raw  = $input[ 'sp_field_' . $key ] ?? null;
			if ( '' === $key || null === $raw ) {
				continue;
			}
			if ( in_array( $type, self::CHOICE_TYPES, true ) ) {
				$typed[ $key ] = array_map( array( self::class, 'option_value' ), array_map( 'strval', array_filter( (array) $raw, 'is_scalar' ) ) );
			} elseif ( is_scalar( $raw ) ) {
				$typed[ $key ] = 'textarea' === $type ? self::text( (string) $raw ) : self::line( (string) $raw );
			}
		}
		return $typed;
	}

	/** Longest accepted value of a text-like field, in characters. */
	public static function max_length( string $type ): int {
		return 'textarea' === $type ? self::MAX_TEXTAREA : self::MAX_LINE;
	}

	/**
	 * The form in which an option of the plan and a submitted choice are compared. A browser posts
	 * the decoded text of the value attribute, so an option stored as "A &amp; B" arrives as "A & B".
	 */
	public static function option_value( string $value ): string {
		return trim( preg_replace( '/\s+/u', ' ', self::line( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) ?? '' );
	}

	/**
	 * One line of plain text as it was typed. "<" and "&" are ordinary characters in a text/plain
	 * email: only invalid UTF-8 and control characters go, and a line break becomes a space, so
	 * the result is also safe in a mail header.
	 */
	public static function line( string $value ): string {
		return trim( str_replace( "\n", ' ', self::text( $value ) ) );
	}

	/** Plain text as it was typed, with "\n" line breaks. */
	private static function text( string $value ): string {
		// ENT_IGNORE drops only the bytes that are not valid UTF-8; wp_check_invalid_utf8() can drop the whole text.
		$value = htmlspecialchars_decode( htmlspecialchars( $value, ENT_NOQUOTES | ENT_IGNORE, 'UTF-8' ), ENT_NOQUOTES );
		$value = preg_replace( '/\R/u', "\n", $value ) ?? '';
		$value = preg_replace( '/[\x{00}-\x{08}\x{0B}\x{0C}\x{0E}-\x{1F}\x{7F}-\x{9F}]/u', '', $value ) ?? '';
		return trim( $value );
	}

	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	/**
	 * Returns an email-safe, plain-text value or null for a tampered value.
	 *
	 * @param mixed    $raw
	 * @param string[] $options
	 */
	private function field_value( string $type, $raw, array $options ): ?string {
		if ( null === $raw ) {
			return '';
		}

		if ( 'checkbox' === $type ) {
			return $this->checkbox_value( $raw, $options );
		}

		if ( is_array( $raw ) ) {
			return null;
		}

		if ( in_array( $type, self::CHOICE_TYPES, true ) ) {
			$value = self::option_value( (string) $raw );
			return '' === $value || in_array( $value, $this->options( $options ), true ) ? $value : null;
		}

		$value = 'textarea' === $type ? self::text( (string) $raw ) : self::line( (string) $raw );
		if ( '' === $value ) {
			return '';
		}
		if ( 'email' === $type && false === filter_var( $value, FILTER_VALIDATE_EMAIL ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * @param mixed    $raw
	 * @param string[] $options
	 */
	private function checkbox_value( $raw, array $options ): ?string {
		$allowed = $this->options( $options );
		if ( array() === $allowed ) {
			if ( is_array( $raw ) ) {
				return null;
			}
			return in_array( strtolower( trim( (string) $raw ) ), array( '1', 'on', 'yes', 'true' ), true ) ? 'Yes' : '';
		}

		$items = is_array( $raw ) ? $raw : array( $raw );
		if ( count( $items ) > count( $allowed ) ) {
			return null;
		}
		$selected = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) ) {
				return null;
			}
			$value = self::option_value( (string) $item );
			if ( '' === $value ) {
				continue;
			}
			if ( ! in_array( $value, $allowed, true ) ) {
				return null;
			}
			if ( ! in_array( $value, $selected, true ) ) {
				$selected[] = $value;
			}
		}

		return implode( ', ', $selected );
	}

	/** @param string[] $options @return string[] */
	private function options( array $options ): array {
		$clean = array();
		foreach ( $options as $option ) {
			$value = self::option_value( (string) $option );
			if ( '' !== $value && ! in_array( $value, $clean, true ) ) {
				$clean[] = $value;
			}
		}
		return $clean;
	}

	private function key( string $value ): string {
		$key = strtolower( trim( $value ) );
		return preg_match( '/^[a-z0-9_]{1,50}$/', $key ) ? $key : '';
	}
}
