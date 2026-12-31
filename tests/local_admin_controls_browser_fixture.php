<?php
/**
 * Prepares and restores the state admin_controls_browser_matrix.cjs needs.
 *
 * Prepare snapshots the settings, the key, the handoff credentials and the activity log (including "the option did not
 * exist"), stores a dummy connection and dummy handoff credentials, and indexes one marker-named post.
 * Restore puts the options back exactly and deletes that post. Nothing is requested or delivered.
 */

declare(strict_types=1);

$mode = $argv[1] ?? 'prepare';
if ( ! in_array( $mode, array( 'prepare', 'restore' ), true ) ) {
	fwrite( STDERR, "Usage: php local_admin_controls_browser_fixture.php prepare|restore\n" );
	exit( 64 );
}

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Content\KnowledgeBase;
use WSAISA\Core\Settings;
use WSAISA\Logging\Logger;

const FIXTURE_OPTION  = 'wsaisa_admin_controls_browser_fixture';
const FIXTURE_OPTIONS = array( Settings::OPTION, Settings::KEY_OPTION, Settings::HANDOFF_SECRET_OPTION, 'wsaisa_logs' );

$restore = static function (): void {
	$record = get_option( FIXTURE_OPTION, null );
	if ( ! is_array( $record ) ) {
		return;
	}
	foreach ( FIXTURE_OPTIONS as $option ) {
		if ( array_key_exists( $option, $record['options'] ) ) {
			update_option( $option, $record['options'][ $option ], false );
		} else {
			delete_option( $option );
		}
	}
	$post_id = (int) ( $record['post'] ?? 0 );
	if ( $post_id > 0 ) {
		( new KnowledgeBase() )->delete_by_post_id( $post_id );
		wp_delete_post( $post_id, true );
	}
	delete_option( FIXTURE_OPTION );
};

$restore();
if ( 'restore' === $mode ) {
	echo "Admin controls browser fixture removed.\n";
	exit( 0 );
}

$record = array( 'options' => array() );
foreach ( FIXTURE_OPTIONS as $option ) {
	$value = get_option( $option, null );
	if ( null !== $value ) {
		$record['options'][ $option ] = $value;
	}
}
update_option( FIXTURE_OPTION, $record, false );

try {
	$record['post'] = wp_insert_post(
		array(
			'post_status' => 'publish',
			'post_title'  => 'AI Site Assistant QA · admin controls',
		)
	);
	update_option( FIXTURE_OPTION, $record, false );
	wp_clear_scheduled_hook( 'wsaisa_index_post', array( $record['post'] ) );

	Settings::update(
		array(
			'provider'                 => 'openai',
			'base_url'                 => 'https://api.openai.com/v1',
			'model'                    => 'gpt-qa-1',
			'key_management'           => 'keyvault',
			'public_assistant_enabled' => true,
			'form_composer_enabled'    => true,
			'default_form_status'      => 'publish',
			'widget'                   => array(
				'enabled'                  => true,
				'position'                 => 'bottom-right',
				'handoff_telegram_enabled' => true,
				'handoff_telegram_chat'    => '-100200',
				'handoff_twilio_enabled'   => true,
				'handoff_twilio_from'      => '+15550000000',
				'handoff_twilio_to'        => '+15553334444',
			),
		)
	);
	Settings::set_api_key( 'sk-qa-1234567890' );
	foreach ( array( 'handoff_telegram_token', 'handoff_twilio_sid', 'handoff_twilio_token' ) as $key ) {
		Settings::set_handoff_secret( $key, 'qa-dummy' );
	}

	( new Logger() )->log( 'info', 'qa.admin_controls', 'Local fixture only.' );

	$kb = new KnowledgeBase();
	$kb->create_table();
	$kb->upsert(
		array(
			'post_id'      => $record['post'],
			'post_type'    => 'post',
			'title'        => 'AI Site Assistant QA · admin controls',
			'summary'      => 'Local fixture only.',
			'keywords'     => 'qa',
			'category'     => 'Testing',
			'content_type' => 'article',
			'content_hash' => hash( 'sha256', 'admin-controls' ),
			'token_count'  => 1,
		)
	);
	echo "Admin controls browser fixture ready.\n";
} catch ( Throwable $error ) {
	$restore();
	fwrite( STDERR, $error->getMessage() . PHP_EOL );
	exit( 1 );
}
