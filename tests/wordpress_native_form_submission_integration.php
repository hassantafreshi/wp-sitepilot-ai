<?php
/**
 * WordPress contract of the public native form: what reaches the mailbox, what the visitor sees
 * after a refused submission, and which form on the page shows it.
 *
 * wp_mail() is short-circuited, and the redirect that ends every submission is caught with an
 * exception, so one run covers many submissions.
 *
 * Run: WSAISA_WP_ROOT=/path/to/wp php tests/wordpress_native_form_submission_integration.php
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Connectors\NativeFormConnector;
use WSAISA\Core\Settings;
use WSAISA\Forms\NativeFormSubmission;
use WSAISA\Frontend\FormShortcode;

final class Wsaisa_Test_Redirect extends RuntimeException {}

// The retry cookie can only be set before output, so everything is printed at the end.
ob_start();

$missing           = new stdClass();
$original_settings = get_option( Settings::OPTION, $missing );
$original_logs     = get_option( 'wsaisa_logs', $missing );
$original_user_id  = get_current_user_id();
$original_get      = $_GET;
$original_post     = $_POST;
$checks            = array();
$created           = array();
$mails             = array();
$mail_works        = true;
$token             = '';
$warnings          = array();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};
$forget = static function (): void {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%wsaisa_form%' OR option_name LIKE '%transient%wsaisa_rate_form%'" );
	wp_cache_flush();
};
$stored = static function (): int {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_wsaisa\\_form\\_retry\\_%'" );
};

add_filter(
	'pre_wp_mail',
	static function ( $pre, array $args ) use ( &$mails, &$mail_works ) {
		$mails[] = $args;
		return $mail_works;
	},
	PHP_INT_MAX,
	2
);
add_filter(
	'wp_redirect',
	static function ( $location ): string {
		throw new Wsaisa_Test_Redirect( (string) $location );
	}
);
add_filter(
	'wp_die_handler',
	static function (): callable {
		return static function ( $message ): void {
			throw new Wsaisa_Test_Redirect( 'died: ' . $message );
		};
	}
);
add_filter(
	'random_password',
	static function ( $password ) use ( &$token ) {
		$token = $password;
		return $password;
	}
);

/** Submits a form and returns the address the visitor is sent to. */
$submit = static function ( int $form_id, array $values, array $extra = array() ) use ( &$mails, &$token ): string {
	$mails = array();
	$token = '';
	$_POST = wp_slash(
		array_merge(
			array(
				'action'           => 'wsaisa_form_submit',
				'form_id'          => (string) $form_id,
				'sp_nonce'         => wp_create_nonce( 'wsaisa_form_submit_' . $form_id ),
				'_wp_http_referer' => '/contact/?sp_form_error=old&sp_form_id=1&sp_form_render=3',
			),
			$values,
			$extra
		)
	);

	$_REQUEST = $_POST;
	try {
		( new FormShortcode() )->handle_submit();
	} catch ( Wsaisa_Test_Redirect $redirect ) {
		return $redirect->getMessage();
	}
	return '';
};

/** Opens the page the visitor was sent to and returns the HTML of each shortcode on it. */
$open = static function ( string $location, array $form_ids ) use ( &$token ): array {
	$_GET = array();
	wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $_GET );
	$_COOKIE['wsaisa_form_retry'] = $token;
	$page                         = new FormShortcode();
	$page->load_retry();
	return array_map( static fn( int $id ): string => $page->render( array( 'id' => (string) $id ) ), $form_ids );
};

/** Finds elements with XPath, because wp_kses() of recent WordPress versions sorts the attributes. */
$find = static function ( string $html, string $xpath ): DOMNodeList {
	$document = new DOMDocument();
	$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	return ( new DOMXPath( $document ) )->query( $xpath );
};
$count = static fn( string $html, string $xpath ): int => $find( $html, $xpath )->length;
/** The text a visitor sees in the message box, after the filters a block theme runs over the whole page. */
$typed = static fn( string $html ): string => (string) ( $find( wptexturize( do_shortcode( $html ) ), '//textarea' )->item( 0 )->textContent ?? '' );

