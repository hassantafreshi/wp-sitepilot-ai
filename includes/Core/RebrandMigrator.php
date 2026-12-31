<?php
declare(strict_types=1);

namespace WSAISA\Core;

defined( 'ABSPATH' ) || exit;

use WSAISA\Chat\ConversationManager;
use WSAISA\Connectors\NativeFormConnector;
use WSAISA\Content\KnowledgeBase;

/**
 * Carries data across the `sitepilot-ai` → `whitestudio-ai-site-assistant` rename.
 *
 * Every persisted name the plugin owns changed with the rebrand: two custom
 * tables, the option keys, the two custom post types, the form-plan meta key,
 * and the indexing cron hook. Without this pass an upgraded site would look
 * factory-fresh — settings gone, knowledge base empty, saved forms invisible —
 * even though all the rows are still sitting in the database.
 *
 * Runs from the activation hook until it completes, guarded by
 * {@see self::DONE_OPTION}. While a legacy table could not be renamed, the
 * migration stays open, no empty table takes its place, and
 * {@see Schema::ensure_all()} runs it again.
 *
 * Note that the encrypted provider keys survive untouched: KeyVault derives its
 * encryption key from a salt that is deliberately frozen at the old slug, so
 * moving the ciphertext to a new option name is all that is required.
 */
final class RebrandMigrator {

	/** Set once the migration has completed, so it never runs twice. */
	private const DONE_OPTION = 'wsaisa_rebrand_migrated';

	/** Before the time in that option, on a site where the old plugin ran. */
	private const MOVED = 'sitepilot-ai ';

	private const OLD_PREFIX    = 'sitepilot_';
	private const OLD_AI_PREFIX = 'sitepilot_ai_';
	private const NEW_PREFIX    = 'wsaisa_';

	/** Seeded by the old plugin on activation. Without it the old plugin never ran here and nothing is migrated. */
	private const SIGNATURE = 'sitepilot_ai_settings';

	/** Every durable option the old plugin wrote. Another plugin may use the same prefix, so the prefix alone proves nothing. */
	private const OPTIONS = array(
		self::SIGNATURE,
		'sitepilot_ai_provider_key',
		'sitepilot_ai_embedding_key',
		'sitepilot_ai_handoff_secrets',
		'sitepilot_ai_wp_connector_key',
		'sitepilot_ai_logs',
		'sitepilot_ai_usage_log',
		'sitepilot_ai_usage_totals',
		'sitepilot_ai_monthly_budget',
		'sitepilot_ai_voice_usage_log',
		'sitepilot_kb_gaps',
		'sitepilot_kb_answer_cache',
		'sitepilot_kb_version',
	);

	/** Legacy table suffix => current table suffix. */
	private const TABLES = array(
		'sitepilot_kb'    => KnowledgeBase::TABLE_SUFFIX,
		'sitepilot_chats' => ConversationManager::TABLE,
	);

	/** Legacy post type => current post type. */
	private const POST_TYPES = array(
		'sitepilot_form'       => NativeFormConnector::POST_TYPE,
		'sitepilot_submission' => NativeFormConnector::SUBMISSION_TYPE,
	);

	private const OLD_META_KEY = '_sitepilot_form_plan';
	private const OLD_CRON     = 'sitepilot_ai_index_post';
	private const NEW_CRON     = 'wsaisa_index_post';

	/**
	 * Migrate legacy data, unless this site has already been migrated.
	 */
	public static function run(): void {
		if ( get_option( self::DONE_OPTION ) ) {
			return;
		}

		$ran = false !== get_option( self::SIGNATURE );
		if ( $ran ) {
			$tables_moved = self::migrate_tables();
			self::migrate_options();
			$post_ids = self::legacy_post_ids();
			self::migrate_post_types();
			self::migrate_post_meta();
			array_map( 'clean_post_cache', $post_ids ); // A persistent object cache would go on giving out the old type and no plan.
			self::migrate_cron();

			if ( ! $tables_moved ) {
				return;
			}
			delete_option( self::SIGNATURE );
		}

		add_option( self::DONE_OPTION, ( $ran ? self::MOVED : '' ) . gmdate( 'c' ), '', true ); // Read on every request, by ran_here().
	}

