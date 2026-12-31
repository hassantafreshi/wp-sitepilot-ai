<?php
/**
 * Local WordPress integration checks for Answer Desk Conversations.
 *
 * The test uses a UUID-scoped VisitorConversationStore fixture. It never calls
 * an AI provider, a remote URL, or a delivery channel.
 *
 * Run: C:\xampp\php\php.exe tests\wordpress_answer_conversations_integration.php
 */
declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\xampp\htdocs\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Admin\AnswerConversationsPage;
use WSAISA\Chat\VisitorConversationStore;
use WSAISA\Core\Settings;

wp_set_current_user( 1 );

$checks            = array();
$missing           = new stdClass();
$original_settings = get_option( Settings::OPTION, $missing );
$conversation_token = '';
$page_tokens        = array();
$source_post_id    = 0;
$store             = new VisitorConversationStore();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'name' => $name,
		'ok'   => $ok,
	);
};

$set_logging = static function ( bool $enabled ): void {
	$settings                                  = Settings::defaults();
	$settings['public_assistant_enabled']      = true;
	$settings['widget']                        = Settings::widget_defaults();
	$settings['widget']['enabled']             = true;
	$settings['widget']['conversation_logging_enabled'] = $enabled;
	update_option( Settings::OPTION, $settings, false );
};

$render_page = static function ( ?Closure $conversation_lister = null ): string {
	ob_start();
	( new AnswerConversationsPage( $conversation_lister ) )->render();
	return (string) ob_get_clean();
};

