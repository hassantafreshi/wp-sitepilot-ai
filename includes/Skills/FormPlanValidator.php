<?php
declare(strict_types=1);

namespace WSAISA\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Validates and normalizes an AI-produced form plan.
 *
 * AI output is untrusted until it passes here. Pure PHP (no WordPress) so it is
 * fully unit testable. Output escaping happens later at render time.
 *
 * The allowed type set, option-required types, forbidden types, aliases, and max
 * fields are injectable so the same validator serves both the built-in connector
 * and the Easy Form Builder connector (which supports more field types).
 */
final class FormPlanValidator {

	/** @var string[] */
	private array $allowed;
	/** @var string[] */
	private array $option_required;
	/** @var string[] */
	private array $forbidden;
	/** @var array<string,string> */
	private array $aliases;
	private int $max_fields;

	/**
	 * @param string[]|null             $allowed         Allowed field types.
	 * @param string[]|null             $option_required Types that must have options.
	 * @param string[]|null             $forbidden       Rejected field types.
	 * @param array<string,string>|null $aliases        Alias => canonical type.
	 */
	public function __construct(
		?array $allowed = null,
		?array $option_required = null,
		?array $forbidden = null,
		?array $aliases = null,
		?int $max_fields = null
	) {
		$this->allowed         = $allowed ?? FormPlanSchema::ALLOWED_FIELD_TYPES;
		$this->option_required = $option_required ?? array( 'select', 'radio' );
		$this->forbidden       = $forbidden ?? FormPlanSchema::FORBIDDEN_FIELD_TYPES;
		// "phone" remains a friendly prompt alias; the persisted contract is
		// the HTML-native `tel` field type.
		$this->aliases    = $aliases ?? array(
			'phone'     => 'tel',
			'telephone' => 'tel',
		);
		$this->max_fields = $max_fields ?? FormPlanSchema::max_fields();
	}

	public function validate( array $raw ): ValidationResult {
		$errors = array();

		$form = isset( $raw['form'] ) && is_array( $raw['form'] ) ? $raw['form'] : $raw;

		$title = $this->clean_text( $form['title'] ?? '', 120 );
		if ( '' === $title ) {
			$errors[] = __( 'The form needs a title.', 'whitestudio-ai-site-assistant' );
		}

		$raw_fields = $form['fields'] ?? null;
		if ( ! is_array( $raw_fields ) || array() === $raw_fields ) {
			$errors[]   = __( 'The form needs at least one field.', 'whitestudio-ai-site-assistant' );
			$raw_fields = array();
		}

		if ( count( $raw_fields ) > $this->max_fields ) {
			$errors[]   = sprintf(
				/* translators: 1: number of fields in the plan, 2: largest accepted number of fields. */
				__( 'The plan has %1$d fields; one form accepts up to %2$d. Split it into smaller forms or remove some fields.', 'whitestudio-ai-site-assistant' ),
				count( $raw_fields ),
				$this->max_fields
			);
			$raw_fields = array_slice( $raw_fields, 0, $this->max_fields );
		}

		$fields    = array();
		$used_keys = array();
		$index     = 0;

		foreach ( $raw_fields as $raw_field ) {
			++$index;
			if ( ! is_array( $raw_field ) ) {
				$errors[] = sprintf(
					/* translators: %d: position of the field in the form. */
					__( 'Field #%d is not valid.', 'whitestudio-ai-site-assistant' ),
					$index
				);
				continue;
			}

			$type  = strtolower( trim( $this->scalar_text( $raw_field['type'] ?? '' ) ) );
			$type  = $this->aliases[ $type ] ?? $type;
			$label = $this->clean_text( $raw_field['label'] ?? '', 120 );

			if ( in_array( $type, $this->forbidden, true ) ) {
				$errors[] = sprintf(
					/* translators: 1: field label. 2: field type. */
					__( 'Field "%1$s" uses a forbidden type (%2$s) and was rejected for safety.', 'whitestudio-ai-site-assistant' ),
					'' !== $label ? $label : '#' . $index,
					$type
				);
				continue;
			}

			if ( ! in_array( $type, $this->allowed, true ) ) {
				$errors[] = sprintf(
					/* translators: 1: field label. 2: field type. */
					__( 'Field "%1$s" uses an unsupported type (%2$s).', 'whitestudio-ai-site-assistant' ),
					'' !== $label ? $label : '#' . $index,
					'' !== $type ? $type : '-'
				);
				continue;
			}

			// Heading is display-only: a label is enough, no input semantics.
			if ( '' === $label ) {
				$errors[] = sprintf(
					/* translators: %d: position of the field in the form. */
					__( 'Field #%d is missing a label.', 'whitestudio-ai-site-assistant' ),
					$index
				);
				continue;
			}

			$key = $this->unique_key( $label, $used_keys );

			$field = array(
				'key'         => $key,
				'type'        => $type,
				'label'       => $label,
				'required'    => $this->to_bool( $raw_field['required'] ?? false ),
				'placeholder' => $this->clean_text( $raw_field['placeholder'] ?? '', 120 ),
				'width'       => $this->normalize_width( $this->scalar_text( $raw_field['width'] ?? 'full' ) ),
				'options'     => array(),
				// Per-type settings (a date's earliest day, an upload's format…).
				// Kept as clean scalars here; the connector decides which of them
				// its own field type actually supports.
				'settings'    => $this->clean_settings( $raw_field['settings'] ?? array() ),
			);

			if ( in_array( $type, $this->option_required, true ) ) {
				$options = $this->clean_options( $raw_field['options'] ?? array() );
				if ( array() === $options ) {
					$errors[] = sprintf(
						/* translators: 1: field label. 2: field type. */
						__( 'Field "%1$s" (%2$s) needs at least one option.', 'whitestudio-ai-site-assistant' ),
						$label,
						$type
					);
					continue;
				}
				$field['options'] = $options;
			} else {
				$field['options'] = $this->clean_options( $raw_field['options'] ?? array() );
			}

			$fields[] = $field;
		}

		if ( array() === $fields && array() === $errors ) {
			$errors[] = __( 'No valid fields could be created from the request.', 'whitestudio-ai-site-assistant' );
		}

		if ( array() !== $errors ) {
			return ValidationResult::failure( $errors );
		}

		$risk = strtolower( trim( $this->scalar_text( $raw['risk_level'] ?? 'medium' ) ) );
		if ( ! in_array( $risk, FormPlanSchema::RISK_LEVELS, true ) ) {
			$risk = 'medium';
		}

		$plan = array(
			'intent'               => 'create_form',
			'title'                => $title,
			'description'          => $this->clean_text( $form['description'] ?? '', 300 ),
			'fields'               => $fields,
			'submit_button'        => $this->clean_text( $form['submit_button'] ?? 'Submit', 40 ) ?: 'Submit',
			'confirmation_message' => $this->clean_text( $form['confirmation_message'] ?? 'Thank you. We received your submission.', 300 ),
			'risk_level'           => $risk,
			'notes'                => $this->clean_text( $raw['notes'] ?? '', 300 ),
			'requires_approval'    => true,
		);

		return ValidationResult::success( $plan );
	}