$field = static function ( string $key, string $type, string $label, bool $required = false, array $options = array() ): array {
	return array(
		'key'         => $key,
		'type'        => $type,
		'label'       => $label,
		'required'    => $required,
		'placeholder' => '',
		'options'     => $options,
	);
};

set_error_handler(
	static function ( int $level, string $message ) use ( &$warnings ): bool {
		$warnings[] = $message;
		return true;
	}
);

try {
	Settings::update( array( 'form_notification_email' => 'team@example.com' ) );
	$plan = array(
		'title'                => 'Contact',
		'description'          => '',
		'submit_button'        => 'Send',
		'confirmation_message' => 'Thanks',
		'notification_email'   => 'old@example.com',
		'fields'               => array(
			$field( 'name', 'text', 'Name', true ),
			$field( 'email', 'email', 'Email' ),
			$field( 'message', 'textarea', 'Message', true ),
			$field( 'dept', 'radio', 'Department', true, array( 'Sales &amp; Marketing', 'A & B' ) ),
			$field( 'topics', 'checkbox', 'Topics', true, array( 'Price', 'Order' ) ),
			$field( 'terms', 'checkbox', 'I agree', true ),
		),
	);
	foreach ( array( 'First', 'Second' ) as $title ) {
		$created[] = (int) ( new NativeFormConnector() )->execute_action( array( 'title' => $title ) + $plan, array( 'status' => 'publish' ) )['form_id'];
	}
	[ $first, $second ] = $created;

	$message = "Budget <5000 EUR, 3<4 & \"q\".\nI <3 it \\o/ &amp; <b>x</b> -- 2x3... [gallery] </textarea> 'سلام'";
	$valid   = array(
		'sp_field_name'    => "Ada <3\r\nBcc: spy@example.test",
		'sp_field_email'   => 'ada@example.test',
		'sp_field_message' => $message,
		'sp_field_dept'    => 'Sales & Marketing',
		'sp_field_topics'  => array( 'Order' ),
		'sp_field_terms'   => '1',
	);

	wp_set_current_user( 0 );
	$forget();
	$location = $submit( $first, $valid );
	$body     = (string) ( $mails[0]['message'] ?? '' );
	$check(
		1 === count( $mails ) && false !== strpos( $body, 'Message: ' . $message ) && false !== strpos( $body, 'Name: Ada <3 Bcc: spy@example.test' ),
		'The email holds everything the visitor typed, including text after a "<", a backslash and an entity'
	);
	$check(
		array( 'Content-Type: text/plain; charset=UTF-8', 'Reply-To: ada@example.test' ) === ( $mails[0]['headers'] ?? null ) && false === strpos( (string) $mails[0]['subject'], "\n" ),
		'A line break in a value cannot add a mail header'
	);
	$check( false !== strpos( $body, 'Department: Sales & Marketing' ), 'An option stored with an HTML entity can be chosen and is delivered' );
	$check( 'team@example.com' === ( $mails[0]['to'] ?? '' ), 'The submission goes to the address in Settings, not to the one stored with the form' );
	$check( '/contact/?sp_form_sent=' . $first . '#wsaisa-form-' . $first . '-result' === $location && 0 === $stored(), 'A sent form redirects to its confirmation and leaves nothing stored' );
	$check( false !== strpos( implode( '', $open( $location, array( $first ) ) ), 'id="wsaisa-form-' . $first . '-result" class="wsaisa-form__confirmation" role="status" tabindex="-1"' ), 'The confirmation is the focusable target of the redirect' );

	add_filter( 'pre_option_admin_email', '__return_empty_string' );
	Settings::update( array( 'form_notification_email' => '' ) );
	$submit( $first, $valid );
	remove_filter( 'pre_option_admin_email', '__return_empty_string' );
	$check( 'old@example.com' === ( $mails[0]['to'] ?? '' ), 'The stored address is used only when Settings has no valid one' );

	$submit( $first, $valid, array( 'sp_nonce' => 'expired000' ) );
	$check( 1 === count( $mails ), 'A logged-out visitor on a cached page with an expired nonce still gets the message through' );

	wp_set_current_user( 1 );
	$forget();
	$location = $submit( $first, $valid, array( 'sp_nonce' => 'expired000' ) );
	$html     = $open( $location, array( $first ) )[0];
	$check(
		array() === $mails && false !== strpos( $location, 'sp_form_error=expired' ) && $message === $typed( $html ),
		'A logged-in submission still needs a valid nonce, and its text is kept'
	);

	wp_set_current_user( 0 );
	$forget();
	$missed   = array_diff_key( $valid, array( 'sp_field_dept' => 1 ) );
	$location = $submit( $second, $missed );
	$tail     = '/contact/?sp_form_error=invalid&sp_form_id=' . $second . '#wsaisa-form-' . $second . '-result';
	$check( array() === $mails && $tail === $location && 32 < strlen( $token ) && 1 === $stored(), 'A refused submission is kept once, and neither its values nor its token are in the address' );
	$html = $open( $location, array( $first, $second ) );
	$check(
		false === strpos( $html[0], 'wsaisa-form__error' ) && '' === $typed( $html[0] )
		&& 1 === substr_count( $html[1], 'wsaisa-form__error' ) && false !== strpos( $html[1], '“Department” is required.' ),
		'Only the submitted form shows the error, and it names the field'
	);
	$check(
		$message === $typed( $html[1] )
		&& 1 === $count( $html[1], '//input[@name="sp_field_email" and @value="ada@example.test"]' )
		&& 1 === $count( $html[1], '//input[@value="Order" and @checked]' ) && 0 === $count( $html[1], '//input[@value="Price" and @checked]' )
		&& 1 === $count( $html[1], '//input[@name="sp_field_terms" and @checked]' ),
		'The submitted form comes back filled in'
	);
	$check( 0 === $stored() && '' === $typed( $open( $location, array( $second ) )[0] ), 'The kept values are deleted once shown' );
	$waiting = static fn(): array => array_values( array_filter( array_map( static fn( $hooks ) => is_array( $hooks ) ? array_values( $hooks[ FormShortcode::FORGET_ACTION ] ?? array() ) : array(), (array) _get_cron_array() ) ) );
	$check( array() === $waiting(), 'Showing the values also removes the event that would delete them' );
	$submit( $second, $missed );
	$event = $waiting()[0][0]['args'] ?? array();
	$due   = (int) wp_next_scheduled( FormShortcode::FORGET_ACTION, $event ) - time();
	$check( 1 === count( $waiting() ) && 590 < $due && 601 > $due && 1 === $stored(), 'One event waits for an unsent submission, ten minutes ahead' );
	FormShortcode::forget_retry( 'siteurl' );
	do_action_ref_array( FormShortcode::FORGET_ACTION, $event );
	$check( 0 === $stored(), 'The event deletes the values of a visitor who does not come back' );
	$submit( $second, $missed );
	$submit( $first, array_diff_key( $valid, array( 'sp_field_name' => 1 ) ) );
	FormShortcode::forget_all_retries();
	$check( 0 === $stored() && array() === $waiting(), 'Deactivation deletes the values and their events' );
	add_filter( 'pre_schedule_event', '__return_false' );
	$submit( $second, $missed );
	remove_filter( 'pre_schedule_event', '__return_false' );
	$check( 0 === $stored(), 'Without an event to delete them the values are not kept' );

	$renamed   = 'It\'s "50% off" & more \\o/ Kids <18 club';
	wp_set_current_user( 1 ); // Without unfiltered_html WordPress itself stores &lt;, and the email decodes it.
	$created[] = (int) ( new NativeFormConnector() )->execute_action( array( 'title' => $renamed ) + $plan, array( 'status' => 'publish' ) )['form_id'];
	wp_set_current_user( 0 );
	$third     = $created[2];
	$subject   = static function () use ( &$mails ): string {
		return (string) preg_replace( '/^\[.*?\] /', '', (string) ( $mails[0]['subject'] ?? '' ) );
	};
	$check( $renamed === get_post( $third )->post_title, 'The title of a new form is stored as it is written' );
	$forget();
	$submit( $third, $valid );
	$check( $renamed === $subject() && false !== strpos( (string) $mails[0]['message'], 'Form: ' . $renamed . "\n" ), 'A "<" in the form title does not cut the subject' );
	$titles = array(
		'Careers'                             => 'Careers',
		'Q&amp;A &lt;18 &#039;x&#039;'        => "Q&A <18 'x'",
		'<b>Bold</b> <3 ' . str_repeat( 'ش', 200 ) => 'Bold <3 ' . str_repeat( 'ش', 200 ),
		''                                    => $renamed,
	);
	foreach ( $titles as $stored_title => $expected ) {
		$wpdb->update( $wpdb->posts, array( 'post_title' => $stored_title ), array( 'ID' => $third ) );
		clean_post_cache( $third );
		$forget();
		$submit( $third, $valid );
		$check( $expected === $subject() && false !== strpos( (string) $mails[0]['message'], 'Form: ' . $expected . "\n" ), 'The email uses the current title of the form: ' . mb_substr( $expected, 0, 30 ) );
	}
	$forget();

	$location = $submit( $second, $missed );
	$own      = $token;
	$token    = 'someone-else';
	$check( '' === $typed( $open( $location, array( $second ) )[0] ) && 1 === $stored(), 'Another visitor with the same address does not see the values' );
	$token = $own;
	$open( $location, array( $second ) );

	preg_match_all( '/ id="([^"]+)"/', implode( '', $open( '', array( $first, $second, $second ) ) ), $ids );
	preg_match_all( '/ for="([^"]+)"/', implode( '', $open( '', array( $first, $second, $second ) ) ), $labels );
	$check( count( $ids[1] ) === count( array_unique( $ids[1] ) ) && array() === array_diff( $labels[1], $ids[1] ), 'Every id is unique with three forms on the page, two of them the same, and every label has its field' );
	$location = $submit( $second, $missed, array( 'sp_form_render' => '2' ) );
	$html     = $open( $location, array( $second, $second ) );
	$check(
		str_ends_with( $location, 'sp_form_render=2#wsaisa-form-' . $second . '-2-result' ) && false === strpos( $html[0], 'wsaisa-form__error' ) && $message === $typed( $html[1] ),
		'With the same form twice on a page the result belongs to the copy that was submitted'
	);

	$forget();
	( new FormShortcode() )->register();
	do_action( 'wp_enqueue_scripts' );
	$html = $open( '', array( $first ) )[0];
	$check(
		2 === $count( $html, '//input[@type="radio" and @required]' ) && 1 === $count( $html, '//fieldset[@data-wsaisa-required]' ) && wp_script_is( 'wsaisa-form', 'enqueued' )
		&& 1 === $count( $html, '//textarea[@maxlength="' . NativeFormSubmission::max_length( 'textarea' ) . '"]' ),
		'Required choices and the longest text are known to the browser'
	);
	$long     = str_repeat( 'x', NativeFormSubmission::max_length( 'textarea' ) ) . 'END';
	$location = $submit( $first, array( 'sp_field_message' => $long ) + $valid );
	$html     = $open( $location, array( $first ) )[0];
	$check( array() === $mails && false !== strpos( $html, '“Message” is too long.' ) && $long === $typed( $html ), 'A text over the limit is refused with a message and given back whole' );

	$mail_works = false;
	$location   = $submit( $first, $valid );
	$mail_works = true;
	$check( false !== strpos( $location, 'sp_form_error=delivery' ) && $message === $typed( $open( $location, array( $first ) )[0] ), 'A failed delivery gives the text back' );
	$latest = static fn(): array => ( new WSAISA\Logging\Logger() )->recent( 1 )[0] ?? array();
	$lost   = $latest();
	$forget();
	$submit( $first, $valid );
	$fine = $latest();
	add_filter( 'pre_option_admin_email', '__return_empty_string' );
	add_filter( 'get_post_metadata', $no_address = static fn( $value, $id, $key ) => $first === $id && NativeFormConnector::META_KEY === $key ? array( array( 'notification_email' => '' ) + $plan ) : $value, 10, 3 );
	Settings::update( array( 'form_notification_email' => '' ) );
	$submit( $first, $valid );
	$unset = $latest();
	remove_filter( 'get_post_metadata', $no_address );
	remove_filter( 'pre_option_admin_email', '__return_empty_string' );
	$name = get_post( $first )->post_title;
	$check(
		'form.email_failed' === ( $lost['event'] ?? '' ) && 'error' === $lost['level'] && str_contains( $lost['message'], $name ) && 'form.email_sent' === ( $fine['event'] ?? '' ) && 'info' === $fine['level'] && str_contains( $fine['message'], $name ) && $lost['message'] !== $fine['message']
		&& 'form.delivery_config_invalid' === ( $unset['event'] ?? '' ) && 'error' === $unset['level'] && $unset['message'] !== $lost['message']
		&& ! str_contains( (string) wp_json_encode( array( $lost, $fine ) ), (string) $valid['sp_field_email'] ),
		'A submission that could not be emailed stands out in the Activity Log and names its form, not its sender'
	);
	$forget();
	while ( false === strpos( $location, 'rate_limited' ) && ( $tries = ( $tries ?? 0 ) + 1 ) < 9 ) {
		$location = $submit( $first, $valid );
	}
	$check( array() === $mails && false !== strpos( $location, 'rate_limited' ) && $message === $typed( $open( $location, array( $first ) )[0] ), 'A rate-limited submission is not sent and gives the text back' );
	for ( $i = 0; $i < 20; $i++ ) {
		$submit( $first, $valid );
	}
	$check( $stored() <= 10, 'One visitor can keep only a few unsent submissions' );

	$warnings = array();
	$forget();
	$submit( $first, array(), array( 'form_id' => array( 'x' ), 'sp_nonce' => array( 'x' ) ) );
	$submit( $first, array( 'sp_field_name' => array( 'x' ), 'sp_field_dept' => array( array( 'x' ) ) ), array( 'sp_nonce' => array( 'x' ), 'sp_form_render' => array( '1' ), '_wp_http_referer' => array( 'x' ) ) );
	$open( '/?sp_form_error[]=x&sp_form_id[]=' . $first . '&sp_form_sent[]=x&sp_form_render[]=1', array( $first ) );
	$check( array() === $warnings, 'Array parameters raise no PHP warning: ' . implode( ' | ', $warnings ) );
} catch ( Throwable $error ) {
	$check( false, 'Native form submissions complete without a fatal error: ' . $error->getMessage() );
} finally {
	restore_error_handler();
	wp_set_current_user( $original_user_id );
	FormShortcode::forget_all_retries();
	$forget();
	foreach ( $created as $post_id ) {
		wp_delete_post( $post_id, true );
	}
	foreach ( array( Settings::OPTION => $original_settings, 'wsaisa_logs' => $original_logs ) as $name => $value ) {
		if ( $missing === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value, false );
		}
	}
	$_GET  = $original_get; // phpcs:ignore WordPress.Variables.GlobalVariables.OverrideProhibited -- restore.
	$_POST = $original_post;
}

ob_end_clean();
$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
