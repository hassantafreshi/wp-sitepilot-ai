<?php
declare(strict_types=1);
namespace WSAISA\Support;

defined( 'ABSPATH' ) || exit;
use WSAISA\Core\Settings;
use WSAISA\Logging\Logger;

class HandoffTwilio {
	public const API_BASE = 'https://api.twilio.com/2010-04-01/Accounts';
	public const TIMEOUT  = 15;

	/**
	 * What two SMS segments hold: 153 units each in the GSM alphabet, 67 in any other script. Twilio bills every
	 * segment and an anonymous visitor supplies the text, so this is the most one handoff may cost.
	 */
	private const MAX_GSM   = 306;
	private const MAX_OTHER = 134;

	/** The GSM 03.38 alphabet and its extension table, whose characters take two units each. */
	private const GSM_BASIC    = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
	private const GSM_EXTENDED = '^{}\\[~]|€';

	private Logger $logger;

	public function __construct() {
		$this->logger = new Logger(); }

	/** Get Account SID from settings. */
	public function get_sid(): string {
		return Settings::get_handoff_secret( 'handoff_twilio_sid' ); }

	/** Get Auth Token from settings. */
	public function get_token(): string {
		return Settings::get_handoff_secret( 'handoff_twilio_token' ); }

	/** Get "From" number from settings. */
	public function get_from(): string {
		$widget = Settings::get( 'widget', array() );
		return is_array( $widget ) ? (string) ( $widget['handoff_twilio_from'] ?? '' ) : ''; }

	/** Get "To" number from settings. */
	public function get_to(): string {
		$widget = Settings::get( 'widget', array() );
		return is_array( $widget ) ? (string) ( $widget['handoff_twilio_to'] ?? '' ) : ''; }

	public function is_configured(): bool {
		return '' !== $this->get_sid() && '' !== $this->get_token() && '' !== $this->get_from() && '' !== $this->get_to();
	}

