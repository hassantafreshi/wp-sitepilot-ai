<?php
/**
 * Local WordPress integration checks for the mockup-aligned Answer Desk Voice
 * tab. No recording, provider request or browser speech request is made.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Admin\AnswerConversationsPage;
use WSAISA\Admin\AnswerDeskNavigation;
use WSAISA\Core\Settings;

$missing           = new stdClass();
$original_settings = get_option( Settings::OPTION, $missing );
$original_get      = $_GET;
$original_user_id  = get_current_user_id();
$checks            = array();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

$render_voice = static function (): string {
	$_GET['tab'] = 'voice';
	ob_start();
	( new AnswerConversationsPage() )->render();
	return (string) ob_get_clean();
};

try {
	wp_set_current_user( 1 );
	Settings::update(
		array(
			'public_assistant_enabled' => true,
			'voice_model'              => 'whisper-1',
			'widget'                   => array_merge(
				Settings::widget_defaults(),
				array(
					'enabled'       => true,
					'voice_enabled' => true,
					'voice_auto'    => true,
					'voice_name'    => 'A stale stored voice name',
				)
			),
		)
	);
	$tabs   = AnswerDeskNavigation::subtabs( AnswerDeskNavigation::TAB_VOICE );
	$markup = $render_voice();

	$check(
		array( 'conversations', 'widget', 'handoff', 'voice' ) === array_column( $tabs, 'id' )
		&& false !== strpos( (string) $tabs[3]['url'], 'page=wsaisa-conversations&tab=voice' )
		&& false !== strpos( $markup, 'data-sp-answer-desk' )
		&& false !== strpos( $markup, 'data-sp-answer-tab="voice"' )
		&& false !== strpos( $markup, 'data-sp-voice-settings' ),
		'Voice is served from the canonical Answer Desk route with the four mockup tabs in order'
	);
	$check(
		'Voice' === (string) $tabs[3]['label']
		&& false === strpos( $markup, 'Real-time voice' )
		&& false === strpos( $markup, 'Realtime stream' )
		&& false === strpos( $markup, 'data-sp-voice-realtime-locked' )
		&& false === strpos( $markup, 'data-sp-voice-engine-locked' )
		&& false === strpos( $markup, 'data-sp-voice-bargein-locked' )
		&& false === strpos( $markup, 'Let visitors interrupt' )
		&& false === strpos( $markup, 'is-locked' )
		&& false === strpos( $markup, 'in this release' )
		&& false === stripos( $markup, 'not available' )
		&& false === strpos( $markup, 'sp-answer-voice-choice' ),
		'The Voice tab is named "Voice" and shows no realtime placeholder, locked engine row, disabled interrupt switch or fixed choice chips'
	);
	$check(
		false !== strpos( $markup, 'data-sp-voice-how' )
		&& false !== strpos( $markup, 'your connected AI provider transcribes it' )
		&& false !== strpos( $markup, 'data-sp-voice-reply-voice' )
		&& false !== strpos( $markup, 'Replies use the speech voice of the visitor’s browser' )
		&& false !== strpos( $markup, 'data-sp-voice-language' ),
		'The Voice tab describes how voice works and states the reply voice and language as plain facts'
	);
	$check(
		false !== strpos( $markup, 'data-sp-voice-engine="transcribe"' )
		&& false !== strpos( $markup, 'data-sp-voice-auto-toggle' )
		&& false !== strpos( $markup, 'data-sp-voice-test' )
		&& false !== strpos( $markup, 'Plays locally in this administrator’' )
		&& false !== strpos( $markup, 'STT model: whisper-1' ),
		'The Voice tab connects only the implemented transcribe-and-browser-speak controls and identifies the STT model'
	);
	$check(
		false === strpos( $markup, 'A stale stored voice name' )
		&& false === strpos( $markup, 'voice_responses_enabled' )
		&& false === strpos( $markup, 'name="voice_model"' )
		&& false === strpos( $markup, 'name="widget[voice_enabled]"' ),
		'Canonical Voice keeps device-specific legacy fields and unrelated settings out of the mockup surface'
	);
} finally {
	$_GET = $original_get;
	if ( $original_settings === $missing ) {
		delete_option( Settings::OPTION );
	} else {
		update_option( Settings::OPTION, $original_settings, false );
	}
	wp_set_current_user( $original_user_id );
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
