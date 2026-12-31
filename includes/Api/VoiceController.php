<?php
declare(strict_types=1);

namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\SiteLanguage;
use WSAISA\Providers\ProviderException;
use WSAISA\Security\RateLimiter;
use WSAISA\Voice\VoiceTranscriber;

/**
 * Authenticated voice endpoints for WordPress administration screens.
 */
final class VoiceController {
	/**
	 * Transcribe a multipart recording from the protected form-builder screen.
	 */
	public function transcribe_efb( \WP_REST_Request $request ): \WP_REST_Response {

		return $this->transcribe_admin_upload( $request, 'admin_voice_transcription' );
	}

	/** Transcribe a protected recording for the independent AI Site Assistant form builder. */
	public function transcribe_form_builder( \WP_REST_Request $request ): \WP_REST_Response {

		return $this->transcribe_admin_upload( $request, 'form_builder_voice_transcription' );
	}

	/** Transcribe a protected voice command from the administrator chat. */
	public function transcribe_chat( \WP_REST_Request $request ): \WP_REST_Response {

		return $this->transcribe_admin_upload( $request, 'chat_voice_transcription' );
	}

	private function transcribe_admin_upload( \WP_REST_Request $request, string $scope ): \WP_REST_Response {
		/*
		 * Abuse guard, not a usage quota: it stops a stolen session or a runaway script from
		 * sending a flood of paid transcription requests. Site owners can change it with the
		 * wsaisa_admin_voice_rate_limit filter (array with 'limit' requests per 'window' seconds).
		 */
		$rate        = (array) apply_filters(
			'wsaisa_admin_voice_rate_limit',
			array(
				'limit'  => 30,
				'window' => 10 * MINUTE_IN_SECONDS,
			)
		);
		$rate_limit  = max( 1, absint( $rate['limit'] ?? 30 ) );
		$rate_window = max( 1, absint( $rate['window'] ?? 10 * MINUTE_IN_SECONDS ) );
		if ( ! RateLimiter::allow( 'admin_voice', $rate_limit, $rate_window ) ) {
			return new \WP_REST_Response(
				array(
					'ok'      => false,
					'code'    => 'rate_limited',
					'message' => __( 'Too many voice requests. Please try again shortly.', 'whitestudio-ai-site-assistant' ),
				),
				429
			);
		}

		$file     = $request->get_file_params()['audio'] ?? array();
		$duration = absint( $request->get_param( 'duration_ms' ) );
		$language = $request->get_param( 'language' );
		$language = SiteLanguage::primary( is_string( $language ) && '' !== $language ? $language : SiteLanguage::site() );

		try {
			$result = ( new VoiceTranscriber() )->transcribe(
				is_array( $file ) ? $file : array(),
				$duration,
				$language,
				$scope
			);
			return new \WP_REST_Response( array( 'ok' => true ) + $result );
		} catch ( ProviderException $e ) {
			return new \WP_REST_Response(
				array(
					'ok'      => false,
					'code'    => $e->error_code(),
					'message' => $e->user_message(),
				),
				'usage_cap_reached' === $e->error_code() ? 429 : 400
			);
		} catch ( \Throwable $e ) {
			return new \WP_REST_Response(
				array(
					'ok'      => false,
					'code'    => 'voice_unavailable',
					'message' => __( 'Voice input is temporarily unavailable. Please try again later.', 'whitestudio-ai-site-assistant' ),
				),
				503
			);
		}
	}
}
