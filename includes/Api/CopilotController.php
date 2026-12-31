<?php
declare(strict_types=1);

namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\ConnectorRegistry;
use WSAISA\Core\Plugin;
use WSAISA\Core\Settings;
use WSAISA\Core\WpConnectors;
use WSAISA\Execution\ActionExecutor;
use WSAISA\Execution\ActionStore;
use WSAISA\Logging\Logger;
use WSAISA\Providers\ModelCatalogInterface;
use WSAISA\Providers\ProviderException;
use WSAISA\Providers\ProviderManager;
use WSAISA\Skills\CreateFormSkill;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Handles the Admin Copilot REST endpoints: plan, execute, and provider test.
 */
final class CopilotController {

	private ProviderManager $providers;
	private ActionStore $store;
	private Logger $logger;

	public function __construct() {
		$this->providers = new ProviderManager();
		$this->store     = new ActionStore();
		$this->logger    = new Logger();
	}

	/**
	 * Generate a validated form plan and store it as a pending action.
	 */
	public function plan( WP_REST_Request $request ): WP_REST_Response {
		if ( ! Settings::get( 'form_composer_enabled', true ) ) {
			return $this->respond( array( 'message' => __( 'Form Studio is turned off in Integrations.', 'whitestudio-ai-site-assistant' ) ), false, 403, 'integration_disabled' );
		}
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

		$skill = new CreateFormSkill( $this->providers->make() );

		try {
			$result = $skill->plan( $prompt );
		} catch ( ProviderException $e ) {
			$this->logger->error( 'plan.provider_error', $e->getMessage(), array( 'code' => $e->error_code() ) );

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

		/*
		* This endpoint serves the built-in native forms. It never auto-switches
		* to Easy Form Builder: EFB has its own route and editor, so the
		* field/data contract here stays predictable.
		*/
		$connector = $this->registry()->get( 'native_form' );
		if ( null === $connector || ! $connector->is_available() ) {
			return $this->respond( array( 'message' => __( 'AI Site Assistant Forms is not available on this site.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'connector_not_available' );
		}

		$notification_email = Settings::form_notification_email();
		if ( '' === $notification_email ) {
			return $this->respond(
				array( 'message' => __( 'Set a valid AI Site Assistant Forms notification email in Advanced settings before creating a form.', 'whitestudio-ai-site-assistant' ) ),
				false,
				400,
				'notification_email_not_configured'
			);
		}

		$plan                       = $result->plan;
		$plan['notification_email'] = $notification_email;

		$default_status = 'publish' === Settings::get( 'default_form_status', 'draft' ) ? 'publish' : 'draft';
		$action_id      = $this->store->create(
			$plan,
			$connector->get_id(),
			array( 'status' => $default_status )
		);
		$this->logger->info(
			'plan.created',
			'Form plan generated.',
			array(
				'connector'   => $connector->get_id(),
				'field_count' => count( $plan['fields'] ),
			)
		);
		return $this->respond(
			array(
				'action_id'  => $action_id,
				'expires_at' => time() + ActionStore::ttl(),
				'preview'    => $this->build_preview( $plan, $connector->get_name(), $default_status ),
			),
			true
		);
	}

	/**
	 * Approve + execute a stored plan.
	 */
	public function execute( WP_REST_Request $request ): WP_REST_Response {
		if ( ! Settings::get( 'form_composer_enabled', true ) ) {
			return $this->respond( array( 'message' => __( 'Form Studio is turned off in Integrations.', 'whitestudio-ai-site-assistant' ) ), false, 403, 'integration_disabled' );
		}
		$action_id = sanitize_text_field( (string) $request->get_param( 'action_id' ) );
		if ( '' === $action_id ) {
			return $this->respond( array( 'message' => __( 'Missing action reference.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'invalid_payload' );
		}

		$executor = new ActionExecutor( $this->registry() );
		$result   = $executor->approve_and_execute( $action_id, 'native_form' );

		if ( ( $result['status'] ?? '' ) !== 'success' ) {
			return $this->respond(
				array( 'message' => $result['message'] ?? __( 'Execution failed.', 'whitestudio-ai-site-assistant' ) ),
				false,
				422,
				(string) ( $result['code'] ?? 'execution_failed' )
			);
		}

		return $this->respond(
			array(
				'result' => array(
					'connector' => $result['connector'] ?? '',
					'form_id'   => $result['form_id'] ?? 0,
					'edit_url'  => $result['edit_url'] ?? '',
					'shortcode' => $result['shortcode'] ?? '',
					'is_draft'  => (bool) ( $result['is_draft'] ?? true ),
				),
			),
			true
		);
	}

	/**
	 * Test the AI provider connection. Accepts an optional not-yet-saved key so
	 * the user can verify before saving. The key is used transiently only.
	 */
	public function test( WP_REST_Request $request ): WP_REST_Response {
		$config = $this->requested_config( $request );
		if ( '' === $config['provider'] ) {
			return $this->respond( array( 'message' => $this->providers->missing_message() ), false, 400, 'provider_not_configured' );
		}
		$provider = ProviderManager::build( $config );
		$health   = $provider->health_check();

		// A test may use a key that has not been saved yet. Bind a successful test
		// to this administrator and promote it only when the same configuration is
		// saved; an unsuccessful draft test must not unset a working live provider.
		\WSAISA\Admin\SettingsPage::record_provider_test( $config, (bool) $health['ok'] );

		$diagnostic = sanitize_key( (string) ( $health['code'] ?? ( $health['ok'] ? 'connected' : 'health_failed' ) ) );
		return $this->respond(
			array(
				'message'    => $health['message'],
				'diagnostic' => $diagnostic,
			),
			(bool) $health['ok'],
			$health['ok'] ? 200 : 400,
			$diagnostic
		);
	}

	/**
	 * Ask the configured endpoint which models the key can use, so the Settings
	 * dropdown reflects the provider's catalogue today rather than the day the
	 * plugin was released.
	 */
	public function models( WP_REST_Request $request ): WP_REST_Response {
		$config = $this->requested_config( $request );
		if ( '' === $config['provider'] ) {
			return $this->respond( array( 'message' => $this->providers->missing_message() ), false, 400, 'provider_not_configured' );
		}
		$provider = ProviderManager::build( $config );

		if ( ! $provider instanceof ModelCatalogInterface ) {
			return $this->respond( array( 'message' => __( 'This provider does not publish a model list.', 'whitestudio-ai-site-assistant' ) ), false, 400, 'models_unsupported' );
		}

		try {
			$models = $provider->list_models();
		} catch ( ProviderException $e ) {
			return $this->respond( array( 'message' => $e->getMessage() ), false, 400, $e->error_code() );
		}

		return $this->respond(
			array(
				'models'  => $models,
				'message' => sprintf(
					/* translators: %s: number of models returned by the provider. */
					__( '%s models loaded from the provider.', 'whitestudio-ai-site-assistant' ),
					number_format_i18n( count( $models ) )
				),
			),
			true,
			200,
			'ok'
		);
	}

	/**
	 * The endpoint under test: whatever the administrator has typed into the
	 * Settings form, falling back to what is already saved.
	 *
	 * @return array<string, mixed>
	 */
	private function requested_config( WP_REST_Request $request ): array {
		$provider = sanitize_key( (string) $request->get_param( 'provider' ) );
		if ( '' === $provider || ! array_key_exists( $provider, Settings::presets() ) ) {
			$provider = Settings::saved_provider();
		}

		$key       = (string) $request->get_param( 'api_key' );
		$key_mode  = sanitize_key( (string) $request->get_param( 'key_management' ) );
		$clear_key = in_array( $request->get_param( 'clear_api_key' ), array( true, 1, '1' ), true );
		// A missing parameter means "use the saved configuration". An explicit
		// empty field must remain empty so a setup test reports invalid_config
		// instead of silently testing the previous provider endpoint.
		$base_url = esc_url_raw( (string) ( $request->has_param( 'base_url' ) ? $request->get_param( 'base_url' ) : Settings::get( 'base_url' ) ) );
		if ( '' === trim( $key ) && ! $clear_key ) {
			$key = WpConnectors::saved_key_for( $provider, $base_url, $key_mode );
		}

		return array(
			'provider'    => $provider,
			'base_url'    => $base_url,
			'model'       => sanitize_text_field( (string) ( $request->has_param( 'model' ) ? $request->get_param( 'model' ) : Settings::get( 'model' ) ) ),
			'api_key'     => $key,
			'temperature' => 0.0,
			'timeout'     => 20,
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
	private function build_preview( array $plan, string $connector_name, string $default_status ): array {
		return array(
			'title'                => $plan['title'],
			'description'          => $plan['description'],
			'fields'               => array_map(
				static function ( array $f ): array {
					return array(
						'label'       => $f['label'],
						'type'        => $f['type'],
						'required'    => (bool) $f['required'],
						'placeholder' => $f['placeholder'],
						'options'     => $f['options'],
					);
				},
				$plan['fields']
			),
			'submit_button'        => $plan['submit_button'],
			'confirmation_message' => $plan['confirmation_message'],
			'risk_level'           => $plan['risk_level'],
			'notes'                => $plan['notes'],
			'connector'            => $connector_name,
			'notification_email'   => $this->mask_email( (string) ( $plan['notification_email'] ?? '' ) ),
			'field_count'          => count( $plan['fields'] ),
			'default_status'       => 'publish' === $default_status ? 'publish' : 'draft',
		);
	}

	private function mask_email( string $email ): string {

		$at = strpos( $email, '@' );
		if ( false === $at ) {
			return '';
		}
		$local = substr( $email, 0, $at );
		return ( strlen( $local ) > 1 ? substr( $local, 0, 1 ) . '***' : '*' ) . substr( $email, $at );
	}
	/**
	 * Uniform response envelope.
	 *
	 * @param array<string, mixed> $data
	 */
	private function respond( array $data, bool $ok, int $status = 200, string $code = 'ok' ): WP_REST_Response {
		$payload = array_merge(
			array(
				'ok'   => $ok,
				'code' => $code,
			),
			$data
		);

		return new WP_REST_Response( $payload, $status );
	}
}