	/** Whether the old plugin ran on this site, so that its shortcodes may stand in the content. */
	public static function ran_here(): bool {
		$done = get_option( self::DONE_OPTION );

		return $done ? str_starts_with( (string) $done, self::MOVED ) : false !== get_option( self::SIGNATURE );
	}

	/**
	 * Whether rows of the old plugin still wait to be renamed to this table.
	 *
	 * @param string $table Full current table name.
	 */
	public static function awaits_rename( string $table ): bool {
		global $wpdb;

		if ( get_option( self::DONE_OPTION ) || false === get_option( self::SIGNATURE ) ) {
			return false;
		}
		foreach ( self::TABLES as $old_suffix => $new_suffix ) {
			if ( $wpdb->prefix . $new_suffix === $table ) {
				return self::table_exists( $wpdb->prefix . $old_suffix ) && ! self::table_exists( $table );
			}
		}
		return false;
	}

	/**
	 * Rename the two custom tables, keeping their rows.
	 *
	 * A legacy table is only renamed when the new name is not already present,
	 * so a partially migrated site cannot clobber live data with stale data.
	 *
	 * @return bool False when the database refused a rename, so it has to be tried again.
	 */
	private static function migrate_tables(): bool {
		global $wpdb;

		$complete = true;
		// Refusals are logged, not printed: this runs during activation, which must not produce output.
		$shown = $wpdb->hide_errors();

		foreach ( self::TABLES as $old_suffix => $new_suffix ) {
			$old = $wpdb->prefix . $old_suffix;
			$new = $wpdb->prefix . $new_suffix;

			if ( ! self::table_exists( $old ) || self::table_exists( $new ) ) {
				continue;
			}

			// A table name cannot be bound as a parameter, so both identifiers are
			// checked against the character set MySQL allows in an unquoted name
			// before they reach the query. Both are built from class constants and
			// $wpdb->prefix, so this can only fail if one of those is malformed.
			if ( ! self::is_safe_identifier( $old ) || ! self::is_safe_identifier( $new ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- identifiers come from constants and the WP prefix and are validated just above; a rename cannot be prepared.
			$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" );
			$complete = self::table_exists( $new ) && $complete;
		}

		$wpdb->show_errors( $shown );
		return $complete;
	}

	/**
	 * Whether a table name is safe to interpolate into a statement.
	 *
	 * @param string $identifier Fully qualified table name.
	 */
	private static function is_safe_identifier( string $identifier ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_]+$/', $identifier );
	}

	/** @phpstan-impure The answer changes after a rename. */
	private static function table_exists( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe during a one-off migration.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/**
	 * Move the old plugin's options to their new keys.
	 *
	 * The autoload flag is preserved so hot options stay hot and cold ones stay
	 * cold. The signature option is only copied here: run() deletes it at the
	 * end, because an unfinished migration needs it to continue.
	 */
	private static function migrate_options(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration over option names; there is no API to list options by prefix.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, autoload FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( self::OLD_PREFIX ) . '%'
			)
		);

		foreach ( (array) $rows as $row ) {
			$old = (string) $row->option_name;
			$new = self::rename_key( $old );

			// Never overwrite a value the rebuilt plugin has already written.
			if ( null === $new || null !== self::raw_option( $new ) ) {
				continue;
			}

			$value = get_option( $old );
			if ( false === $value ) {
				continue;
			}

			add_option( $new, $value, '', self::is_autoloaded( (string) $row->autoload ) );
			if ( self::SIGNATURE !== $old ) {
				delete_option( $old );
			}
		}
	}