	/**
	 * The AI may answer with a list or an object where a text belongs.
	 *
	 * @param mixed $value
	 */
	private function scalar_text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Plain text without markup. Entities are decoded first, so "A &amp; B" is stored the way a
	 * browser shows it and posts it back.
	 *
	 * @param mixed $value
	 */
	private function clean_text( $value, int $max ): string {
		$value = html_entity_decode( $this->scalar_text( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// strip_tags() reads "<18" as an unfinished tag and drops the rest of the text. In HTML a tag
		// starts with a letter, "/", "!" or "?", so any other "<" is kept as an ordinary character.
		$value = str_replace( "\x01", '', $value );
		$value = wp_strip_all_tags( preg_replace( '~<(?![a-z/!?])~i', "\x01", $value ) ?? '' );
		$value = str_replace( "\x01", '<', $value );
		if ( 1 === preg_match( '~<[a-z/!?]~i', $value ) ) {
			// Removing a tag joined the pieces of another one.
			$value = str_replace( '<', '', $value );
		}
		$value = trim( preg_replace( '/\s+/', ' ', $value ) ?? '' );

		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * @param mixed $raw
	 * @return array<string,scalar>
	 */
	private function clean_settings( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $key => $value ) {
			if ( ! is_string( $key ) || is_array( $value ) || is_object( $value ) || null === $value ) {
				continue;
			}
			$name = strtolower( $this->clean_text( $key, 40 ) );
			if ( '' === $name || ! preg_match( '/^[a-z0-9_]+$/', $name ) ) {
				continue;
			}
			$out[ $name ] = is_bool( $value ) ? $value : $this->clean_text( $value, 100 );
			if ( count( $out ) >= 10 ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return string[]
	 */
	private function clean_options( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $option ) {
			if ( is_array( $option ) ) {
				$option = $option['label'] ?? ( $option['value'] ?? '' );
			}
			$clean = $this->clean_text( $option, 80 );
			if ( '' !== $clean && ! in_array( $clean, $out, true ) ) {
				$out[] = $clean;
			}
		}

		return array_slice( $out, 0, 30 );
	}

	/**
	 * @param array<string,bool> $used
	 */
	private function unique_key( string $label, array &$used ): string {
		$base = strtolower( $label );
		$base = preg_replace( '/[^a-z0-9]+/', '_', $base ) ?? '';
		$base = trim( $base, '_' );
		if ( '' === $base ) {
			$base = 'field';
		}
		$base = substr( $base, 0, 40 );

		$key = $base;
		$n   = 1;
		while ( isset( $used[ $key ] ) ) {
			++$n;
			$key = $base . '_' . $n;
		}
		$used[ $key ] = true;

		return $key;
	}

	private function normalize_width( string $value ): string {
		$v = strtolower( trim( $value ) );
		if ( in_array( $v, array( 'half', '50', '1/2', 'two', '2' ), true ) ) {
			return 'half';
		}
		if ( in_array( $v, array( 'third', '33', '1/3', '3' ), true ) ) {
			return 'third';
		}
		if ( in_array( $v, array( 'quarter', '25', '1/4', '4' ), true ) ) {
			return 'quarter';
		}

		return 'full';
	}

	private function to_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return in_array( strtolower( $value ), array( 'true', '1', 'yes', 'required' ), true );
		}

		return (bool) $value;
	}
}
