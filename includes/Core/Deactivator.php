<?php
declare(strict_types=1);

namespace WSAISA\Core;

defined( 'ABSPATH' ) || exit;

use WSAISA\Content\ContentHooks;
use WSAISA\Frontend\FormShortcode;

/**
 * Runs on plugin deactivation. Keeps user data; only clears scheduled/transient state.
 */
final class Deactivator {

	/** @param bool $network_wide Whether a network administrator turns the plugin off for every site. */
	public static function deactivate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			// WordPress calls this once, on the main site, but every site has its own events and form values.
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $sites as $site ) {
				switch_to_blog( (int) $site );
				self::clear_site();
				restore_current_blog();
			}
		} else {
			self::clear_site();
		}
		flush_rewrite_rules();
	}

	private static function clear_site(): void {
		wp_unschedule_hook( ContentHooks::CRON_ACTION );
		// Visitors' unsent form values must not outlive the event that deletes them.
		FormShortcode::forget_all_retries();
	}
}