	/**
	 * Interpret the raw `autoload` column as a boolean.
	 *
	 * WordPress 6.6 widened this column: besides the historical `yes`/`no` it
	 * now also stores `on`/`off` and the auto-managed `auto`, `auto-on` and
	 * `auto-off`. Comparing against `yes` alone would silently drop options on
	 * any modern install, so every "on" spelling is matched here.
	 */
	private static function is_autoloaded( string $autoload ): bool {
		return in_array( $autoload, array( 'yes', 'on', 'auto', 'auto-on' ), true );
	}

	/**
	 * Read an option without the `false`-means-missing ambiguity.
	 *
	 * An option legitimately holding `false` must not look absent, otherwise the
	 * migration would treat an already-migrated key as free and overwrite it.
	 */
	private static function raw_option( string $name ) {
		$sentinel = new \stdClass();
		$value    = get_option( $name, $sentinel );

		return $value === $sentinel ? null : $value;
	}

	/**
	 * Map a legacy key onto its new name, or null when it is not ours.
	 *
	 * `sitepilot_ai_` collapses to the new prefix because the product name now
	 * carries the "AI" itself: `sitepilot_ai_settings` → `wsaisa_settings`.
	 */
	private static function rename_key( string $old ): ?string {
		if ( ! in_array( $old, self::OPTIONS, true ) ) {
			return null;
		}
		$prefix = str_starts_with( $old, self::OLD_AI_PREFIX ) ? self::OLD_AI_PREFIX : self::OLD_PREFIX;

		return self::NEW_PREFIX . substr( $old, strlen( $prefix ) );
	}

	/** @return int[] The posts the next two methods change. */
	private static function legacy_post_ids(): array {
		global $wpdb;

		$types = array_keys( self::POST_TYPES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration; the cached copies are what this is about.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN (%s, %s) UNION SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", $types[0], $types[1], self::OLD_META_KEY ) ) );
	}

	/**
	 * Re-point existing forms and submissions at the renamed post types.
	 */
	private static function migrate_post_types(): void {
		global $wpdb;

		foreach ( self::POST_TYPES as $old => $new ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk column update; no per-post API would be sane here.
			$wpdb->update( $wpdb->posts, array( 'post_type' => $new ), array( 'post_type' => $old ) );
		}
	}

	/**
	 * Rename the stored form-plan meta key.
	 */
	private static function migrate_post_meta(): void {
		global $wpdb;

		// The slow_db_query sniff is aimed at meta_key in a WP_Query; here the two
		// are column names in a single UPDATE that runs once, at activation, so it
		// is disabled across the whole call rather than one line.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_key' => NativeFormConnector::META_KEY ),
			array( 'meta_key' => self::OLD_META_KEY )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	}

	/**
	 * Move pending indexing jobs onto the new hook name, arguments intact.
	 *
	 * Each event carries the post ID it should re-index, so the arguments have
	 * to travel with it — rescheduling a bare hook would hand the handler no
	 * post to work on. The whole cron array is walked because there is no public
	 * API to enumerate the pending events of a hook across every argument set.
	 *
	 * Timestamps in the past are pushed out a minute so a backlog cannot all
	 * fire inside the activation request.
	 */
	private static function migrate_cron(): void {
		$cron = _get_cron_array();
		if ( ! is_array( $cron ) ) {
			return;
		}

		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! isset( $hooks[ self::OLD_CRON ] ) || ! is_array( $hooks[ self::OLD_CRON ] ) ) {
				continue;
			}

			foreach ( $hooks[ self::OLD_CRON ] as $event ) {
				$args = ( isset( $event['args'] ) && is_array( $event['args'] ) ) ? $event['args'] : array();
				if ( false === wp_next_scheduled( self::NEW_CRON, $args ) ) {
					wp_schedule_single_event( max( (int) $timestamp, time() + 60 ), self::NEW_CRON, $args );
				}
			}
		}

		// Clears every pending event for the hook regardless of its arguments,
		// which wp_clear_scheduled_hook() alone would not do.
		wp_unschedule_hook( self::OLD_CRON );
	}
}
