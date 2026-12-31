<?php
declare(strict_types=1);

namespace WSAISA\Core;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\NativeFormConnector;
use WSAISA\Content\ContentHooks;

/**
 * Runs on plugin activation.
 */
final class Activator {

	/** @param bool $network_wide Whether a network administrator turns the plugin on for every site. */
	public static function activate( bool $network_wide = false ): void {
		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			deactivate_plugins( WSAISA_BASENAME );
			wp_die(
				esc_html__( 'WhiteStudio AI Site Assistant requires PHP 8.1 or higher.', 'whitestudio-ai-site-assistant' ),
				esc_html__( 'Plugin activation error', 'whitestudio-ai-site-assistant' ),
				array( 'back_link' => true )
			);
		}

		/*
		 * Carry data over from the pre-rebrand names before anything reads or
		 * seeds an option, otherwise the defaults below would be written first
		 * and the migration would then decline to overwrite them.
		 */
		RebrandMigrator::run();

		NativeFormConnector::register_post_types();
		flush_rewrite_rules();

		// Seed default settings if none exist.
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults() );
		}

		// Knowledge Base, admin chats, visitor conversations and handoff inbox. A table the
		// database refuses is reported by AdminMenu::tables_notice() and tried again later.
		Schema::ensure_all( true );

		// WordPress calls this once for a whole network; the other sites set themselves up when they are first
		// opened, but the index jobs put away at deactivation would stay there.
		Deactivator::on_sites( $network_wide, array( ContentHooks::class, 'restore_queue' ) );
	}
}
