<?php
declare(strict_types=1);

namespace WSAISA\Security;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Settings;

/**
 * Removes secrets from strings/arrays before they reach logs.
 */
final class Redactor {

	private const REPLACEMENT = '[REDACTED]';

	/** Placeholder keys of local endpoints ("ollama", "none") are shorter and also ordinary words. */
	private const MIN_SECRET = 8;

	/** @var string[] Sensitive array keys (case-insensitive). */
	private const SECRET_KEYS = array( 'authorization', 'api_key', 'apikey', 'key', 'provider_key', 'password', 'token', 'secret', 'sid', 'account_sid', 'auth_token', 'bot_token' );

	public static function text( string $value ): string {
		// The exact credentials of this site first: a provider can name its keys any way it likes.
		foreach ( Settings::configured_secrets() as $secret ) {
			if ( strlen( $secret ) >= self::MIN_SECRET ) {
				$value = str_replace( $secret, self::REPLACEMENT, $value );
			}
		}

		// Common key shapes, for a key that is no longer (or not yet) configured, and Authorization headers.
		$patterns = array(
			'/\bBearer\s+[A-Za-z0-9._\-]+/i',
			'/\b(?:sk|pplx|xai)-[A-Za-z0-9._\-]{8,}/',
			'/\b(?:gsk|rk|hf)_[A-Za-z0-9._\-]{8,}/',
			'/\bAIza[A-Za-z0-9_\-]{20,}/',
			// Telegram bot tokens, also inside an API URL ("/bot123456:ABC…"),
			// where no word boundary precedes the digits.
			'/(?<![0-9])\d{6,}:[A-Za-z0-9_-]{16,}\b/',
			'/\b(?:AC|SK)[a-zA-Z0-9]{24,}\b/',
		);

		return (string) preg_replace( $patterns, self::REPLACEMENT, $value );
	}

	/**
	 * @param array<mixed> $data
	 * @return array<mixed>
	 */
	public static function array( array $data ): array {
		$out = array();
		foreach ( $data as $k => $v ) {
			if ( is_string( $k ) && in_array( strtolower( $k ), self::SECRET_KEYS, true ) ) {
				$out[ $k ] = self::REPLACEMENT;
				continue;
			}
			if ( is_array( $v ) ) {
				$out[ $k ] = self::array( $v );
			} elseif ( is_string( $v ) ) {
				$out[ $k ] = self::text( $v );
			} else {
				$out[ $k ] = $v;
			}
		}

		return $out;
	}
}
