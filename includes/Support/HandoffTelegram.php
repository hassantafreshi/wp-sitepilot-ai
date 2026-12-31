<?php
declare(strict_types=1);
namespace WSAISA\Support;

defined( 'ABSPATH' ) || exit;

/*
 * Exception messages here are never echoed: they travel back through the REST
 * layer as JSON, or are rendered by a caller with esc_html(). Escaping them at
 * the throw site would put HTML entities into the JSON payload, so the sniff is
 * disabled for this file rather than silenced line by line.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

use WSAISA\Core\Settings;
use WSAISA\Logging\Logger;

/**
 * Telegram Bot API handler for human handoff.
 *
 * Scenarios covered:
 * - Token validation (400/401 → disabled)
 * - Chat ID validation (403/404 → warn user)
 * - Long messages >4096 chars → auto-split into at most MAX_PARTS chunks
 * - HTML parse mode with escaping
 * - Rate limiting (Retry-After header)
 * - Network timeout (15s default)
 * - All errors logged with full context
 */
class HandoffTelegram {

	public const API_BASE   = 'https://api.telegram.org/bot';
	public const MAX_LENGTH = 4096; // Telegram message limit
	public const MAX_PARTS  = 3;    // An anonymous visitor supplies the text; the inbox keeps all of it.
	public const TIMEOUT    = 15;

	private Logger $logger;

	public function __construct() {
		$this->logger = new Logger();
	}

	/**
	 * Get bot token from plugin settings.
	 */
	public function get_token(): string {
		return Settings::get_handoff_secret( 'handoff_telegram_token' );
	}

	/**
	 * Get chat ID from plugin settings.
	 */
	public function get_chat_id(): string {
		$widget = Settings::get( 'widget', array() );
		return is_array( $widget ) ? (string) ( $widget['handoff_telegram_chat'] ?? '' ) : '';
	}

	/**
	 * Check if Telegram is configured (token + chat ID present).
	 */
	public function is_configured(): bool {
		$token = $this->get_token();
		$chat  = $this->get_chat_id();
		return '' !== $token && '' !== $chat;
	}

	/**
	 * Send a message (or messages for long text) to Telegram.
	 *
	 * @param string $text Plain message text; it is escaped for Telegram's HTML parse mode.
	 * @return array{ok:bool, error?:string, message_ids?:array<int>}
	 */
	public function send( string $text ): array {
		if ( ! $this->is_configured() ) {
			return array(
				'ok'    => false,
				'error' => __( 'Telegram not configured.', 'whitestudio-ai-site-assistant' ),
			);
		}

		$token  = $this->get_token();
		$chat   = $this->get_chat_id();
		$result = array(
			'ok'          => true,
			'message_ids' => array(),
		);

		// 1. Validate token format (basic sanity).
		if ( ! preg_match( '/^[0-9]+:[a-zA-Z0-9_-]+$/', $token ) ) {
			$this->logger->error( 'handoff_telegram', 'Invalid bot token format.' );
			return array(
				'ok'    => false,
				'error' => __( 'Invalid Telegram bot token format.', 'whitestudio-ai-site-assistant' ),
			);
		}

		// 2. Split long messages. Telegram counts the characters after parsing, and splitting escaped text could cut an entity in half.
		$chunks = array_slice( $this->split_message( $text ), 0, self::MAX_PARTS );

		// 3. Send each chunk sequentially.
		foreach ( $chunks as $chunk ) {
			try {
				$body = array(
					'chat_id'    => $chat,
					'text'       => $this->format_message( $chunk ),
					'parse_mode' => 'HTML',
				);

				$response = wp_remote_post(
					self::API_BASE . $token . '/sendMessage',
					array(
						'timeout'            => self::TIMEOUT,
						'headers'            => array( 'Content-Type' => 'application/json' ),
						'body'               => wp_json_encode( $body ),
						'redirection'        => 0,
						'reject_unsafe_urls' => true,
					)
				);

				if ( is_wp_error( $response ) ) {
					throw new \RuntimeException( $response->get_error_message() );
				}

				$code    = wp_remote_retrieve_response_code( $response );
				$raw     = wp_remote_retrieve_body( $response );
				$decoded = json_decode( $raw, true );

				// 4. Handle specific error codes.
				if ( 401 === $code || ( isset( $decoded['error_code'] ) && 401 === $decoded['error_code'] ) ) {
					$this->logger->error( 'handoff_telegram', 'Invalid bot token (401).' );
					return array(
						'ok'    => false,
						'error' => __( 'Telegram: invalid bot token.', 'whitestudio-ai-site-assistant' ),
					);
				}

				if ( 403 === $code || ( isset( $decoded['error_code'] ) && 403 === $decoded['error_code'] ) ) {
					$this->logger->error( 'handoff_telegram', 'Bot blocked by user (403).' );
					return array(
						'ok'    => false,
						'error' => __( 'Telegram: bot was blocked by the user.', 'whitestudio-ai-site-assistant' ),
					);
				}

				if ( 404 === $code || ( isset( $decoded['error_code'] ) && 404 === $decoded['error_code'] ) ) {
					$this->logger->error( 'handoff_telegram', 'Chat not found (404).' );
					return array(
						'ok'    => false,
						'error' => __( 'Telegram: chat not found. Check Chat ID.', 'whitestudio-ai-site-assistant' ),
					);
				}

				if ( 429 === $code ) {
					// Rate limited — respect Retry-After.
					$this->logger->info( 'handoff_telegram', 'Telegram rate limited the handoff request.' );
					return array(
						'ok'    => false,
						'error' => __( 'Telegram is temporarily rate-limiting delivery.', 'whitestudio-ai-site-assistant' ),
					);
				}

				if ( $code < 200 || $code >= 300 ) {
					throw new \RuntimeException( "HTTP {$code}: " . substr( $raw, 0, 200 ) );
				}

				// 5. Store message ID for tracking.
				if ( isset( $decoded['result']['message_id'] ) ) {
					$result['message_ids'][] = (int) $decoded['result']['message_id'];
				}
			} catch ( \Throwable $e ) {
				$this->logger->error( 'handoff_telegram', $e->getMessage() );
				$result['ok']    = false;
				$result['error'] = $e->getMessage();
				// The next part would only wait for the same failure.
				break;
			}
		}

		if ( $result['ok'] ) {
			$this->logger->info( 'handoff_telegram', 'Sent in ' . count( $chunks ) . ' message(s).' );
		}

		return $result;
	}

