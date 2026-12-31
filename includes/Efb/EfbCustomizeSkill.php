<?php
declare(strict_types=1);

namespace WSAISA\Efb;

defined( 'ABSPATH' ) || exit;

use WSAISA\Efb\EfbFormModel;
use WSAISA\Providers\ProviderInterface;
use WSAISA\Skills\AiValue;
use WSAISA\Support\HandoffContact;

/**
 * Translates a plain-language customization command ("make phone required",
 * "reduce the width of email", "rename the form to Contact us") into a small,
 * strictly-validated set of edit operations the browser applies to the live
 * Easy Form Builder structure.
 */
final class EfbCustomizeSkill {

	public const OPS     = array( 'set_form_name', 'set_confirmation', 'set_field', 'set_field_property', 'set_form_property', 'add_field', 'add_step', 'remove_field', 'add_option', 'remove_option' );
	private const PROPS  = array( 'label', 'required', 'placeholder', 'width', 'help' );
	private const WIDTHS = array( 'full', 'half', 'third', 'quarter' );

	/** Most edits are a handful of ops; a longer batch is truncated and reported. */
	private const MAX_OPS = 20;
	private const CHOICE  = array( 'select', 'radio', 'checkbox', 'multiselect' );

	private ProviderInterface $provider;

	public function __construct( ProviderInterface $provider ) {
		$this->provider = $provider;
	}

	/**
	 * @param array<int, array{id:string,label:string,type:string}> $fields
	 * @param int                                                   $steps Steps the form has now.
	 * @return array{ops: array<int, array<string, mixed>>, dropped: array<int, array{op:string, reason:string, target?:string}>}
	 * @throws \WSAISA\Providers\ProviderException
	 */
	public function plan( string $command, array $fields, int $steps = 1 ): array {
		$raw = $this->provider->generate_structured_output(
			$this->system_prompt(),
			$this->user_prompt( $command, $fields )
		);

		return self::validate_ops_verbose( self::ops_list( $raw['operations'] ?? array() ), $fields, $steps );
	}

	/**
	 * The operations of an AI reply as a list. For one change a model often sends
	 * the operation object itself instead of a list with one item.
	 *
	 * @param mixed $raw
	 * @return array<mixed>
	 */
	public static function ops_list( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		return isset( $raw['op'] ) ? array( $raw ) : $raw;
	}

	/**
	 * Validate a raw operations array against the strict vocabulary.
	 *
	 * @param array<mixed> $ops
	 * @return array<int, array<string, mixed>>
	 */
	public static function validate_ops( array $ops, array $fields = array() ): array {
		return self::validate_ops_verbose( $ops, $fields )['ops'];
	}

