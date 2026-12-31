<?php
declare(strict_types=1);

namespace WSAISA\Connectors;

defined( 'ABSPATH' ) || exit;

use WSAISA\Forms\NativeFormSubmission;
use WSAISA\Skills\FormPlanSchema;
use WSAISA\Support\Text;

/**
 * Built-in form connector — the safe fallback that always works.
 *
 * Stores the form as a `wsaisa_form` custom post type and renders it with the
 * [wsaisa_form] shortcode. This guarantees the full request→approve→create
 * loop is demonstrable even when no third-party form plugin is installed.
 */
final class NativeFormConnector implements ConnectorInterface {

	public const POST_TYPE = 'wsaisa_form';

	/**
	 * Legacy submission post type name.
	 *
	 * Submissions are emailed and never stored, so this type is not
	 * registered. The name is kept only so the rebrand migration can map old
	 * `sitepilot_submission` rows onto it.
	 */
	public const SUBMISSION_TYPE = 'wsaisa_entry';

	public const META_KEY = '_wsaisa_form_plan';

	public function get_id(): string {
		return 'native_form';
	}

	public function get_name(): string {
		return __( 'AI Site Assistant Built-in Forms', 'whitestudio-ai-site-assistant' );
	}

	public function is_available(): bool {
		return true;
	}

	public function get_capabilities(): array {
		return array( 'form.create' );
	}

	public function validate_action( array $plan ): array {
		$errors = array();

		if ( '' === trim( (string) ( $plan['title'] ?? '' ) ) ) {
			$errors[] = __( 'The form has no title.', 'whitestudio-ai-site-assistant' );
		}

		$fields = $plan['fields'] ?? array();
		if ( ! is_array( $fields ) || array() === $fields ) {
			$errors[] = __( 'The form has no fields.', 'whitestudio-ai-site-assistant' );
			$fields   = array();
		}
		$max_fields = FormPlanSchema::max_fields();
		if ( count( $fields ) > $max_fields ) {
			$errors[] = sprintf(
				/* translators: 1: number of fields in the plan, 2: largest accepted number of fields. */
				__( 'The plan has %1$d fields; one form accepts up to %2$d. Split it into smaller forms or remove some fields.', 'whitestudio-ai-site-assistant' ),
				count( $fields ),
				$max_fields
			);
		}

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				$errors[] = __( 'The form contains an invalid field definition.', 'whitestudio-ai-site-assistant' );
				continue;
			}
			$type = (string) ( $field['type'] ?? '' );
			if ( in_array( $type, FormPlanSchema::FORBIDDEN_FIELD_TYPES, true ) ) {
				$errors[] = sprintf( /* translators: %s: field type. */ __( 'Field type "%s" is not allowed.', 'whitestudio-ai-site-assistant' ), $type );
			} elseif ( ! in_array( $type, FormPlanSchema::ALLOWED_FIELD_TYPES, true ) ) {
				$errors[] = sprintf( /* translators: %s: field type. */ __( 'Unsupported field type "%s".', 'whitestudio-ai-site-assistant' ), $type );
			}
			if ( '' === sanitize_key( (string) ( $field['key'] ?? '' ) ) || '' === trim( (string) ( $field['label'] ?? '' ) ) ) {
				$errors[] = __( 'Every form field needs a stable key and a label.', 'whitestudio-ai-site-assistant' );
			}
			if ( in_array( $type, array( 'select', 'radio' ), true ) && array() === (array) ( $field['options'] ?? array() ) ) {
				$errors[] = __( 'Select and radio fields need at least one option.', 'whitestudio-ai-site-assistant' );
			}
		}

		$recipient = sanitize_email( (string) ( $plan['notification_email'] ?? '' ) );
		if ( '' === $recipient || ! is_email( $recipient ) ) {
			$errors[] = __( 'The form needs a valid notification email address.', 'whitestudio-ai-site-assistant' );
		}

		return $errors;
	}

	public function execute_action( array $plan, array $context = array() ): array {
		$status = ( 'publish' === ( $context['status'] ?? 'draft' ) ) ? 'publish' : 'draft';

		// wp_insert_post() expects slashed data and would otherwise eat every backslash.
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::POST_TYPE,
					'post_status'  => $status,
					// Not sanitize_text_field(): it would turn "<18" into "&lt;18" in the title box.
					'post_title'   => NativeFormSubmission::line( Text::without_tags( (string) $plan['title'] ) ),
					'post_content' => sanitize_textarea_field( (string) ( $plan['description'] ?? '' ) ),
				)
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return array(
				'status'  => 'failed',
				'code'    => 'execution_failed',
				'message' => __( 'The form could not be saved.', 'whitestudio-ai-site-assistant' ),
			);
		}

		update_post_meta( $post_id, self::META_KEY, wp_slash( $plan ) );

		return array(
			'status'    => 'success',
			'connector' => $this->get_name(),
			'form_id'   => (int) $post_id,
			'edit_url'  => (string) get_edit_post_link( $post_id, 'raw' ),
			'shortcode' => sprintf( '[wsaisa_form id="%d"]', (int) $post_id ),
			'is_draft'  => 'draft' === $status,
			'warnings'  => array(),
		);
	}

	public function get_health(): array {
		return array(
			'available' => true,
			'version'   => WSAISA_VERSION,
			'notes'     => __( 'Always available.', 'whitestudio-ai-site-assistant' ),
		);
	}

	/**
	 * Register the form post type. Called on init and activation.
	 */
	public static function register_post_types(): void {
		if ( ! post_type_exists( self::POST_TYPE ) ) {
			register_post_type(
				self::POST_TYPE,
				array(
					'label'           => __( 'AI Site Assistant Forms', 'whitestudio-ai-site-assistant' ),
					// The edit screen holds the title and the publish box only, so it must not say "Edit Post".
					'labels'          => array( 'edit_item' => __( 'Rename or publish the form', 'whitestudio-ai-site-assistant' ) ),
					'public'          => false,
					'rewrite'         => false, // Forms have no address of their own.
					'show_ui'         => true,
					'show_in_menu'    => false,
					'supports'        => array( 'title' ),
					'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
					'capability_type' => 'post',
					'map_meta_cap'    => true,
				)
			);
			add_filter( 'post_updated_messages', array( self::class, 'updated_messages' ) );
		}
	}

	/**
	 * Notices of the form's edit screen; WordPress would say "Post published."
	 *
	 * @param array<string, array<int, string|false>> $messages
	 * @return array<string, array<int, string|false>>
	 */
	public static function updated_messages( array $messages ): array {
		$messages[ self::POST_TYPE ]    = array_fill( 1, 10, __( 'Form saved.', 'whitestudio-ai-site-assistant' ) );
		$messages[ self::POST_TYPE ][6] = __( 'Form published.', 'whitestudio-ai-site-assistant' );
		return $messages;
	}
}