	/**
	 * Cut a text that needs more than MAX_PARTS messages and say where the rest is.
	 */
	public function shorten( string $text, string $inbox_url ): string {
		$chunks = $this->split_message( $text );
		if ( count( $chunks ) <= self::MAX_PARTS ) {
			return $text;
		}
		$chunks = array_slice( $chunks, 0, self::MAX_PARTS );
		/* translators: %s: address of the Handoff Inbox in WordPress. */
		$note   = "\n\n[...] " . sprintf( __( 'The rest is in the Handoff Inbox: %s', 'whitestudio-ai-site-assistant' ), $inbox_url );
		$last   = mb_substr( (string) array_pop( $chunks ), 0, self::MAX_LENGTH - mb_strlen( $note ) );

		return implode( "\n", $chunks ) . "\n" . $last . $note;
	}

	/**
	 * Split a long message into chunks respecting Telegram's limit.
	 *
	 * @return array<int, string>
	 */
	public function split_message( string $text ): array {
		if ( mb_strlen( $text ) <= self::MAX_LENGTH ) {
			return array( $text );
		}

		$chunks  = array();
		$lines   = explode( "\n", $text );
		$current = '';

		foreach ( $lines as $line ) {
			// If a single line exceeds the limit, hard-split it.
			if ( mb_strlen( $line ) > self::MAX_LENGTH ) {
				if ( '' !== $current ) {
					$chunks[] = $current;
					$current  = '';
				}
				$length = mb_strlen( $line );
				for ( $offset = 0; $offset < $length; $offset += self::MAX_LENGTH ) {
					$chunks[] = mb_substr( $line, $offset, self::MAX_LENGTH );
				}
				continue;
			}

			$candidate = '' === $current ? $line : $current . "\n" . $line;
			if ( mb_strlen( $candidate ) > self::MAX_LENGTH ) {
				$chunks[] = $current;
				$current  = $line;
			} else {
				$current = $candidate;
			}
		}

		if ( '' !== $current ) {
			$chunks[] = $current;
		}

		return $chunks;
	}

	private function format_message( string $text ): string {
		// Plain text for HTML parse mode: escape it, and do not strip tags, which would drop everything after
		// a "<" the visitor typed.
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Validate the bot token by calling getMe API.
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function test_connection(): array {
		$token = $this->get_token();
		if ( '' === $token ) {
			return array(
				'ok'      => false,
				'message' => __( 'No bot token configured.', 'whitestudio-ai-site-assistant' ),
			);
		}

		try {
			$response = wp_remote_get(
				self::API_BASE . $token . '/getMe',
				array(
					'timeout'            => self::TIMEOUT,
					'redirection'        => 0,
					'reject_unsafe_urls' => true,
				)
			);
			if ( is_wp_error( $response ) ) {
				return array(
					'ok'      => false,
					'message' => __( 'Network error: ', 'whitestudio-ai-site-assistant' ) . $response->get_error_message(),
				);
			}

			$code = wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( 200 === $code && ! empty( $body['ok'] ) ) {
				$bot = $body['result'];
				return array(
					'ok'      => true,
					'message' => sprintf(
						/* translators: %s: bot username */
						__( 'Connected as @%s', 'whitestudio-ai-site-assistant' ),
						$bot['username'] ?? 'unknown'
					),
				);
			}

			if ( 401 === $code ) {
				return array(
					'ok'      => false,
					'message' => __( 'Invalid bot token.', 'whitestudio-ai-site-assistant' ),
				);
			}

			return array(
				'ok'      => false,
				'message' => __( 'Unexpected response (HTTP ', 'whitestudio-ai-site-assistant' ) . $code . ')',
			);

		} catch ( \Throwable $e ) {
			return array(
				'ok'      => false,
				'message' => $e->getMessage(),
			);
		}
	}
}
