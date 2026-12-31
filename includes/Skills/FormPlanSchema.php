<?php
declare(strict_types=1);

namespace WSAISA\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * The contract for a native form plan.
 * Kept WordPress-free so it can be shared by the validator, prompt, and tests.
 */
final class FormPlanSchema {

	/**
	 * Field types of the built-in native form.
	 *
	 * The native form is a single-step, email-only form. Uploads, payments,
	 * multi-step layouts and logic are handled by the separate Easy Form
	 * Builder plugin.
	 */
	public const ALLOWED_FIELD_TYPES = array( 'text', 'email', 'tel', 'textarea', 'select', 'checkbox', 'radio' );

	/** Field types rejected for safety: they would collect credentials, payments or identity data. */
	public const FORBIDDEN_FIELD_TYPES = array( 'password', 'payment', 'credit_card', 'card', 'registration', 'user', 'ssn' );

	/**
	 * Default upper bound on fields in one form plan. It is an input sanity
	 * check on AI output, adjustable with the `wsaisa_native_form_max_fields`
	 * filter.
	 */
	public const MAX_FIELDS = 50;

	public const RISK_LEVELS = array( 'low', 'medium', 'high' );

	/**
	 * Effective field bound for one native form plan.
	 *
	 * Kept WordPress-optional: outside WordPress (unit tests) the default is used.
	 */
	public static function max_fields(): int {
		$max = self::MAX_FIELDS;
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the largest number of fields one native form plan may contain.
			 *
			 * @param int $max Default 50.
			 */
			$max = (int) apply_filters( 'wsaisa_native_form_max_fields', $max );
		}
		return max( 1, $max );
	}

	/**
	 * The JSON shape we instruct the model to return.
	 */
	public static function json_shape_hint(): string {
		return implode(
			"\n",
			array(
				'{',
				'  "intent": "create_form",',
				'  "form": {',
				'    "title": "string (required)",',
				'    "description": "string (optional)",',
				'    "fields": [',
				'      {',
				'        "type": "one of: text | email | tel | textarea | select | checkbox | radio",',
				'        "label": "string (required)",',
				'        "required": true,',
				'        "placeholder": "string (optional)",',
				'        "options": ["only for select | radio | checkbox groups"]',
				'      }',
				'    ],',
				'    "submit_button": "string (optional, defaults to Submit)",',
				'    "confirmation_message": "string (optional)"',
				'  },',
				'  "risk_level": "low | medium | high",',
				'  "notes": "short note to the admin (optional)"',
				'}',
			)
		);
	}
}
