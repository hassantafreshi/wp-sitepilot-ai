<?php
declare(strict_types=1);

namespace WSAISA\Efb;

defined( 'ABSPATH' ) || exit;

/**
 * What the installed edition of Easy Form Builder accepts.
 *
 * These are Easy Form Builder's own limits, not limits of this plugin: its free
 * editor allows two steps and refuses to save a form that holds a field of its
 * paid edition. A form designed here has to stay inside them, or the owner gets
 * a form that EFB will not save. Without EFB, or with its paid edition, there
 * are no limits.
 *
 * @phpstan-type Limits array{max_steps:int,types:string[],properties:string[]}
 */
final class EfbEdition {

	/** EFB's editor: `step_el_efb <= 2 || ( step_el_efb > 2 && pro_efb == true )`. */
	private const FREE_STEPS = 2;

	/** Settings EFB's free editor locks, or its public page ignores. */
	private const PAID_PROPERTIES = array(
		'custom_required_message',
		'checked_color',
		'range_thumb_color',
		'range_value_color',
		'switch_on_color',
		'switch_off_color',
		'switch_handle_color',
		'mobile_width',
		'mobile_label_position',
		'mobile_label_size',
		'mobile_label_align',
		'mobile_help_align',
		'mobile_hide_label',
		'mobile_hide_help',
		'mobile_option_columns',
		'global_mobile_hide_labels',
		'loading_type',
		'loading_color',
	);

	/** Items of a plan that collect no answer. */
	private const DISPLAY_TYPES = array( 'steps', 'step', 'heading' );

	/**
	 * Limits of the installed edition; 0 and empty lists mean "no limit".
	 *
	 * @return Limits
	 */
	public static function limits(): array {
		if ( ! self::is_free() ) {
			return self::none();
		}

		$types = array( 'esign' );
		// A heading belongs to the paid edition before EFB 4.3.1, which then
		// introduced this list of the types it made free.
		$free = function_exists( 'emsfb_free_element_types_efb' ) ? (array) emsfb_free_element_types_efb() : array();
		if ( ! in_array( 'heading', $free, true ) ) {
			$types[] = 'heading';
		}

		return array(
			'max_steps'  => self::FREE_STEPS,
			'types'      => $types,
			'properties' => self::PAID_PROPERTIES,
		);
	}

	/** @return Limits */
	private static function none(): array {
		return array(
			'max_steps'  => 0,
			'types'      => array(),
			'properties' => array(),
		);
	}

	/** Every supported EFB version answers this itself. Without an answer nothing is limited. */
	private static function is_free(): bool {
		if ( ! defined( 'EMSFB_PLUGIN_VERSION' ) || ! function_exists( 'get_efbFunction' ) ) {
			return false;
		}
		try {
			$efb = get_efbFunction();

			return is_object( $efb ) && is_callable( array( $efb, 'is_efb_pro' ) ) && ! $efb->is_efb_pro( 1 );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Fit a validated form plan into the installed edition: merge the steps that
	 * are too many into the last allowed one and leave out what EFB would refuse.
	 *
	 * @param array<string,mixed> $plan
	 * @param Limits|null         $limits
	 * @return array{plan:array<string,mixed>,notes:string[],usable:bool} `usable` is
	 *         false when no question is left after the changes.
	 */
	public static function fit_plan( array $plan, ?array $limits = null ): array {
		$limits  = $limits ?? self::limits();
		$notes   = array();
		$fields  = array();
		$steps   = 1;
		$on_page = 0;
		$inputs  = 0;

		foreach ( (array) ( $plan['fields'] ?? array() ) as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$type  = (string) ( $field['type'] ?? '' );
			$label = (string) ( $field['label'] ?? '' );

			if ( in_array( $type, $limits['types'], true ) ) {
				$notes[] = self::type_note( $label );
				continue;
			}
			if ( 'steps' === $type || 'step' === $type ) {
				// A break above the first item of a page only titles that page.
				if ( $on_page > 0 ) {
					if ( $limits['max_steps'] > 0 && $steps >= $limits['max_steps'] ) {
						$notes[] = self::step_note( $label, $limits['max_steps'] );
						continue;
					}
					++$steps;
					$on_page = 0;
				}
				$fields[] = $field;
				continue;
			}

			++$on_page;
			if ( ! in_array( $type, self::DISPLAY_TYPES, true ) ) {
				++$inputs;
			}
			foreach ( array_keys( is_array( $field['settings'] ?? null ) ? $field['settings'] : array() ) as $key ) {
				$property = EfbFormModel::resolve_field_property( (string) $key );
				if ( null !== $property && in_array( $property, $limits['properties'], true ) ) {
					unset( $field['settings'][ $key ] );
					$notes[] = self::property_note( $property, $label );
				}
			}
			$fields[] = $field;
		}

		$plan['fields'] = $fields;

		return array(
			'plan'   => $plan,
			'notes'  => array_values( array_unique( $notes ) ),
			'usable' => array() === $notes || $inputs > 0,
		);
	}

	public static function step_note( string $label, int $max ): string {
		return sprintf(
			/* translators: 1: step title, 2: number of steps the free edition of Easy Form Builder allows. */
			__( '“%1$s” is not a step of its own: the free edition of Easy Form Builder allows %2$d steps. Fields meant for it are in the last step.', 'whitestudio-ai-site-assistant' ),
			$label,
			$max
		);
	}

	public static function type_note( string $label ): string {
		/* translators: %s: field label. */
		return sprintf( __( '“%s” was left out: the free edition of Easy Form Builder does not include this field type.', 'whitestudio-ai-site-assistant' ), $label );
	}

	public static function property_note( string $property, string $label ): string {
		$name = str_replace( '_', ' ', $property );
		if ( '' === $label ) {
			/* translators: %s: Easy Form Builder setting, such as loading color. */
			return sprintf( __( 'The setting “%s” was left out: the free edition of Easy Form Builder does not include it.', 'whitestudio-ai-site-assistant' ), $name );
		}

		/* translators: 1: Easy Form Builder setting, such as mobile width, 2: field label. */
		return sprintf( __( 'The setting “%1$s” of “%2$s” was left out: the free edition of Easy Form Builder does not include it.', 'whitestudio-ai-site-assistant' ), $name, $label );
	}

	/** Lines for the AI prompts; empty when the installed edition has no limits. */
	public static function prompt_rules(): string {
		$limits = self::limits();
		if ( 0 === $limits['max_steps'] ) {
			return '';
		}

		return "\n" . implode(
			"\n",
			array(
				'- INSTALLED EDITION: this site runs the free edition of Easy Form Builder.',
				sprintf( '  A form has at most %d steps (pages) in total, the first one included. Put everything else into the last step.', $limits['max_steps'] ),
				'  An open form that already has that many steps or more can be edited, but never gets another step.',
				sprintf( '  These field types are not available: %s. Never add them and never say that you did.', implode( ', ', $limits['types'] ) ),
				'  If the request needs more steps or such a field, say in one sentence that the free edition does not include it.',
			)
		);
	}
}
