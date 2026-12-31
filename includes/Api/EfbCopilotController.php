<?php
declare(strict_types=1);

namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\ConnectorRegistry;
use WSAISA\Core\Plugin;
use WSAISA\Efb\EfbChatSkill;
use WSAISA\Efb\EfbCustomizeSkill;
use WSAISA\Efb\EfbEdition;
use WSAISA\Efb\EfbFormConverter;
use WSAISA\Efb\EfbFormModel;
use WSAISA\Efb\EfbFormSkill;
use WSAISA\Efb\EfbKnowledge;
use WSAISA\Efb\EfbText;
use WSAISA\Execution\ActionStore;
use WSAISA\Logging\Logger;
use WSAISA\Providers\ProviderException;
use WSAISA\Providers\ProviderManager;
use WSAISA\Security\PlainText;
use WSAISA\Skills\AiValue;
use WSAISA\Skills\FormPlanValidator;
use WP_REST_Request;
use WP_REST_Response;

/**
 * REST endpoints for the Easy Form Builder Assistant (floating button on EFB pages).
 * plan: prompt -> validated EFB plan + preview. create: approve -> real EFB form.
 */
final class EfbCopilotController {

	private ProviderManager $providers;
	private ActionStore $store;
	private Logger $logger;

	public function __construct() {
		$this->providers = new ProviderManager();
		$this->store     = new ActionStore();
		$this->logger    = new Logger();
	}