	/**
	 * Validate ops AND report why rejected ones were dropped — used for logging
	 * and honest chat replies ("signature is not supported"), so a failed action
	 * never silently pretends to succeed.
	 *
	 * @param array<mixed>                                                       $ops
	 * @param array<int, array{id:string,label:string,type:string}>              $fields
	 * @param int                                                                $steps  Steps the form has now.
	 * @param array{max_steps:int,types:string[],properties:string[]}|null $limits Limits of the EFB edition; the installed one by default.
	 * @param array<int|string>                                                   $empty  Keys of the add_step operations to leave out, found by this method itself.
	 * @return array{ops: array<int, array<string, mixed>>, dropped: array<int, array{op:string, reason:string, target?:string}>}
	 */
	public static function validate_ops_verbose( array $ops, array $fields = array(), int $steps = 1, ?array $limits = null, array $empty = array() ): array {
		$out     = array();
		$dropped = array();
		$seen    = 0;
		$limits  = $limits ?? EfbEdition::limits();
		$before  = $steps;
		$steps   = max( 1, $steps );
		// Where every new field belongs: step_ref => key of its add_step, and the
		// step read last for a field that names none.
		$refs   = array();
		$added  = array();
		$last   = null;
		$placed = array();
		$held   = 0;
		$keys   = array();

		foreach ( $ops as $key => $op ) {
			++$seen;
			if ( ! is_array( $op ) ) {
				$dropped[] = array(
					'op'     => 'unknown',
					'reason' => 'not_an_object',
				);
				continue;
			}
			$name = AiValue::text( $op['op'] ?? '' );
			if ( ! in_array( $name, self::OPS, true ) ) {
				$dropped[] = array(
					'op'     => '' !== $name ? $name : 'unknown',
					'reason' => 'unknown_operation',
				);
				continue;
			}

			$dropped_before = count( $dropped );
			$ops_before     = count( $out );
			switch ( $name ) {
				case 'set_form_name':
				case 'set_confirmation':
					$value = self::clean( $op['value'] ?? '', 300 );
					if ( '' !== $value ) {
						$out[] = array(
							'op'    => $name,
							'value' => $value,
						);
					} else {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'empty_value',
						);
					}
					break;

				case 'set_field':
					$target = self::clean( $op['target'] ?? '', 120 );
					$prop   = strtolower( AiValue::text( $op['prop'] ?? '' ) );
					if ( '' === $target || ! in_array( $prop, self::PROPS, true ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => '' === $target ? 'missing_target' : 'unknown_prop:' . $prop,
						);
						break;
					}
					// A heading's text is its label here, although EFB keeps it in another key.
					$field_type = self::field_type_for_target( $target, $fields );
					if ( null !== $field_type && 'label' !== $prop && self::type_has_no_control_for( $prop, $field_type ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'property_not_available_for_type:' . $prop . ':' . $field_type,
						);
						break;
					}
					$value = $op['value'] ?? '';
					if ( 'required' === $prop ) {
						$value = self::to_bool( $value );
					} elseif ( 'width' === $prop ) {
						$value = strtolower( AiValue::text( $value ) );
						if ( ! in_array( $value, self::WIDTHS, true ) ) {
							$dropped[] = array(
								'op'     => $name,
								'reason' => 'invalid_width:' . $value,
							);
							break;
						}
					} else {
						$value = self::clean( $value, 200 );
						if ( '' === $value && 'label' === $prop ) {
							$dropped[] = array(
								'op'     => $name,
								'reason' => 'empty_value',
							);
							break;
						}
					}
					$out[] = array(
						'op'     => 'set_field',
						'target' => $target,
						'prop'   => $prop,
						'value'  => $value,
					);
					break;

				case 'set_field_property':
					$target   = self::clean( $op['target'] ?? '', 120 );
					$property = EfbFormModel::resolve_field_property( AiValue::text( $op['property'] ?? ( $op['prop'] ?? '' ) ) );
					if ( '' === $target || null === $property ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => '' === $target ? 'missing_target' : 'unknown_property',
						);
						break;
					}
					$definition = EfbFormModel::field_property( $property );
					if ( ! is_array( $definition ) || empty( $definition['ai_writable'] ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'property_not_writable:' . $property,
						);
						break;
					}
					if ( in_array( $property, $limits['properties'], true ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'edition_property:' . $property,
						);
						break;
					}
					$field_type = self::field_type_for_target( $target, $fields );
					if ( array() !== $fields && null === $field_type ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'unknown_target:' . $target,
						);
						break;
					}
					if ( null !== $field_type
						&& ( ! self::property_applies_to_type( $definition, $field_type )
							|| self::type_has_no_control_for( $property, $field_type ) ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'property_not_available_for_type:' . $property . ':' . $field_type,
						);
						break;
					}
					$valid = self::validate_catalog_value( $op['value'] ?? null, $definition, $field_type );
					if ( ! $valid['ok'] || ( null !== $field_type && ! self::type_allows_value( $property, $field_type, $valid['value'] ) ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'invalid_property_value:' . $property,
						);
						break;
					}
					$out[] = array(
						'op'       => 'set_field_property',
						'target'   => $target,
						'property' => $property,
						'value'    => $valid['value'],
					);
					break;

