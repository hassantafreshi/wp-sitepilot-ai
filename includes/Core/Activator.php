<?php
declare(strict_types=1);

namespace WSAISA\Core;

use WSAISA\Connectors\NativeFormConnector;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Chat\ConversationManager;
use WSAISA\Support\HandoffInbox;
use WSAISA\Chat\VisitorConversationStore;

/**
 * Runs on plugin activation.
 */
final class Activator {

	public static function activate(): void {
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

		// Create the Knowledge Base table.
		$kb = new KnowledgeBase();
		$kb->create_table();

		// Create the Conversations table.
		$chat = new ConversationManager();
		$chat->create_table();

		// Create the private visitor-initiated handoff inbox table.
		HandoffInbox::ensure_schema();
		VisitorConversationStore::ensure_schema();
	}
}
