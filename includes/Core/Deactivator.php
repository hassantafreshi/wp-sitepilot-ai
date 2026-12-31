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
		// WordPress calls this once, on the main site, but every site has its own events and form values.
		self::on_sites(
			$network_wide,
			static function () use ( $network_wide ): void {
				// A site that also turned the plugin on for itself keeps it running, and the other way round.
				$stays = $network_wide ? in_array( WSAISA_BASENAME, (array) get_option( 'active_plugins', array() ), true ) : is_multisite() && is_plugin_active_for_network( WSAISA_BASENAME );
				if ( ! $stays ) {
					self::clear_site();
				}
			}
		);
	}

	/** Run a task on this site, or on every site of the network. */
	public static function on_sites( bool $network_wide, callable $task ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$task();
			return;
		}
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site ) {
			switch_to_blog( (int) $site );
			$task();
			restore_current_blog();
		}
	}

	private static function clear_site(): void {
		ContentHooks::put_queue_away();
		// Visitors' unsent form values must not outlive the event that deletes them.
		FormShortcode::forget_all_retries();
		// WordPress makes the rules again on the next visit; now they would still get those of this plugin's post type.
		delete_option( 'rewrite_rules' );
	}
}
