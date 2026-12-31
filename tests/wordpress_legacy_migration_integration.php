<?php
/**
 * Local WordPress contracts for taking over the data of the plugin's former name.
 *
 * Only data the former plugin really wrote is moved, only where it ran, and a table that could not be
 * renamed keeps waiting instead of being replaced by an empty one.
 *
 * The tables live under a throwaway prefix. Every option the test touches is restored in finally.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Content\KnowledgeBase;
use WSAISA\Connectors\NativeFormConnector;
use WSAISA\Core\Plugin;
use WSAISA\Core\RebrandMigrator;
use WSAISA\Core\Schema;
use WSAISA\Core\Settings;

global $wpdb;

$foreign = array(
	'sitepilot_license'        => 'OTHER-VENDOR',
	'sitepilot_theme_settings' => array( 'logo' => 'other' ),
);
$options = array_merge(
	array_keys( $foreign ),
	array( 'sitepilot_ai_settings', 'sitepilot_kb_gaps', 'wsaisa_license', 'wsaisa_theme_settings', 'wsaisa_rebrand_migrated', Settings::OPTION, 'wsaisa_kb_gaps', 'wsaisa_kb_schema', 'wsaisa_chats_schema', 'wsaisa_widget_chat_schema', 'wsaisa_handoff_inbox_schema' )
);
$missing = new stdClass();
$saved   = array();
foreach ( $options as $option ) {
	$saved[ $option ] = get_option( $option, $missing );
}
$original_prefix = $wpdb->prefix;
$original_log    = ini_get( 'error_log' );
$test_prefix     = $original_prefix . 'qa' . strtolower( wp_generate_password( 5, false ) ) . '_';
$old_table       = $test_prefix . 'sitepilot_kb';
$new_table       = $test_prefix . KnowledgeBase::TABLE_SUFFIX;
$checks          = array();
$refuse          = false;
$form            = 0;
$visit           = static function () use ( &$form ): string { // The content of a page from the time of the former plugin.
	remove_shortcode( 'sitepilot_form' );
	remove_shortcode( 'sitepilot_chat' );
	Plugin::instance()->on_init();
	return do_shortcode( 'Write to us [sitepilot_form id="' . $form . '"] or chat [sitepilot_chat].' );
};

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

$database = static function ( string $query ) use ( &$refuse ): string {
	return $refuse && 1 === preg_match( '/^\s*RENAME TABLE/i', $query ) ? 'WSAISA_REFUSED' : $query;
};

$reset = static function () use ( $options ): void {
	foreach ( $options as $option ) {
		delete_option( $option );
	}
	delete_transient( 'wsaisa_schema_retry' );
};

try {
	// The refused renames below are expected; keep them out of the site's debug.log.
	ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restored in finally.
	add_filter( 'query', $database );
	$wpdb->prefix = $test_prefix;

	// 1. Another product uses the same option prefix and the former plugin never ran here.
	$reset();
	foreach ( $foreign as $name => $value ) {
		add_option( $name, $value );
	}
	RebrandMigrator::run();
	$check(
		get_option( 'sitepilot_license' ) === $foreign['sitepilot_license'] && get_option( 'sitepilot_theme_settings' ) === $foreign['sitepilot_theme_settings']
		&& false === get_option( 'wsaisa_license' ) && false === get_option( 'wsaisa_theme_settings' ) && false !== get_option( 'wsaisa_rebrand_migrated' ),
		'options of another product are left alone where the former plugin never ran'
	);
	$check( ! RebrandMigrator::ran_here() && str_contains( $visit(), '[sitepilot_form id="0"] or chat [sitepilot_chat]' ), 'there its shortcodes mean nothing' );

	// 2. The former plugin ran here, next to that product, and the database refuses the rename.
	$reset();
	foreach ( $foreign as $name => $value ) {
		add_option( $name, $value );
	}
	add_option( 'sitepilot_ai_settings', array( 'model' => 'legacy-model' ) );
	add_option( 'sitepilot_kb_gaps', array( 'question' => 1 ) );
	Schema::ensure_all( true );
	$wpdb->query( "RENAME TABLE {$new_table} TO {$old_table}" ); // phpcs:ignore WordPress.DB -- throwaway table.
	$wpdb->insert( // phpcs:ignore WordPress.DB -- throwaway table.
		$old_table,
		array(
			'post_id' => 1,
			'title'   => 'Legacy answer',
			'summary' => 'Legacy summary',
		)
	);
	register_post_type( 'sitepilot_form' );
	$form = (int) wp_insert_post( array( 'post_title' => 'Old form', 'post_status' => 'publish', 'post_type' => 'sitepilot_form' ) ); // phpcs:ignore
	add_post_meta( $form, '_sitepilot_form_plan', array( 'title' => 'Old form', 'fields' => array( array( 'key' => 'name', 'type' => 'text', 'label' => 'Your old name', 'required' => true ) ) ) ); // phpcs:ignore
	unregister_post_type( 'sitepilot_form' );
	$in_cache = 'sitepilot_form' === get_post( $form )->post_type && '' === get_post_meta( $form, NativeFormConnector::META_KEY, true );
	$refuse   = true;
	delete_option( 'wsaisa_rebrand_migrated' );
	add_option( 'sitepilot_ai_settings', array( 'model' => 'legacy-model' ) );
	RebrandMigrator::run();
	Schema::ensure_all( true );
	$check( $new_table !== (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_table ) ), 'no empty table is created over an unmigrated one' ); // phpcs:ignore WordPress.DB -- schema probe.
	$check( in_array( $new_table, Schema::missing_tables(), true ), 'the table that waits for its rename is reported as missing' );
	$check( 'legacy-model' === ( get_option( Settings::OPTION )['model'] ?? '' ) && false === get_option( 'wsaisa_rebrand_migrated' ), 'the settings already work and the migration stays open' );
	$check( $in_cache && NativeFormConnector::POST_TYPE === get_post( $form )->post_type && is_array( get_post_meta( $form, NativeFormConnector::META_KEY, true ) ), 'a form that was in the object cache is read again under its new type' );
	$page = $visit();
	$check( str_contains( $page, 'Your old name' ) && ! str_contains( $page, '[sitepilot' ), 'a page with the old shortcodes shows the form, also while the migration is open' );

	// 3. The database accepts the rename on a later request, without reactivation.
	$refuse = false;
	delete_transient( 'wsaisa_schema_retry' );
	Schema::ensure_all();
	$check(
		array() === Schema::missing_tables() && '1' === (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$new_table} WHERE title = 'Legacy answer'" ), // phpcs:ignore WordPress.DB -- throwaway table.
		'the next attempt keeps the old rows'
	);
	$check(
		array( 'question' => 1 ) === get_option( 'wsaisa_kb_gaps' ) && false === get_option( 'sitepilot_ai_settings' ) && false === get_option( 'sitepilot_kb_gaps' ) && false !== get_option( 'wsaisa_rebrand_migrated' ),
		'the former plugin\'s options moved and the migration is closed'
	);
	$page = $visit();
	$check( RebrandMigrator::ran_here() && str_contains( $page, 'Your old name' ) && ! str_contains( $page, '[sitepilot' ), 'and after it is closed' );
	$check(
		get_option( 'sitepilot_license' ) === $foreign['sitepilot_license'] && get_option( 'sitepilot_theme_settings' ) === $foreign['sitepilot_theme_settings'] && false === get_option( 'wsaisa_license' ),
		'the other product keeps its options here too'
	);
} catch ( Throwable $error ) {
	$check( false, 'Migration contracts complete without a fatal error: ' . $error->getMessage() );
} finally {
	$refuse = false;
	if ( $wpdb->prefix === $test_prefix ) {
		foreach ( array( 'sitepilot_kb', KnowledgeBase::TABLE_SUFFIX, 'wsaisa_chats', 'wsaisa_widget_chats', 'wsaisa_handoffs' ) as $suffix ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$test_prefix}{$suffix}" ); // phpcs:ignore WordPress.DB -- throwaway table.
		}
	}
	$wpdb->prefix = $original_prefix;
	if ( $form > 0 ) {
		wp_delete_post( $form, true );
	}
	remove_filter( 'query', $database );
	$reset();
	foreach ( $saved as $option => $value ) {
		if ( $value !== $missing ) {
			update_option( $option, $value );
		}
	}
	ini_set( 'error_log', (string) $original_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the value read above.
}

$failed = array_filter( $checks, static fn( array $row ): bool => ! $row['ok'] );
foreach ( $checks as $row ) {
	echo ( $row['ok'] ? 'PASS ' : 'FAIL ' ) . $row['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
