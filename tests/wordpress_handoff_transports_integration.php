<?php
/**
 * Local WordPress checks for the Twilio and Telegram handoff transports.
 *
 * Every HTTP request is answered in memory by pre_http_request, so nothing reaches Twilio or
 * Telegram. The checks cover the Twilio "Check connection" URL, its translated result without a
 * made-up account type, and the exact message bodies both transports send (no PDF attachment,
 * no messaging-service override, HTML parse mode only). Settings and secrets are restored.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Core\Settings;
use WSAISA\Support\HandoffTelegram;
use WSAISA\Support\HandoffTwilio;

$missing           = new stdClass();
$original_settings = get_option( Settings::OPTION, $missing );
$original_secrets  = get_option( Settings::HANDOFF_SECRET_OPTION, $missing );
$checks            = array();
$requests          = array();
$next_response     = array();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

$http = static function ( $pre, array $args, string $url ) use ( &$requests, &$next_response ) {
	$requests[] = array(
		'url'    => $url,
		'method' => (string) ( $args['method'] ?? 'GET' ),
		'body'   => $args['body'] ?? null,
	);
	return array(
		'headers'  => array(),
		'body'     => (string) ( $next_response['body'] ?? '{}' ),
		'response' => array(
			'code'    => (int) ( $next_response['code'] ?? 200 ),
			'message' => 'OK',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $http, 1, 3 );

try {
	$sid = 'AC' . str_repeat( '0123456789abcdef', 2 );
	Settings::update(
		array(
			'widget' => array(
				'handoff_twilio_enabled'   => true,
				'handoff_twilio_from'      => '+15550000000',
				'handoff_twilio_to'        => '+15550194471',
				'handoff_twilio_msg_svc'   => 'MG-stale-stored-value',
				'handoff_telegram_enabled' => true,
				'handoff_telegram_chat'    => '-1001234567890',
			),
		)
	);
	Settings::set_handoff_secret( 'handoff_twilio_sid', $sid );
	Settings::set_handoff_secret( 'handoff_twilio_token', 'token-for-local-check' );
	Settings::set_handoff_secret( 'handoff_telegram_token', '123456789:abcdefghijklmnop' );

	$twilio = new HandoffTwilio();

	// Check connection: the account resource sits directly under API_BASE, which already ends in /Accounts.
	$requests      = array();
	$next_response = array(
		'code' => 200,
		'body' => wp_json_encode( array( 'friendly_name' => 'Support desk' ) ),
	);
	$plain = $twilio->test_connection();
	$check(
		1 === count( $requests )
		&& 'https://api.twilio.com/2010-04-01/Accounts/' . $sid . '.json' === $requests[0]['url']
		&& false === strpos( $requests[0]['url'], '/Accounts/' . $sid . '/Accounts/' ),
		'Check connection requests the Twilio account resource at /2010-04-01/Accounts/{sid}.json'
	);
	$check(
		true === ( $plain['ok'] ?? false )
		&& 'Connected as Support desk' === ( $plain['message'] ?? '' )
		&& false === stripos( (string) ( $plain['message'] ?? '' ), 'trial' ),
		'Without an account type from Twilio the result names only the account, with no invented type'
	);

	$next_response = array(
		'code' => 200,
		'body' => wp_json_encode(
			array(
				'friendly_name' => 'Support desk',
				'type'          => 'Full',
			)
		),
	);
	$typed = $twilio->test_connection();
	$check(
		'Connected as Support desk (Full)' === ( $typed['message'] ?? '' ),
		'When Twilio reports the account type, the result shows it as Twilio returned it'
	);

	$next_response = array(
		'code' => 401,
		'body' => '{}',
	);
	$denied = $twilio->test_connection();
	$check(
		false === ( $denied['ok'] ?? true ) && 'Invalid Twilio credentials.' === ( $denied['message'] ?? '' ),
		'Rejected credentials are reported in translatable copy'
	);

	// Delivery: plain From/To/Body only, even if a stale messaging-service value is stored.
	$requests      = array();
	$next_response = array(
		'code' => 201,
		'body' => wp_json_encode( array( 'sid' => 'SM123' ) ),
	);
	$sent = $twilio->send( 'Support Request: local check' );
	$body = is_array( $requests[0]['body'] ?? null ) ? $requests[0]['body'] : array();
	$check(
		true === ( $sent['ok'] ?? false )
		&& 'https://api.twilio.com/2010-04-01/Accounts/' . $sid . '/Messages.json' === ( $requests[0]['url'] ?? '' )
		&& array( 'To', 'From', 'Body' ) === array_keys( $body )
		&& '+15550000000' === $body['From'],
		'SMS delivery sends only To, From and Body: no media attachment and no messaging-service override'
	);

	$reflection = new ReflectionMethod( HandoffTwilio::class, 'send' );
	$check(
		1 === $reflection->getNumberOfParameters()
		&& ! method_exists( HandoffTwilio::class, 'get_msg_svc' ),
		'The Twilio transport takes only the message text'
	);

	$requests      = array();
	$next_response = array(
		'code' => 200,
		'body' => wp_json_encode(
			array(
				'ok'     => true,
				'result' => array( 'message_id' => 7 ),
			)
		),
	);
	$telegram = new HandoffTelegram();
	$tg_sent  = $telegram->send( 'Visitor <asked> & waited' );
	$tg_body  = json_decode( (string) ( $requests[0]['body'] ?? '' ), true );
	$check(
		true === ( $tg_sent['ok'] ?? false )
		&& 1 === count( $requests )
		&& false !== strpos( (string) $requests[0]['url'], '/sendMessage' )
		&& 'HTML' === ( $tg_body['parse_mode'] ?? '' )
		&& 'Visitor &lt;asked&gt; &amp; waited' === ( $tg_body['text'] ?? '' ),
		'Telegram delivery sends one escaped HTML message and no document upload'
	);
	$check(
		1 === ( new ReflectionMethod( HandoffTelegram::class, 'send' ) )->getNumberOfParameters()
		&& ! method_exists( HandoffTelegram::class, 'send_document' )
		&& ! class_exists( 'WSAISA\\Support\\PdfExporter' ),
		'No PDF transcript path remains in the handoff transports'
	);
} catch ( Throwable $error ) {
	$check( false, 'Handoff transport checks complete without a fatal error: ' . $error->getMessage() );
} finally {
	remove_filter( 'pre_http_request', $http, 1 );
	if ( $original_settings === $missing ) {
		delete_option( Settings::OPTION );
	} else {
		update_option( Settings::OPTION, $original_settings, false );
	}
	if ( $original_secrets === $missing ) {
		delete_option( Settings::HANDOFF_SECRET_OPTION );
	} else {
		update_option( Settings::HANDOFF_SECRET_OPTION, $original_secrets, false );
	}
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
