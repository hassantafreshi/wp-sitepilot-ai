<?php
declare(strict_types=1);

namespace WSAISA\Frontend;

defined( 'ABSPATH' ) || exit;

use WSAISA\Admin\AnswerDeskNavigation;
use WSAISA\Admin\ConnectionChip;
use WSAISA\Admin\Ui;
use WSAISA\Core\Settings;
use WSAISA\Support\Text;

/**
 * Advanced Widget settings: how the visitor chat looks, the pages it appears on, what it says
 * first and whether conversations are recorded, with a live preview that follows every control.
 *
 * Only the fields this form renders are saved. Each switch posts an explicit "0" before its
 * checkbox, and settings the form does not show (the on/off switch, voice, handoff channels and
 * credentials) are left exactly as they are; they live on their own Answer Desk tabs.
 */
final class ChatWidgetSettings {

	/** Position keys mapped to the short codes the preview stage uses. */
	private const POSITIONS = array(
		'bottom-right' => 'br',
		'bottom-left'  => 'bl',
		'top-right'    => 'tr',
		'top-left'     => 'tl',
	);

	/** Brand colour shortcuts; any other colour can be picked with the colour input. */
	private const BRANDS = array( '#202a8d', '#1b4d89', '#198754', '#14152b', '#ff455f' );

	/** Floating-button corner radius behind each shape choice. */
	private const BUTTON_SHAPES = array(
		'circle'  => 30,
		'rounded' => 16,
		'square'  => 6,
	);

	/** Text fields and their saved length limits. */
	private const TEXT_LIMITS = array(
		'title'               => 80,
		'subtitle'            => 80,
		'greeting'            => 160,
		'handoff_text'        => 40,
		'handoff_hook'        => 120,
		'conversation_notice' => 240,
	);

	/** Text fields that keep their previous value instead of being saved empty. */
	private const REQUIRED_TEXT = array( 'title', 'greeting', 'handoff_text' );

	/** Delays offered for opening the chat by itself, in seconds; 0 never opens it. */
	private const AUTO_OPEN_CHOICES = array( 0, 5, 10, 20, 30, 60 );

	/** The longest delay a saved value may carry, in seconds. */
	private const AUTO_OPEN_MAX = 120;

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$saved = $this->save();
		$w     = array_merge( Settings::widget_defaults(), (array) Settings::get( 'widget', array() ) );
		// Untouched defaults show in the admin's language; save() stores them back as defaults.
		$w = array_merge( $w, Settings::widget_copy( $w ) );

		$brand         = sanitize_hex_color( (string) ( $w['color'] ?? '' ) ) ?: '#202a8d';
		$theme         = 'dark' === ( $w['theme'] ?? 'light' ) ? 'dark' : 'light';
		$custom        = ! empty( $w['custom_colors'] );
		$colors        = Settings::widget_colors( $w );
		$icons         = (array) ( $w['icons'] ?? array() );
		$position      = array_key_exists( (string) ( $w['position'] ?? '' ), self::POSITIONS ) ? (string) $w['position'] : 'bottom-right';
		$recording     = ! empty( $w['conversation_logging_enabled'] );
		$bubble_radius = max( 6, min( 30, (int) $w['bubble_radius'] ) );
		$preset_shape  = in_array( $bubble_radius, self::BUTTON_SHAPES, true );
		$auto_open     = max( 0, min( self::AUTO_OPEN_MAX, (int) $w['auto_open'] ) );
		$auto_choices  = self::AUTO_OPEN_CHOICES;
		if ( ! in_array( $auto_open, $auto_choices, true ) ) {
			$auto_choices[] = $auto_open;
			sort( $auto_choices );
		}

