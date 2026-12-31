<?php
declare(strict_types=1);

namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Settings;
use WSAISA\Support\HandoffContact;
use WSAISA\Support\HandoffEmail;

/**
 * Restricted, channel-scoped updates for the Answer Desk Human handoff tab.
 *
 * Credentials are accepted only when a manager deliberately submits a new
 * value. They are stored by Settings outside the normal settings option and
 * never included in this endpoint's response; the other values are, as stored.
 */
final class AdminHandoffSettingsController {

	/** @var array<string, string> */
	private const ENABLE_KEYS = array(
		'email'    => 'handoff_email_enabled',
		'telegram' => 'handoff_telegram_enabled',
		'twilio'   => 'handoff_twilio_enabled',
	);

	public function update( \WP_REST_Request $request ): \WP_REST_Response {
		$channel = sanitize_key( (string) $request->get_param( 'channel' ) );
		if ( ! array_key_exists( $channel, self::ENABLE_KEYS ) ) {
			return $this->error(
				'handoff_channel_invalid',
				__( 'Choose a supported handoff channel.', 'whitestudio-ai-site-assistant' )
			);
		}

		if ( ! $request->has_param( 'enabled' ) ) {
			return $this->error(
				'handoff_channel_incomplete',
				__( 'The channel status is required.', 'whitestudio-ai-site-assistant' )
			);
		}

		$enabled = rest_sanitize_boolean( $request->get_param( 'enabled' ) );
		$widget  = (array) Settings::get( 'widget', array() );
		$update  = array(
			self::ENABLE_KEYS[ $channel ] => $enabled,
		);

		if ( 'email' === $channel ) {
			$error = $this->email_update( $request, $update );
		} elseif ( 'telegram' === $channel ) {
			$error = $this->telegram_update( $request, $update );
		} else {
			$error = $this->twilio_update( $request, $update );
		}

		if ( null !== $error ) {
			return $error;
		}

		$next = array_merge( $widget, $update );
		// The compact tab has no separate global switch in the mockup. Derive the
		// old global gate from the only controls it does expose: enabled channels.
		$next['handoff_enabled'] = $this->has_ready_channel( $next );
		Settings::update( array( 'widget' => $next ) );

		$saved = (array) Settings::get( 'widget', array() );
		return new \WP_REST_Response(
			array(
				'ok'                => true,
				'code'              => 'handoff_channel_updated',
				'handoff_enabled'   => ! empty( $saved['handoff_enabled'] ),
				'handoff_available' => Settings::answer_desk_handoff_available(),
				'channel'           => $this->channel_response( $channel, $saved ),
			)
		);
	}

	/**
	 * Saves which contact details the widget's handoff card asks for: each of name, email, phone and
	 * website is 'off', 'optional' or 'required'. All four must be sent, so a partial form never
	 * switches a detail off by accident.
	 */
	public function update_fields( \WP_REST_Request $request ): \WP_REST_Response {
		$raw     = $request->get_param( 'fields' );
		$message = __( 'Choose Off, Optional or Required for each detail.', 'whitestudio-ai-site-assistant' );
		if ( ! is_array( $raw ) || array() !== array_diff( array_keys( $raw ), Settings::HANDOFF_FIELD_KEYS ) ) {
			return $this->error( 'handoff_fields_invalid', $message );
		}

		$fields = array();
		foreach ( Settings::HANDOFF_FIELD_KEYS as $key ) {
			$mode = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? $raw[ $key ] : '';
			if ( ! in_array( $mode, Settings::HANDOFF_FIELD_MODES, true ) ) {
				return $this->error( 'handoff_fields_invalid', $message );
			}
			$fields[ $key ] = $mode;
		}

		Settings::update( array( 'widget' => array( 'handoff_fields' => $fields ) ) );
		return new \WP_REST_Response(
			array(
				'ok'     => true,
				'code'   => 'handoff_fields_updated',
				'fields' => Settings::handoff_fields(),
			)
		);
	}

	/**
	 * @param array<string, mixed> $update
	 */
	private function email_update( \WP_REST_Request $request, array &$update ): ?\WP_REST_Response {
		if ( ! $request->has_param( 'email_to' ) ) {
			return $this->error(
				'handoff_email_recipient_missing',
				__( 'The email recipient is required.', 'whitestudio-ai-site-assistant' )
			);
		}

		$raw       = trim( (string) $request->get_param( 'email_to' ) );
		$recipient = sanitize_email( $raw );
		if ( '' !== $raw && ( '' === $recipient || ! is_email( $recipient ) ) ) {
			return $this->error(
				'handoff_email_recipient_invalid',
				__( 'Enter a valid email recipient or leave it empty to use the WordPress administration email.', 'whitestudio-ai-site-assistant' )
			);
		}

		$update['handoff_email_to'] = $recipient;
		return null;
	}