try {
	VisitorConversationStore::ensure_schema();

	$set_logging( false );
	$logging_off_markup = $render_page( static fn(): array => array() );
	$check(
		false !== strpos( $logging_off_markup, 'data-sp-answer-desk' )
		&& false !== strpos( $logging_off_markup, 'data-sp-answer-tab="conversations"' )
		&& false !== strpos( $logging_off_markup, 'data-sp-answer-state="logging-off"' )
		&& false === strpos( $logging_off_markup, 'data-sp-answer-conversation-list' )
		&& false === strpos( $logging_off_markup, 'data-sp-answer-conversation' ),
		'Conversations exposes the canonical logging-off state without a retained-conversation list'
	);
	$recording_url = esc_url( admin_url( 'admin.php?page=wsaisa-widget#sp-wz-recording' ) );
	$check(
		false !== strpos( $logging_off_markup, 'href="' . $recording_url . '"' ),
		'The logging-off state links to the recording setting itself'
	);

	$set_logging( true );
	$empty_markup = $render_page( static fn(): array => array() );
	$check(
		false !== strpos( $empty_markup, 'data-sp-answer-desk' )
		&& false !== strpos( $empty_markup, 'data-sp-answer-tab="conversations"' )
		&& false !== strpos( $empty_markup, 'data-sp-answer-state="empty"' )
		&& false === strpos( $empty_markup, 'data-sp-answer-conversation-list' )
		&& false === strpos( $empty_markup, 'data-sp-answer-conversation' ),
		'Conversations exposes the canonical empty state when opt-in recording has no retained data'
	);

	$source_post_id = wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'AI Site Assistant Answer Desk source fixture',
			'post_content' => 'Temporary source for the Answer Desk Conversations integration check.',
		),
		true
	);
	if ( is_wp_error( $source_post_id ) ) {
		$source_post_id = 0;
	}

	$source_title = 'AI Site Assistant Answer Desk source fixture';
	$source_url   = $source_post_id > 0 ? (string) get_permalink( $source_post_id ) : '';
	$question     = 'What are the Answer Desk fixture support hours?';
	$answer       = 'The Answer Desk fixture is answered from its retained source.';
	$conversation_token = wp_generate_uuid4();
	$stored = $store->append_turn(
		$conversation_token,
		$question,
		$answer,
		array(
			array(
				'title' => $source_title,
				'url'   => $source_url,
			),
		)
	);
	$stored_messages = (array) ( $stored['messages'] ?? array() );
	$stored_rows     = array_values(
		array_filter(
			$store->list(),
			static fn( array $item ): bool => $conversation_token === (string) ( $item['session_token'] ?? '' )
		)
	);

	$ready_markup = $render_page( static fn(): array => $stored_rows );
	$check(
		$source_post_id > 0
		&& '' !== $source_url
		&& 2 === count( $stored_messages )
		&& false !== strpos( $ready_markup, 'data-sp-answer-desk' )
		&& false !== strpos( $ready_markup, 'data-sp-answer-tab="conversations"' )
		&& false !== strpos( $ready_markup, 'data-sp-answer-state="ready"' )
		&& 1 === substr_count( $ready_markup, 'data-sp-answer-conversation-list' )
		&& false !== strpos( $ready_markup, 'data-sp-answer-conversation' )
		&& false !== strpos( $ready_markup, esc_html( $question ) )
		&& false !== strpos( $ready_markup, esc_html( $answer ) )
		&& false !== strpos( $ready_markup, 'data-sp-answer-time' ),
		'Conversations renders its real retained title, time, and message fixture in the ready state'
	);
	$check(
		false !== strpos( $ready_markup, 'data-sp-answer-source' )
		&& false !== strpos( $ready_markup, esc_html( $source_title ) )
		&& false !== strpos( $ready_markup, esc_url( $source_url ) ),
		'Conversations renders an actual stored assistant citation as a source link'
	);
	$check(
		false === stripos( $ready_markup, '94% answered without you' )
		&& false === stripos( $ready_markup, 'Visitor ·' )
		&& false === stripos( $ready_markup, 'Needs a person' )
		&& false === stripos( $ready_markup, 'AI Site Assistant is writing a reply' ),
		'Conversations does not invent confidence, geography, or live-status data'
	);
	$check(
		false === strpos( $ready_markup, 'data-sp-answer-pagination' ),
		'A list that fits on one page shows no pagination'
	);

	// The card and the transcript are plain text, so Markdown markers go; what the visitor typed stays.
	$markdown_rows = $stored_rows;
	foreach ( $markdown_rows as &$markdown_row ) {
		$markdown_row['messages'] = array(
			array( 'role' => 'user', 'content' => 'Is it **really** 2*3*4?' ),
			array( 'role' => 'assistant', 'content' => 'It takes **2 days**, see [the page](https://example.com/).' ),
		);
	}
	unset( $markdown_row );
	$markdown_markup = $render_page( static fn(): array => $markdown_rows );
	$check(
		2 === substr_count( $markdown_markup, 'It takes 2 days, see the page.' ) && 2 === substr_count( $markdown_markup, 'Is it **really** 2*3*4?' ),
		'An answer is shown without Markdown markers in the card and in the transcript'
	);

	// The small previews follow the theme and the palette; the standard look carries no colours of its own.
	Settings::update(
		array(
			'widget' => array(
				'theme'         => 'dark',
				'custom_colors' => true,
				'colors'        => array( 'head_from' => '#b91c1c' ),
			),
		)
	);
	$dark_card = $render_page( static fn(): array => $stored_rows );
	ob_start();
	( new \WSAISA\Admin\AnswerDeskWidgetPage() )->render();
	$dark_tab = (string) ob_get_clean();
	$set_logging( true );
	$dark_background = '--sp-wp-msgs:' . Settings::widget_derived_colors( '#202a8d', 'dark' )['msgs'] . ';';
	$check(
		str_contains( $dark_card, ' sp-widget-palette"' ) && str_contains( $dark_card, '--sp-wp-head-from:#b91c1c;' ) && str_contains( $dark_card, $dark_background )
		&& str_contains( $dark_tab, ' sp-widget-palette"' ) && str_contains( $dark_tab, '--sp-wp-head-from:#b91c1c;' ) && str_contains( $dark_tab, $dark_background )
		&& ! str_contains( $ready_markup, 'sp-widget-palette' ),
		'The previews in Conversations and Widget show a dark theme and a custom palette'
	);

	// Turning recording, the widget or the integration off hides nothing that is already stored.
	$set_logging( false );
	$kept_logging_off = $render_page( static fn(): array => $stored_rows );
	Settings::update( array( 'widget' => array( 'enabled' => false ) ) );
	$kept_widget_off = $render_page( static fn(): array => $stored_rows );
	Settings::update( array( 'public_assistant_enabled' => false ) );
	$kept_desk_off = $render_page( static fn(): array => $stored_rows );
	$set_logging( true );
	$check(
		false !== strpos( $kept_logging_off, esc_html( $question ) )
		&& false !== strpos( $kept_logging_off, 'Conversation recording is off.' )
		&& false !== strpos( $kept_logging_off, 'href="' . $recording_url . '"' )
		&& false === strpos( $ready_markup, 'Conversation recording is off.' ),
		'Stored conversations stay readable when recording is off, with a notice that links to the setting'
	);
	$check(
		false !== strpos( $kept_widget_off, esc_html( $question ) )
		&& false !== strpos( $kept_widget_off, 'its widget is hidden from visitors' )
		&& false !== strpos( $kept_desk_off, esc_html( $question ) )
		&& false !== strpos( $kept_desk_off, 'Answer Desk is turned off in Integrations' ),
		'Stored conversations stay readable when the widget or the Answer Desk is off'
	);

	// More than one page of recorded conversations: older ones are reachable through ?paged= links.
	$original_get = $_GET;
	$needed       = max( 0, 51 - $store->count() );
	for ( $i = 0; $i < $needed; $i++ ) {
		$page_token    = wp_generate_uuid4();
		$page_tokens[] = $page_token;
		$store->append_turn( $page_token, 'Pagination fixture question ' . $i, 'Pagination fixture answer ' . $i );
	}
	$total = $store->count();
	unset( $_GET['paged'], $_GET['tab'] );
	$first_page = $render_page();
	$_GET['paged'] = (string) (int) ceil( $total / 50 );
	$last_page = $render_page();
	$_GET['paged'] = '999';
	$past_end  = $render_page();
	$_GET      = $original_get;
	$check(
		$total > 50
		&& 50 === substr_count( $first_page, 'data-sp-answer-conversation>' )
		&& false !== strpos( $first_page, 'data-sp-answer-pagination' )
		&& false !== strpos( $first_page, number_format_i18n( $total ) . ' recorded threads' )
		&& false !== strpos( $first_page, 'Showing 1–50 of ' . number_format_i18n( $total ) )
		&& 1 === preg_match( '/data-sp-answer-page="older" href="[^"]*tab=conversations[^"]*paged=2"/', $first_page )
		&& false === strpos( $first_page, 'data-sp-answer-page="newer"' ),
		'The first page shows 50 conversations, the real total and a link to older conversations'
	);
	$check(
		false !== strpos( $last_page, 'data-sp-answer-page="newer"' )
		&& false === strpos( $last_page, 'data-sp-answer-page="older"' )
		&& ( $total - 50 * ( (int) ceil( $total / 50 ) - 1 ) ) === substr_count( $last_page, 'data-sp-answer-conversation>' )
		&& $last_page === $past_end,
		'The last page shows the remaining conversations with a link back, and a page past the end shows the last page'
	);
} finally {
	global $wpdb;
	foreach ( array_merge( array( $conversation_token ), $page_tokens ) as $fixture_token ) {
		if ( '' !== $fixture_token ) {
			$wpdb->delete( $store->table(), array( 'session_token' => $fixture_token ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- removes only this test's UUID-scoped fixtures.
		}
	}
	if ( $source_post_id > 0 ) {
		wp_delete_post( $source_post_id, true );
	}
	if ( $original_settings === $missing ) {
		delete_option( Settings::OPTION );
	} else {
		update_option( Settings::OPTION, $original_settings, false );
	}
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
