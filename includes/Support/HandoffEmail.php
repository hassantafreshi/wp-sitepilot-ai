<?php
declare(strict_types=1);
namespace WSAISA\Support;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Settings;
use WSAISA\Logging\Logger;

class HandoffEmail {
	private Logger $logger;
	public function __construct() {
		$this->logger = new Logger(); }

	public function get_recipient(): string {
		return self::resolve_recipient( (array) Settings::get( 'widget', array() ) );
	}

	/**
	 * The one rule for the recipient: an empty "Send to" means the WordPress administration email.
	 *
	 * @param array<string,mixed> $widget Widget settings, saved or about to be saved.
	 */
	public static function resolve_recipient( array $widget ): string {
		$configured = sanitize_email( (string) ( $widget['handoff_email_to'] ?? '' ) );
		return '' !== $configured ? $configured : sanitize_email( (string) get_option( 'admin_email', '' ) );
	}

	public function is_configured(): bool {
		return false !== is_email( $this->get_recipient() );}

	public function build_template( string $messages_html, string $blog_name, string $color = '#202a8d' ): string {
		/* translators: 1: site name, 2: date and time of a visitor's request. */
		$blog = sprintf( __( 'Blog: %1$s - %2$s', 'whitestudio-ai-site-assistant' ), $blog_name, gmdate( 'Y-m-d H:i T' ) );
		/* translators: %s: address of the site. */
		$sent_by = sprintf( __( 'Sent by WhiteStudio AI Site Assistant - %s', 'whitestudio-ai-site-assistant' ), get_site_url() );
		$headers = '<!DOCTYPE html><html dir="' . ( is_rtl() ? 'rtl' : 'ltr' ) . '"><head><meta charset="utf-8"><style>
            body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;max-width:640px;margin:0 auto;padding:20px;background:#f9fafb;color:#1f2937;}
            .hdr{background:' . $color . ';color:white;padding:28px 24px;border-radius:12px 12px 0 0;}
            .hdr h1{margin:0;font-size:20px;}.hdr p{margin:6px 0 0;opacity:0.85;font-size:13px;}
            .body{background:white;padding:24px;border:1px solid #e5e7eb;border-top:none;}
            .ftr{background:#f3f4f6;padding:16px 24px;border-radius:0 0 12px 12px;font-size:12px;color:#6b7280;text-align:center;border:1px solid #e5e7eb;border-top:none;}
            .msg{margin:12px 0;padding:12px 16px;border-radius:8px;max-width:85%;}
            .msg-user{background:#eef2ff;margin-left:auto;border-bottom-right-radius:2px;}
            .msg-ai{background:#f3f4f6;margin-right:auto;border-bottom-left-radius:2px;}
            .msg-role{font-size:11px;font-weight:600;color:' . $color . ';margin-bottom:4px;}
            .msg-text{font-size:14px;line-height:1.6;white-space:pre-wrap;}
        </style></head><body>
        <div class="hdr"><h1>' . esc_html__( 'Support Request', 'whitestudio-ai-site-assistant' ) . '</h1><p>' . esc_html( $blog ) . '</p></div>
        <div class="body"><h2 style="margin:0 0 16px;font-size:16px;">' . esc_html__( 'Conversation:', 'whitestudio-ai-site-assistant' ) . '</h2>' . $messages_html . '</div>
        <div class="ftr">' . esc_html( $sent_by ) . '</div></body></html>';
		return $headers;
	}

	public function build_messages_html( array $messages ): string {
		$html = '';
		foreach ( $messages as $m ) {
			$role    = ( $m['role'] ?? 'user' ) === 'user' ? 'user' : 'ai';
			$caption = 'user' === $role ? __( 'User', 'whitestudio-ai-site-assistant' ) : __( 'Ai', 'whitestudio-ai-site-assistant' );
			// Plain text: escape it. Stripping tags would drop everything after a "<" the visitor typed.
			$content = nl2br( esc_html( (string) ( $m['content'] ?? '' ) ) );
			$html   .= '<div class="msg msg-' . $role . '"><div class="msg-role">' . esc_html( $caption ) . '</div><div class="msg-text" dir="auto">' . $content . '</div></div>';
		}
		return $html;
	}

	/**
	 * The details a visitor left, escaped. Empty when they left none.
	 *
	 * @param array<string,string> $contact name, email, phone and website.
	 */
	public function build_contact_html( array $contact ): string {
		$rows = array();
		foreach ( array(
			'name'    => __( 'Visitor', 'whitestudio-ai-site-assistant' ),
			'email'   => __( 'Email', 'whitestudio-ai-site-assistant' ),
			'phone'   => __( 'Mobile', 'whitestudio-ai-site-assistant' ),
			'website' => __( 'Website', 'whitestudio-ai-site-assistant' ),
		) as $key => $label ) {
			$value = (string) ( $contact[ $key ] ?? '' );
			if ( '' !== $value ) {
				$rows[] = '<strong>' . esc_html( $label ) . ':</strong> <span dir="auto">' . esc_html( $value ) . '</span>';
			}
		}
		return array() !== $rows ? '<p>' . implode( '<br>', $rows ) . '</p>' : '';
	}

	public function send( string $to, string $subject, string $html, string $reply_to = '' ): array {
		try {
			if ( ! is_email( $to ) ) {
				return array(
					'ok'    => false,
					'error' => 'Invalid email: ' . $to,
				);}
			// WordPress stores the site name with HTML entities; a header is plain text. Without the angle brackets
			// a name such as "I <3 Tea" would be read as the start of the address.
			$name     = trim( str_replace( array( '<', '>', '"', "\r", "\n" ), '', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) );
			$headers  = array( 'Content-Type: text/html; charset=UTF-8', 'From: ' . $name . ' <' . get_option( 'admin_email' ) . '>' );
			$reply_to = sanitize_email( $reply_to );
			if ( '' !== $reply_to && is_email( $reply_to ) ) {
				$headers[] = 'Reply-To: ' . $reply_to;
			}
			$result = wp_mail( $to, $subject, $html, $headers );
			if ( ! $result ) {
				throw new \RuntimeException( 'wp_mail returned false' );}
			$this->logger->info( 'handoff_email', "Sent to {$to}" );
			return array(
				'ok'      => true,
				'message' => "Email sent to {$to}.",
			);
		} catch ( \Throwable $e ) {
			$this->logger->error( 'handoff_email', $e->getMessage() );
			return array(
				'ok'    => false,
				'error' => $e->getMessage(),
			);
		}
	}
}
