<?php
declare(strict_types=1);

namespace WSAISA\Frontend;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\NativeFormConnector;
use WSAISA\Core\Settings;
use WSAISA\Forms\NativeFormSubmission;
use WSAISA\Logging\Logger;
use WSAISA\Security\RateLimiter;
use WSAISA\Support\Text;

/**
 * Renders [wsaisa_form id="123"] and delivers submissions by email only.
 *
 * Submission values are validated in memory, sent with wp_mail(), then
 * discarded. AI Site Assistant never creates a submission post, post meta, log entry,
 * or option containing visitor-supplied values. The one exception is a submission that
 * was not sent: its values wait in a transient for ten minutes, so the visitor gets the
 * form back filled in. They are deleted as soon as that page is opened, or by a cron event
 * when the visitor does not come back.
 */
final class FormShortcode {

	/** Cron event that deletes the values of one unsent submission. */
	public const FORGET_ACTION = 'wsaisa_forget_form_retry';

	private const ACTION      = 'wsaisa_form_submit';
	private const RATE_LIMIT  = 5;
	private const RATE_WINDOW = 600;

	/** Cookie with the random token, and prefix of the transient, of a submission that was not sent. */
	private const RETRY        = 'wsaisa_form_retry';
	private const RETRY_TTL    = 600;
	private const RETRY_LIMIT  = 10;
	private const RETRY_BYTES  = 262144;

	/** @var array<int, int> How often each form was rendered on this page. */
	private array $renders = array();

	/** @var array<string, mixed> The unsent submission this page shows again. */
	private array $retry = array();