	public function plan( WP_REST_Request $request ): WP_REST_Response {
		$prompt = trim( (string) $request->get_param( 'prompt' ) );

		if ( '' === $prompt ) {
			return $this->respond( array( 'message' => __( 'Please describe the form you want.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'empty_prompt' );
		}
		if ( mb_strlen( $prompt ) > 2000 ) {
			return $this->respond( array( 'message' => __( 'Your request is too long.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'prompt_too_long' );
		}
		if ( ! $this->providers->is_configured() ) {
			return $this->respond(
				array( 'message' => $this->providers->missing_message() ),
				false,
				400,
				'provider_not_configured'
			);
		}

		$connector = $this->registry()->get( 'easy_form_builder' );
		if ( null === $connector || ! $connector->is_available() ) {
			return $this->respond( array( 'message' => __( 'Easy Form Builder is not active.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'connector_not_available' );
		}

		try {
			$result = ( new EfbFormSkill( $this->providers->make() ) )->plan( $prompt );
		} catch ( ProviderException $e ) {
			$this->logger->error( 'efb.plan.provider_error', $e->getMessage(), array( 'code' => $e->error_code() ) );

			return $this->respond( array( 'message' => $e->user_message() ), false, $e->status_code(), $e->error_code() );
		}

		if ( ! $result->ok ) {
			return $this->respond(
				array(
					'message' => __( 'The form plan was not safe or complete.', 'whitestudio-ai-site-assistant' ),
					'errors'  => $result->errors,
				),
				false,
				422,
				'validation_failed'
			);
		}

		$fitted = EfbEdition::fit_plan( $result->plan );
		if ( ! $fitted['usable'] ) {
			return $this->respond( array( 'message' => implode( ' ', $fitted['notes'] ) ), false, 422, 'edition_not_supported' );
		}

		$plan      = $fitted['plan'];
		$action_id = $this->store->create( $plan, 'easy_form_builder' );
		$this->logger->info(
			'efb.plan.created',
			'EFB form plan generated.',
			array(
				'title' => $plan['title'],
			)
		);

		$payload = array(
			'action_id'  => $action_id,
			'expires_at' => time() + ActionStore::ttl(),
			'preview'    => $this->build_preview( $plan, $connector->get_name() ),
		);
		if ( array() !== $fitted['notes'] ) {
			$payload['errors'] = $fitted['notes'];
		}

		return $this->respond( $payload, true );
	}

	public function create( WP_REST_Request $request ): WP_REST_Response {
		$action_id = sanitize_text_field( (string) $request->get_param( 'action_id' ) );
		if ( '' === $action_id ) {
			return $this->respond( array( 'message' => __( 'Missing action reference.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'invalid_payload' );
		}

		$claim = $this->store->claim( $action_id, get_current_user_id(), 'easy_form_builder' );
		if ( 'missing' === $claim['status'] ) {
			return $this->respond( array( 'message' => __( 'This proposal has expired. Please generate the form again.', 'whitestudio-ai-site-assistant' ) ), false, 422, 'action_expired' );
		}
		if ( 'forbidden' === $claim['status'] ) {
			return $this->respond( array( 'message' => __( 'You are not allowed to approve this action.', 'whitestudio-ai-site-assistant' ) ), false, 403, 'permission_denied' );
		}
		if ( 'already_claimed' === $claim['status'] ) {
			return $this->respond( array( 'message' => __( 'This proposal is already being processed or has already been used.', 'whitestudio-ai-site-assistant' ) ), false, 422, 'action_already_processed' );
		}
		if ( 'wrong_connector' === $claim['status'] ) {
			return $this->respond( array( 'message' => __( 'This approval does not belong to Easy Form Builder.', 'whitestudio-ai-site-assistant' ) ), false, 422, 'invalid_action' );
		}
		$record    = (array) ( $claim['record'] ?? array() );
		$connector = $this->registry()->get( 'easy_form_builder' );
		if ( null === $connector || ! $connector->is_available() ) {
			return $this->respond( array( 'message' => __( 'Easy Form Builder is not active.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'connector_not_available' );
		}

		$plan   = (array) $record['plan'];
		$errors = $connector->validate_action( $plan );
		if ( array() !== $errors ) {
			return $this->respond( array( 'message' => implode( ' ', $errors ) ), false, 422, 'invalid_payload' );
		}

		$result = $connector->execute_action( $plan );
		if ( ( $result['status'] ?? '' ) !== 'success' ) {
			$this->logger->error( 'efb.create.failed', (string) ( $result['message'] ?? 'failed' ), array( 'code' => $result['code'] ?? 'execution_failed' ) );

			return $this->respond( array( 'message' => $result['message'] ?? __( 'Creation failed.', 'whitestudio-ai-site-assistant' ) ), false, 422, (string) ( $result['code'] ?? 'execution_failed' ) );
		}

		$this->logger->info(
			'efb.create.executed',
			'EFB form created.',
			array(
				'form_id' => $result['form_id'] ?? null,
				'title'   => $plan['title'] ?? '',
			)
		);

		return $this->respond(
			array(
				'result' => array(
					'connector' => $result['connector'] ?? '',
					'form_id'   => $result['form_id'] ?? 0,
					'edit_url'  => $result['edit_url'] ?? '',
					'shortcode' => $result['shortcode'] ?? '',
					'warnings'  => (array) ( $result['warnings'] ?? array() ),
				),
			),
			true
		);
	}

	/**
	 * Unified conversational endpoint (ChatGPT-style single thread). Decides intent
	 * and returns a typed response: message | preview | ops | help.
	 */
	public function chat( WP_REST_Request $request ): WP_REST_Response {
		$trace_id = $this->trace_id( $request->get_param( 'trace_id' ) );
		$message  = trim( (string) $request->get_param( 'message' ) );
		if ( '' === $message ) {
			return $this->respond(
				array(
					'type'  => 'message',
					'reply' => __( 'Tell me what form you need, ask me to change the open form, or ask how to do something.', 'whitestudio-ai-site-assistant' ),
				),
				true
			);
		}
		if ( mb_strlen( $message ) > 2000 ) {
			return $this->respond(
				array(
					'type'  => 'message',
					'reply' => __( 'That message is a bit long — please shorten it.', 'whitestudio-ai-site-assistant' ),
				),
				true
			);
		}
		if ( ! $this->providers->is_configured() ) {
			return $this->respond(
				array(
					'type'  => 'message',
					'reply' => $this->providers->missing_message(),
				),
				false,
				400,
				'provider_not_configured'
			);
		}

		$has_form = (bool) $request->get_param( 'has_form' );
		$fields   = $this->clean_fields( (array) $request->get_param( 'fields' ) );
		$steps    = $this->clean_steps( (array) $request->get_param( 'steps' ) );
		$history  = $this->clean_history( (array) $request->get_param( 'history' ) );
		$selected = $this->selected_field( $request->get_param( 'selected_field' ), $fields );
		$this->logger->info(
			'efb.chat.received',
			'Chat request received.',
			array(
				'trace_id'      => $trace_id,
				'message'       => mb_substr( $message, 0, 200 ),
				'has_form'      => $has_form,
				'field_count'   => count( $fields ),
				'step_count'    => count( $steps ),
				'history_count' => count( $history ),
				'selected_id'   => null !== $selected ? $selected['id'] : '',
			)
		);

		try {
			$raw = ( new EfbChatSkill( $this->providers->make() ) )->respond( $message, $history, $has_form, $fields, $steps, $selected );
		} catch ( ProviderException $e ) {
			$this->logger->error(
				'efb.chat.provider_error',
				$e->getMessage(),
				array(
					'trace_id' => $trace_id,
					'code'     => $e->error_code(),
					'message'  => mb_substr( $message, 0, 200 ),
				)
			);

			return $this->respond(
				array(
					'type'  => 'message',
					'reply' => $e->user_message(),
				),
				false,
				$e->status_code(),
				$e->error_code()
			);
		}

		$reply  = trim( AiValue::text( $raw['reply'] ?? '' ) );
		$action = AiValue::text( $raw['action'] ?? 'chat' );

		// Trace every turn: what the user asked, what the AI decided, raw op names.
		$raw_ops        = EfbCustomizeSkill::ops_list( $raw['operations'] ?? null );
		$normalized_ops = $this->normalize_structural_ops( $raw_ops, $message );
		$this->logger->info(
			'efb.chat.turn',
			'Chat turn decided.',
			array(
				'trace_id'       => $trace_id,
				'message'        => mb_substr( $message, 0, 200 ),
				'action'         => $action,
				'has_form'       => $has_form,
				'fields'         => count( $fields ),
				'raw_ops'        => array_map(
					static fn ( $o ) => is_array( $o ) ? AiValue::text( $o['op'] ?? '?' ) : '?',
					$raw_ops
				),
				'normalized_ops' => array_map(
					static fn ( $o ) => is_array( $o ) ? AiValue::text( $o['op'] ?? '?' ) : '?',
					$normalized_ops
				),
			)
		);

		if ( 'answer_help' === $action ) {
			$topic  = trim( AiValue::text( $raw['help_topic'] ?? '' ) );
			$result = EfbKnowledge::answer( '' !== $topic ? $topic : $message );
			if ( empty( $result['ok'] ) ) {
				return $this->respond(
					array(
						'type'        => 'help',
						'reply'       => '' !== $reply ? $reply : __( 'Here are topics I can walk you through:', 'whitestudio-ai-site-assistant' ),
						'suggestions' => $result['suggestions'] ?? array(),
					),
					true
				);
			}
			return $this->respond(
				array(
					'type'   => 'help',
					'reply'  => $reply,
					'title'  => $result['title'] ?? '',
					'answer' => $result['answer'] ?? '',
				),
				true
			);
		}

		if ( 'customize' === $action ) {
			$verbose = EfbCustomizeSkill::validate_ops_verbose( $normalized_ops, $fields, count( $steps ) );
			$ops     = $verbose['ops'];
			$dropped = $verbose['dropped'];

			if ( array() !== $dropped ) {
				$this->logger->error(
					'efb.chat.ops_dropped',
					'Some operations were rejected by validation.',
					array(
						'trace_id' => $trace_id,
						'dropped'  => $dropped,
						'message'  => mb_substr( $message, 0, 200 ),
					)
				);
			}

			$notes = $this->customize_notes( $dropped );

			if ( array() === $ops ) {
				// Never pretend success: the AI's reply may already say "Done".
				array_unshift( $notes, __( 'Nothing in the form was changed.', 'whitestudio-ai-site-assistant' ) );
				if ( str_starts_with( (string) ( $dropped[0]['reason'] ?? '' ), 'edition_' ) || in_array( 'replacement_refused', array_column( $dropped, 'reason' ), true ) ) {
					$reply = (string) array_shift( $notes );
				}
				return $this->respond(
					array(
						'type'   => 'message',
						'reply'  => '' !== $reply ? $reply : __( 'I could not turn that into a change. Try e.g. "add a mobile field" or "make Email required".', 'whitestudio-ai-site-assistant' ),
						'errors' => $notes,
					),
					true
				);
			}

			$ops = $this->bind_new_step_references( $ops );
			$ops = $this->expand_add_fields( $ops, $fields );

			$this->logger->info(
				'efb.chat.customize',
				'Customize ops ready.',
				array(
					'trace_id' => $trace_id,
					'ops'      => $ops,
				)
			);

			// A partly-applied batch must say so rather than answering a plain "Done".
			$payload = array(
				'type'       => 'ops',
				'reply'      => '' !== $reply ? $reply : __( 'Done — applying your change.', 'whitestudio-ai-site-assistant' ),
				'operations' => $ops,
			);
			if ( array() !== $notes ) {
				$payload['errors'] = $notes;
			}

			return $this->respond( $payload, true );
		}

		if ( 'create_form' === $action && is_array( $raw['form'] ?? null ) ) {
			$validator = $this->efb_validator();
			$result    = $validator->validate( EfbText::structure( $raw['form'] ) );
			if ( ! $result->ok ) {
				return $this->respond(
					array(
						'type'   => 'message',
						'reply'  => '' !== $reply ? $reply : __( 'I could not build a safe form from that. Could you add a bit more detail?', 'whitestudio-ai-site-assistant' ),
						'errors' => $result->errors,
					),
					true
				);
			}
			$fitted = EfbEdition::fit_plan( $result->plan );
			if ( ! $fitted['usable'] ) {
				return $this->respond(
					array(
						'type'  => 'message',
						'reply' => implode( ' ', $fitted['notes'] ),
					),
					true
				);
			}
			$plan      = $fitted['plan'];
			$connector = $this->registry()->get( 'easy_form_builder' );
			$name      = ( null !== $connector ) ? $connector->get_name() : 'Easy Form Builder';
			$action_id = $this->store->create( $plan, 'easy_form_builder' );
			$this->logger->info(
				'efb.chat.plan',
				'Form planned via chat.',
				array(
					'trace_id' => $trace_id,
					'title'    => $plan['title'],
				)
			);

			$payload = array(
				'type'      => 'preview',
				'reply'     => '' !== $reply ? $reply : __( 'Here is the form I designed — review it and approve to create it.', 'whitestudio-ai-site-assistant' ),
				'action_id' => $action_id,
				'preview'   => $this->build_preview( $plan, $name ),
			);
			if ( array() !== $fitted['notes'] ) {
				$payload['errors'] = $fitted['notes'];
			}

			return $this->respond( $payload, true );
		}

		// ask / chat / fallback.
		return $this->respond(
			array(
				'type'  => 'message',
				'reply' => '' !== $reply ? $reply : __( 'How can I help with your form?', 'whitestudio-ai-site-assistant' ),
			),
			true
		);
	}

	/**
	 * Server-side expansion of add_field ops: build the full EFB field (+ option)
	 * items from the model templates, so the browser only splices them in.
	 *
	 * @param array<int, array<string, mixed>>                      $ops
	 * @param array<int, array{id:string,label:string,type:string}> $fields
	 * @return array<int, array<string, mixed>>
	 */
	private function expand_add_fields( array $ops, array $fields ): array {
		$existing  = array_map( static fn ( $f ) => (string) $f['id'], $fields );
		$converter = new EfbFormConverter();

		foreach ( $ops as &$op ) {
			if ( 'add_field' === ( $op['op'] ?? '' ) && is_array( $op['field'] ?? null ) ) {
				$items       = $converter->build_field( $op['field'], $existing );
				$op['items'] = $items;
				foreach ( $items as $item ) {
					$existing[] = (string) ( $item['id_'] ?? '' );
				}
			} elseif ( 'add_step' === ( $op['op'] ?? '' ) ) {
				$op['item'] = $converter->build_step( (string) ( $op['label'] ?? 'Step' ) );
			}
		}
		unset( $op );

		return $ops;
	}

	/**
	 * Receive a client-side apply report so the Logs page shows the full story:
	 * which operations were applied in the browser and which failed.
	 */
	public function client_log( WP_REST_Request $request ): WP_REST_Response {
		$event               = sanitize_key( (string) $request->get_param( 'event' ) );
		$msg                 = sanitize_text_field( mb_substr( (string) $request->get_param( 'message' ), 0, 300 ) );
		$context             = $this->clean_trace_context( $request->get_param( 'context' ) );
		$context['trace_id'] = $this->trace_id( $request->get_param( 'trace_id' ) );

		if ( '' === $event ) {
			return $this->respond( array( 'message' => 'missing event' ), false, 400, 'invalid_payload' );
		}

		$failed = is_array( $context['failed'] ?? null ) ? $context['failed'] : array();
		if ( array() !== $failed ) {
			$this->logger->error( 'efb.client.' . $event, '' !== $msg ? $msg : 'Client reported failures.', $context );
		} else {
			$this->logger->info( 'efb.client.' . $event, '' !== $msg ? $msg : 'Client report.', $context );
		}

		return $this->respond( array(), true );
	}

	private function efb_validator(): FormPlanValidator {
		$limits = EfbFormModel::limits();

		return new FormPlanValidator(
			EfbFormModel::designable_types(),
			EfbFormModel::option_types(),
			EfbFormModel::forbidden_types(),
			EfbFormModel::aliases(),
			(int) ( $limits['max_fields'] ?? 30 )
		);
	}

	/**
	 * Correct a known model failure mode before validation: a request for a real
	 * EFB Step was previously represented as a display Heading. The conversion is
	 * deliberately narrow so an explicit request for a heading remains a heading.
	 *
	 * @param array<int,mixed> $ops
	 * @return array<int,mixed>
	 */
	private function normalize_structural_ops( array $ops, string $message ): array {
		$asks_for_step    = (bool) preg_match( '/(?:\\bstep(?:s)?\\b|گام|مرحله)/iu', $message );
		$asks_for_heading = (bool) preg_match( '/(?:\\bheading\\b|عنوان|سرتیتر)/iu', $message );
		if ( ! $asks_for_step || $asks_for_heading ) {
			return $ops;
		}

		foreach ( $ops as &$op ) {
			if ( ! is_array( $op ) || 'add_field' !== ( $op['op'] ?? '' ) || ! is_array( $op['field'] ?? null ) ) {
				continue;
			}
			$type  = strtolower( trim( AiValue::text( $op['field']['type'] ?? '' ) ) );
			$label = AiValue::text( $op['field']['label'] ?? '' );
			if ( 'heading' === $type && ( '' === $label || (bool) preg_match( '/(?:\\bstep(?:s)?\\b|گام|مرحله)/iu', $label ) ) ) {
				$op = array(
					'op'    => 'add_step',
					'label' => '' !== trim( $label ) ? $label : 'Step',
				);
			}
		}
		unset( $op );

		return $ops;
	}

	/**
	 * Give new steps stable per-response references and attach following fields
	 * when the model omitted the reference. This preserves operation order and
	 * lets the browser place "Address" in the Step just created above it. A field
	 * that replaces another one stays in its place, unless the new Step would stay empty,
	 * and the other fields of a split stay beside it.
	 *
	 * @param array<int,array<string,mixed>> $ops
	 * @return array<int,array<string,mixed>>
	 */
	private function bind_new_step_references( array $ops ): array {
		$active_ref = '';
		$filled     = false;
		$number     = 0;
		foreach ( $ops as $i => &$op ) {
			if ( 'add_step' === ( $op['op'] ?? '' ) ) {
				++$number;
				$ref            = sanitize_key( (string) ( $op['step_ref'] ?? '' ) );
				$active_ref     = '' !== $ref ? $ref : 'new_step_' . $number;
				$op['step_ref'] = $active_ref;
				$filled         = false;
			} elseif ( 'add_field' === ( $op['op'] ?? '' ) && '' !== $active_ref ) {
				if ( empty( $op['step_ref'] ) && empty( $op['beside'] ) && ( empty( $op['replaces'] ) || ( ! $filled && ! self::is_filled_later( array_slice( $ops, $i + 1 ), $active_ref ) ) ) ) {
					$op['step_ref'] = $active_ref;
				}
				$filled = $filled || ( $op['step_ref'] ?? '' ) === $active_ref;
			}
		}
		unset( $op );

		return $ops;
	}

	/**
	 * Whether one of the following operations puts a field into the new step that was added last.
	 *
	 * @param array<int,array<string,mixed>> $ops
	 */
	private static function is_filled_later( array $ops, string $step_ref ): bool {
		$is_last = true;
		foreach ( $ops as $op ) {
			if ( 'add_step' === ( $op['op'] ?? '' ) ) {
				$is_last = false;
			} elseif ( 'add_field' === ( $op['op'] ?? '' )
				&& ( ( $op['step_ref'] ?? '' ) === $step_ref || ( $is_last && empty( $op['step_ref'] ) && empty( $op['replaces'] ) && empty( $op['beside'] ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Turn validation rejections into sentences for the admin. Used whether the
	 * batch was refused outright or only partly applied — either way the reply
	 * has to account for what did not happen.
	 *
	 * @param array<int,array{op:string,reason:string,target?:string}> $dropped
	 * @return string[]
	 */
	private function customize_notes( array $dropped ): array {
		$notes = array();
		foreach ( $dropped as $d ) {
			$reason = (string) ( $d['reason'] ?? '' );
			if ( str_starts_with( $reason, 'unsupported_type:' ) || str_starts_with( $reason, 'forbidden_type:' ) ) {
				/* translators: %s: field type. */
				$notes[] = sprintf( __( 'Field type "%s" is not supported in Easy Form Builder.', 'whitestudio-ai-site-assistant' ), substr( $reason, strpos( $reason, ':' ) + 1 ) );
			} elseif ( str_starts_with( $reason, 'choice_needs_options:' ) ) {
				$notes[] = __( 'A choice field needs at least one option — tell me the options.', 'whitestudio-ai-site-assistant' );
			} elseif ( str_starts_with( $reason, 'recognized_but_not_creatable:' ) ) {
				$type       = substr( $reason, strpos( $reason, ':' ) + 1 );
				$definition = EfbFormModel::field_type( $type );
				/* translators: %s: field name. */
				$notes[] = sprintf( __( 'I can configure a "%s" field but not add one — drag it in from the Easy Form Builder palette, then ask me again.', 'whitestudio-ai-site-assistant' ), (string) ( $definition['label'] ?? $type ) );
			} elseif ( str_starts_with( $reason, 'edition_steps:' ) ) {
				$notes[] = EfbEdition::step_note( (string) ( $d['target'] ?? '' ), (int) substr( $reason, strlen( 'edition_steps:' ) ) );
			} elseif ( 'empty_step' === $reason ) {
				/* translators: %s: step title. */
				$notes[] = sprintf( __( 'The step “%s” was not added: none of its fields could be added, and Easy Form Builder does not save a form with an empty step.', 'whitestudio-ai-site-assistant' ), (string) ( $d['target'] ?? '' ) );
			} elseif ( 'replacement_refused' === $reason ) {
				/* translators: %s: field label. */
				$notes[] = sprintf( __( '“%s” was not removed, because the field that was to replace it could not be added.', 'whitestudio-ai-site-assistant' ), (string) ( $d['target'] ?? '' ) );
			} elseif ( str_starts_with( $reason, 'edition_type:' ) ) {
				$notes[] = EfbEdition::type_note( (string) ( $d['target'] ?? '' ) );
			} elseif ( str_starts_with( $reason, 'edition_property:' ) ) {
				$notes[] = EfbEdition::property_note( substr( $reason, strlen( 'edition_property:' ) ), (string) ( $d['target'] ?? '' ) );
			} elseif ( str_starts_with( $reason, 'operation_limit_reached:' ) ) {
				$parts   = explode( ':', $reason );
				$skipped = (int) ( $parts[2] ?? 0 );
				$notes[] = sprintf(
					/* translators: 1: number of applied operations, 2: number of skipped operations. */
					__( 'I apply up to %1$d changes per message so each batch stays easy to review; %2$d were left for your next message. Ask for them again and I will apply them.', 'whitestudio-ai-site-assistant' ),
					(int) ( $parts[1] ?? 0 ),
					$skipped
				);
			} else {
				$target  = (string) ( $d['target'] ?? '' );
				$text    = $this->rejection_text( (string) strtok( $reason, ':' ) );
				if ( '' !== $target ) {
					/* translators: 1: field label, 2: reason the change was not applied. */
					$notes[] = sprintf( __( 'Not applied to “%1$s”: %2$s', 'whitestudio-ai-site-assistant' ), $target, $text );
				} else {
					/* translators: %s: reason the change was not applied. */
					$notes[] = sprintf( __( 'Not applied: %s', 'whitestudio-ai-site-assistant' ), $text );
				}
			}
		}

		return array_values( array_unique( $notes ) );
	}

	/** The same sentences the browser shows for a change it could not apply. */
	private function rejection_text( string $code ): string {
		switch ( $code ) {
			case 'unknown_target':
				return __( 'the field was not found in this form', 'whitestudio-ai-site-assistant' );
			case 'unknown_prop':
			case 'unknown_property':
			case 'property_not_writable':
				return __( 'that field setting cannot be changed here', 'whitestudio-ai-site-assistant' );
			case 'property_not_available_for_type':
				return __( 'that setting is not available for this field type', 'whitestudio-ai-site-assistant' );
			case 'invalid_property_value':
			case 'invalid_width':
				return __( 'Easy Form Builder does not accept that value', 'whitestudio-ai-site-assistant' );
			case 'empty_value':
			case 'missing_label':
				return __( 'the new text was empty', 'whitestudio-ai-site-assistant' );
			case 'missing_target':
			case 'step_requires_add_step':
			case 'not_an_object':
				return __( 'the operation was malformed', 'whitestudio-ai-site-assistant' );
			case 'unknown_operation':
				return __( 'this change is not supported', 'whitestudio-ai-site-assistant' );
			default:
				return __( 'this change could not be applied', 'whitestudio-ai-site-assistant' );
		}
	}

	/**
	 * @param array<mixed> $raw
	 * @return array<int, array{id:string,label:string,type:string}>
	 */
	private function clean_fields( array $raw ): array {
		$out = array();
		foreach ( $raw as $f ) {
			if ( is_array( $f ) ) {
				$out[] = array(
					'id'    => sanitize_text_field( (string) ( $f['id'] ?? '' ) ),
					'label' => sanitize_text_field( (string) ( $f['label'] ?? '' ) ),
					'type'  => sanitize_text_field( (string) ( $f['type'] ?? '' ) ),
				);
			}
		}

		return $out;
	}

	/**
	 * Resolve client selection against the current, sanitized field catalogue.
	 * The client only supplies an ID; label and type always come from live fields.
	 *
	 * @param mixed                                                    $raw
	 * @param array<int, array{id:string,label:string,type:string}>     $fields
	 * @return array{id:string,label:string,type:string}|null
	 */
	private function selected_field( $raw, array $fields ): ?array {
		$id = sanitize_text_field( is_scalar( $raw ) ? (string) $raw : '' );
		if ( '' === $id ) {
			return null;
		}

		foreach ( $fields as $field ) {
			if ( hash_equals( $field['id'], $id ) ) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * @param array<mixed> $raw
	 * @return array<int,array{id:string,label:string}>
	 */
	private function clean_steps( array $raw ): array {
		$out = array();
		foreach ( array_slice( $raw, 0, 30 ) as $step ) {
			if ( is_array( $step ) ) {
				$id = sanitize_text_field( (string) ( $step['id'] ?? '' ) );
				if ( '' !== $id ) {
					$out[] = array(
						'id'    => $id,
						'label' => sanitize_text_field( (string) ( $step['label'] ?? '' ) ),
					);
				}
			}
		}

		return $out;
	}

	/**
	 * @param array<mixed> $raw
	 * @return array<int, array{role:string,text:string}>
	 */
	private function clean_history( array $raw ): array {
		$out = array();
		foreach ( array_slice( $raw, -10 ) as $h ) {
			if ( is_array( $h ) ) {
				$out[] = array(
					'role' => ( ( $h['role'] ?? '' ) === 'user' ) ? 'user' : 'assistant',
					'text' => PlainText::clean( $h['text'] ?? '', 400 ),
				);
			}
		}

		return $out;
	}

	/**
	 * Answer a "how do I …?" question from the grounded EFB knowledge base.
	 */
	public function help( WP_REST_Request $request ): WP_REST_Response {
		$question = trim( (string) $request->get_param( 'question' ) );
		if ( '' === $question ) {
			return $this->respond( array( 'message' => __( 'Ask a question, e.g. "how do I make a field required?"', 'whitestudio-ai-site-assistant' ) ), false, 400, 'empty_question' );
		}

		$result = EfbKnowledge::answer( $question );

		if ( empty( $result['ok'] ) ) {
			return $this->respond(
				array(
					'message'     => __( 'I could not match that exactly. Try one of these topics:', 'whitestudio-ai-site-assistant' ),
					'suggestions' => $result['suggestions'] ?? array(),
				),
				true,
				200,
				'no_match'
			);
		}

		return $this->respond(
			array(
				'title'  => $result['title'] ?? '',
				'answer' => $result['answer'] ?? '',
			),
			true
		);
	}

	/**
	 * Translate a plain-language command into validated edit operations that the
	 * browser applies to the live Easy Form Builder structure.
	 */
	public function customize( WP_REST_Request $request ): WP_REST_Response {
		$command = trim( (string) $request->get_param( 'command' ) );
		if ( '' === $command ) {
			return $this->respond( array( 'message' => __( 'Type what you want to change.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'empty_command' );
		}
		if ( ! $this->providers->is_configured() ) {
			return $this->respond( array( 'message' => $this->providers->missing_message() ), false, 400, 'provider_not_configured' );
		}

		$raw_fields = (array) $request->get_param( 'fields' );
		$fields     = array();
		foreach ( $raw_fields as $f ) {
			if ( is_array( $f ) ) {
				$fields[] = array(
					'id'    => sanitize_text_field( (string) ( $f['id'] ?? '' ) ),
					'label' => sanitize_text_field( (string) ( $f['label'] ?? '' ) ),
					'type'  => sanitize_text_field( (string) ( $f['type'] ?? '' ) ),
				);
			}
		}

		$steps = $this->clean_steps( (array) $request->get_param( 'steps' ) );
		try {
			$result = ( new EfbCustomizeSkill( $this->providers->make() ) )->plan( $command, $fields, count( $steps ) );
		} catch ( ProviderException $e ) {
			return $this->respond( array( 'message' => $e->user_message() ), false, $e->status_code(), $e->error_code() );
		}

		$ops   = $result['ops'];
		$notes = $this->customize_notes( $result['dropped'] );
		if ( array() === $ops ) {
			return $this->respond(
				array(
					'message' => __( 'I could not turn that into a change. Try being more specific, e.g. "make Email required" or "rename the form to Contact us".', 'whitestudio-ai-site-assistant' ),
					'errors'  => $notes,
				),
				true,
				200,
				'no_ops'
			);
		}

		$ops = $this->bind_new_step_references( $ops );

		$ops = $this->expand_add_fields( $ops, $fields );

		$this->logger->info( 'efb.customize', 'Customize command interpreted.', array( 'ops' => count( $ops ) ) );

		return $this->respond(
			array(
				'operations' => $ops,
				'errors'     => $notes,
			),
			true
		);
	}

	private function registry(): ConnectorRegistry {
		/** @var ConnectorRegistry $registry */
		$registry = Plugin::instance()->container()->get( ConnectorRegistry::class );

		return $registry;
	}

	/**
	 * @param array<string, mixed> $plan
	 * @return array<string, mixed>
	 */
	private function build_preview( array $plan, string $connector_name ): array {
		return array(
			'title'                => $plan['title'],
			'fields'               => array_map(
				static function ( array $f ): array {
					return array(
						'label'    => $f['label'],
						'type'     => $f['type'],
						'required' => (bool) $f['required'],
						'width'    => $f['width'] ?? 'full',
						'options'  => $f['options'],
					);
				},
				$plan['fields']
			),
			'confirmation_message' => $plan['confirmation_message'] ?? '',
			'risk_level'           => $plan['risk_level'] ?? 'medium',
			'connector'            => $connector_name,
			'field_count'          => count( $plan['fields'] ),
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function respond( array $data, bool $ok, int $status = 200, string $code = 'ok' ): WP_REST_Response {
		return new WP_REST_Response(
			array_merge(
				array(
					'ok'   => $ok,
					'code' => $code,
				),
				$data
			),
			$status
		);
	}

	/** @param mixed $value */
	private function trace_id( $value ): string {
		$trace = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $value ) ?? '';
		if ( '' === $trace ) {
			$trace = substr( wp_generate_uuid4(), 0, 12 );
		}

		return substr( $trace, 0, 64 );
	}

	/**
	 * Keep browser diagnostics useful but bounded. The client is authenticated,
	 * yet its payload is still untrusted and must not turn the option log into an
	 * unbounded arbitrary-data store.
	 *
	 * @param mixed $value
	 * @return array<string|int, mixed>
	 */
	private function clean_trace_context( $value, int $depth = 0 ): array {
		if ( ! is_array( $value ) || $depth > 3 ) {
			return array();
		}

		$out = array();
		foreach ( array_slice( $value, 0, 20, true ) as $key => $item ) {
			$clean_key = is_int( $key ) ? $key : sanitize_key( (string) $key );
			if ( is_array( $item ) ) {
				$out[ $clean_key ] = $this->clean_trace_context( $item, $depth + 1 );
			} elseif ( is_scalar( $item ) || null === $item ) {
				$out[ $clean_key ] = mb_substr( sanitize_text_field( (string) $item ), 0, 500 );
			}
		}

		return $out;
	}
}
