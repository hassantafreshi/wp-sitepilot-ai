<?php
/**
 * Local WordPress integration checks for the compact Human handoff endpoint.
 *
 * No provider request or test delivery is made. The test is intentionally
 * limited to capability checks, validation, encrypted credential storage, the
 * visitor-availability gate and the details the handoff card asks visitors for.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

use WSAISA\Core\Settings;

$missing           = new stdClass();
$original_settings = get_option( Settings::OPTION, $missing );
$original_secrets  = get_option( Settings::HANDOFF_SECRET_OPTION, $missing );
$original_user_id  = get_current_user_id();
$checks            = array();
$subscriber_id     = 0;

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

$dispatch = static function ( int $user_id, array $params ): \WP_REST_Response {
	wp_set_current_user( $user_id );
	$request = new \WP_REST_Request( 'POST', '/wsaisa/v1/handoff/admin-settings' );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}

	return rest_do_request( $request );
};

try {
	wp_set_current_user( 1 );
	Settings::update(
		array(
			'public_assistant_enabled' => true,
			'widget'                   => array_merge(
				Settings::widget_defaults(),
				array(
					'enabled'                  => true,
					'title'                    => 'Keep this title',
					'subtitle'                 => 'Keep this subtitle',
					'handoff_enabled'          => false,
					'handoff_email_enabled'    => false,
					'handoff_email_to'         => '',
					'handoff_telegram_enabled' => false,
					'handoff_telegram_chat'    => '',
					'handoff_twilio_enabled'   => false,
					'handoff_twilio_from'      => '',
					'handoff_twilio_to'        => '',
				)
			),
		)
	);
	$before = (array) Settings::get( 'widget', array() );

	do_action( 'rest_api_init' );
	$routes = rest_get_server()->get_routes();
	$check(
		isset( $routes['/wsaisa/v1/handoff/admin-settings'] ),
		'Human handoff stores channel settings through a separate protected route'
	);

	$subscriber_id = wp_insert_user(
		array(
			'user_login' => 'wsaisa_handoff_' . wp_generate_password( 12, false, false ),
			'user_pass'  => wp_generate_password( 24, true, true ),
			'user_email' => 'handoff-' . wp_generate_password( 12, false, false ) . '@example.test',
			'role'       => 'subscriber',
		)
	);
	$subscriber_id = is_wp_error( $subscriber_id ) ? 0 : (int) $subscriber_id;
	$subscriber    = $dispatch(
		$subscriber_id,
		array(
			'channel'       => 'telegram',
			'enabled'       => true,
			'telegram_chat' => '-1001234567890',
		)
	);
	$check(
		$subscriber_id > 0 && in_array( $subscriber->get_status(), array( 401, 403 ), true ) && $before === (array) Settings::get( 'widget', array() ),
		'Human handoff channel updates require the manage_options capability'
	);

	$updated = $dispatch(
		1,
		array(
			'channel'        => 'telegram',
			'enabled'        => true,
			'telegram_chat'  => '-1001234567890',
			'telegram_token' => '123456789:abcdefghijklmnop',
		)
	);
	$after          = (array) Settings::get( 'widget', array() );
	$stored_secrets = get_option( Settings::HANDOFF_SECRET_OPTION, array() );
	$check(
		200 === $updated->get_status()
		&& true === ( $after['handoff_telegram_enabled'] ?? false )
		&& '-1001234567890' === ( $after['handoff_telegram_chat'] ?? '' )
		&& true === ( $after['handoff_enabled'] ?? false )
		&& 'Keep this title' === ( $after['title'] ?? '' )
		&& 'Keep this subtitle' === ( $after['subtitle'] ?? '' )
		&& '123456789:abcdefghijklmnop' === Settings::get_handoff_secret( 'handoff_telegram_token' )
		&& false === strpos( (string) ( $stored_secrets['handoff_telegram_token'] ?? '' ), '123456789:abcdefghijklmnop' )
		&& Settings::answer_desk_handoff_available(),
		'Channel update preserves unrelated settings, encrypts its credential and exposes handoff only when it is ready'
	);

	$before_invalid = (array) Settings::get( 'widget', array() );
	$invalid        = $dispatch(
		1,
		array(
			'channel'  => 'email',
			'enabled'  => true,
			'email_to' => 'not an address',
		)
	);
	$check(
		400 === $invalid->get_status() && $before_invalid === (array) Settings::get( 'widget', array() ),
		'Invalid email configuration is rejected without mutating a channel or the global handoff gate'
	);

	$cleared = $dispatch(
		1,
		array(
			'channel'              => 'telegram',
			'enabled'              => true,
			'telegram_chat'        => '-1001234567890',
			'clear_telegram_token' => true,
		)
	);
	$check(
		200 === $cleared->get_status()
		&& '' === Settings::get_handoff_secret( 'handoff_telegram_token' )
		&& ! Settings::answer_desk_handoff_available(),
		'An explicit credential removal keeps the channel honest and hides the visitor handoff action'
	);

	// A credential typed in the same save replaces the old one, even while "Remove" is still ticked.
	$replaced = $dispatch(
		1,
		array(
			'channel'              => 'telegram',
			'enabled'              => true,
			'telegram_chat'        => '-1001234567890',
			'telegram_token'       => '987654321:ponmlkjihgfedcba',
			'clear_telegram_token' => true,
		)
	);
	$check(
		200 === $replaced->get_status() && '987654321:ponmlkjihgfedcba' === Settings::get_handoff_secret( 'handoff_telegram_token' ),
		'A new credential wins over a removal in the same request'
	);

	// An empty "Send to" is the WordPress administration email everywhere: switch, availability and delivery.
	$dispatch(
		1,
		array(
			'channel'              => 'telegram',
			'enabled'              => false,
			'clear_telegram_token' => true,
		)
	);
	$email      = $dispatch(
		1,
		array(
			'channel'  => 'email',
			'enabled'  => true,
			'email_to' => '',
		)
	);
	$email_data = (array) $email->get_data();
	$check(
		200 === $email->get_status()
		&& true === ( $email_data['handoff_enabled'] ?? null )
		&& true === ( $email_data['handoff_available'] ?? null )
		&& true === ( $email_data['channel']['configured'] ?? null )
		&& Settings::answer_desk_handoff_available()
		&& (string) get_option( 'admin_email' ) === ( new \WSAISA\Support\HandoffEmail() )->get_recipient(),
		'Email with an empty recipient is ready, offered to visitors and sent to the WordPress administration email'
	);

	// A value the service cannot use is refused with its field, and nothing of that save is stored.
	$sid     = 'AC' . str_repeat( 'a1', 16 );
	$token   = str_repeat( 'b2', 16 );
	$refused = array(
		array( 'telegram_chat', 'handoff_telegram_chat_invalid', array( 'channel' => 'telegram', 'telegram_chat' => 'abc def', 'telegram_token' => '123456789:abcdefghijklmnop' ) ),
		array( 'telegram_token', 'handoff_telegram_token_invalid', array( 'channel' => 'telegram', 'telegram_chat' => '@mychannel', 'telegram_token' => 'garbage' ) ),
		array( 'twilio_sid', 'handoff_twilio_sid_invalid', array( 'channel' => 'twilio', 'twilio_sid' => 'ACxx', 'twilio_token' => $token, 'twilio_from' => '+15550000000', 'twilio_to' => '+15550194471' ) ),
		array( 'twilio_token', 'handoff_twilio_token_invalid', array( 'channel' => 'twilio', 'twilio_sid' => $sid, 'twilio_token' => 'short', 'twilio_from' => '+15550000000', 'twilio_to' => '+15550194471' ) ),
		array( 'twilio_from', 'handoff_twilio_from_invalid', array( 'channel' => 'twilio', 'twilio_sid' => $sid, 'twilio_from' => '123', 'twilio_to' => '+15550194471' ) ),
		array( 'twilio_to', 'handoff_twilio_to_invalid', array( 'channel' => 'twilio', 'twilio_sid' => $sid, 'twilio_from' => '+15550000000', 'twilio_to' => 'abc' ) ),
	);
	$stored_before = array( Settings::get( 'widget', array() ), get_option( Settings::HANDOFF_SECRET_OPTION ) );
	$right         = array();
	foreach ( $refused as list( $field, $code, $params ) ) {
		$response = $dispatch( 1, array_merge( array( 'enabled' => true ), $params ) );
		$data     = (array) $response->get_data();
		$right[]  = 400 === $response->get_status() && $code === ( $data['code'] ?? '' ) && $field === ( $data['field'] ?? '' ) && '' !== ( $data['message'] ?? '' );
	}
	$check(
		array_fill( 0, 6, true ) === $right && array( Settings::get( 'widget', array() ), get_option( Settings::HANDOFF_SECRET_OPTION ) ) === $stored_before,
		'A chat ID, bot token, SID, Auth token or phone number of the wrong form is refused, names its field and stores nothing'
	);

	$numbers = array();
	$echoed  = array();
	foreach ( array(
		array( '+1 (555) 000-0000', '+۱ ۵۵۵ ۰۱۹ ۴۴۷۱' ),
		array( 'Northwind', '+15550194471' ),
		array( '12345', 'whatsapp:+15550194471' ),
		array( '', '' ),
	) as list( $from, $to ) ) {
		$response  = $dispatch( 1, array( 'channel' => 'twilio', 'enabled' => false, 'twilio_from' => $from, 'twilio_to' => $to ) );
		$after     = (array) Settings::get( 'widget', array() );
		$numbers[] = array( $response->get_status(), $after['handoff_twilio_from'], $after['handoff_twilio_to'] );
		$echoed[]  = array( 'twilio_from' => $after['handoff_twilio_from'], 'twilio_to' => $after['handoff_twilio_to'] ) === ( $response->get_data()['channel']['values'] ?? null );
	}
	$check(
		array(
			array( 200, '+15550000000', '+15550194471' ),
			array( 200, 'Northwind', '+15550194471' ),
			array( 200, '12345', 'whatsapp:+15550194471' ),
			array( 200, '', '' ),
		) === $numbers,
		'Phone numbers are stored the way Twilio takes them; a sender name, a short code, WhatsApp and an empty field stay possible'
	);

	$chat_reply  = $dispatch( 1, array( 'channel' => 'telegram', 'enabled' => false, 'telegram_chat' => '-۱۰۰۱۲۳۴۵۶۷۸۹۰' ) )->get_data();
	$email_reply = $dispatch( 1, array( 'channel' => 'email', 'enabled' => false, 'email_to' => ' desk@example.test ' ) )->get_data();
	$check(
		array_fill( 0, 4, true ) === $echoed
		&& array( 'telegram_chat' => '-1001234567890' ) === ( $chat_reply['channel']['values'] ?? null )
		&& array( 'email_to' => 'desk@example.test' ) === ( $email_reply['channel']['values'] ?? null ),
		'The answer to a save holds the values as they were stored, so the form can show them, and no credential'
	);

	Settings::update( array( 'widget' => array( 'handoff_twilio_from' => 'My long old sender', 'handoff_twilio_to' => '0555 019 4471', 'handoff_telegram_chat' => 'old chat' ) ) );
	$old_twilio   = $dispatch( 1, array( 'channel' => 'twilio', 'enabled' => true, 'twilio_from' => 'My long old sender', 'twilio_to' => '0555 019 4471' ) );
	$old_telegram = $dispatch( 1, array( 'channel' => 'telegram', 'enabled' => true, 'telegram_chat' => 'old chat' ) );
	$after        = (array) Settings::get( 'widget', array() );
	$check(
		200 === $old_twilio->get_status() && 200 === $old_telegram->get_status()
		&& array( 'My long old sender', '0555 019 4471', 'old chat', true ) === array( $after['handoff_twilio_from'], $after['handoff_twilio_to'], $after['handoff_telegram_chat'], $after['handoff_twilio_enabled'] ),
		'Values saved before they were checked do not block a save that leaves them alone'
	);

	// Details the handoff card asks for.
	$fields_request = static function ( int $user_id, $fields ): \WP_REST_Response {
		wp_set_current_user( $user_id );
		$request = new \WP_REST_Request( 'POST', '/wsaisa/v1/handoff/visitor-fields' );
		$request->set_param( 'fields', $fields );
		return rest_do_request( $request );
	};
	$check(
		isset( $routes['/wsaisa/v1/handoff/visitor-fields'] )
		&& array(
			'name'    => 'off',
			'email'   => 'off',
			'phone'   => 'off',
			'website' => 'off',
		) === Settings::handoff_fields(),
		'Visitor details have their own protected route and every detail starts switched off'
	);
	$wanted          = array(
		'name'    => 'required',
		'email'   => 'optional',
		'phone'   => 'optional',
		'website' => 'off',
	);
	$fields_before   = (array) Settings::get( 'widget', array() );
	$subscriber_save = $fields_request( $subscriber_id, $wanted );
	$check(
		$subscriber_id > 0 && in_array( $subscriber_save->get_status(), array( 401, 403 ), true ) && $fields_before === (array) Settings::get( 'widget', array() ),
		'Saving visitor details requires the manage_options capability'
	);
	$saved_fields = $fields_request( 1, $wanted );
	$check(
		200 === $saved_fields->get_status()
		&& $wanted === ( $saved_fields->get_data()['fields'] ?? null )
		&& $wanted === Settings::handoff_fields()
		&& 'Keep this title' === ( (array) Settings::get( 'widget', array() ) )['title'],
		'An administrator saves off, optional or required per detail without touching other widget settings'
	);
	$refusals = array(
		array_merge( $wanted, array( 'name' => 'maybe' ) ),
		array( 'name' => 'off' ),
		array_merge( $wanted, array( 'fax' => 'optional' ) ),
		'required',
	);
	$all_refused = true;
	foreach ( $refusals as $refusal ) {
		$response    = $fields_request( 1, $refusal );
		$all_refused = $all_refused && 400 === $response->get_status() && 'handoff_fields_invalid' === ( $response->get_data()['code'] ?? '' );
	}
	$check( $all_refused && $wanted === Settings::handoff_fields(), 'An unknown mode, a partial set, an unknown detail or a non-object is refused and nothing changes' );

	wp_set_current_user( 1 );
	ob_start();
	( new \WSAISA\Admin\AnswerDeskHandoffPage() )->render();
	$page_html = (string) ob_get_clean();
	$check(
		false !== strpos( $page_html, 'data-sp-handoff-details-form' )
		&& 4 === substr_count( $page_html, 'role="radiogroup"' )
		&& 12 === substr_count( $page_html, 'class="sp-answer-handoff-seg__option"' )
		&& 1 === preg_match( '/name="name" value="required" checked=\'checked\'/', $page_html )
		&& 1 === preg_match( '/name="website" value="off" checked=\'checked\'/', $page_html ),
		'The Human handoff tab lists the four details with Off, Optional and Required and marks the saved choice'
	);
} finally {
	if ( $subscriber_id > 0 ) {
		wp_delete_user( $subscriber_id );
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
	wp_set_current_user( $original_user_id );
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
