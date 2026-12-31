<?php
declare(strict_types=1);

namespace WSAISA\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Provider error carrying a stable, safe code (never contains secrets).
 */
final class ProviderException extends \RuntimeException {

	private string $error_code;
	private int $provider_status;

	/**
	 * @param int $provider_status HTTP status the provider answered with, 0 when there was none.
	 */
	public function __construct( string $error_code, string $message, int $provider_status = 0 ) {
		parent::__construct( $message );
		$this->error_code      = $error_code;
		$this->provider_status = $provider_status;
	}

	public function error_code(): string {
		return $this->error_code;
	}

	/** HTTP status of the provider's own answer, 0 when unknown. */
	public function provider_status(): int {
		return $this->provider_status;
	}

	/**
	 * HTTP status for API endpoints that can expose a provider failure.
	 */
	public function status_code(): int {
		return 'usage_cap_reached' === $this->error_code ? 429 : 502;
	}

	/** A safe, actionable message for the UI; technical details stay in logs. */
	public function user_message(): string {
		return match ( $this->error_code ) {
			'usage_cap_reached' => __( 'Your monthly token budget (set in Usage & Cost) is used up. Raise or reset it there before trying again.', 'whitestudio-ai-site-assistant' ),
			'provider_unauthorized' => __( 'The AI provider rejected the API key. Check the key in AI Site Assistant → Setup & Connection, then test the connection.', 'whitestudio-ai-site-assistant' ),
			'provider_rate_limited' => __( 'The AI provider is temporarily rate-limiting requests. Please wait a moment and try again.', 'whitestudio-ai-site-assistant' ),
			'provider_unreachable', 'stt_unreachable' => __( 'AI Site Assistant could not reach the AI provider. Check the API base URL, server internet access, and the provider status, then test the connection in AI Site Assistant → Setup & Connection.', 'whitestudio-ai-site-assistant' ),
			'voice_unsupported' => __( 'The connected AI provider cannot transcribe recordings. To use voice input, choose a provider with a speech-to-text service in AI Site Assistant → Setup & Connection.', 'whitestudio-ai-site-assistant' ),
			'no_speech' => __( 'No speech was heard. Please try again.', 'whitestudio-ai-site-assistant' ),
			'provider_not_configured' => __( 'No usable AI provider is configured. Choose a provider and add its API key and model in AI Site Assistant → Setup & Connection, then test the connection.', 'whitestudio-ai-site-assistant' ),
			// The connection works in these cases, so they do not send the owner to the connection settings.
			'invalid_ai_output' => __( 'The AI answered, but without a result that can be used. It may have declined the request, or its answer was cut off. Rephrase or simplify the request and try again. No changes were made.', 'whitestudio-ai-site-assistant' ),
			'provider_refused' => __( 'The AI declined this request. Rephrase it and try again. No changes were made.', 'whitestudio-ai-site-assistant' ),
			'provider_empty_response', 'provider_bad_response' => __( 'The AI sent an empty answer. Please try again. No changes were made.', 'whitestudio-ai-site-assistant' ),
			'provider_payment_required' => __( 'The AI provider requires an active billing account or available credit.', 'whitestudio-ai-site-assistant' ),
			default => __( 'The AI provider could not complete this request. Check that the configured base URL and model are supported by your provider, then test the connection in AI Site Assistant → Setup & Connection. No changes were made.', 'whitestudio-ai-site-assistant' ),
		};
	}
}