		Ui::grad_defs();
		?>
		<div class="wrap sp-app" data-sp-widget>
			<section class="sp-screen">
		<?php
		Ui::page_header(
			__( 'Answer Desk', 'whitestudio-ai-site-assistant' ),
			__( 'The support chat on your site, and every conversation it handled.', 'whitestudio-ai-site-assistant' ),
			array(
				'chip'    => ConnectionChip::derive(),
				'action'  => array(
					'label' => __( 'Back to Widget', 'whitestudio-ai-site-assistant' ),
					'url'   => AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_WIDGET ),
				),
				'subtabs' => AnswerDeskNavigation::subtabs( AnswerDeskNavigation::TAB_WIDGET ),
			)
		);
		?>
		<div class="sp-pagebody">

		<?php if ( $saved ) : ?>
			<?php Ui::alert( 'ok', 'check-circle', esc_html__( 'Settings saved.', 'whitestudio-ai-site-assistant' ) ); ?>
		<?php endif; ?>

			<div class="sp-wz-intro">
				<div class="sp-wz-intro__body">
					<h2 class="sp-wz-intro__title"><?php esc_html_e( 'Customise the widget', 'whitestudio-ai-site-assistant' ); ?></h2>
					<p class="sp-wz-intro__text"><?php esc_html_e( 'How the chat looks, which pages it appears on, what it says first and whether conversations are recorded. The on/off switch, voice and human handoff have their own tabs.', 'whitestudio-ai-site-assistant' ); ?></p>
				</div>
				<nav class="sp-wz-intro__links" aria-label="<?php esc_attr_e( 'Related Answer Desk settings', 'whitestudio-ai-site-assistant' ); ?>">
					<a href="<?php echo esc_url( AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_WIDGET ) ); ?>"><?php esc_html_e( 'Show or hide the widget', 'whitestudio-ai-site-assistant' ); ?></a>
					<a href="<?php echo esc_url( AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_VOICE ) ); ?>"><?php esc_html_e( 'Voice', 'whitestudio-ai-site-assistant' ); ?></a>
					<a href="<?php echo esc_url( AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_HANDOFF ) ); ?>"><?php esc_html_e( 'Human handoff channels', 'whitestudio-ai-site-assistant' ); ?></a>
				</nav>
			</div>

			<form method="post" class="sp-wz" data-sp-widget-form>
		<?php wp_nonce_field( 'sp_widget_save' ); ?>
				<div class="sp-wz__main">

					<section class="sp-wz-card" id="answer-desk-widget" aria-labelledby="sp-wz-look-title">
						<h2 class="sp-wz-card__title" id="sp-wz-look-title"><?php esc_html_e( 'Where it sits and how it looks', 'whitestudio-ai-site-assistant' ); ?></h2>
						<div class="sp-wz-card__grid">
							<fieldset class="sp-wz-field">
								<legend class="sp-wz-field__label"><?php esc_html_e( 'Position', 'whitestudio-ai-site-assistant' ); ?></legend>
								<div class="sp-wz-choices sp-wz-choices--2" data-sp-radio-group="position">
								<?php foreach ( self::POSITIONS as $key => $code ) : ?>
									<label class="sp-wz-choice<?php echo $position === $key ? ' is-on' : ''; ?>">
										<input type="radio" class="sp-sr" name="widget[position]" value="<?php echo esc_attr( $key ); ?>" data-sp-pos="<?php echo esc_attr( $code ); ?>" <?php checked( $position, $key ); ?> />
										<span><?php echo esc_html( $this->position_label( $key ) ); ?></span>
									</label>
								<?php endforeach; ?>
								</div>
							</fieldset>
							<fieldset class="sp-wz-field">
								<legend class="sp-wz-field__label"><?php esc_html_e( 'Theme', 'whitestudio-ai-site-assistant' ); ?></legend>
								<div class="sp-wz-choices sp-wz-choices--2" data-sp-radio-group="theme">
									<label class="sp-wz-choice<?php echo 'light' === $theme ? ' is-on' : ''; ?>">
										<input type="radio" class="sp-sr" name="widget[theme]" value="light" data-sp-theme="light" <?php checked( 'light', $theme ); ?> />
										<span><?php esc_html_e( 'Light', 'whitestudio-ai-site-assistant' ); ?></span>
									</label>
									<label class="sp-wz-choice<?php echo 'dark' === $theme ? ' is-on' : ''; ?>">
										<input type="radio" class="sp-sr" name="widget[theme]" value="dark" data-sp-theme="dark" <?php checked( 'dark', $theme ); ?> />
										<span><?php esc_html_e( 'Dark', 'whitestudio-ai-site-assistant' ); ?></span>
									</label>
								</div>
							</fieldset>
						</div>
					</section>

					<?php $this->render_visibility( $w ); ?>

					<section class="sp-wz-card" aria-labelledby="sp-wz-colours-title">
						<div class="sp-wz-card__head">
							<h2 class="sp-wz-card__title" id="sp-wz-colours-title"><?php esc_html_e( 'Colours', 'whitestudio-ai-site-assistant' ); ?></h2>
							<button type="button" class="sp-wz-link" id="sp-w-reset-colors"><?php esc_html_e( 'Reset to brand colour', 'whitestudio-ai-site-assistant' ); ?></button>
						</div>
						<p class="sp-wz-card__text"><?php esc_html_e( 'Pick a brand colour, then adjust any single part.', 'whitestudio-ai-site-assistant' ); ?></p>
						<div class="sp-wz-brands" role="group" aria-label="<?php esc_attr_e( 'Brand colour', 'whitestudio-ai-site-assistant' ); ?>">
						<?php foreach ( self::BRANDS as $swatch ) : ?>
							<?php $is_brand = strtolower( $brand ) === $swatch; ?>
							<button type="button" class="sp-wz-brand<?php echo $is_brand ? ' is-on' : ''; ?>" data-sp-brand="<?php echo esc_attr( $swatch ); ?>" aria-pressed="<?php echo $is_brand ? 'true' : 'false'; ?>" aria-label="<?php /* translators: %s: hex colour such as #202a8d. */ echo esc_attr( sprintf( __( 'Use %s as the brand colour', 'whitestudio-ai-site-assistant' ), $swatch ) ); ?>">
								<span style="background:<?php echo esc_attr( $swatch ); ?>"></span>
							</button>
						<?php endforeach; ?>
							<label class="sp-wz-brand-custom">
								<input type="color" value="<?php echo esc_attr( $brand ); ?>" data-sp-brand-custom />
								<span><?php esc_html_e( 'Other colour', 'whitestudio-ai-site-assistant' ); ?></span>
							</label>
							<input type="hidden" name="widget[color]" id="sp-w-brand" value="<?php echo esc_attr( $brand ); ?>" />
							<input type="hidden" name="widget[custom_colors]" id="sp-w-custom-flag" value="<?php echo $custom ? '1' : '0'; ?>" />
						</div>
						<p class="sp-wz-card__note" id="sp-w-custom-hint" data-custom-text="<?php esc_attr_e( 'Some parts use their own colour. Reset to follow the brand colour again.', 'whitestudio-ai-site-assistant' ); ?>" data-derived-text="<?php esc_attr_e( 'Every part follows the brand colour.', 'whitestudio-ai-site-assistant' ); ?>">
						<?php
						echo esc_html(
							$custom
								? __( 'Some parts use their own colour. Reset to follow the brand colour again.', 'whitestudio-ai-site-assistant' )
								: __( 'Every part follows the brand colour.', 'whitestudio-ai-site-assistant' )
						);
						?>
						</p>
						<div class="sp-wz-parts">
						<?php foreach ( $this->color_labels() as $key => $label ) : ?>
							<?php $hex = (string) ( $colors[ $key ] ?? '#202a8d' ); ?>
							<label class="sp-wz-part">
								<input type="color" class="sp-wz-part__input" name="widget[colors][<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $hex ); ?>" data-sp-color="<?php echo esc_attr( $key ); ?>" />
								<span class="sp-wz-part__label"><?php echo esc_html( $label ); ?></span>
								<code class="sp-wz-part__hex" dir="ltr" data-sp-color-hex="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $hex ); ?></code>
							</label>
						<?php endforeach; ?>
						</div>
					</section>

					<section class="sp-wz-card" aria-labelledby="sp-wz-header-title">
						<h2 class="sp-wz-card__title" id="sp-wz-header-title"><?php esc_html_e( 'Header text and icons', 'whitestudio-ai-site-assistant' ); ?></h2>
						<div class="sp-wz-card__grid">
							<label class="sp-wz-field">
								<span class="sp-wz-field__label"><?php esc_html_e( 'Title', 'whitestudio-ai-site-assistant' ); ?></span>
								<input type="text" class="sp-input sp-input--sm" name="widget[title]" maxlength="80" required value="<?php echo esc_attr( (string) $w['title'] ); ?>" data-sp-bind="title" />
							</label>
							<label class="sp-wz-field">
								<span class="sp-wz-field__label"><?php esc_html_e( 'Subtitle', 'whitestudio-ai-site-assistant' ); ?></span>
								<input type="text" class="sp-input sp-input--sm" name="widget[subtitle]" maxlength="80" value="<?php echo esc_attr( (string) $w['subtitle'] ); ?>" data-sp-bind="subtitle" />
							</label>
						</div>
						<div class="sp-wz-slots">
						<?php
						Ui::slot( 'widget[icons][avatar]', __( 'Header icon', 'whitestudio-ai-site-assistant' ), __( 'Beside the header title', 'whitestudio-ai-site-assistant' ), (string) ( $icons['avatar'] ?? '' ) );
						Ui::slot( 'widget[icons][voice]', __( 'Voice icon', 'whitestudio-ai-site-assistant' ), __( 'The mic button', 'whitestudio-ai-site-assistant' ), (string) ( $icons['voice'] ?? '' ) );
						Ui::slot( 'widget[icons][handoff]', __( 'Handoff icon', 'whitestudio-ai-site-assistant' ), __( 'The talk-to-human button', 'whitestudio-ai-site-assistant' ), (string) ( $icons['handoff'] ?? '' ) );
						?>
						</div>
						<p class="sp-wz-card__note"><?php esc_html_e( 'PNG, JPEG or WebP up to 200 KB. Remove an image to use the built-in icon again.', 'whitestudio-ai-site-assistant' ); ?></p>
					</section>

					<section class="sp-wz-card" aria-labelledby="sp-wz-first-title">
						<h2 class="sp-wz-card__title" id="sp-wz-first-title"><?php esc_html_e( 'What visitors see first', 'whitestudio-ai-site-assistant' ); ?></h2>
						<label class="sp-wz-field">
							<span class="sp-wz-field__label"><?php esc_html_e( 'Greeting', 'whitestudio-ai-site-assistant' ); ?></span>
							<input type="text" class="sp-input sp-input--sm" name="widget[greeting]" maxlength="160" required value="<?php echo esc_attr( (string) $w['greeting'] ); ?>" data-sp-bind="greeting" />
						</label>
						<label class="sp-wz-field">
							<span class="sp-wz-field__label"><?php esc_html_e( 'Suggested questions', 'whitestudio-ai-site-assistant' ); ?></span>
							<textarea class="sp-textarea" name="widget[suggestions]" rows="4" aria-describedby="sp-wz-suggestions-help"
								placeholder="<?php esc_attr_e( "Do you ship to my city?\nWhat are your opening hours?\nHow do I return an item?", 'whitestudio-ai-site-assistant' ); ?>"
								data-sp-bind="suggestions"><?php echo esc_textarea( implode( "\n", (array) ( $w['suggestions'] ?? array() ) ) ); ?></textarea>
							<span class="sp-wz-field__help" id="sp-wz-suggestions-help"><?php esc_html_e( 'One per line, up to four. Shown as one-tap buttons before the visitor types — the fastest way to a useful first answer.', 'whitestudio-ai-site-assistant' ); ?></span>
						</label>
						<label class="sp-wz-field" data-sp-auto-open-field>
							<span class="sp-wz-field__label"><?php esc_html_e( 'Open the chat by itself', 'whitestudio-ai-site-assistant' ); ?></span>
							<select class="sp-select sp-input--sm" name="widget[auto_open]" aria-describedby="sp-wz-auto-open-help" data-sp-auto-open>
								<?php foreach ( $auto_choices as $seconds ) : ?>
									<option value="<?php echo esc_attr( (string) $seconds ); ?>" <?php selected( $auto_open, $seconds ); ?>>
									<?php
									echo esc_html(
										0 === $seconds
											? __( 'Never — show a short hint beside the button', 'whitestudio-ai-site-assistant' )
											: sprintf(
												/* translators: %d: number of seconds after the page loads. */
												_n( 'After %d second', 'After %d seconds', $seconds, 'whitestudio-ai-site-assistant' ),
												$seconds
											)
									);
									?>
									</option>
								<?php endforeach; ?>
							</select>
							<span class="sp-wz-field__help" id="sp-wz-auto-open-help"><?php esc_html_e( 'Counted from each page load. On phones the open chat covers the whole screen, so most sites leave this off.', 'whitestudio-ai-site-assistant' ); ?></span>
						</label>
					</section>

					<section class="sp-wz-card" aria-labelledby="sp-wz-corners-title">
						<h2 class="sp-wz-card__title" id="sp-wz-corners-title"><?php esc_html_e( 'Corners and the floating button', 'whitestudio-ai-site-assistant' ); ?></h2>
						<div class="sp-wz-card__grid">
							<label class="sp-wz-field">
								<span class="sp-wz-field__label sp-wz-field__label--split">
									<span><?php esc_html_e( 'Panel corners', 'whitestudio-ai-site-assistant' ); ?></span>
									<span class="sp-wz-field__value" dir="ltr" data-sp-out="panel_radius"><?php echo esc_html( (string) (int) $w['panel_radius'] ); ?>px</span>
								</span>
								<input type="range" class="sp-wz-range" min="0" max="28" name="widget[panel_radius]" value="<?php echo esc_attr( (string) (int) $w['panel_radius'] ); ?>" data-sp-range="panel_radius" />
							</label>
							<label class="sp-wz-field">
								<span class="sp-wz-field__label sp-wz-field__label--split">
									<span><?php esc_html_e( 'Message corners', 'whitestudio-ai-site-assistant' ); ?></span>
									<span class="sp-wz-field__value" dir="ltr" data-sp-out="msg_radius"><?php echo esc_html( (string) (int) $w['msg_radius'] ); ?>px</span>
								</span>
								<input type="range" class="sp-wz-range" min="0" max="24" name="widget[msg_radius]" value="<?php echo esc_attr( (string) (int) $w['msg_radius'] ); ?>" data-sp-range="msg_radius" />
							</label>
						</div>
						<fieldset class="sp-wz-field">
							<legend class="sp-wz-field__label"><?php esc_html_e( 'Button shape', 'whitestudio-ai-site-assistant' ); ?></legend>
							<div class="sp-wz-choices sp-wz-choices--auto" data-sp-radio-group="shape">
							<?php foreach ( self::BUTTON_SHAPES as $shape => $radius ) : ?>
								<label class="sp-wz-choice<?php echo $bubble_radius === $radius ? ' is-on' : ''; ?>">
									<input type="radio" class="sp-sr" name="widget[bubble_radius]" value="<?php echo esc_attr( (string) $radius ); ?>" data-sp-shape="<?php echo esc_attr( (string) $radius ); ?>" <?php checked( $bubble_radius, $radius ); ?> />
									<span><?php echo esc_html( $this->shape_label( $shape ) ); ?></span>
								</label>
							<?php endforeach; ?>
							<?php if ( ! $preset_shape ) : ?>
								<label class="sp-wz-choice is-on">
									<input type="radio" class="sp-sr" name="widget[bubble_radius]" value="<?php echo esc_attr( (string) $bubble_radius ); ?>" data-sp-shape="<?php echo esc_attr( (string) $bubble_radius ); ?>" checked />
									<span>
									<?php
									/* translators: %d: corner radius in pixels. */
									echo esc_html( sprintf( __( 'Custom (%dpx)', 'whitestudio-ai-site-assistant' ), $bubble_radius ) );
									?>
									</span>
								</label>
							<?php endif; ?>
							</div>
						</fieldset>
						<div class="sp-wz-slots sp-wz-slots--single">
						<?php Ui::slot( 'widget[icons][float]', __( 'Floating button icon', 'whitestudio-ai-site-assistant' ), __( 'Replaces the chat bubble on the button', 'whitestudio-ai-site-assistant' ), (string) ( $icons['float'] ?? '' ) ); ?>
						</div>
					</section>

					<section class="sp-wz-card" aria-labelledby="sp-wz-handoff-title">
						<h2 class="sp-wz-card__title" id="sp-wz-handoff-title"><?php esc_html_e( 'Talk to a person button', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-wz-card__text"><?php esc_html_e( 'Visitors see this button only while Human handoff has a ready channel.', 'whitestudio-ai-site-assistant' ); ?></p>
						<div class="sp-wz-card__grid">
							<label class="sp-wz-field">
								<span class="sp-wz-field__label"><?php esc_html_e( 'Button text', 'whitestudio-ai-site-assistant' ); ?></span>
								<input type="text" class="sp-input sp-input--sm" name="widget[handoff_text]" maxlength="40" required value="<?php echo esc_attr( (string) ( $w['handoff_text'] ?? __( 'Talk to a human', 'whitestudio-ai-site-assistant' ) ) ); ?>" data-sp-bind="handoffText" />
							</label>
							<label class="sp-wz-field">
								<span class="sp-wz-field__label"><?php esc_html_e( 'Text above the button', 'whitestudio-ai-site-assistant' ); ?></span>
								<input type="text" class="sp-input sp-input--sm" name="widget[handoff_hook]" maxlength="120" value="<?php echo esc_attr( (string) ( $w['handoff_hook'] ?? '' ) ); ?>" data-sp-bind="hook" />
							</label>
						</div>
						<a class="sp-wz-link" href="<?php echo esc_url( AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_HANDOFF ) ); ?>"><?php esc_html_e( 'Set up handoff channels', 'whitestudio-ai-site-assistant' ); ?></a>
					</section>

					<section class="sp-wz-card" id="answer-desk-privacy" aria-labelledby="sp-wz-privacy-title">
						<h2 class="sp-wz-card__title" id="sp-wz-privacy-title"><?php esc_html_e( 'Recording and privacy', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-wz-card__text"><?php esc_html_e( 'Decide whether visitor conversations are kept, and what visitors are told.', 'whitestudio-ai-site-assistant' ); ?></p>
						<div class="sp-wz-switch-row">
							<input type="hidden" name="widget[conversation_logging_enabled]" value="0" />
							<input type="checkbox" class="sp-wz-switch" id="sp-wz-recording" role="switch" name="widget[conversation_logging_enabled]" value="1" aria-describedby="sp-wz-recording-note" data-sp-recording <?php checked( $recording ); ?> />
							<div class="sp-wz-switch-row__body">
								<label class="sp-wz-switch-row__title" for="sp-wz-recording"><?php esc_html_e( 'Record visitor conversations', 'whitestudio-ai-site-assistant' ); ?></label>
								<p class="sp-wz-switch-row__note" id="sp-wz-recording-note" data-on-text="<?php esc_attr_e( 'Recorded conversations appear under Conversations with the pages each answer used. Each conversation keeps its 40 most recent messages.', 'whitestudio-ai-site-assistant' ); ?>" data-off-text="<?php esc_attr_e( 'Conversations are not kept. Questions your content could not answer are still listed as content gaps, without who asked.', 'whitestudio-ai-site-assistant' ); ?>">
								<?php
								echo esc_html(
									$recording
										? __( 'Recorded conversations appear under Conversations with the pages each answer used. Each conversation keeps its 40 most recent messages.', 'whitestudio-ai-site-assistant' )
										: __( 'Conversations are not kept. Questions your content could not answer are still listed as content gaps, without who asked.', 'whitestudio-ai-site-assistant' )
								);
								?>
								</p>
							</div>
						</div>
						<label class="sp-wz-field<?php echo $recording ? '' : ' is-muted'; ?>" data-sp-notice-field>
							<span class="sp-wz-field__label"><?php esc_html_e( 'What visitors are told', 'whitestudio-ai-site-assistant' ); ?></span>
							<textarea class="sp-textarea" name="widget[conversation_notice]" rows="3" maxlength="240" aria-describedby="sp-wz-notice-help" data-sp-bind="notice"><?php echo esc_textarea( (string) $w['conversation_notice'] ); ?></textarea>
							<span class="sp-wz-field__help" id="sp-wz-notice-help"><?php esc_html_e( 'Shown above the message box while recording is on. Make sure it matches your privacy policy.', 'whitestudio-ai-site-assistant' ); ?></span>
						</label>
						<p class="sp-wz-info">
							<?php echo wp_kses( Ui::icon( 'info', 15, '#202a8d', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							<span><?php esc_html_e( 'When a visitor asks for a person, that conversation is kept in the handoff inbox so your team can reply — even while recording is off.', 'whitestudio-ai-site-assistant' ); ?></span>
						</p>
					</section>

					<div class="sp-wz-actions">
						<button type="submit" class="sp-btn sp-btn--r8"><?php esc_html_e( 'Save changes', 'whitestudio-ai-site-assistant' ); ?></button>
					</div>
				</div>

				<aside class="sp-wz__preview" aria-labelledby="sp-wz-preview-title">
					<div class="sp-wz-preview__head">
						<h2 class="sp-wz-preview__title" id="sp-wz-preview-title"><?php esc_html_e( 'Live preview', 'whitestudio-ai-site-assistant' ); ?></h2>
						<div class="sp-wz-devices" role="group" aria-label="<?php esc_attr_e( 'Preview size', 'whitestudio-ai-site-assistant' ); ?>">
							<button type="button" class="sp-wz-device is-on" data-sp-device="desktop" aria-pressed="true"><?php esc_html_e( 'Desktop', 'whitestudio-ai-site-assistant' ); ?></button>
							<button type="button" class="sp-wz-device" data-sp-device="mobile" aria-pressed="false"><?php esc_html_e( 'Mobile', 'whitestudio-ai-site-assistant' ); ?></button>
						</div>
					</div>
					<?php $this->preview( $w, $colors, $icons, self::POSITIONS[ $position ], $theme, $recording, $bubble_radius ); ?>
					<p class="sp-wz-preview__note"><?php esc_html_e( 'Preview only. Visitors see changes after you save.', 'whitestudio-ai-site-assistant' ); ?></p>
				</aside>

				<div class="sp-wz-savebar" data-sp-savebar hidden>
					<div class="sp-wz-savebar__inner" role="region" aria-label="<?php esc_attr_e( 'Unsaved changes', 'whitestudio-ai-site-assistant' ); ?>">
						<span class="sp-wz-savebar__dot" aria-hidden="true"></span>
						<span class="sp-wz-savebar__text"><?php esc_html_e( 'Unsaved widget changes — visitors still see the saved version', 'whitestudio-ai-site-assistant' ); ?></span>
						<button type="button" class="sp-wz-savebar__discard" data-sp-discard><?php esc_html_e( 'Discard', 'whitestudio-ai-site-assistant' ); ?></button>
						<button type="submit" class="sp-wz-savebar__save"><?php esc_html_e( 'Save changes', 'whitestudio-ai-site-assistant' ); ?></button>
					</div>
				</div>
			</form>

			<?php
			Ui::json_script(
				'sp-wz-i18n',
				array(
					'discardTitle' => __( 'Discard your changes?', 'whitestudio-ai-site-assistant' ),
					'discardBody'  => __( 'The widget goes back to its last saved settings. Nothing is sent to visitors.', 'whitestudio-ai-site-assistant' ),
					'discardCta'   => __( 'Discard changes', 'whitestudio-ai-site-assistant' ),
					'iconTooLarge' => __( 'That image is too large. Please use a PNG under 200 KB.', 'whitestudio-ai-site-assistant' ),
					'whereLoading' => __( 'Searching…', 'whitestudio-ai-site-assistant' ),
					'whereFound'   => __( 'Choose an entry to hide the chat on it.', 'whitestudio-ai-site-assistant' ),
					'whereNone'    => __( 'No published page, post or product has that title.', 'whitestudio-ai-site-assistant' ),
					'whereError'   => __( 'Search is not available right now. Try again.', 'whitestudio-ai-site-assistant' ),
					'whereAdd'     => __( 'Hide here', 'whitestudio-ai-site-assistant' ),
					'whereAdded'   => __( 'Hidden', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: title of a page, post or product. */
					'whereAddedOn' => __( '%s added. Save changes to apply it.', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: title of a page, post or product. */
					'whereRemove'  => __( 'Show the chat again on %s', 'whitestudio-ai-site-assistant' ),
					/* translators: %d: the most single entries the chat can be hidden on. */
					'whereMax'     => sprintf( __( 'The list holds %d single entries so every page load stays fast. To hide the chat on more, choose a whole content type or category instead.', 'whitestudio-ai-site-assistant' ), Settings::WIDGET_EXCLUDE_IDS_MAX ),
					'whereNoTitle' => __( '(no title)', 'whitestudio-ai-site-assistant' ),
				)
			);
			?>
		</div>
		</section>
		<?php Ui::overlays(); ?>
		</div>
		<?php
	}

	// ── Pages where the chat appears ────────────────────────────

	/**
	 * @param array<string, mixed> $w
	 */
	private function render_visibility( array $w ): void {
		$except    = 'exclude' === ( $w['widget_visibility'] ?? 'all' );
		$rules     = Settings::widget_exclusions( $w );
		$types     = $this->visibility_types();
		$cats      = get_categories(
			array(
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		$cat_ids   = array_map( static fn( \WP_Term $term ): int => (int) $term->term_id, $cats );
		$picked    = $this->picked_entries( $rules['ids'] );
		$has_rules = array() !== array_intersect( $rules['types'], array_keys( $types ) )
			|| array() !== array_intersect( $rules['cats'], $cat_ids )
			|| array() !== $picked;
		?>
		<section class="sp-wz-card" id="answer-desk-visibility" aria-labelledby="sp-wz-where-title" data-sp-visibility data-sp-where-url="<?php echo esc_url( rest_url( 'wp/v2/search' ) ); ?>" data-sp-where-max="<?php echo esc_attr( (string) Settings::WIDGET_EXCLUDE_IDS_MAX ); ?>">
			<h2 class="sp-wz-card__title" id="sp-wz-where-title"><?php esc_html_e( 'Pages where the chat appears', 'whitestudio-ai-site-assistant' ); ?></h2>
			<p class="sp-wz-card__text"><?php esc_html_e( 'Hide the chat where it gets in the way, such as checkout or a page that already has its own contact form.', 'whitestudio-ai-site-assistant' ); ?></p>
			<fieldset class="sp-wz-field">
				<legend class="sp-wz-field__label"><?php esc_html_e( 'Show the chat on', 'whitestudio-ai-site-assistant' ); ?></legend>
				<div class="sp-wz-choices sp-wz-choices--2" data-sp-radio-group="visibility">
					<label class="sp-wz-choice<?php echo $except ? '' : ' is-on'; ?>">
						<input type="radio" class="sp-sr" name="widget[widget_visibility]" value="all" <?php checked( ! $except ); ?> />
						<span><?php esc_html_e( 'Every page', 'whitestudio-ai-site-assistant' ); ?></span>
					</label>
					<label class="sp-wz-choice<?php echo $except ? ' is-on' : ''; ?>">
						<input type="radio" class="sp-sr" name="widget[widget_visibility]" value="exclude" <?php checked( $except ); ?> />
						<span><?php esc_html_e( 'Every page except the ones below', 'whitestudio-ai-site-assistant' ); ?></span>
					</label>
				</div>
			</fieldset>
			<p class="sp-wz-where__warn" data-sp-visibility-none<?php echo $except && ! $has_rules ? '' : ' hidden'; ?>><?php esc_html_e( 'Nothing is chosen below yet, so the chat still shows on every page.', 'whitestudio-ai-site-assistant' ); ?></p>
			<div class="sp-wz-where" data-sp-visibility-rules<?php echo $except ? '' : ' hidden'; ?>>
				<fieldset class="sp-wz-field">
					<legend class="sp-wz-field__label"><?php esc_html_e( 'Content types', 'whitestudio-ai-site-assistant' ); ?></legend>
					<input type="hidden" name="widget[exclude_types][]" value="" />
					<div class="sp-wz-checks">
					<?php foreach ( $types as $slug => $label ) : ?>
						<label class="sp-wz-check">
							<input type="checkbox" name="widget[exclude_types][]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $rules['types'], true ) ); ?> />
							<span><?php echo esc_html( $label ); ?></span>
						</label>
					<?php endforeach; ?>
					</div>
					<span class="sp-wz-field__help"><?php esc_html_e( 'Hides the chat on every item of a ticked type and on that type’s archive page.', 'whitestudio-ai-site-assistant' ); ?></span>
				</fieldset>
				<?php if ( array() !== $cats ) : ?>
					<fieldset class="sp-wz-field">
						<legend class="sp-wz-field__label"><?php esc_html_e( 'Post categories', 'whitestudio-ai-site-assistant' ); ?></legend>
						<input type="hidden" name="widget[exclude_cats][]" value="" />
						<div class="sp-wz-checks sp-wz-checks--scroll">
						<?php foreach ( $cats as $cat ) : ?>
							<label class="sp-wz-check">
								<input type="checkbox" name="widget[exclude_cats][]" value="<?php echo esc_attr( (string) $cat->term_id ); ?>" <?php checked( in_array( (int) $cat->term_id, $rules['cats'], true ) ); ?> />
								<span><?php echo esc_html( $cat->name ); ?></span>
							</label>
						<?php endforeach; ?>
						</div>
						<span class="sp-wz-field__help"><?php esc_html_e( 'Hides the chat on posts filed in a ticked category and on that category’s own page.', 'whitestudio-ai-site-assistant' ); ?></span>
					</fieldset>
				<?php endif; ?>
				<div class="sp-wz-field">
					<label class="sp-wz-field__label" for="sp-wz-where-search"><?php esc_html_e( 'Single pages, posts or products', 'whitestudio-ai-site-assistant' ); ?></label>
					<input type="search" id="sp-wz-where-search" class="sp-input sp-input--sm" autocomplete="off" placeholder="<?php esc_attr_e( 'Search by title', 'whitestudio-ai-site-assistant' ); ?>" aria-describedby="sp-wz-where-status" aria-controls="sp-wz-where-results" data-sp-where-search />
					<p class="sp-wz-where__status" id="sp-wz-where-status" role="status" aria-live="polite" data-sp-where-status></p>
					<ul class="sp-wz-where__results" id="sp-wz-where-results" data-sp-where-results hidden></ul>
					<input type="hidden" name="widget[exclude_ids][]" value="" />
					<ul class="sp-wz-where__picked" aria-label="<?php esc_attr_e( 'The chat is hidden on', 'whitestudio-ai-site-assistant' ); ?>" data-sp-where-picked>
					<?php foreach ( $picked as $entry ) : ?>
						<li class="sp-wz-where__item" data-sp-where-item="<?php echo esc_attr( (string) $entry['id'] ); ?>">
							<span class="sp-wz-where__name"><?php echo esc_html( $entry['title'] ); ?></span>
							<span class="sp-wz-where__type"><?php echo esc_html( $entry['type'] ); ?></span>
							<input type="hidden" name="widget[exclude_ids][]" value="<?php echo esc_attr( (string) $entry['id'] ); ?>" />
							<button type="button" class="sp-wz-where__remove" data-sp-where-remove aria-label="<?php /* translators: %s: title of a page, post or product. */ echo esc_attr( sprintf( __( 'Show the chat again on %s', 'whitestudio-ai-site-assistant' ), $entry['title'] ) ); ?>"><span aria-hidden="true">&times;</span></button>
						</li>
					<?php endforeach; ?>
					</ul>
					<p class="sp-wz-field__help" data-sp-where-empty<?php echo array() === $picked ? '' : ' hidden'; ?>><?php esc_html_e( 'No single entry is chosen.', 'whitestudio-ai-site-assistant' ); ?></p>
				</div>
			</div>
			<p class="sp-wz-card__note"><?php esc_html_e( 'The same rules apply to the [wsaisa_chat] shortcode.', 'whitestudio-ai-site-assistant' ); ?></p>
		</section>
		<?php
		Ui::json_script( 'sp-wz-where-types', $this->entry_type_labels() );
	}

	/**
	 * Post types a visitor can open, as slug => plural name. Media attachments are left out.
	 *
	 * @return array<string, string>
	 */
	private function visibility_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $slug => $type ) {
			if ( 'attachment' !== $slug ) {
				$out[ (string) $slug ] = (string) $type->labels->name;
			}
		}
		return $out;
	}

	/**
	 * Singular names for the entry type shown beside each search result and chosen entry.
	 *
	 * @return array<string, string>
	 */
	private function entry_type_labels(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $slug => $type ) {
			$out[ (string) $slug ] = (string) $type->labels->singular_name;
		}
		return $out;
	}

	/**
	 * Saved entry IDs that still exist, with the title and type the picker shows.
	 *
	 * @param array<int, int> $ids
	 * @return array<int, array{id:int, title:string, type:string}>
	 */
	private function picked_entries( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$entry = get_post( $id );
			if ( ! $entry instanceof \WP_Post || 'trash' === $entry->post_status ) {
				continue;
			}
			$type  = get_post_type_object( $entry->post_type );
			$title = trim( Text::without_tags( get_the_title( $entry ) ) );
			$out[] = array(
				'id'    => $id,
				/* translators: %d: numeric ID of a page or post that has no title. */
				'title' => '' !== $title ? $title : sprintf( __( '(no title) #%d', 'whitestudio-ai-site-assistant' ), $id ),
				'type'  => $type ? (string) $type->labels->singular_name : $entry->post_type,
			);
		}
		return $out;
	}

	/**
	 * @param array<int|string, mixed> $raw
	 * @return array<int, string>
	 */
	private function sanitize_types( array $raw ): array {
		$allowed = $this->visibility_types();
		$out     = array();
		foreach ( $raw as $value ) {
			$slug = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
			if ( isset( $allowed[ $slug ] ) ) {
				$out[ $slug ] = $slug;
			}
		}
		return array_values( $out );
	}

	/**
	 * @param array<int|string, mixed> $raw
	 * @return array<int, int>
	 */
	private function sanitize_categories( array $raw ): array {
		$out = array();
		foreach ( $raw as $value ) {
			$id = Settings::positive_id( $value );
			if ( $id > 0 && get_term( $id, 'category' ) instanceof \WP_Term ) {
				$out[ $id ] = $id;
			}
		}
		return array_values( $out );
	}

	/**
	 * Entries that exist, are not in the trash and have a public page, up to the saved limit.
	 *
	 * @param array<int|string, mixed> $raw
	 * @return array<int, int>
	 */
	private function sanitize_entries( array $raw ): array {
		$out = array();
		foreach ( $raw as $value ) {
			$id    = Settings::positive_id( $value );
			$entry = $id > 0 ? get_post( $id ) : null;
			if ( ! $entry instanceof \WP_Post || 'trash' === $entry->post_status || ! is_post_type_viewable( $entry->post_type ) ) {
				continue;
			}
			$out[ $id ] = $id;
			if ( count( $out ) >= Settings::WIDGET_EXCLUDE_IDS_MAX ) {
				break;
			}
		}
		return array_values( $out );
	}

	// ── Live preview ────────────────────────────────────────────

	/**
	 * @param array<string, mixed>  $w
	 * @param array<string, string> $colors
	 * @param array<string, mixed>  $icons
	 */
	private function preview( array $w, array $colors, array $icons, string $position, string $theme, bool $recording, int $bubble_radius ): void {
		$text  = Settings::widget_text_colors( $colors, $theme );
		$style = sprintf(
			'--wc-panel:%s;--wc-msgs:%s;--wc-border:%s;--wc-ai-bg:%s;--wc-ai-text:%s;--wc-user:%s;--wc-send:%s;--wc-handoff:%s;--wc-bubble:%s;--wc-input:%s;--wc-head-from:%s;--wc-head-to:%s;--wc-mic:%s;--wc-muted:%s;--wc-input-text:%s;--wc-user-text:%s;--wc-handoff-text:%s;--wc-head-text:%s;--wc-send-text:%s;--wc-bubble-text:%s;--wc-greeting:%s;--wc-welcome-icon:%s;--wp-radius:%dpx;--wp-msg-radius:%dpx;--wp-bubble-radius:%dpx',
			esc_attr( $colors['panel'] ),
			esc_attr( $colors['msgs'] ),
			esc_attr( $colors['border'] ),
			esc_attr( $colors['ai_bg'] ),
			esc_attr( $colors['ai_text'] ),
			esc_attr( $colors['user'] ),
			esc_attr( $colors['send'] ),
			esc_attr( $colors['handoff'] ),
			esc_attr( $colors['bubble'] ),
			esc_attr( $colors['input'] ),
			esc_attr( $colors['head_from'] ),
			esc_attr( $colors['head_to'] ),
			'#ffffff' === Settings::readable_color( $colors['msgs'], array() ) ? '#374151' : '#ffffff',
			esc_attr( $text['msgs_secondary'] ),
			esc_attr( $text['input_secondary'] ),
			esc_attr( $text['user_text'] ),
			// The button stands for the owner's colour, but the preview must show it: like the widget, light on a dark background.
			esc_attr( Settings::readable_color( $colors['msgs'], array( $colors['handoff'], '#e5e7eb' ), 3 ) ),
			esc_attr( $text['head_text'] ),
			esc_attr( $text['send_text'] ),
			esc_attr( $text['bubble_text'] ),
			// Here it stands on the conversation, in the widget in a bubble of the assistant.
			esc_attr( Settings::readable_color( $colors['msgs'], array( $colors['ai_text'] ) ) ),
			esc_attr( $text['chip_text'] ),
			(int) $w['panel_radius'],
			(int) $w['msg_radius'],
			$bubble_radius
		);
		?>
		<div class="sp-wstage" id="sp-w-stage" data-pos="<?php echo esc_attr( $position ); ?>" data-theme="<?php echo esc_attr( $theme ); ?>" data-device="desktop" aria-hidden="true" style="<?php echo esc_attr( $style ); ?>">
			<div class="sp-wpanel">
				<div class="sp-wpanel__head">
					<span class="sp-wpanel__avatar" data-sp-icon="avatar">
		<?php if ( ! empty( $icons['avatar'] ) ) : ?>
							<img src="<?php echo esc_url( (string) $icons['avatar'], \WSAISA\Security\Kses::protocols() ); ?>" alt="" />
						<?php else : ?>
							<?php echo wp_kses( Ui::solid( 'sparkle2', 22, 'currentColor' ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
						<?php endif; ?>
					</span>
					<span class="sp-wpanel__id">
						<span class="sp-wpanel__title" data-sp-out="title"><?php echo esc_html( (string) $w['title'] ); ?></span>
						<span class="sp-wpanel__sub" data-sp-out="subtitle"><?php echo esc_html( (string) $w['subtitle'] ); ?></span>
					</span>
					<span class="sp-wpanel__x"><?php echo wp_kses( Ui::icon( 'close', 16, 'currentColor', 2.2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
				</div>

		<?php
		/*
		* Mirrors the real panel's empty state: greeting as a heading, then
		* the one-tap suggested questions, then a sample exchange.
		*/
		$preview_suggestions = array_slice( (array) ( $w['suggestions'] ?? array() ), 0, 4 );
		?>
				<div class="sp-wpanel__msgs">
					<div class="sp-wwelcome">
						<span class="sp-wwelcome__icon" data-sp-icon="avatar">
			<?php if ( ! empty( $icons['avatar'] ) ) : ?>
								<img src="<?php echo esc_url( (string) $icons['avatar'], \WSAISA\Security\Kses::protocols() ); ?>" alt="" />
							<?php else : ?>
								<?php echo wp_kses( Ui::solid( 'sparkle2', 22, 'currentColor' ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							<?php endif; ?>
						</span>
						<span class="sp-wwelcome__title" data-sp-out="greeting"><?php echo esc_html( (string) $w['greeting'] ); ?></span>
						<span class="sp-wwelcome__list" data-sp-out="suggestions">
		<?php foreach ( $preview_suggestions as $suggestion ) : ?>
								<span class="sp-wwelcome__chip" dir="auto"><?php echo esc_html( (string) $suggestion ); ?></span>
		<?php endforeach; ?>
						</span>
					</div>
					<span class="sp-wbubble sp-wbubble--me"><?php esc_html_e( 'Do you ship to Shiraz?', 'whitestudio-ai-site-assistant' ); ?></span>
				</div>

				<div class="sp-wpanel__handoff" data-sp-region="handoff">
					<span class="sp-wpanel__hook" data-sp-out="hook"><?php echo esc_html( (string) ( $w['handoff_hook'] ?? '' ) ); ?></span>
					<span class="sp-wpanel__handoff-btn">
						<span data-sp-icon="handoff">
		<?php if ( ! empty( $icons['handoff'] ) ) : ?>
								<img src="<?php echo esc_url( (string) $icons['handoff'], \WSAISA\Security\Kses::protocols() ); ?>" alt="" style="width:14px;height:14px;object-fit:contain" />
							<?php else : ?>
								<?php echo wp_kses( Ui::icon( 'headset', 14, 'currentColor', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							<?php endif; ?>
						</span>
						<span data-sp-out="handoffText"><?php echo esc_html( (string) ( $w['handoff_text'] ?? __( 'Talk to a human', 'whitestudio-ai-site-assistant' ) ) ); ?></span>
					</span>
				</div>

				<div class="sp-wpanel__notice" data-sp-region="notice"<?php echo $recording ? '' : ' hidden'; ?>>
					<span data-sp-out="notice"><?php echo esc_html( (string) $w['conversation_notice'] ); ?></span>
				</div>

				<div class="sp-wpanel__foot">
					<span class="sp-wpanel__mic" data-sp-icon="voice">
		<?php if ( ! empty( $icons['voice'] ) ) : ?>
							<img src="<?php echo esc_url( (string) $icons['voice'], \WSAISA\Security\Kses::protocols() ); ?>" alt="" />
						<?php else : ?>
							<?php echo wp_kses( Ui::icon( 'mic-full', 15, 'var(--wc-muted,#6b7280)', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
						<?php endif; ?>
					</span>
					<span class="sp-wpanel__input"><?php esc_html_e( 'Type your message…', 'whitestudio-ai-site-assistant' ); ?></span>
					<span class="sp-wpanel__send"><?php echo wp_kses( Ui::icon( 'send', 16, 'currentColor', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
				</div>
			</div>

			<span class="sp-wfloat" data-sp-icon="float">
		<?php if ( ! empty( $icons['float'] ) ) : ?>
					<img src="<?php echo esc_url( (string) $icons['float'], \WSAISA\Security\Kses::protocols() ); ?>" alt="" />
				<?php else : ?>
					<?php echo wp_kses( Ui::icon( 'chat', 26, 'currentColor', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
				<?php endif; ?>
			</span>
		</div>
		<?php
	}

	// ── Helpers ─────────────────────────────────────────────────

	private function position_label( string $key ): string {
		switch ( $key ) {
			case 'bottom-left':
				return __( 'Bottom Left', 'whitestudio-ai-site-assistant' );
			case 'top-right':
				return __( 'Top Right', 'whitestudio-ai-site-assistant' );
			case 'top-left':
				return __( 'Top Left', 'whitestudio-ai-site-assistant' );
			default:
				return __( 'Bottom Right', 'whitestudio-ai-site-assistant' );
		}
	}

	private function shape_label( string $shape ): string {
		switch ( $shape ) {
			case 'rounded':
				return __( 'Rounded', 'whitestudio-ai-site-assistant' );
			case 'square':
				return __( 'Square', 'whitestudio-ai-site-assistant' );
			default:
				return __( 'Circle', 'whitestudio-ai-site-assistant' );
		}
	}

	/**
	 * @return array<string, string>
	 */
	private function color_labels(): array {
		return array(
			'head_from' => __( 'Header from', 'whitestudio-ai-site-assistant' ),
			'head_to'   => __( 'Header to', 'whitestudio-ai-site-assistant' ),
			'user'      => __( 'User bubble', 'whitestudio-ai-site-assistant' ),
			'ai_bg'     => __( 'Assistant bubble', 'whitestudio-ai-site-assistant' ),
			'ai_text'   => __( 'Assistant text', 'whitestudio-ai-site-assistant' ),
			'panel'     => __( 'Panel background', 'whitestudio-ai-site-assistant' ),
			'msgs'      => __( 'Messages background', 'whitestudio-ai-site-assistant' ),
			'border'    => __( 'Border', 'whitestudio-ai-site-assistant' ),
			'input'     => __( 'Input background', 'whitestudio-ai-site-assistant' ),
			'send'      => __( 'Send button', 'whitestudio-ai-site-assistant' ),
			'handoff'   => __( 'Handoff button', 'whitestudio-ai-site-assistant' ),
			'bubble'    => __( 'Floating button', 'whitestudio-ai-site-assistant' ),
		);
	}

	// ── Save ────────────────────────────────────────────────────

	private function save(): bool {
		if ( empty( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'sp_widget_save' ) ) {
			return false;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		// Every value is sanitized as text on the way in; each field is then
		// validated against its own allow-list or range below.
		$raw      = isset( $_POST['widget'] ) ? (array) map_deep( wp_unslash( $_POST['widget'] ), 'sanitize_textarea_field' ) : array();
		$existing = array_merge( Settings::widget_defaults(), (array) Settings::get( 'widget', array() ) );
		$parsed   = array();

		// Only keys this form submitted are written, so the on/off switch, voice and handoff settings stay untouched.
		if ( array_key_exists( 'position', $raw ) ) {
			$parsed['position'] = array_key_exists( (string) $raw['position'], self::POSITIONS ) ? (string) $raw['position'] : 'bottom-right';
		}
		if ( array_key_exists( 'theme', $raw ) ) {
			$parsed['theme'] = 'dark' === $raw['theme'] ? 'dark' : 'light';
		}
		if ( array_key_exists( 'color', $raw ) ) {
			$parsed['color'] = sanitize_hex_color( (string) $raw['color'] ) ?: '#202a8d';
		}
		if ( array_key_exists( 'custom_colors', $raw ) ) {
			// empty() already treats the string '0' as off.
			$parsed['custom_colors'] = ! empty( $raw['custom_colors'] );
		}
		if ( array_key_exists( 'colors', $raw ) ) {
			$parsed['colors'] = $this->sanitize_colors( (array) $raw['colors'] );
		}
		if ( array_key_exists( 'icons', $raw ) ) {
			$parsed['icons'] = $this->sanitize_icons( (array) $raw['icons'], (array) ( $existing['icons'] ?? array() ) );
		}
		if ( array_key_exists( 'suggestions', $raw ) ) {
			$parsed['suggestions'] = $this->sanitize_suggestions( (string) $raw['suggestions'] );
		}
		$default_copy = Settings::widget_default_copy();
		$defaults     = Settings::widget_defaults();
		foreach ( self::TEXT_LIMITS as $key => $limit ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}
			$value = mb_substr( trim( sanitize_text_field( (string) $raw[ $key ] ) ), 0, $limit );
			if ( '' === $value && in_array( $key, self::REQUIRED_TEXT, true ) ) {
				continue;
			}
			// The form shows untouched defaults translated; keep them stored as defaults so they follow the site language.
			if ( isset( $default_copy[ $key ] ) && $value === $default_copy[ $key ] ) {
				$value = (string) $defaults[ $key ];
			}
			$parsed[ $key ] = $value;
		}
		if ( array_key_exists( 'auto_open', $raw ) ) {
			$parsed['auto_open'] = min( self::AUTO_OPEN_MAX, absint( $raw['auto_open'] ) );
		}
		foreach ( array(
			'panel_radius'  => array( 0, 28 ),
			'msg_radius'    => array( 0, 24 ),
			'bubble_radius' => array( 6, 30 ),
		) as $key => $bounds ) {
			if ( array_key_exists( $key, $raw ) ) {
				$parsed[ $key ] = max( $bounds[0], min( $bounds[1], absint( $raw[ $key ] ) ) );
			}
		}
		if ( array_key_exists( 'conversation_logging_enabled', $raw ) ) {
			$parsed['conversation_logging_enabled'] = ! empty( $raw['conversation_logging_enabled'] );
		}
		if ( array_key_exists( 'widget_visibility', $raw ) ) {
			$parsed['widget_visibility'] = 'exclude' === $raw['widget_visibility'] ? 'exclude' : 'all';
		}
		if ( array_key_exists( 'exclude_types', $raw ) ) {
			$parsed['exclude_types'] = $this->sanitize_types( (array) $raw['exclude_types'] );
		}
		if ( array_key_exists( 'exclude_cats', $raw ) ) {
			$parsed['exclude_cats'] = $this->sanitize_categories( (array) $raw['exclude_cats'] );
		}
		if ( array_key_exists( 'exclude_ids', $raw ) ) {
			$parsed['exclude_ids'] = $this->sanitize_entries( (array) $raw['exclude_ids'] );
			// The picker showed entries from every key the renderer reads, so a removal must empty them all.
			$parsed['exclude_pages'] = array();
			if ( array_key_exists( 'widget_exclude_ids', $existing ) ) {
				$parsed['widget_exclude_ids'] = array();
			}
		}

		if ( array() === $parsed ) {
			return false;
		}

		Settings::update( array( 'widget' => array_merge( $existing, $parsed ) ) );

		return true;
	}

	/**
	 * One suggestion per line, capped so the empty state stays scannable.
	 *
	 * @return array<int, string>
	 */
	private function sanitize_suggestions( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $raw ) ?: array() as $line ) {
			$line = trim( sanitize_text_field( $line ) );
			if ( '' !== $line ) {
				$out[] = mb_substr( $line, 0, 90 );
			}
		}

		return array_slice( $out, 0, 4 );
	}

	/**
	 * @param  array<string, mixed> $raw
	 * @return array<string, string>
	 */
	private function sanitize_colors( array $raw ): array {
		$out = array();
		foreach ( Settings::WIDGET_COLOR_KEYS as $key ) {
			$value = sanitize_hex_color( (string) ( $raw[ $key ] ?? '' ) );
			if ( $value ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * Accept either an uploaded data URI (produced by the drop slot) or a plain
	 * URL. Anything else — or an oversized payload — is dropped, and an empty
	 * submission keeps whatever was saved before.
	 *
	 * @param  array<string, mixed> $raw
	 * @param  array<string, mixed> $existing
	 * @return array<string, string>
	 */
	private function sanitize_icons( array $raw, array $existing ): array {
		$out = array();
		foreach ( Settings::WIDGET_ICON_KEYS as $key ) {
			$value = trim( (string) ( $raw[ $key ] ?? '' ) );

			if ( '' === $value ) {
				continue; // Explicitly cleared by the slot's remove button.
			}

			if ( 0 === strpos( $value, 'data:image/' ) ) {
				// ~200 KB of base64 keeps the option small enough to autoload safely.
				if ( strlen( $value ) > 280000 ) {
					$out[ $key ] = (string) ( $existing[ $key ] ?? '' );
					continue;
				}
				// Raster formats only: an SVG can carry script, so it is never accepted.
				if ( preg_match( '#^data:image/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+$#', $value ) && self::is_raster_image( $value ) ) {
					$out[ $key ] = $value;
				}
				continue;
			}

			$url = esc_url_raw( $value );
			if ( '' !== $url ) {
				$out[ $key ] = $url;
			}
		}

		return array_filter( $out );
	}

	/**
	 * Confirm that a data URI really decodes to the raster image it claims to be,
	 * so a renamed SVG or HTML payload cannot pass as a PNG.
	 */
	private static function is_raster_image( string $data_uri ): bool {
		$comma = strpos( $data_uri, ',' );
		if ( false === $comma ) {
			return false;
		}
		$bytes = base64_decode( substr( $data_uri, $comma + 1 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding an uploaded image to verify its type.
		if ( false === $bytes || '' === $bytes ) {
			return false;
		}
		$info = function_exists( 'getimagesizefromstring' ) ? @getimagesizefromstring( $bytes ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid images return false with a warning.
		if ( ! is_array( $info ) ) {
			return false;
		}

		return in_array( (int) $info[2], array( IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP ), true );
	}
}
