<?php
/**
 * Local WordPress checks for the Twilio and Telegram handoff transports.
 *
 * Every HTTP request is answered in memory by pre_http_request, so nothing reaches Twilio or
 * Telegram. The checks cover the Twilio "Check connection" URL, its translated result without a
 * made-up account type, and the exact message bodies both transports send (no PDF attachment,
 * no messaging-service override, HTML parse mode only), the hard limits on how much one anonymous
 * handoff may send, and the site name in plain text. Settings and secrets are restored.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Core\Settings;
use WSAISA\Security\Redactor;
use WSAISA\Support\HandoffService;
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

	$check(
		'Token [REDACTED] refused for [REDACTED]' === Redactor::text( 'Token token-for-local-check refused for ' . $sid ),
		'The exact configured credentials are blanked in log text whatever their shape'
	);

	// One handoff of the largest size the widget accepts, on a site whose stored name contains entities.
	$original_name = get_option( 'blogname' );
	$original_logs = get_option( 'wsaisa_logs', null );
	$mail          = array();
	$capture       = static function ( $pre, array $args ) use ( &$mail ) {
		$mail = $args;
		return true;
	};
	add_filter( 'pre_wp_mail', $capture, 10, 2 );
	update_option( 'blogname', 'Tom & Jerry\'s <"Shop">' );
	Settings::update( array( 'widget' => array( 'handoff_email_enabled' => true ) ) );
	$contact = array(
		'name'    => 'Sara',
		'email'   => 'sara@example.test',
		'phone'   => '+98 912 000 0000',
		'website' => '',
	);
	foreach ( array(
		'Latin'   => str_repeat( 'Where is my order? ', 250 ),
		'Persian' => str_repeat( 'سفارش من کجاست؟ ', 250 ),
		'markup'  => str_repeat( '&<>"', 1000 ),
	) as $script => $question ) {
		$requests = array();
		delete_option( 'wsaisa_logs' );
		$flood = array_fill(
			0,
			4,
			array(
				'role'    => 'user',
				'content' => $question,
			)
		);
		( new HandoffService() )->handoff( $flood, $contact );
		$sms      = array_values( array_filter( $requests, static fn( array $request ): bool => str_contains( $request['url'], 'twilio' ) ) );
		$telegram = array_values( array_filter( $requests, static fn( array $request ): bool => str_contains( $request['url'], 'telegram' ) ) );
		$text     = (string) ( $sms[0]['body']['Body'] ?? '' );
		$limit    = 'Persian' === $script ? 134 : 306;
		$check(
			1 === count( $sms ) && mb_strlen( $text ) <= $limit
			&& str_starts_with( $text, 'Tom & Jerry\'s' ) && str_contains( $text, '+98 912 000 0000' ) && str_contains( $text, mb_substr( trim( $question ), 0, 10 ) )
			&& ( str_contains( $text, 'page=wsaisa-handoffs' ) || str_contains( $text, 'Handoff Inbox' ) ),
			"{$script}: a long conversation is one SMS of at most two segments with the site, the contact, the question and where to read the rest"
		);
		$parts = array_map( static fn( array $request ): string => (string) ( (array) json_decode( (string) $request['body'], true ) )['text'], $telegram );
		$whole = array_filter( $parts, static fn( string $part ): bool => mb_strlen( html_entity_decode( $part, ENT_QUOTES, 'UTF-8' ) ) <= 4096 && 1 !== preg_match( '/&(?!(?:amp|lt|gt|quot|#039);)/', $part ) );
		$check(
			3 === count( $parts ) && 3 === count( $whole ) && str_contains( $parts[2], 'The rest is in the Handoff Inbox: ' ),
			"{$script}: Telegram gets at most three complete messages and the last one says where the rest is"
		);
		$check( 3 === count( (array) get_option( 'wsaisa_logs', array() ) ), "{$script}: one log entry per channel, so a visitor cannot push the site's own entries out of the log" );
	}
	$from = implode( "\n", (array) ( $mail['headers'] ?? array() ) );
	$check(
		'Support Request: Tom & Jerry\'s <"Shop">' === ( $mail['subject'] ?? '' )
		&& str_contains( $from, 'From: Tom & Jerry\'s Shop <' . get_option( 'admin_email' ) . '>' )
		&& str_contains( (string) ( $mail['message'] ?? '' ), 'Tom &amp; Jerry' ),
		'The mail subject and sender show the site name as typed; the HTML body still escapes it'
	);

	// Twilio's refusal reaches the log; the visitor and the settings screen only learn that sending failed.
	foreach ( array( 401, 403 ) as $code ) {
		delete_option( 'wsaisa_logs' );
		$next_response = array(
			'code' => $code,
			'body' => '{}',
		);
		$twilio->send( 'Refused' );
		$errors = array_filter( (array) get_option( 'wsaisa_logs', array() ), static fn( array $entry ): bool => 'error' === $entry['level'] && 'handoff_twilio' === $entry['event'] );
		$check( 1 === count( $errors ) && str_contains( (string) end( $errors )['message'], "({$code})" ), "A Twilio {$code} is written to the log" );
	}

	// Every sentence of a notification is translatable, and the mail follows the direction of the site language.
	$marked    = array();
	$translate = static function ( string $translation ) use ( &$marked ): string {
		$marked[] = $translation;
		return '«' . $translation . '»';
	};
	add_filter( 'gettext_whitestudio-ai-site-assistant', $translate );
	$direction                     = $GLOBALS['wp_locale']->text_direction;
	$GLOBALS['wp_locale']->text_direction = 'rtl';
	$requests                      = array();
	$next_response                 = array( 'code' => 201 );
	try {
		( new HandoffService() )->handoff(
			array(
				array( 'role' => 'user', 'content' => 'Q?' ),
				array( 'role' => 'assistant', 'content' => 'A.' ),
			),
			array()
		);
	} finally {
		remove_filter( 'gettext_whitestudio-ai-site-assistant', $translate );
		$GLOBALS['wp_locale']->text_direction = $direction;
	}
	$html     = (string) ( $mail['message'] ?? '' );
	$words    = trim( (string) preg_replace( '/«[^»]*»|<style>.*?<\/style>|<[^>]+>/su', ' ', $html ) );
	$telegram = '';
	$sms      = '';
	foreach ( $requests as $request ) {
		if ( str_contains( $request['url'], 'telegram' ) ) {
			$telegram = (string) ( (array) json_decode( (string) $request['body'], true ) )['text'];
		} else {
			$sms = (string) $request['body']['Body'];
		}
	}
	$check(
		str_starts_with( (string) ( $mail['subject'] ?? '' ), '«Support Request: ' ) && str_contains( $html, '<html dir="rtl">' ) && 'Q?A.' === preg_replace( '/\s+/', '', $words ),
		'The mail has no sentence outside the translation, only what the visitor and the assistant wrote, and is right to left for a right-to-left language'
	);
	$check(
		'Q?A.' === preg_replace( '/[\s:]+/', '', (string) preg_replace( '/«[^»]*»/u', '', html_entity_decode( $telegram, ENT_QUOTES, 'UTF-8' ) ) ) && 7 === substr_count( $telegram, '«' ),
		'The Telegram message has no sentence outside the translation'
	);
	$check( str_contains( $sms, '«' ) && ! str_contains( (string) preg_replace( '/«.*»/su', '', $sms ), 'visitor' ), 'The text message is translatable' );
	remove_filter( 'pre_wp_mail', $capture, 10 );
} catch ( Throwable $error ) {
	$check( false, 'Handoff transport checks complete without a fatal error: ' . $error->getMessage() );
} finally {
	remove_filter( 'pre_http_request', $http, 1 );
	if ( isset( $original_name ) ) {
		update_option( 'blogname', $original_name );
		null === $original_logs ? delete_option( 'wsaisa_logs' ) : update_option( 'wsaisa_logs', $original_logs, false );
	}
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
