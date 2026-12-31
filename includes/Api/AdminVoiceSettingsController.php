<?php
declare(strict_types=1);

namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Settings;

/**
 * Updates for the Answer Desk voice controls.
 *
 * The visitor widget records one short clip for transcription and can speak a
 * completed text answer through the visitor's browser.
 */
final class AdminVoiceSettingsController {

	public function update( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $request->has_param( 'voice_enabled' ) || ! $request->has_param( 'voice_auto' ) ) {
			return $this->error(
				'voice_settings_incomplete',
				__( 'Both voice input and reply playback settings are required.', 'whitestudio-ai-site-assistant' )
			);
		}

		Settings::update(
			array(
				'widget' => array(
					'voice_enabled' => rest_sanitize_boolean( $request->get_param( 'voice_enabled' ) ),
					'voice_auto'    => rest_sanitize_boolean( $request->get_param( 'voice_auto' ) ),
				),
			)
		);

		$widget = (array) Settings::get( 'widget', array() );

		return new \WP_REST_Response(
			array(
				'ok'    => true,
				'code'  => 'voice_settings_updated',
				'voice' => array(
					'enabled' => ! empty( $widget['voice_enabled'] ),
					'auto'    => ! empty( $widget['voice_auto'] ),
				),
			)
		);
	}

	private function error( string $code, string $message ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ok'      => false,
				'code'    => $code,
				'message' => $message,
			),
			400
		);
	}
}
