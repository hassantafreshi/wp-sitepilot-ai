<?php
/**
 * Local WordPress contracts for table creation (WordPress.org review, December 2026).
 *
 * A schema version may be recorded only for a table that exists with every column; a refused table is
 * not queried, is reported to an administrator, and is created on a later request.
 *
 * Everything runs under a throwaway table prefix. Refusals are simulated by breaking the statement in
 * the "query" filter. The schema options and the retry marker are restored and the throwaway tables
 * dropped in finally, so the site's own tables are never touched.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use WSAISA\Admin\AdminMenu;
use WSAISA\Chat\ConversationManager;
use WSAISA\Chat\VisitorConversationStore;
use WSAISA\Content\ContentIndexer;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Core\Schema;
use WSAISA\Support\HandoffInbox;

global $wpdb;

$options = array( 'wsaisa_kb_schema', 'wsaisa_chats_schema', 'wsaisa_widget_chat_schema', 'wsaisa_handoff_inbox_schema' );
$missing = new stdClass();
$saved   = array();
foreach ( $options as $option ) {
	$saved[ $option ] = get_option( $option, $missing );
}
$original_user   = get_current_user_id();
$original_prefix = $wpdb->prefix;
$original_page   = $_GET['page'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- snapshot for restore.
$original_log    = ini_get( 'error_log' );
$test_prefix     = $original_prefix . 'qa' . strtolower( wp_generate_password( 5, false ) ) . '_';
$checks          = array();
$refuse          = '';
$ddl             = 0;

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

$database = static function ( string $query ) use ( &$refuse, &$ddl ): string {
	if ( 1 === preg_match( '/^\s*(CREATE TABLE|ALTER TABLE)\b/i', $query ) ) {
		++$ddl;
	}
	return '' !== $refuse && 1 === preg_match( $refuse, $query ) ? 'WSAISA_REFUSED ' . strtok( trim( $query ), '(' ) : $query;
};

$notice = static function ( string $page ): string {
	$_GET['page'] = $page;
	ob_start();
	( new AdminMenu() )->tables_notice();
	return (string) ob_get_clean();
};

try {
	// The refusals below are expected; keep them out of the site's debug.log.
	ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restored in finally.
	wp_set_current_user( 1 );
	switch_to_locale( 'en_US' );
	set_current_screen( 'plugins' );
	add_filter( 'query', $database );
	$wpdb->show_errors( true );
	$wpdb->prefix = $test_prefix;
	foreach ( $options as $option ) {
		delete_option( $option );
	}
	delete_transient( 'wsaisa_schema_retry' );

	$kb       = new KnowledgeBase();
	$chats    = new ConversationManager();
	$visitors = new VisitorConversationStore();
	$inbox    = new HandoffInbox();
	$tables   = array( $kb->table(), $chats->table(), $visitors->table(), $inbox->table() );

	// 1. Activation on a database that refuses every table.
	$refuse = '/^\s*CREATE TABLE/i';
	ob_start();
	Schema::ensure_all( true );
	$output = (string) ob_get_clean();
	$check( '' === $output, 'a refused table prints nothing during activation' );
	foreach ( $options as $option ) {
		$check( false === get_option( $option ), "no version is recorded for a table that was not created: {$option}" );
	}
	$check( Schema::missing_tables() === $tables, 'all four tables are reported as missing' );

	// 2. While they are missing, nothing queries them.
	ob_start();
	$recorded = $inbox->record( array( array( 'role' => 'user', 'content' => 'x' ) ), 'QA', 'qa@example.com', 'new' );
	$turn     = $visitors->append_turn( '', 'Question', 'Answer' );
	$quiet    = 0 === $recorded && 2 === count( $turn['messages'] ) && array() === $visitors->list() && 0 === $visitors->count() && null === $visitors->get( 1 )
		&& 0 === $chats->create() && array() === $chats->list() && null === $chats->get( 1 )
		&& 0 === $kb->get_stats()['total'] && array() === $kb->search( 'x' ) && array() === $kb->get_all()['items'] && '' === $kb->get_context_for_ai() && ! $kb->delete_by_post_id( 1 );
	$check( $quiet, 'the stores answer with empty results while their table is missing' );
	$check( '' === (string) ob_get_clean(), 'no store sends a query to a missing table' );
	$batch = ( new ContentIndexer() )->process_batch();
	$check( 'storage_unavailable' === ( $batch['code'] ?? '' ) && 0 === $batch['processed'], 'indexing stops with a reason before it calls the AI provider' );

	// 3. The administrator is told, on the Plugins screen and on the plugin's own screens only.
	$html = $notice( '' );
	$check( str_contains( $html, 'notice-error' ) && str_contains( $html, $inbox->table() ) && str_contains( $html, $visitors->table() ), 'the Plugins screen names the missing tables' );
	set_current_screen( 'plugins-network' );
	$check( str_contains( $notice( '' ), $inbox->table() ), 'the Plugins screen of the network admin names them too' );
	set_current_screen( 'dashboard' );
	$check( '' === $notice( '' ), 'other WordPress screens show no notice' );
	$check( str_contains( $notice( AdminMenu::SLUG_HOME ), 'notice-error' ), 'the plugin\'s own screens show the notice' );
	wp_set_current_user( 0 );
	$check( '' === $notice( AdminMenu::SLUG_HOME ), 'a user who cannot activate plugins sees no notice' );
	wp_set_current_user( 1 );

	// 4. Retry: not on every request, but by itself once the database accepts tables again.
	$ddl = 0;
	Schema::ensure_all();
	$check( 0 === $ddl, 'the next request does not repeat the failed statements' );
	$refuse = '';
	delete_transient( 'wsaisa_schema_retry' );
	Schema::ensure_all();
	$check( array() === Schema::missing_tables(), 'a later request creates every table without reactivation' );
	$check( false === get_transient( 'wsaisa_schema_retry' ) && '' === $notice( AdminMenu::SLUG_HOME ), 'the retry marker and the notice are gone' );
	$ddl = 0;
	Schema::ensure_all();
	$check( 0 === $ddl, 'verified tables cause no further schema statements' );
	$check( $inbox->record( array( array( 'role' => 'user', 'content' => 'x' ) ), 'QA', 'qa@example.com', 'new' ) > 0 && 1 === $inbox->count_new(), 'the handoff inbox stores threads after recovery' );
	$visitors->append_turn( '', 'Question', 'Answer' );
	$check( 1 === $visitors->count() && $chats->create( 'QA' ) > 0, 'the conversation stores work after recovery' );

	// 5. One refused table does not hold back the others, and only that one is reported.
	$wpdb->query( "DROP TABLE {$inbox->table()}" ); // phpcs:ignore WordPress.DB -- throwaway table.
	$refuse = '/^\s*CREATE TABLE \S*' . HandoffInbox::TABLE . '/i';
	Schema::ensure_all( true );
	$check( array( $inbox->table() ) === Schema::missing_tables(), 'activation checks recorded tables again and withdraws the version of one that is gone' );

	// 6. An older table whose upgrade is refused stays "not ready" until the column really exists.
	$refuse = '';
	Schema::ensure_all( true );
	$wpdb->query( "ALTER TABLE {$inbox->table()} DROP COLUMN archived_at" ); // phpcs:ignore WordPress.DB -- throwaway table.
	update_option( 'wsaisa_handoff_inbox_schema', '1' );
	$refuse = '/^\s*ALTER TABLE/i';
	ob_start();
	$upgraded = HandoffInbox::ensure_schema();
	$check( ! $upgraded && ! $inbox->is_ready() && '' === (string) ob_get_clean(), 'a refused column upgrade is not recorded as done' );
	$refuse = '';
	$check( HandoffInbox::ensure_schema() && $inbox->is_ready() && array() === $inbox->list( 1, 0, true ), 'the column is added on the next attempt' );

	// 7. A parallel request stored the version after this one had cached the options: the verified table is ready here at once.
	get_option( 'wsaisa_handoff_inbox_schema' );
	delete_option( 'wsaisa_handoff_inbox_schema' );
	$check( ! $inbox->is_ready(), 'without a recorded version the table is not used' );
	$wpdb->insert( // phpcs:ignore WordPress.DB -- stands in for the other request, which does not touch this one's cache.
		$wpdb->options,
		array(
			'option_name'  => 'wsaisa_handoff_inbox_schema',
			'option_value' => '3',
			'autoload'     => 'on',
		)
	);
	$check( HandoffInbox::ensure_schema() && $inbox->is_ready(), 'a version stored first by a parallel request does not leave the verified table unused' );
	$check( $inbox->record( array( array( 'role' => 'user', 'content' => 'x' ) ), 'QA', 'qa@example.com', 'new' ) > 0, 'that request stores its handoff' );
	$check( Schema::drop_with_site( array( 'core_table' ) ) === array_merge( array( 'core_table' ), $tables ), 'deleting a site of a network drops the four tables with it' );
} catch ( Throwable $error ) {
	$check( false, 'Schema contracts complete without a fatal error: ' . $error->getMessage() );
} finally {
	$refuse = '';
	if ( $wpdb->prefix === $test_prefix ) {
		foreach ( array( KnowledgeBase::TABLE_SUFFIX, ConversationManager::TABLE, VisitorConversationStore::TABLE, HandoffInbox::TABLE ) as $suffix ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$test_prefix}{$suffix}" ); // phpcs:ignore WordPress.DB -- throwaway table.
		}
	}
	$wpdb->prefix = $original_prefix;
	remove_filter( 'query', $database );
	foreach ( $saved as $option => $value ) {
		if ( $value === $missing ) {
			delete_option( $option );
		} else {
			update_option( $option, $value, true );
		}
	}
	delete_transient( 'wsaisa_schema_retry' );
	if ( null === $original_page ) {
		unset( $_GET['page'] );
	} else {
		$_GET['page'] = $original_page;
	}
	while ( is_locale_switched() ) {
		restore_previous_locale();
	}
	wp_set_current_user( $original_user );
	ini_set( 'error_log', (string) $original_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the value read above.
}

$failed = array_filter( $checks, static fn( array $row ): bool => ! $row['ok'] );
foreach ( $checks as $row ) {
	echo ( $row['ok'] ? 'PASS ' : 'FAIL ' ) . $row['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
