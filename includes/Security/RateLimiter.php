<?php
declare(strict_types=1);

namespace WSAISA\Security;

defined( 'ABSPATH' ) || exit;

use WSAISA\Support\OptionLock;

/**
 * Small, privacy-preserving fixed-window limiter for unauthenticated and
 * privileged REST actions. The stored transient contains only a keyed hash of
 * the caller identity; raw IP addresses are never persisted by this class.
 */
final class RateLimiter {

	private const PREFIX = 'wsaisa_rate_';

	public static function allow( string $scope, int $limit, int $window_seconds ): bool {

		if ( $limit < 1 || $window_seconds < 1 ) {
			return false;
		}

		$scope = sanitize_key( $scope );
		if ( '' === $scope ) {
			return false;
		}

		$key = self::PREFIX . $scope . '_' . self::identity_hash( $scope );

		// Locked, so that parallel requests cannot all read the same count and pass together.
		return OptionLock::with_lock(
			$key,
			static function () use ( $key, $limit, $window_seconds ): bool {
				$now    = time();
				$window = get_transient( $key );
				if ( ! is_array( $window ) || (int) ( $window['reset'] ?? 0 ) <= $now ) {
					$window = array(
						'count' => 0,
						'reset' => $now + $window_seconds,
					);
				}
				if ( (int) $window['count'] >= $limit ) {
					return false;
				}

				++$window['count'];
				// The window keeps the end it opened with. Renewing it on every request would never let a
				// steady visitor, or an office behind one address, start again at zero.
				set_transient( $key, $window, $window['reset'] - $now );

				return true;
			}
		);
	}

	private static function identity_hash( string $scope ): string {

		$user_id = get_current_user_id();
		if ( $user_id > 0 && str_starts_with( $scope, 'admin_' ) ) {
			$identity = 'user:' . $user_id;
		} else {
			/*
			 * Do not trust X-Forwarded-For, X-Real-IP, or CDN-specific headers.
			 * Those headers are client-controlled unless a site has explicitly
			 * configured and validated trusted proxies. REMOTE_ADDR is the safe
			 * default for a WordPress plugin.
			 */
			$ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			$ip       = false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
			$identity = 'ip:' . $ip;
		}

		return hash_hmac( 'sha256', $identity, wp_salt( 'auth' ) );
	}
}
