<?php
declare(strict_types=1);

namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Settings;
use WSAISA\Core\SiteLanguage;
use WSAISA\Providers\ProviderException;
use WSAISA\Security\RateLimiter;
use WSAISA\Voice\VoiceTranscriber;

/** Public voice input of the visitor widget. It keeps no audio. */
final class PublicChatController {
	private const VOICE_LIMIT = 8;

	/** What a visitor can fix by recording again. Everything else is for the site owner. */
	private const RECORDING_ERRORS = array( 'invalid_audio', 'audio_too_large', 'audio_too_long', 'audio_read_failed' );

	public function transcribe( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->is_enabled() ) {
			return $this->error( 'assistant_disabled', __( 'The site assistant is not enabled.', 'whitestudio-ai-site-assistant' ), 403 );
		}
		// The mic is a widget setting, so this route follows it. The gate runs before the rate
		// limiter: a site with voice switched off should spend neither the visitor's voice
		// quota nor a provider call.
		if ( ! $this->is_voice_enabled() ) {
			return $this->error( 'voice_disabled', __( 'Voice input is turned off for this site.', 'whitestudio-ai-site-assistant' ), 403 );
		}
		if ( ! $this->allow( 'voice', self::VOICE_LIMIT ) ) {
			return $this->error( 'rate_limited', __( 'Too many voice requests. Please try again later.', 'whitestudio-ai-site-assistant' ), 429 );
		}
		$file     = $request->get_file_params()['audio'] ?? array();
		$duration = absint( $request->get_param( 'duration_ms' ) );
		$language = $request->get_param( 'language' );
		$language = SiteLanguage::primary( is_string( $language ) && '' !== $language ? $language : SiteLanguage::site() );
		try {
			$result = ( new VoiceTranscriber() )->transcribe( is_array( $file ) ? $file : array(), $duration, $language, 'public_voice_transcription' );
			return new \WP_REST_Response( array( 'ok' => true ) + $result );
		} catch ( ProviderException $e ) {
			// user_message() tells the site owner to check the key, the base URL or the budget. None of that is for visitors.
			if ( in_array( $e->error_code(), self::RECORDING_ERRORS, true ) ) {
				return $this->error( $e->error_code(), __( 'The audio recording is invalid, too large, or too long.', 'whitestudio-ai-site-assistant' ), 400 );
			}
			if ( 'no_speech' === $e->error_code() ) {
				return $this->error( 'no_speech', $e->user_message(), 400 );
			}
			return 'usage_cap_reached' === $e->error_code() ? $this->unavailable( 'usage_cap_reached', 429 ) : $this->unavailable();
		} catch ( \Throwable $e ) {
			return $this->unavailable();
		}
	}

	private function unavailable( string $code = 'voice_unavailable', int $status = 503 ): \WP_REST_Response {
		return $this->error( $code, __( 'Voice input is temporarily unavailable. Please try again later.', 'whitestudio-ai-site-assistant' ), $status );
	}

	/**
	 * Per-visitor abuse guard for these unauthenticated endpoints, not a usage quota: it stops
	 * one visitor or bot from flooding the site's AI provider with requests.
	 */
	private function allow( string $kind, int $limit ): bool {
		return RateLimiter::allow( 'public_' . $kind, $limit, HOUR_IN_SECONDS );
	}

	private function is_enabled(): bool {
		return Settings::answer_desk_enabled();
	}

	/** The same rule that decides whether the widget renders a mic at all. */
	private function is_voice_enabled(): bool {
		$widget = (array) ( Settings::all()['widget'] ?? array() );
		return ! empty( $widget['voice_enabled'] ) && Settings::voice_input_supported();
	}

	private function error( string $code, string $message, int $status ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ok'      => false,
				'code'    => $code,
				'message' => $message,
			),
			$status
		);
	}
}
