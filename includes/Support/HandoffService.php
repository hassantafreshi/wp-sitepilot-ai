<?php
declare(strict_types=1);
namespace WSAISA\Support;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Settings;
use WSAISA\Logging\Logger;

class HandoffService {
	private Logger $logger;
	public function __construct() {
		$this->logger = new Logger();}

	/**
	 * Sends one visitor request to every enabled and configured channel.
	 *
	 * @param array<int,array<string,mixed>> $messages Plain-text transcript.
	 * @param array<string,string>           $contact  Validated details: name, email, phone, website (empty when not left).
	 */
	public function handoff( array $messages, array $contact = array() ): array {
		$contact = $this->contact( $contact );
		// WordPress stores the site name with HTML entities. Every channel gets plain text and escapes for its own format.
		$blog    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$inbox   = admin_url( 'admin.php?page=wsaisa-handoffs' );
		$results = array();
		try {
			$text    = $this->transcript_text( $messages );
			/* translators: %s: date and time of a visitor's request. */
			$time = sprintf( __( 'Time: %s', 'whitestudio-ai-site-assistant' ), gmdate( 'Y-m-d H:i T' ) );
			/* translators: %s: address of the site. */
			$url     = sprintf( __( 'URL: %s', 'whitestudio-ai-site-assistant' ), get_site_url() );
			$summary = self::subject( $blog )
				. "\n" . $this->contact_text( $contact )
				. "\n" . $time
				. "\n" . $url
				. "\n\n" . __( '--- Messages ---', 'whitestudio-ai-site-assistant' ) . "\n" . $text;

			// Try each configured channel independently
			$channels = array(
				'email'    => function () use ( $messages, $contact, $blog ) {
					return $this->try_email( $messages, $contact, $blog );
				},
				'telegram' => function () use ( $summary, $inbox ) {
					return $this->try_telegram( $summary, $inbox );},
				'twilio'   => function () use ( $blog, $contact, $messages, $inbox ) {
					return $this->try_twilio( HandoffTwilio::build_message( $blog, $contact, $messages, $inbox ) );},
			);

			foreach ( $channels as $key => $fn ) {
				try {
					$results[ $key ] = $fn();} catch ( \Throwable $e ) {
					$results[ $key ] = array(
						'ok'    => false,
						'error' => $e->getMessage(),
					);}
			}
		} catch ( \Throwable $e ) {
			$this->logger->error( 'handoff_service', $e->getMessage() );
			return array(
				'ok'    => false,
				'error' => $e->getMessage(),
			);
		}
		$any_ok = ! empty( array_filter( $results, fn( $r )=> ! empty( $r['ok'] ) ) );
		return array(
			'ok'       => $any_ok,
			'channels' => $results,
		);
	}

	/** Subject of the mail and first line of the Telegram message. */
	private static function subject( string $blog ): string {
		/* translators: %s: site name. */
		return sprintf( __( 'Support Request: %s', 'whitestudio-ai-site-assistant' ), $blog );
	}

	/**
	 * Plain-text transcript for Telegram, which escapes it for its own format.
	 *
	 * @param array<int,array<string,mixed>> $messages
	 */
	private function transcript_text( array $messages ): string {
		$text = '';
		foreach ( $messages as $m ) {
			$r     = ( $m['role'] ?? 'user' ) === 'user' ? __( 'User', 'whitestudio-ai-site-assistant' ) : __( 'AI', 'whitestudio-ai-site-assistant' );
			$text .= $r . ': ' . (string) ( $m['content'] ?? '' ) . "\n\n";
		}
		return trim( $text );
	}

	/**
	 * @param array<string,mixed> $contact
	 * @return array{name:string,email:string,phone:string,website:string}
	 */
	private function contact( array $contact ): array {
		return array(
			'name'    => (string) ( $contact['name'] ?? '' ),
			'email'   => (string) ( $contact['email'] ?? '' ),
			'phone'   => (string) ( $contact['phone'] ?? '' ),
			'website' => (string) ( $contact['website'] ?? '' ),
		);
	}

	/**
	 * The details a visitor left, one per line, for Telegram, which escapes them for its own format.
	 *
	 * @param array{name:string,email:string,phone:string,website:string} $contact
	 */
	private function contact_text( array $contact ): string {
		$lines = array();
		foreach ( array(
			'name'    => __( 'Name', 'whitestudio-ai-site-assistant' ),
			'email'   => __( 'Email', 'whitestudio-ai-site-assistant' ),
			'phone'   => __( 'Mobile', 'whitestudio-ai-site-assistant' ),
			'website' => __( 'Website', 'whitestudio-ai-site-assistant' ),
		) as $key => $label ) {
			if ( '' !== $contact[ $key ] ) {
				$lines[] = $label . ': ' . $contact[ $key ];
			}
		}
		return array() !== $lines ? implode( "\n", $lines ) : __( 'Contact: not provided', 'whitestudio-ai-site-assistant' );
	}

	/**
	 * @param array<int,array<string,mixed>>                               $messages
	 * @param array{name:string,email:string,phone:string,website:string} $contact
	 */
	private function try_email( array $messages, array $contact, string $blog ): array {
		if ( ! $this->channel_enabled( 'handoff_email_enabled' ) ) {
			return array(
				'ok'      => false,
				'skipped' => true,
				'reason'  => 'Email delivery disabled.',
			);
		}
		$h = new HandoffEmail();
		if ( ! $h->is_configured() ) {
			return array(
				'ok'      => false,
				'skipped' => true,
				'reason'  => 'Email not configured.',
			);
		}
		$messages_html = $h->build_messages_html( $messages );
		$full_html     = $h->build_template( $h->build_contact_html( $contact ) . $messages_html, $blog );
		// Replying to the notification reaches the visitor when they left an email address.
		return $h->send( $h->get_recipient(), self::subject( $blog ), $full_html, $contact['email'] );
	}
	private function try_telegram( string $text, string $inbox ): array {
		if ( ! $this->channel_enabled( 'handoff_telegram_enabled' ) ) {
			return array(
				'ok'      => false,
				'skipped' => true,
				'reason'  => 'Telegram delivery disabled.',
			);
		}
		$t = new HandoffTelegram();
		if ( ! $t->is_configured() ) {
			return array(
				'ok'      => false,
				'skipped' => true,
				'reason'  => 'Telegram not configured.',
			);}
		return $t->send( $t->shorten( $text, $inbox ) );
	}

	private function try_twilio( string $text ): array {
		if ( ! $this->channel_enabled( 'handoff_twilio_enabled' ) ) {
			return array(
				'ok'      => false,
				'skipped' => true,
				'reason'  => 'Twilio delivery disabled.',
			);
		}
		$tw = new HandoffTwilio();
		if ( ! $tw->is_configured() ) {
			return array(
				'ok'      => false,
				'skipped' => true,
				'reason'  => 'Twilio not configured.',
			);}
		return $tw->send( $text );
	}

	private function channel_enabled( string $key ): bool {
		$widget = Settings::get( 'widget', array() );
		return is_array( $widget ) && ! empty( $widget[ $key ] );
	}
}