	public function send( string $text ): array {
		if ( ! $this->is_configured() ) {
			return array(
				'ok'    => false,
				'error' => 'Twilio not configured.',
			);}
		$sid    = $this->get_sid();
		$token  = $this->get_token();
		$from   = $this->get_from();
		$to     = $this->get_to();
		$result = array(
			'ok'           => true,
			'message_sids' => array(),
		);
		try {
			$body     = array(
				'To'   => $to,
				'From' => $from,
				'Body' => self::clip( $text, self::limit( $text ) ),
			);
			$auth     = base64_encode( "{$sid}:{$token}" );
			$response = wp_remote_post(
				self::API_BASE . "/{$sid}/Messages.json",
				array(
					'timeout'            => self::TIMEOUT,
					'headers'            => array(
						'Authorization' => "Basic {$auth}",
						'Content-Type'  => 'application/x-www-form-urlencoded',
					),
					'body'               => $body,
					'redirection'        => 0,
					'reject_unsafe_urls' => true,
				)
			);
			if ( is_wp_error( $response ) ) {
				throw new \RuntimeException( $response->get_error_message() );}
			$code    = wp_remote_retrieve_response_code( $response );
			$raw     = wp_remote_retrieve_body( $response );
			$decoded = json_decode( $raw, true );
			if ( 401 === $code ) {
				$this->logger->error( 'handoff_twilio', 'Invalid Account SID or Auth Token (401).' );
				return array(
					'ok'    => false,
					'error' => 'Twilio: invalid Account SID or Auth Token.',
				);}
			if ( 400 === $code ) {
				$msg = isset( $decoded['message'] ) ? $decoded['message'] : 'Bad request.';
				$this->logger->error( 'handoff_twilio', $msg );
				return array(
					'ok'    => false,
					'error' => "Twilio: {$msg}",
				);}
			if ( 403 === $code ) {
				$this->logger->error( 'handoff_twilio', 'Account suspended or number not verified (403).' );
				return array(
					'ok'    => false,
					'error' => 'Twilio: account suspended or number not verified.',
				);}
			if ( 429 === $code ) {
				$this->logger->info( 'handoff_twilio', 'Twilio rate limited the handoff request.' );
				return array(
					'ok'    => false,
					'error' => 'Twilio is temporarily rate-limiting delivery.',
				);}
			if ( $code < 200 || $code >= 300 ) {
				throw new \RuntimeException( "HTTP {$code}: " . substr( $raw, 0, 200 ) );}
			if ( isset( $decoded['sid'] ) ) {
				$result['message_sids'][] = $decoded['sid'];}
			$this->logger->info( 'handoff_twilio', 'Message sent: ' . ( $decoded['sid'] ?? '' ) );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'handoff_twilio', $e->getMessage() );
			$result['ok']    = false;
			$result['error'] = $e->getMessage();}
		return $result;
	}

	/**
	 * One short SMS: the site, how to reach the visitor, the start of the last question and where to read the rest.
	 * The full conversation stays in the Handoff Inbox and the email.
	 *
	 * @param array<string,string>           $contact  name, email, phone and website, empty when not left.
	 * @param array<int,array<string,mixed>> $messages Plain-text transcript.
	 */
	public static function build_message( string $site, array $contact, array $messages, string $inbox_url ): string {
		$question = '';
		foreach ( $messages as $message ) {
			if ( 'assistant' !== ( $message['role'] ?? 'user' ) ) {
				$question = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $message['content'] ?? '' ) ) );
			}
		}

		/* translators: Start of a text message to the site's team. 1: site name, 2: how to reach the visitor. Keep it short: every character is paid for. */
		$head_format = __( '%1$s - visitor: %2$s', 'whitestudio-ai-site-assistant' );
		/* translators: Stands in a text message for the contact details of a visitor who left none. Keep it short. */
		$no_contact = __( 'see the inbox', 'whitestudio-ai-site-assistant' );
		/* translators: Last line of a text message to the site's team. Keep it short. */
		$more = __( 'More in the Handoff Inbox.', 'whitestudio-ai-site-assistant' );

		$limit = self::limit( $site . implode( '', $contact ) . $question . $head_format . $no_contact . $more );
		$who   = '';
		foreach ( array( 'phone', 'email', 'name', 'website' ) as $key ) {
			// Whole details only: half an email address or phone number is of no use.
			$next = $who . ( '' !== $who ? ', ' : '' ) . ( $contact[ $key ] ?? '' );
			if ( '' !== ( $contact[ $key ] ?? '' ) && self::units( $next ) <= $limit * 0.4 ) {
				$who = $next;
			}
		}

		$head = sprintf( $head_format, self::clip( $site, (int) ( $limit * 0.2 ) ), '' !== $who ? $who : $no_contact );
		$rest = $inbox_url;
		if ( self::units( $head . $rest ) + 25 > $limit ) {
			$rest = $more;
		}
		$question = self::clip( $question, $limit - self::units( $head . $rest ) - 2 );

		return implode( "\n", array_filter( array( $head, $question, $rest ), static fn( string $line ): bool => '' !== $line ) );
	}

	/** How many units two segments offer for this text. */
	private static function limit( string $text ): int {
		return 1 === preg_match( '/^[' . preg_quote( self::GSM_BASIC . self::GSM_EXTENDED, '/' ) . ']*$/u', $text ) ? self::MAX_GSM : self::MAX_OTHER;
	}

	/** Units a text takes: one per character, two for the GSM extension table and for characters outside the BMP. */
	private static function units( string $text ): int {
		return mb_strlen( $text ) + (int) preg_match_all( '/[' . preg_quote( self::GSM_EXTENDED, '/' ) . '\x{10000}-\x{10FFFF}]/u', $text );
	}

	/** The text, or its start with "..." when it takes more units than allowed. */
	private static function clip( string $text, int $units ): string {
		if ( self::units( $text ) <= $units ) {
			return $text;
		}
		$length = min( mb_strlen( $text ), max( 0, $units - 3 ) );
		while ( $length > 0 && self::units( mb_substr( $text, 0, $length ) ) > $units - 3 ) {
			--$length;
		}
		return $length > 0 ? rtrim( mb_substr( $text, 0, $length ) ) . '...' : '';
	}

	public function test_connection(): array {
		$sid   = $this->get_sid();
		$token = $this->get_token();
		if ( '' === $sid || '' === $token ) {
			return array(
				'ok'      => false,
				'message' => __( 'Twilio not configured.', 'whitestudio-ai-site-assistant' ),
			);}
		try {
			$auth     = base64_encode( "{$sid}:{$token}" );
			$response = wp_remote_get(
				// API_BASE already ends in /Accounts, so the account resource is API_BASE/{sid}.json.
				self::API_BASE . '/' . rawurlencode( $sid ) . '.json',
				array(
					'timeout'            => self::TIMEOUT,
					'headers'            => array( 'Authorization' => "Basic {$auth}" ),
					'redirection'        => 0,
					'reject_unsafe_urls' => true,
				)
			);
			if ( is_wp_error( $response ) ) {
				return array(
					'ok'      => false,
					'message' => sprintf(
						/* translators: %s: network error message. */
						__( 'Network error: %s', 'whitestudio-ai-site-assistant' ),
						$response->get_error_message()
					),
				);}
			$code = wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 === $code ) {
				$name = is_array( $body ) && ! empty( $body['friendly_name'] ) ? sanitize_text_field( (string) $body['friendly_name'] ) : 'Twilio';
				$type = is_array( $body ) && ! empty( $body['type'] ) ? sanitize_text_field( (string) $body['type'] ) : '';
				return array(
					'ok'      => true,
					'message' => '' !== $type
						? sprintf(
							/* translators: 1: Twilio account name, 2: account type as reported by Twilio. */
							__( 'Connected as %1$s (%2$s)', 'whitestudio-ai-site-assistant' ),
							$name,
							$type
						)
						: sprintf(
							/* translators: %s: Twilio account name. */
							__( 'Connected as %s', 'whitestudio-ai-site-assistant' ),
							$name
						),
				);}
			if ( 401 === $code ) {
				return array(
					'ok'      => false,
					'message' => __( 'Invalid Twilio credentials.', 'whitestudio-ai-site-assistant' ),
				);}
			return array(
				'ok'      => false,
				'message' => "HTTP {$code}",
			);
		} catch ( \Throwable $e ) {
			return array(
				'ok'      => false,
				'message' => $e->getMessage(),
			);}
	}
}