	/**
	 * @param array<string, mixed> $update
	 */
	private function telegram_update( \WP_REST_Request $request, array &$update ): ?\WP_REST_Response {
		if ( ! $request->has_param( 'telegram_chat' ) ) {
			return $this->error(
				'handoff_telegram_chat_missing',
				__( 'The Telegram chat ID is required.', 'whitestudio-ai-site-assistant' )
			);
		}

		$chat = $this->text( $request->get_param( 'telegram_chat' ), 120 );
		if ( $this->is_new( $chat, 'handoff_telegram_chat' ) ) {
			$chat = (string) preg_replace( '/\p{Cf}+/u', '', HandoffContact::latin_digits( $chat ) );
			if ( 1 !== preg_match( '/^(?:-?\d{1,20}|@[A-Za-z]\w{3,31})$/', $chat ) ) {
				return $this->error( 'handoff_telegram_chat_invalid', __( 'Enter a chat ID such as -1001234567890, or the public name of a channel or group such as @mychannel.', 'whitestudio-ai-site-assistant' ), 'telegram_chat' );
			}
		}
		if ( ! $this->secret_fits( $request, 'telegram_token', '/^\d+:[A-Za-z0-9_-]+$/' ) ) {
			return $this->error( 'handoff_telegram_token_invalid', __( 'This is not a Telegram bot token. Copy the whole token from BotFather: digits, a colon, then letters and digits.', 'whitestudio-ai-site-assistant' ), 'telegram_token' );
		}

		$update['handoff_telegram_chat'] = $chat;
		return $this->update_secret( $request, 'telegram_token', 'handoff_telegram_token' );
	}

	/**
	 * @param array<string, mixed> $update
	 */
	private function twilio_update( \WP_REST_Request $request, array &$update ): ?\WP_REST_Response {
		foreach ( array( 'twilio_from', 'twilio_to' ) as $field ) {
			if ( ! $request->has_param( $field ) ) {
				return $this->error(
					'handoff_twilio_number_missing',
					__( 'Both Twilio phone numbers are required.', 'whitestudio-ai-site-assistant' )
				);
			}
		}

		// Everything is checked before a credential is stored, so a refused save changes nothing.
		if ( ! $this->secret_fits( $request, 'twilio_sid', '/^AC[0-9a-fA-F]{32}$/' ) ) {
			return $this->error( 'handoff_twilio_sid_invalid', __( 'This is not a Twilio Account SID. It starts with AC, followed by 32 digits and letters from a to f.', 'whitestudio-ai-site-assistant' ), 'twilio_sid' );
		}
		if ( ! $this->secret_fits( $request, 'twilio_token', '/^[0-9a-zA-Z]{32}$/' ) ) {
			return $this->error( 'handoff_twilio_token_invalid', __( 'This is not a Twilio Auth token. It has 32 letters and digits.', 'whitestudio-ai-site-assistant' ), 'twilio_token' );
		}
		$from = $this->text( $request->get_param( 'twilio_from' ), 64 );
		if ( $this->is_new( $from, 'handoff_twilio_from' ) ) {
			$number = $this->phone( $from );
			// Twilio also sends from a short code or, in many countries, from a name of up to 11 characters.
			if ( '' === $number && 1 !== preg_match( '/^(?:\d{5,6}|(?=.*[A-Za-z])[A-Za-z0-9 &+_-]{1,11})$/', $from ) ) {
				return $this->error( 'handoff_twilio_from_invalid', __( 'Enter the From number with its country code, such as +15550000000. A Twilio short code or sender name works too.', 'whitestudio-ai-site-assistant' ), 'twilio_from' );
			}
			$from = '' !== $number ? $number : $from;
		}
		$to = $this->text( $request->get_param( 'twilio_to' ), 64 );
		if ( $this->is_new( $to, 'handoff_twilio_to' ) ) {
			$to = $this->phone( $to );
			if ( '' === $to ) {
				return $this->error( 'handoff_twilio_to_invalid', __( 'Enter the number that receives the messages with its country code, such as +15550194471.', 'whitestudio-ai-site-assistant' ), 'twilio_to' );
			}
		}

		$update['handoff_twilio_from'] = $from;
		$update['handoff_twilio_to']   = $to;
		$error                         = $this->update_secret( $request, 'twilio_sid', 'handoff_twilio_sid' );
		if ( null !== $error ) {
			return $error;
		}

		return $this->update_secret( $request, 'twilio_token', 'handoff_twilio_token' );
	}

	/** Whether a value has to be checked: an empty one clears the setting, and one saved earlier stays accepted. */
	private function is_new( string $value, string $key ): bool {
		$widget = (array) Settings::get( 'widget', array() );
		return '' !== $value && (string) ( $widget[ $key ] ?? '' ) !== $value;
	}

	/** Whether a newly typed credential has the shape the service issues. No new credential is fine too. */
	private function secret_fits( \WP_REST_Request $request, string $field, string $pattern ): bool {
		$value = $this->text( $request->get_param( $field ), 512 );
		return '' === $value || 1 === preg_match( $pattern, $value );
	}