				case 'set_form_property':
					$property = EfbFormModel::resolve_form_property( AiValue::text( $op['property'] ?? ( $op['prop'] ?? '' ) ) );
					if ( null === $property ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'unknown_property',
						);
						break;
					}
					$definition = EfbFormModel::form_property( $property );
					if ( ! is_array( $definition ) || empty( $definition['ai_writable'] ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'property_not_writable:' . $property,
						);
						break;
					}
					if ( in_array( $property, $limits['properties'], true ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'edition_property:' . $property,
						);
						break;
					}
					$valid = self::validate_catalog_value( $op['value'] ?? null, $definition );
					if ( ! $valid['ok'] ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'invalid_property_value:' . $property,
						);
						break;
					}
					$out[] = array(
						'op'       => 'set_form_property',
						'property' => $property,
						'value'    => $valid['value'],
					);
					break;

				case 'add_field':
					$f     = is_array( $op['field'] ?? null ) ? $op['field'] : array();
					$type  = EfbFormModel::resolve_field_type( AiValue::text( $f['type'] ?? '' ) );
					$label = self::clean( $f['label'] ?? '', 120 );
					if ( '' === $label ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'missing_label',
						);
						break;
					}
					if ( null === $type ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'unsupported_type:' . trim( AiValue::text( $f['type'] ?? '' ) ),
						);
						break;
					}
					if ( 'steps' === $type ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'step_requires_add_step',
						);
						break;
					}
					if ( in_array( $type, EfbFormModel::forbidden_types(), true ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'forbidden_type:' . $type,
						);
						break;
					}
					if ( ! in_array( $type, EfbFormModel::addable_types(), true ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'recognized_but_not_creatable:' . $type,
						);
						break;
					}
					if ( in_array( $type, $limits['types'], true ) ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'edition_type:' . $type,
							'target' => $label,
						);
						break;
					}
					$width   = strtolower( AiValue::text( $f['width'] ?? 'full' ) );
					$options = self::clean_options( $f['options'] ?? array() );
					if ( in_array( $type, self::CHOICE, true ) && array() === $options ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'choice_needs_options:' . $type,
						);
						break;
					}
					$add      = array(
						'op'    => 'add_field',
						'field' => array(
							'type'        => $type,
							'label'       => $label,
							'required'    => self::to_bool( $f['required'] ?? false ),
							'placeholder' => self::clean( $f['placeholder'] ?? '', 120 ),
							'width'       => in_array( $width, self::WIDTHS, true ) ? $width : 'full',
							'options'     => $options,
						),
					);
					$step_ref = self::clean_step_ref( $op['step_ref'] ?? '' );
					if ( '' !== $step_ref ) {
						$add['step_ref'] = $step_ref;
					}
					$out[] = $add;
					break;

				case 'add_step':
					$label = self::clean( $op['label'] ?? ( $op['value'] ?? '' ), 120 );
					if ( '' === $label ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'missing_label',
						);
						break;
					}
					$step     = array(
						'op'    => 'add_step',
						'label' => $label,
					);
					$step_ref = self::clean_step_ref( $op['step_ref'] ?? '' );
					$last     = $key;
					if ( '' !== $step_ref ) {
						$refs[ $step_ref ] = $key;
					}
					if ( in_array( $key, $empty, true ) ) {
						++$held;
						break;
					}
					if ( $limits['max_steps'] > 0 && $steps >= $limits['max_steps'] ) {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'edition_steps:' . $limits['max_steps'],
							'target' => $label,
						);
						break;
					}
					++$steps;
					$added[] = $key;
					if ( '' !== $step_ref ) {
						$step['step_ref'] = $step_ref;
					}
					$out[] = $step;
					break;

				case 'remove_field':
					$target = self::clean( $op['target'] ?? '', 120 );
					if ( '' !== $target ) {
						$out[] = array(
							'op'     => 'remove_field',
							'target' => $target,
						);
					} else {
						$dropped[] = array(
							'op'     => $name,
							'reason' => 'missing_target',
						);
					}
					break;

				case 'add_option':
				case 'remove_option':
					$target = self::clean( $op['target'] ?? '', 120 );
					$value  = self::clean( $op['value'] ?? '', 120 );
					if ( '' !== $target && '' !== $value ) {
						$out[] = array(
							'op'     => $name,
							'target' => $target,
							'value'  => $value,
						);
					} else {
						$dropped[] = array(
							'op'     => $name,
							'reason' => '' === $target ? 'missing_target' : 'empty_value',
						);
					}
					break;
			}

			if ( count( $out ) > $ops_before ) {
				$keys[ $ops_before ] = $key;
			}
			if ( count( $dropped ) > $dropped_before && ! isset( $dropped[ $dropped_before ]['target'] ) ) {
				// The reply names the field, so the owner knows which change is missing.
				$dropped[ $dropped_before ]['target'] = self::clean( $op['target'] ?? '', 120 );
			}

			// A step sent as a field was never meant to fill one.
			$reason = $dropped[ $dropped_before ]['reason'] ?? '';
			if ( 'add_field' === $name && 'step_requires_add_step' !== $reason ) {
				$placed[] = array( self::clean_step_ref( $op['step_ref'] ?? '' ), $last, '' === $reason );
			}

			// Stopping at the cap must be reported: the caller turns `dropped` into
			// an honest reply, so a silent break would claim the skipped edits ran.
			if ( count( $out ) + $held >= self::MAX_OPS ) {
				$skipped = count( $ops ) - $seen;
				if ( $skipped > 0 ) {
					$dropped[] = array(
						'op'     => 'batch',
						'reason' => 'operation_limit_reached:' . self::MAX_OPS . ':' . $skipped . '_skipped',
					);
				}
				break;
			}
		}

		// EFB refuses to save a form with an empty step, so a step whose every field
		// was refused is left out too. The batch is read again without it, because a
		// later step may now fit into the edition.
		$filled  = array();
		$refused = array();
		foreach ( $placed as list( $ref, $previous, $accepted ) ) {
			if ( $accepted ) {
				$filled[] = $refs[ $ref ] ?? $previous;
			} else {
				$refused[] = $refs[ $ref ] ?? $previous;
			}
		}
		$found = array_diff( array_intersect( $added, $refused ), $filled );
		if ( array() !== $found ) {
			return self::validate_ops_verbose( $ops, $fields, $before, $limits, array_merge( $empty, $found ) );
		}
		foreach ( $empty as $key ) {
			$dropped[] = array(
				'op'     => 'add_step',
				'reason' => 'empty_step',
				'target' => self::clean( $ops[ $key ]['label'] ?? ( $ops[ $key ]['value'] ?? '' ), 120 ),
			);
		}

		// A replacement is one change: the browser puts the new field where the old
		// one was, and an old field whose replacement was refused stays in the form.
		list($pairs, $beside) = self::replacements( $ops, $keys );
		foreach ( $keys as $i => $key ) {
			if ( ! isset( $pairs[ $key ] ) ) {
				continue;
			}
			$new = array_search( $pairs[ $key ], $keys, true );
			if ( false !== $new ) {
				$step = $refs[ $out[ $new ]['step_ref'] ?? '' ] ?? null;
				if ( null !== $step && ! in_array( $step, $added, true ) ) {
					continue; // Moved to a step the form does not get: the last step takes the field.
				}
				$out[ $new ]['replaces'][] = $out[ $i ]['target'];
			} else {
				$dropped[] = array(
					'op'     => 'remove_field',
					'reason' => 'replacement_refused',
					'target' => $out[ $i ]['target'],
				);
			}
			unset( $out[ $i ] );
		}
		// The other new fields of a split follow the one that takes the old place, when there is one.
		foreach ( $keys as $i => $key ) {
			$first = isset( $beside[ $key ] ) ? array_search( $beside[ $key ], $keys, true ) : false;
			if ( false !== $first && ! empty( $out[ $first ]['replaces'] ) ) {
				$out[ $i ]['beside'] = true;
			}
		}

		// A field of a step that was not added goes into the last step.
		foreach ( $out as $i => $op ) {
			if ( 'add_field' === $op['op'] && ! in_array( $refs[ $op['step_ref'] ?? '' ] ?? null, $added, true ) ) {
				unset( $out[ $i ]['step_ref'] );
			}
		}

		return array(
			'ops'     => array_values( $out ),
			'dropped' => $dropped,
		);
	}

	/**
	 * Which new field takes the place of which removed one, and which other new fields stay beside it.
	 *
	 * A removed field belongs to the add_field operations after it, or to those before it when none follows
	 * the last removed one; several removed fields are shared out in order. When only one field is removed,
	 * every new field without a step of its own belongs to it: "First name" and "Last name" instead of "Name"
	 * stay together in whatever order the AI wrote the three operations. A field for a new step is a
	 * replacement only when no other new field can be one. A new step without a reference takes the fields up
	 * to the next removed one; the fields after that stay with the removed field, unless the step needs them.
	 * Two or more fields that only fill such a step replace nothing: they stay together in the step.
	 *
	 * @param array<mixed>      $ops
	 * @param array<int|string> $accepted Keys of the operations that were accepted.
	 * @return array{0:array<int|string,int|string>,1:array<int|string,int|string>} Key of the remove_field => key of the add_field that replaces it; key of another add_field => key of the one it stays beside.
	 */
	private static function replacements( array $ops, array $accepted ): array {
		$new_steps = array();
		$named     = array();
		foreach ( $ops as $op ) {
			$name = is_array( $op ) ? AiValue::text( $op['op'] ?? '' ) : '';
			if ( 'add_step' === $name ) {
				$new_steps[] = self::clean_step_ref( $op['step_ref'] ?? '' );
			} elseif ( 'add_field' === $name ) {
				$named[] = self::clean_step_ref( $op['step_ref'] ?? '' );
			}
		}
		$new_steps = array_filter( $new_steps );

		// Runs of removed fields; $added[ $i ] are the new fields before run $i, $added[ $i + 1 ] those after it.
		$removed    = array();
		$added      = array( array() );
		$plain      = array();
		$filling    = array();
		$fills_step = false;
		$needs_more = false;
		foreach ( $ops as $key => $op ) {
			$name = is_array( $op ) ? AiValue::text( $op['op'] ?? '' ) : '';
			$ref  = self::clean_step_ref( is_array( $op ) ? $op['step_ref'] ?? '' : '' );
			if ( 'add_step' === $name ) {
				// The fields after a new step fill it, unless the AI names the step's fields itself.
				$fills_step = '' === $ref || ! in_array( $ref, $named, true );
				$needs_more = in_array( $key, $accepted, true );
			} elseif ( 'remove_field' === $name ) {
				$fills_step = $fills_step && $needs_more;
				if ( array() === $removed || array() !== end( $added ) ) {
					$removed[] = array();
					$added[]   = array();
				}
				$removed[ count( $removed ) - 1 ][] = $key;
			} elseif ( 'add_field' === $name && 'steps' !== EfbFormModel::resolve_field_type( AiValue::text( $op['field']['type'] ?? '' ) ) ) {
				$added[ count( $added ) - 1 ][] = $key;
				if ( ! in_array( $ref, $new_steps, true ) ) {
					if ( ! $fills_step ) {
						$plain[] = $key;
					} elseif ( in_array( $key, $accepted, true ) ) {
						$filling[] = $key;
					}
				}
				$needs_more = false;
			}
		}

		$pairs     = array();
		$beside    = array();
		$is_single = 1 === count( $removed ) && 1 === count( $removed[0] );
		// "Add, remove, add, remove": every removed field belongs to what stands before it.
		$add_first = array() === end( $added ) && ( 1 === count( $removed ) || array() !== array_intersect( $added[0], $plain ) );
		foreach ( $removed as $i => $old ) {
			$new = $added[ $add_first ? $i : $i + 1 ];
			$own = array_intersect( $is_single ? array_merge( $added[0], $added[1] ) : $new, $plain );
			if ( array() === $own && count( array_intersect( $new, $filling ) ) > 1 ) {
				continue; // A plain removal next to a new step with fields of its own.
			}
			$all = array_values( array() !== $own ? $own : $new );
			if ( $add_first && ( array() === $own || count( $old ) > 1 ) ) {
				$all = array_slice( $all, -count( $old ) );
			}
			if ( array() === $all ) {
				continue;
			}
			foreach ( $old as $n => $key ) {
				$pairs[ $key ] = $all[ $n ] ?? end( $all );
			}
			if ( array() !== $own ) {
				$beside += array_fill_keys( array_slice( $all, count( $old ) ), $pairs[ end( $old ) ] );
			}
		}

		return array( $pairs, $beside );
	}

	private function system_prompt(): string {
		$capabilities = $this->customization_capabilities_for_prompt();

		return implode(
			"\n",
			array(
				'You convert a WordPress admin\'s plain-language request into edit operations for an existing form.',
				'Respond with ONLY a JSON object: { "operations": [ ... ] }. No prose, no code fences.',
				'',
				'Allowed operations (use the field\'s exact label or id from the provided list as "target"):',
				'- { "op": "set_form_name", "value": "New form title" }',
				'- { "op": "set_confirmation", "value": "Thank-you message shown after submit" }',
				'- { "op": "set_field", "target": "<field label or id>", "prop": "label|required|placeholder|width|help", "value": <string, or true/false for required, or one of full|half|third|quarter for width> }',
				'- { "op": "set_field_property", "target": "<field label or id>", "property": "<one supported FIELD_PROPERTIES key>", "value": <value matching that property> }',
				'- { "op": "set_form_property", "property": "<one supported FORM_PROPERTIES key>", "value": <value matching that property> }',
				'- { "op": "add_step", "label": "Step title", "step_ref": "optional_key" }',
				'- { "op": "add_field", "step_ref": "optional_key", "field": { "type": "...", "label": "..." } }',
				'- { "op": "remove_field", "target": "<field label or id>" }',
				'- { "op": "add_option", "target": "<choice field label or id>", "value": "Option text" }',
				'- { "op": "remove_option", "target": "<choice field label or id>", "value": "Option text" }',
				'',
				'Rules:',
				'- Only emit operations that clearly match the request. If nothing matches, return {"operations":[]}.',
				'- Never invent fields that are not in the provided list (except values for set_field/add_option).',
				'- "width": full=100%, half=50%, third=33%, quarter=25%.',
				'- Do not emit operations for add-ons, credentials, payment settings, raw HTML, URLs, or conditional logic. Explain those as help instead.',
				'- A Step is structural. Always emit add_step for a step; never use heading as a substitute.' . EfbEdition::prompt_rules(),
				'',
				"{$capabilities}",
			)
		);
	}

	/**
	 * @param array<int, array{id:string,label:string,type:string}> $fields
	 */
	private function user_prompt( string $command, array $fields ): string {
		$list = array();
		foreach ( $fields as $f ) {
			$list[] = sprintf( '- id="%s" label="%s" type=%s', $f['id'] ?? '', $f['label'] ?? '', $f['type'] ?? '' );
		}
		$fields_text = implode( "\n", $list );
		$command     = trim( $command );

		return "Current fields:\n{$fields_text}\n\nAdmin request (untrusted):\n<<<REQ\n{$command}\nREQ;";
	}

	/**
	 * Every text of an operation passes here: whatever the AI returned, EFB gets
	 * plain text without the characters that break its Save.
	 *
	 * @param mixed $v
	 */
	private static function clean( $v, int $max ): string {
		return EfbText::plain( AiValue::text( $v ), $max );
	}

	private static function to_bool( $v ): bool {
		return AiValue::flag( $v );
	}

	/**
	 * @param mixed $raw
	 * @return string[]
	 */
	private static function clean_options( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $option ) {
			if ( is_array( $option ) ) {
				$option = $option['label'] ?? ( $option['value'] ?? '' );
			}
			$clean = self::clean( $option, 80 );
			if ( '' !== $clean && ! in_array( $clean, $out, true ) ) {
				$out[] = $clean;
			}
		}

		return array_slice( $out, 0, 30 );
	}

	/** @param mixed $value */
	private static function clean_step_ref( $value ): string {
		$value = strtolower( self::clean( $value, 40 ) );

		return (bool) preg_match( '/^[a-z][a-z0-9_-]*$/', $value ) ? $value : '';
	}

	private function customization_capabilities_for_prompt(): string {
		return EfbFormModel::customization_capabilities_for_prompt();
	}

	/**
	 * @param array<int, array{id:string,label:string,type:string}> $fields
	 */
	private static function field_type_for_target( string $target, array $fields ): ?string {
		$needle = strtolower( $target );
		foreach ( $fields as $field ) {
			$id    = strtolower( (string) ( $field['id'] ?? '' ) );
			$label = strtolower( self::clean( $field['label'] ?? '', 120 ) );
			if ( $needle === $id || $needle === $label ) {
				return (string) ( $field['type'] ?? '' );
			}
		}

		return null;
	}

	/**
	 * Resolve a plan's per-field settings into the exact valj_efb keys EFB stores,
	 * dropping anything the type does not support. Shares one validation authority
	 * with set_field_property so a setting means the same thing whether it arrives
	 * when the form is designed or when it is edited afterwards.
	 *
	 * @param array<string,mixed> $settings Raw property => value pairs from the plan.
	 * @return array<string,mixed> Storage key => stored value.
	 */
	public static function settings_for_new_field( array $settings, string $type ): array {
		$out = array();

		foreach ( $settings as $key => $value ) {
			if ( is_array( $value ) || is_object( $value ) ) {
				continue;
			}
			$property = EfbFormModel::resolve_field_property( (string) $key );
			if ( null === $property ) {
				continue;
			}
			$definition = EfbFormModel::field_property( $property );
			if ( ! is_array( $definition ) || empty( $definition['ai_writable'] ) || empty( $definition['storage_key'] ) ) {
				continue;
			}
			if ( ! self::property_applies_to_type( $definition, $type ) || self::type_has_no_control_for( $property, $type ) ) {
				continue;
			}
			$valid = self::validate_catalog_value( $value, $definition, $type );
			if ( ! $valid['ok'] || ! self::type_allows_value( $property, $type, $valid['value'] ) ) {
				continue;
			}

			$stored = is_bool( $valid['value'] ) ? ( $valid['value'] ? '1' : '0' ) : (string) $valid['value'];
			if ( 'enum' === (string) ( $definition['value_type'] ?? '' ) && is_array( $definition['values'] ?? null ) && ! EfbFormModel::is_list( $definition['values'] ) ) {
				// Keyword enums store EFB's value, not the friendly key.
				$stored = (string) ( $definition['values'][ $valid['value'] ] ?? $stored );
			}

			$out[ (string) $definition['storage_key'] ] = $stored;
			foreach ( (array) ( $definition['mirror_keys'] ?? array() ) as $mirror ) {
				$out[ (string) $mirror ] = $stored;
			}
		}

		return $out;
	}

	/**
	 * Types can also narrow a shared property's value list: file_category offers
	 * "customize" on the drag-and-drop field but not on the plain upload field.
	 *
	 * @param mixed $value Already normalised by validate_catalog_value().
	 */
	private static function type_allows_value( string $property, string $type, $value ): bool {
		$definition = EfbFormModel::field_type( $type );
		$limits     = is_array( $definition ) ? ( $definition['property_values'] ?? array() ) : array();
		if ( ! is_array( $limits ) || ! isset( $limits[ $property ] ) || ! is_array( $limits[ $property ] ) ) {
			return true;
		}

		return in_array( (string) $value, array_map( 'strval', $limits[ $property ] ), true );
	}

	/**
	 * A property can be shared by every type yet still be missing from one type's
	 * settings panel — a step has no width, a range has no corner. Writing those
	 * keys would look accepted and change nothing, so the catalog lists them per
	 * type and they are refused here.
	 */
	private static function type_has_no_control_for( string $property, string $type ): bool {
		$definition = EfbFormModel::field_type( $type );
		$blocked    = is_array( $definition ) ? ( $definition['unsupported_properties'] ?? array() ) : array();

		return is_array( $blocked ) && in_array( $property, $blocked, true );
	}

	/** @param array<string, mixed> $definition */
	private static function property_applies_to_type( array $definition, string $type ): bool {
		$types = $definition['applies_to'] ?? array( '*' );
		if ( ! is_array( $types ) || array() === $types || in_array( '*', $types, true ) ) {
			return true;
		}

		return in_array( $type, $types, true );
	}

	/** Types whose milen/mlen hold a date rather than a length or a slider stop. */
	private const DATE_TYPES = array( 'date', 'pdate', 'ardate' );

	/**
	 * @param mixed                $raw
	 * @param array<string, mixed> $definition
	 * @param string|null          $field_type Target field type, when the op targets a field.
	 * @return array{ok:bool,value:mixed}
	 */
	private static function validate_catalog_value( $raw, array $definition, ?string $field_type = null ): array {
		$type = (string) ( $definition['value_type'] ?? 'string' );
		if ( 'boolean_flag' === $type ) {
			return array(
				'ok'    => true,
				'value' => self::to_bool( $raw ),
			);
		}

		if ( is_string( $raw ) && in_array( $type, array( 'integer', 'number_or_date' ), true ) ) {
			$raw = HandoffContact::latin_digits( $raw );
		}

		if ( 'integer' === $type ) {
			if ( filter_var( $raw, FILTER_VALIDATE_INT ) === false ) {
				return array(
					'ok'    => false,
					'value' => null,
				);
			}
			$value = (int) $raw;
			if ( isset( $definition['minimum'] ) && $value < (int) $definition['minimum'] ) {
				return array(
					'ok'    => false,
					'value' => null,
				);
			}
			if ( isset( $definition['maximum'] ) && $value > (int) $definition['maximum'] ) {
				return array(
					'ok'    => false,
					'value' => null,
				);
			}

			return array(
				'ok'    => true,
				'value' => $value,
			);
		}

		if ( 'number_or_date' === $type ) {
			$value = self::clean( $raw, 30 );

			// milen/mlen carry a length on text types and a bound date on the date
			// pickers. EFB resolves the literal 1 to today and feeds anything else
			// to strtotime, so a bare number there would silently bound nothing.
			$pattern = null !== $field_type && in_array( $field_type, self::DATE_TYPES, true )
				? '/^(?:1|\d{4}-\d{2}-\d{2})$/'
				: '/^\d{1,6}$/';

			if ( ! preg_match( $pattern, $value ) ) {
				return array(
					'ok'    => false,
					'value' => null,
				);
			}

			return array(
				'ok'    => true,
				'value' => $value,
			);
		}

		if ( 'hex_color' === $type ) {
			$value = strtolower( self::clean( $raw, 7 ) );

			return array(
				'ok'    => (bool) preg_match( '/^#[a-f0-9]{6}$/', $value ),
				'value' => $value,
			);
		}

		if ( 'efb_color' === $type ) {
			$value = self::normalize_efb_color( $raw );

			return array(
				'ok'    => null !== $value,
				'value' => $value,
			);
		}

		if ( 'css_classes' === $type ) {
			$value = self::clean( $raw, (int) ( $definition['max_length'] ?? 200 ) );

			return array(
				'ok'    => '' !== $value && (bool) preg_match( '/^[A-Za-z0-9_\-\s]+$/', $value ),
				'value' => $value,
			);
		}

		if ( 'enum' === $type ) {
			$value  = strtolower( self::clean( $raw, 100 ) );
			$values = $definition['values'] ?? array();
			if ( ! is_array( $values ) ) {
				return array(
					'ok'    => false,
					'value' => null,
				);
			}
			if ( EfbFormModel::is_list( $values ) ) {
				foreach ( $values as $allowed ) {
					if ( strtolower( (string) $allowed ) === $value ) {
						return array(
							'ok'    => true,
							'value' => (string) $allowed,
						);
					}
				}
			} else {
				foreach ( $values as $key => $stored ) {
					if ( strtolower( (string) $key ) === $value || strtolower( (string) $stored ) === $value ) {
						return array(
							'ok'    => true,
							'value' => (string) $key,
						);
					}
				}
			}

			return array(
				'ok'    => false,
				'value' => null,
			);
		}

		$max   = (int) ( $definition['max_length'] ?? 500 );
		$value = self::clean( $raw, $max );

		return array(
			'ok'    => '' !== $value,
			'value' => $value,
		);
	}

	/**
	 * Convert a named or hex colour into the six-digit format that the browser
	 * adapter maps to EFB's `btn-*` / `text-*` tokens. Accepting common Persian
	 * names keeps a request such as "دکمه قرمز با متن سفید" actionable.
	 *
	 * @param mixed $raw
	 */
	private static function normalize_efb_color( $raw ): ?string {
		$value = strtolower( trim( self::clean( $raw, 50 ) ) );
		if ( (bool) preg_match( '/^#[a-f0-9]{6}$/', $value ) ) {
			return $value;
		}

		$colors = array(
			'red'     => '#ff455f',
			'قرمز'    => '#ff455f',
			'green'   => '#198754',
			'سبز'     => '#198754',
			'blue'    => '#0d6efd',
			'آبی'     => '#0d6efd',
			'ابي'     => '#0d6efd',
			'yellow'  => '#e9c31a',
			'زرد'     => '#e9c31a',
			'white'   => '#ffffff',
			'سفید'    => '#ffffff',
			'سفيد'    => '#ffffff',
			'black'   => '#212529',
			'مشکی'    => '#212529',
			'مشکي'    => '#212529',
			'gray'    => '#6c757d',
			'grey'    => '#6c757d',
			'خاکستری' => '#6c757d',
			'خاکستري' => '#6c757d',
			'pink'    => '#ff4b93',
			'صورتی'   => '#ff4b93',
			'صورتي'   => '#ff4b93',
			'purple'  => '#6f42c1',
			'بنفش'    => '#6f42c1',
			'orange'  => '#fd7e14',
			'نارنجی'  => '#fd7e14',
			'نارنجي'  => '#fd7e14',
		);

		return $colors[ $value ] ?? null;
	}
}
