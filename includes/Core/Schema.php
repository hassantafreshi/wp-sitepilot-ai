<?php
declare(strict_types=1);

namespace WSAISA\Core;

use WSAISA\Chat\ConversationManager;
use WSAISA\Chat\VisitorConversationStore;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Support\HandoffInbox;

/**
 * Creates the plugin's tables and records which of them are really there.
 *
 * dbDelta() reports the statements it tried, not whether the database accepted
 * them. A table's schema version is therefore stored only after the table has
 * been read back with every column. Until then the table counts as missing: its
 * class does not query it, creation is tried again, and an administrator is told.
 */
final class Schema {

	/** Present while a recent attempt failed, so a site that refuses the tables does not run DDL on every request. */
	private const RETRY_TRANSIENT = 'wsaisa_schema_retry';
	private const RETRY_SECONDS   = 300;

	/**
	 * Create or upgrade every table that is not at its current version.
	 *
	 * @param bool $force Check every table now, whatever is recorded and however recent the last failure is (activation).
	 */
	public static function ensure_all( bool $force = false ): void {
		if ( ! $force ) {
			if ( array() === self::missing_tables() || false !== get_transient( self::RETRY_TRANSIENT ) ) {
				return;
			}
			// Tables under the pre-rebrand names are renamed before an empty one could take their place.
			RebrandMigrator::run();
		}

		KnowledgeBase::ensure_schema( $force );
		ConversationManager::ensure_schema( $force );
		VisitorConversationStore::ensure_schema( $force );
		HandoffInbox::ensure_schema( $force );

		if ( array() === self::missing_tables() ) {
			delete_transient( self::RETRY_TRANSIENT );
		} else {
			set_transient( self::RETRY_TRANSIENT, 1, self::RETRY_SECONDS );
		}
	}

	/**
	 * Tables that could not be created or upgraded.
	 *
	 * @return string[] Full table names.
	 */
	public static function missing_tables(): array {
		$missing = array();
		foreach ( array( new KnowledgeBase(), new ConversationManager(), new VisitorConversationStore(), new HandoffInbox() ) as $store ) {
			if ( ! $store->is_ready() ) {
				$missing[] = $store->table();
			}
		}
		return $missing;
	}

	/** Whether the table was verified at this version. */
	public static function is_current( string $option, string $version ): bool {
		return get_option( $option, '' ) === $version;
	}

	/**
	 * Bring one table to a schema version and record that version only on success.
	 *
	 * @param callable():bool $create Creates or upgrades the table and returns whether it is complete.
	 */
	public static function ensure( string $option, string $version, callable $create, bool $force = false ): bool {
		if ( ! $force && self::is_current( $option, $version ) ) {
			return true;
		}
		if ( ! $create() ) {
			delete_option( $option );
			return false;
		}
		// Autoloaded: this is read on every request, before anything decides whether a table is needed.
		update_option( $option, $version, true );
		return true;
	}

	/**
	 * Run dbDelta() and check its result against the database.
	 *
	 * @param string[] $columns Columns the table must have afterwards.
	 */
	public static function create_table( \wpdb $db, string $table, string $sql, array $columns ): bool {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// A refused statement is still written to the debug log. It is not printed, because output
		// during activation is reported as "unexpected output" and breaks redirects and REST replies.
		$shown = $db->hide_errors();
		dbDelta( $sql );
		$db->show_errors( $shown );

		return self::has_columns( $db, $table, $columns );
	}

	/** @param string[] $columns */
	private static function has_columns( \wpdb $db, string $table, array $columns ): bool {
		// A missing table is an expected answer here, not an error to log.
		$suppressed = $db->suppress_errors( true );
		$found      = $db->get_col( "SHOW COLUMNS FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- schema probe; the name is $wpdb->prefix plus a class constant.
		$db->suppress_errors( $suppressed );

		return array() === array_diff( $columns, array_map( 'strtolower', $found ) );
	}
}