	/** A phone number the way Twilio takes it, "+" and digits with an optional channel, or '' when it is none. */
	private function phone( string $value ): string {
		$value = (string) preg_replace( '/[\s().\p{Cf}-]+/u', '', HandoffContact::latin_digits( $value ) );
		return 1 === preg_match( '/^(?:whatsapp:)?\+[1-9]\d{6,14}$/', $value ) ? $value : '';
	}

	private function update_secret( \WP_REST_Request $request, string $field, string $key ): ?\WP_REST_Response {
		$value = $request->has_param( $field ) ? $this->text( $request->get_param( $field ), 512 ) : '';

		// A credential typed in the same save replaces the old one, even when "Remove" is still ticked.
		if ( '' === $value && rest_sanitize_boolean( $request->get_param( 'clear_' . $field ) ) ) {
			if ( ! Settings::set_handoff_secret( $key, '' ) ) {
				return $this->error( 'handoff_secret_clear_failed', __( 'Could not remove the saved credential.', 'whitestudio-ai-site-assistant' ) );
			}
			return null;
		}

		if ( '' !== $value && ! Settings::set_handoff_secret( $key, $value ) ) {
			return $this->error(
				'handoff_secret_save_failed',
				__( 'Could not store the credential securely. Please try again.', 'whitestudio-ai-site-assistant' )
			);
		}

		return null;
	}

	/** @param array<string, mixed> $widget */
	private function has_ready_channel( array $widget ): bool {
		if ( ! empty( $widget['handoff_email_enabled'] ) && false !== is_email( HandoffEmail::resolve_recipient( $widget ) ) ) {
			return true;
		}

		if ( ! empty( $widget['handoff_telegram_enabled'] )
			&& Settings::has_handoff_secret( 'handoff_telegram_token' )
			&& '' !== trim( (string) ( $widget['handoff_telegram_chat'] ?? '' ) ) ) {
			return true;
		}

		return ! empty( $widget['handoff_twilio_enabled'] )
			&& Settings::has_handoff_secret( 'handoff_twilio_sid' )
			&& Settings::has_handoff_secret( 'handoff_twilio_token' )
			&& '' !== trim( (string) ( $widget['handoff_twilio_from'] ?? '' ) )
			&& '' !== trim( (string) ( $widget['handoff_twilio_to'] ?? '' ) );
	}

	/**
	 * @param array<string, mixed> $widget
	 * @return array<string, mixed>
	 */
	private function channel_response( string $channel, array $widget ): array {
		$enabled = ! empty( $widget[ self::ENABLE_KEYS[ $channel ] ] );
		if ( 'email' === $channel ) {
			return array(
				'id'         => $channel,
				'enabled'    => $enabled,
				'configured' => false !== is_email( HandoffEmail::resolve_recipient( $widget ) ),
				'values'     => array( 'email_to' => (string) ( $widget['handoff_email_to'] ?? '' ) ),
			);
		}

		if ( 'telegram' === $channel ) {
			return array(
				'id'         => $channel,
				'enabled'    => $enabled,
				'configured' => Settings::has_handoff_secret( 'handoff_telegram_token' ) && '' !== trim( (string) ( $widget['handoff_telegram_chat'] ?? '' ) ),
				'has_secret' => Settings::has_handoff_secret( 'handoff_telegram_token' ),
				'values'     => array( 'telegram_chat' => (string) ( $widget['handoff_telegram_chat'] ?? '' ) ),
			);
		}

		return array(
			'id'         => $channel,
			'enabled'    => $enabled,
			'configured' => Settings::has_handoff_secret( 'handoff_twilio_sid' )
				&& Settings::has_handoff_secret( 'handoff_twilio_token' )
				&& '' !== trim( (string) ( $widget['handoff_twilio_from'] ?? '' ) )
				&& '' !== trim( (string) ( $widget['handoff_twilio_to'] ?? '' ) ),
			'has_sid'    => Settings::has_handoff_secret( 'handoff_twilio_sid' ),
			'has_token'  => Settings::has_handoff_secret( 'handoff_twilio_token' ),
			'values'     => array(
				'twilio_from' => (string) ( $widget['handoff_twilio_from'] ?? '' ),
				'twilio_to'   => (string) ( $widget['handoff_twilio_to'] ?? '' ),
			),
		);
	}

	private function text( $value, int $limit ): string {
		return mb_substr( sanitize_text_field( (string) $value ), 0, $limit );
	}

	/** @param string $field The form field to correct, when one is to blame. */
	private function error( string $code, string $message, string $field = '' ): \WP_REST_Response {
		return new \WP_REST_Response(
			array_filter(
				array(
					'ok'      => false,
					'code'    => $code,
					'message' => $message,
					'field'   => $field,
				),
				static fn( $value ): bool => '' !== $value
			),
			400
		);
	}
}