	public function register(): void {
		add_shortcode( 'wsaisa_form', array( $this, 'render' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle_submit' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_submit' ) );
		// Late, so a canonical redirect does not use up the values before the page is shown.
		add_action( 'template_redirect', array( $this, 'load_retry' ), 99 );
		add_action( self::FORGET_ACTION, array( self::class, 'forget_retry' ) );
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				wp_register_style( 'wsaisa-form', WSAISA_URL . 'assets/frontend/form.css', array(), WSAISA_VERSION );
				wp_register_script( 'wsaisa-form', WSAISA_URL . 'assets/frontend/form.js', array(), WSAISA_VERSION, true );
			}
		);
	}

	/**
	 * @param array<string, mixed>|string $atts
	 */
	public function render( $atts ): string {
		$atts = shortcode_atts( array( 'id' => 0 ), (array) $atts, 'wsaisa_form' );
		$id   = (int) $atts['id'];

		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || NativeFormConnector::POST_TYPE !== $post->post_type ) {
			return '';
		}
		if ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $id ) ) {
			return '';
		}

		$plan = get_post_meta( $id, NativeFormConnector::META_KEY, true );
		if ( ! is_array( $plan ) || empty( $plan['fields'] ) ) {
			return '';
		}

		// The same form can be on the page twice, so the result belongs to one form and one render of it.
		$render = ( $this->renders[ $id ] ?? 0 ) + 1;
		if ( ! doing_action( 'wp_head' ) ) {
			// In wp_head an SEO plugin only reads the content for a description; no form is printed.
			$this->renders[ $id ] = $render;
		}
		$answered   = max( 1, absint( self::query_value( 'sp_form_render' ) ) ) === $render;
		$submitted  = $answered && absint( self::query_value( 'sp_form_sent' ) ) === $id;
		$error      = $answered && absint( self::query_value( 'sp_form_id' ) ) === $id ? sanitize_key( self::query_value( 'sp_form_error' ) ) : '';
		$retry      = '' !== $error && ( $this->retry['form_id'] ?? 0 ) === $id ? $this->retry : array();
		$refused    = (array) ( $retry['fields'] ?? array() );
		$element_id = self::element_id( $id, $render );

		wp_enqueue_style( 'wsaisa-form' );

		ob_start();
		?>
		<?php // Declared here so labels and inputs read correctly even in a theme that never sets dir on <html>. ?>
		<div id="<?php echo esc_attr( $element_id ); ?>" class="wsaisa-form" dir="<?php echo is_rtl() ? 'rtl' : 'ltr'; ?>">
			<?php if ( $submitted ) : ?>
				<div id="<?php echo esc_attr( $element_id ); ?>-result" class="wsaisa-form__confirmation" role="status" tabindex="-1">
					<?php echo esc_html( (string) ( $plan['confirmation_message'] ?? __( 'Thank you.', 'whitestudio-ai-site-assistant' ) ) ); ?>
				</div>
			<?php else : ?>
				<?php if ( '' !== $error ) : ?>
					<div id="<?php echo esc_attr( $element_id ); ?>-result" class="wsaisa-form__error" role="alert" tabindex="-1">
						<?php echo esc_html( array() === $refused ? $this->error_message( $error ) : __( 'Nothing was sent yet. Please correct the form and send it again.', 'whitestudio-ai-site-assistant' ) ); ?>
						<?php if ( array() !== $refused ) : ?>
							<ul>
								<?php foreach ( $this->field_errors( (array) $plan['fields'], $refused ) as $message ) : ?>
									<li><?php echo esc_html( $message ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $plan['description'] ) ) : ?>
					<p class="wsaisa-form__desc"><?php echo esc_html( (string) $plan['description'] ); ?></p>
				<?php endif; ?>
				<form class="wsaisa-form__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<input type="hidden" name="form_id" value="<?php echo esc_attr( (string) $id ); ?>" />
					<input type="hidden" name="sp_form_render" value="<?php echo esc_attr( (string) $render ); ?>" />
					<?php // Not wp_nonce_field(): it prints an id, which would repeat with a second form on the page. ?>
					<input type="hidden" name="sp_nonce" value="<?php echo esc_attr( wp_create_nonce( self::ACTION . '_' . $id ) ); ?>" />
					<?php wp_referer_field(); ?>
					<div class="wsaisa-form__honeypot" aria-hidden="true">
						<label for="<?php echo esc_attr( $element_id ); ?>-website"><?php esc_html_e( 'Website', 'whitestudio-ai-site-assistant' ); ?></label>
						<input id="<?php echo esc_attr( $element_id ); ?>-website" type="text" name="sp_website" tabindex="-1" autocomplete="off" />
					</div>
					<?php echo wp_kses( $this->render_fields( (array) $plan['fields'], $element_id, (array) ( $retry['values'] ?? array() ), $refused ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
					<button type="submit" class="wsaisa-form__submit">
						<?php echo esc_html( (string) ( $plan['submit_button'] ?? __( 'Submit', 'whitestudio-ai-site-assistant' ) ) ); ?>
					</button>
				</form>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * @param array<int, array<string, mixed>> $fields
	 * @param array<string, mixed>             $typed   What the visitor typed in the submission that was not sent.
	 * @param array<string, string>            $refused Field key => reason.
	 */
	private function render_fields( array $fields, string $element_id, array $typed, array $refused ): string {
		$html = '';
		foreach ( $fields as $field ) {
			$key      = sanitize_key( (string) ( $field['key'] ?? '' ) );
			$label    = esc_html( (string) ( $field['label'] ?? '' ) );
			$type     = (string) ( $field['type'] ?? 'text' );
			$required = ! empty( $field['required'] );
			$ph       = esc_attr( (string) ( $field['placeholder'] ?? '' ) );
			$name     = 'sp_field_' . $key;
			$id_attr  = $element_id . '-f-' . $key;
			$req_attr = $required ? ' required' : '';
			$max_attr = ' maxlength="' . esc_attr( (string) NativeFormSubmission::max_length( $type ) ) . '"';
			$value    = $typed[ $key ] ?? '';
			$err_attr = isset( $refused[ $key ] ) ? ' aria-describedby="' . esc_attr( $element_id ) . '-result"' : '';
			$req_mark = $required ? ' <span class="wsaisa-form__req" aria-hidden="true">*</span>' : '';

			if ( '' === $key || '' === $label ) {
				continue;
			}
			if ( '' !== $err_attr && 'radio' !== $type && 'checkbox' !== $type ) {
				$req_attr .= ' aria-invalid="true"' . $err_attr;
			}

			$html .= '<div class="wsaisa-form__row">';
			switch ( $type ) {
				case 'textarea':
					$html .= '<label for="' . esc_attr( $id_attr ) . '">' . $label . $req_mark . '</label>';
					$html .= '<textarea id="' . esc_attr( $id_attr ) . '" name="' . esc_attr( $name ) . '" placeholder="' . $ph . '"' . $max_attr . $req_attr . '>' . esc_html( self::literal( $value ) ) . '</textarea>';
					break;
				case 'select':
					$html .= '<label for="' . esc_attr( $id_attr ) . '">' . $label . $req_mark . '</label>';
					$html .= '<select id="' . esc_attr( $id_attr ) . '" name="' . esc_attr( $name ) . '"' . $req_attr . '>';
					$html .= '<option value="">' . esc_html__( '— Select —', 'whitestudio-ai-site-assistant' ) . '</option>';
					foreach ( (array) ( $field['options'] ?? array() ) as $opt ) {
						$html .= '<option value="' . esc_attr( (string) $opt ) . '"' . self::was_chosen( (string) $opt, $value, ' selected="selected"' ) . '>' . esc_html( (string) $opt ) . '</option>';
					}
					$html .= '</select>';
					break;
				case 'radio':
				case 'checkbox':
					$html .= $this->render_choice_field( $field, $name, $id_attr, $label, $required, $req_mark, $err_attr, $value );
					break;
				case 'email':
				case 'tel':
				case 'text':
				default:
					$input_type = in_array( $type, array( 'email', 'tel' ), true ) ? $type : 'text';
					$html      .= '<label for="' . esc_attr( $id_attr ) . '">' . $label . $req_mark . '</label>';
					$html      .= '<input type="' . esc_attr( $input_type ) . '" id="' . esc_attr( $id_attr ) . '" name="' . esc_attr( $name ) . '" placeholder="' . $ph . '" value="' . esc_attr( self::literal( $value ) ) . '"' . $max_attr . $req_attr . ' />';
			}
			$html .= '</div>';
		}

		return $html;
	}

	/**
	 * @param array<string,mixed> $field
	 * @param mixed               $typed The choices of the submission that was not sent.
	 */
	private function render_choice_field( array $field, string $name, string $id_attr, string $label, bool $required, string $req_mark, string $err_attr, $typed ): string {
		$type    = (string) $field['type'];
		$options = (array) ( $field['options'] ?? array() );
		if ( $required && 'checkbox' === $type && array() !== $options ) {
			// HTML has no "at least one of these boxes", so form.js checks a required group before it is sent.
			$required  = false;
			$err_attr .= ' data-wsaisa-required="' . esc_attr__( 'Choose at least one option.', 'whitestudio-ai-site-assistant' ) . '"';
			wp_enqueue_script( 'wsaisa-form' );
		}
		$html = '<fieldset class="wsaisa-form__choices"' . $err_attr . '><legend>' . $label . $req_mark . '</legend>';

		if ( 'checkbox' === $type && array() === $options ) {
			$html .= '<label class="wsaisa-form__check" for="' . esc_attr( $id_attr ) . '">';
			$html .= '<input type="checkbox" id="' . esc_attr( $id_attr ) . '" name="' . esc_attr( $name ) . '" value="1"' . self::was_chosen( '1', $typed, ' checked="checked"' ) . ( $required ? ' required' : '' ) . ' /> ';
			$html .= $label . '</label>';
			return $html . '</fieldset>';
		}

		$field_name = 'checkbox' === $type ? $name . '[]' : $name;
		foreach ( $options as $index => $option ) {
			$choice_id = $id_attr . '-' . (int) $index;
			$html     .= '<label class="wsaisa-form__check" for="' . esc_attr( $choice_id ) . '">';
			$html     .= '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $choice_id ) . '" name="' . esc_attr( $field_name ) . '" value="' . esc_attr( (string) $option ) . '"' . self::was_chosen( (string) $option, $typed, ' checked="checked"' ) . ( $required ? ' required' : '' ) . ' /> ';
			$html     .= esc_html( (string) $option ) . '</label>';
		}

		return $html . '</fieldset>';
	}

	/**
	 * Typed text with every ASCII sign as a numeric entity, which esc_html() and esc_attr() keep.
	 * WordPress and themes also filter the finished page: a typed "--" would become a dash, "2x3"
	 * a multiplication sign, and "[...]" a shortcode. The browser still shows what was typed.
	 *
	 * @param mixed $value
	 */
	private static function literal( $value ): string {
		return is_string( $value )
			? (string) preg_replace_callback( '/[^a-wyzA-Z0-9 \x80-\xFF]/', static fn( array $sign ): string => sprintf( '&#%03d;', ord( $sign[0] ) ), $value )
			: '';
	}

	/**
	 * The given attribute when the option was chosen in the submission that was not sent.
	 *
	 * @param mixed $typed
	 */
	private static function was_chosen( string $option, $typed, string $attribute ): string {
		return is_array( $typed ) && in_array( NativeFormSubmission::option_value( $option ), $typed, true ) ? $attribute : '';
	}

	/** Id of one rendered form; the ids of its fields and of its result start with it. */
	private static function element_id( int $form_id, int $render ): string {
		return 'wsaisa-form-' . $form_id . ( $render > 1 ? '-' . $render : '' );
	}

	/** One text parameter of the redirect after a submission; it only decides what is shown. */
	private static function query_value( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only redirect state.
		return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
	}

	/**
	 * Takes over what the visitor typed in a submission that was not sent. Runs before any output,
	 * because the page then carries that visitor's own text: no cache may keep it.
	 */
	public function load_retry(): void {
		if ( '' === self::query_value( 'sp_form_error' ) ) {
			return;
		}
		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name page cache plugins look for.
		}
		$token = isset( $_COOKIE[ self::RETRY ] ) && is_string( $_COOKIE[ self::RETRY ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::RETRY ] ) ) : '';
		if ( '' === $token ) {
			return;
		}
		$key   = self::retry_key( $token );
		$retry = get_transient( $key );
		if ( false !== $retry ) {
			delete_transient( $key );
			wp_clear_scheduled_hook( self::FORGET_ACTION, array( $key ) );
		}
		$this->send_retry_cookie( '', time() - DAY_IN_SECONDS );
		$this->retry = is_array( $retry ) ? $retry : array();
	}

	/**
	 * Keeps an unsent submission until the page is shown again. The token travels in a cookie that
	 * scripts cannot read, so neither the values nor the token reach the URL, a log or a referrer.
	 *
	 * @param array<string,mixed>  $plan
	 * @param array<string,mixed>  $input
	 * @param array<string,string> $refused
	 */
	private function keep_for_retry( int $form_id, array $plan, array $input, array $refused ): void {
		// Bounded per visitor, because everyone may post to this endpoint.
		if ( headers_sent() || ! RateLimiter::allow( 'form_retry', self::RETRY_LIMIT, self::RETRY_TTL ) ) {
			return;
		}
		$values = ( new NativeFormSubmission() )->typed_values( (array) $plan['fields'], $input );
		if ( strlen( (string) wp_json_encode( $values ) ) > self::RETRY_BYTES ) {
			$values = array();
		}
		$token = wp_generate_password( 43, false );
		$retry = array(
			'form_id' => $form_id,
			'values'  => $values,
			'fields'  => $refused,
		);
		$key   = self::retry_key( $token );
		// WordPress deletes an expired transient only when it is read or once a day, so the values are
		// kept only when an event is there to delete them on time.
		if ( wp_schedule_single_event( time() + self::RETRY_TTL, self::FORGET_ACTION, array( $key ) ) && set_transient( $key, $retry, self::RETRY_TTL ) ) {
			$this->send_retry_cookie( $token, time() + self::RETRY_TTL );
		}
	}

	/**
	 * Deletes the values of an unsent submission whose visitor did not come back.
	 *
	 * @param mixed $key The transient, as keep_for_retry() named it.
	 */
	public static function forget_retry( $key ): void {
		if ( is_string( $key ) && str_starts_with( $key, self::RETRY . '_' ) ) {
			delete_transient( $key );
		}
	}

	/** Deletes the values of every unsent submission and the events that wait for them. */
	public static function forget_all_retries(): void {
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( is_array( $hooks ) ? (array) ( $hooks[ self::FORGET_ACTION ] ?? array() ) : array() as $event ) {
				self::forget_retry( $event['args'][0] ?? '' );
			}
		}
		wp_unschedule_hook( self::FORGET_ACTION );
	}

	private static function retry_key( string $token ): string {
		return self::RETRY . '_' . hash( 'sha256', $token );
	}

	private function send_retry_cookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::RETRY,
			$value,
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH,
				'domain'   => (string) COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/** Deliver a validated submission and redirect without persisting values. */
	public function handle_submit(): void {
		$form_id = isset( $_POST['form_id'] ) && is_string( $_POST['form_id'] ) ? absint( wp_unslash( $_POST['form_id'] ) ) : 0;
		$nonce   = isset( $_POST['sp_nonce'] ) && is_string( $_POST['sp_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['sp_nonce'] ) ) : '';
		$valid   = (bool) wp_verify_nonce( $nonce, self::ACTION . '_' . $form_id );

		if ( $form_id <= 0 ) {
			wp_die( esc_html__( 'Invalid form submission.', 'whitestudio-ai-site-assistant' ), '', array( 'response' => 400 ) );
		}

		$post = get_post( $form_id );
		if ( ! $post || NativeFormConnector::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			wp_die( esc_html__( 'Form not found.', 'whitestudio-ai-site-assistant' ), '', array( 'response' => 404 ) );
		}

		$plan = get_post_meta( $form_id, NativeFormConnector::META_KEY, true );
		if ( ! is_array( $plan ) || empty( $plan['fields'] ) ) {
			wp_die( esc_html__( 'Form not found.', 'whitestudio-ai-site-assistant' ), '', array( 'response' => 404 ) );
		}

		// The form can be renamed after it was approved; the email names it as the screens do.
		$title = NativeFormSubmission::line( wp_specialchars_decode( Text::without_tags( $post->post_title ), ENT_QUOTES ) );
		if ( '' !== $title ) {
			$plan['title'] = $title;
		}

		// A completed honeypot receives a harmless success redirect. No mail,
		// no logging and no rate-limit state is created for bot-supplied data.
		if ( ! empty( $_POST['sp_website'] ) ) {
			$this->redirect( $form_id, 'sent' );
		}

		$input = (array) wp_unslash( $_POST );
		// A page cache can serve a form for longer than its nonce lives. For a logged-out visitor the
		// nonce protects nothing: the honeypot and the rate limit do. A logged-in user still needs it.
		if ( ! $valid && is_user_logged_in() ) {
			$this->keep_for_retry( $form_id, $plan, $input, array() );
			$this->redirect( $form_id, 'expired' );
		}
		if ( $this->is_rate_limited( $form_id ) ) {
			$this->keep_for_retry( $form_id, $plan, $input, array() );
			$this->redirect( $form_id, 'rate_limited' );
		}

		$result = ( new NativeFormSubmission() )->validate( (array) $plan['fields'], $input );
		if ( ! $result['ok'] ) {
			$this->keep_for_retry( $form_id, $plan, $input, $result['fields'] );
			$this->redirect( $form_id, 'invalid' );
		}

		// The address in Settings is the one "Your forms" shows and tests. The address stored with
		// the form is as old as the form, so it is only a fallback.
		$recipient = Settings::form_notification_email();
		if ( '' === $recipient ) {
			$recipient = sanitize_email( (string) ( $plan['notification_email'] ?? '' ) );
		}
		if ( '' === $recipient || ! is_email( $recipient ) ) {
			$this->audit_delivery( 'form.delivery_config_invalid', $form_id );
			$this->keep_for_retry( $form_id, $plan, $input, array() );
			$this->redirect( $form_id, 'delivery' );
		}

		if ( ! wp_mail( $recipient, $this->email_subject( $plan ), $this->email_body( $plan, $result['values'] ), $this->email_headers( $plan, $result['values'] ) ) ) {
			$this->audit_delivery( 'form.email_failed', $form_id );
			$this->keep_for_retry( $form_id, $plan, $input, array() );
			$this->redirect( $form_id, 'delivery' );
		}

		$this->audit_delivery( 'form.email_sent', $form_id );
		$this->redirect( $form_id, 'sent' );
	}

	/** @param array<string,mixed> $plan */
	private function email_subject( array $plan ): string {
		// WordPress stores the site name with HTML entities; a subject is plain text.
		$site  = str_replace( array( "\r", "\n" ), '', wp_specialchars_decode( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ), ENT_QUOTES ) );
		$title = NativeFormSubmission::line( (string) ( $plan['title'] ?? __( 'Form', 'whitestudio-ai-site-assistant' ) ) );
		return sprintf( '[%s] %s', $site, $title );
	}

	/** @param array<string,mixed> $plan @param array<string,string> $values */
	private function email_body( array $plan, array $values ): string {
		$lines = array(
			__( 'New AI Site Assistant Form submission', 'whitestudio-ai-site-assistant' ),
			/* translators: %s: the title of the submitted form. */
			sprintf( __( 'Form: %s', 'whitestudio-ai-site-assistant' ), NativeFormSubmission::line( (string) ( $plan['title'] ?? '' ) ) ),
			'',
		);
		foreach ( (array) ( $plan['fields'] ?? array() ) as $field ) {
			$key = sanitize_key( (string) ( $field['key'] ?? '' ) );
			if ( '' === $key || ! isset( $values[ $key ] ) ) {
				continue;
			}
			$label   = NativeFormSubmission::line( (string) ( $field['label'] ?? $key ) );
			$lines[] = $label . ': ' . $values[ $key ];
		}
		if ( 3 === count( $lines ) ) {
			$lines[] = __( '(No optional fields were completed.)', 'whitestudio-ai-site-assistant' );
		}

		return implode( "\n", $lines );
	}

	/** @param array<string,mixed> $plan @param array<string,string> $values @return string[] */
	private function email_headers( array $plan, array $values ): array {
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		foreach ( (array) ( $plan['fields'] ?? array() ) as $field ) {
			if ( 'email' !== ( $field['type'] ?? '' ) ) {
				continue;
			}
			$key   = sanitize_key( (string) ( $field['key'] ?? '' ) );
			$email = sanitize_email( (string) ( $values[ $key ] ?? '' ) );
			if ( '' !== $email && is_email( $email ) ) {
				$headers[] = 'Reply-To: ' . $email;
				break;
			}
		}
		return $headers;
	}

	private function is_rate_limited( int $form_id ): bool {
		return ! RateLimiter::allow( 'form_' . $form_id, self::RATE_LIMIT, self::RATE_WINDOW );
	}

	private function redirect( int $form_id, string $state ): void {
		// WordPress 6.2 passes an array in this field on to trim(), which is a fatal error.
		$referer  = is_string( $_REQUEST['_wp_http_referer'] ?? '' ) ? wp_get_referer() : false; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- only its type is read.
		$redirect = $referer ?: get_permalink( $form_id );
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = home_url();
		}
		$render   = isset( $_POST['sp_form_render'] ) && is_string( $_POST['sp_form_render'] ) ? max( 1, absint( wp_unslash( $_POST['sp_form_render'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only decides where the result is shown.
		$redirect = remove_query_arg( array( 'sp_form_sent', 'sp_form_error', 'sp_form_id', 'sp_form_render' ), (string) strtok( $redirect, '#' ) );
		$args     = 'sent' === $state
			? array( 'sp_form_sent' => $form_id )
			: array(
				'sp_form_error' => sanitize_key( $state ),
				'sp_form_id'    => $form_id,
			);
		if ( $render > 1 ) {
			$args['sp_form_render'] = $render;
		}
		// The fragment scrolls to the result and, because of its tabindex, moves the focus there.
		wp_safe_redirect( add_query_arg( $args, $redirect ) . '#' . self::element_id( $form_id, $render ) . '-result' );
		exit;
	}

	private function error_message( string $error ): string {
		$messages = array(
			'expired'      => __( 'This page was open for too long, so nothing was sent yet. Please send the form again.', 'whitestudio-ai-site-assistant' ),
			'invalid'      => __( 'Please check the required fields and try again.', 'whitestudio-ai-site-assistant' ),
			'rate_limited' => __( 'Too many submissions. Please wait a few minutes and try again.', 'whitestudio-ai-site-assistant' ),
			'delivery'     => __( 'We could not send your submission. Please try again later.', 'whitestudio-ai-site-assistant' ),
		);
		return $messages[ $error ] ?? __( 'We could not process your submission. Please try again.', 'whitestudio-ai-site-assistant' );
	}

	/**
	 * One sentence per refused field, with its label.
	 *
	 * @param array<int, array<string,mixed>> $fields
	 * @param array<string,string>            $refused
	 * @return string[]
	 */
	private function field_errors( array $fields, array $refused ): array {
		$messages = array();
		foreach ( $fields as $field ) {
			$label  = (string) ( $field['label'] ?? '' );
			$type   = (string) ( $field['type'] ?? '' );
			$reason = $refused[ (string) ( $field['key'] ?? '' ) ] ?? '';
			if ( 'required' === $reason ) {
				/* translators: %s: label of a form field. */
				$messages[] = sprintf( __( '“%s” is required.', 'whitestudio-ai-site-assistant' ), $label );
			} elseif ( 'too_long' === $reason ) {
				/* translators: 1: label of a form field, 2: number of characters. */
				$messages[] = sprintf( __( '“%1$s” is too long. It can have up to %2$s characters.', 'whitestudio-ai-site-assistant' ), $label, number_format_i18n( NativeFormSubmission::max_length( $type ) ) );
			} elseif ( 'invalid' === $reason && 'email' === $type ) {
				/* translators: %s: label of a form field. */
				$messages[] = sprintf( __( '“%s” needs a valid email address.', 'whitestudio-ai-site-assistant' ), $label );
			} elseif ( '' !== $reason ) {
				/* translators: %s: label of a form field. */
				$messages[] = sprintf( __( '“%s” has a value that is not allowed.', 'whitestudio-ai-site-assistant' ), $label );
			}
		}
		return $messages;
	}

	private function audit_delivery( string $event, int $form_id ): void {
		$form = sprintf( '“%s” (ID %d)', get_post( $form_id )->post_title ?? '', $form_id );
		$more = array( 'form_id' => $form_id );
		if ( 'form.email_sent' === $event ) {
			( new Logger() )->info( $event, 'A submission of the form ' . $form . ' was emailed.', $more );
			return;
		}
		// What the visitor typed is not kept, so this is the only sign of it.
		( new Logger() )->error( $event, 'A submission of the form ' . $form . ' could not be emailed' . ( 'form.delivery_config_invalid' === $event ? ', because no valid recipient address is saved.' : '.' ), $more );
	}
}
