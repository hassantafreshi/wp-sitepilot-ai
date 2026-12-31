<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Settings;

/**
 * Answer Desk Voice surface.
 *
 * Visitors record a short clip that is transcribed by the connected AI
 * provider; replies can be read aloud with the visitor's browser
 * SpeechSynthesis API.
 */
final class AnswerDeskVoicePage {

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$widget        = array_merge( Settings::widget_defaults(), (array) Settings::get( 'widget', array() ) );
		$voice_enabled = ! empty( $widget['voice_enabled'] );
		$voice_auto    = ! empty( $widget['voice_auto'] );
		$integration   = ! empty( Settings::get( 'public_assistant_enabled', false ) );
		$model         = trim( sanitize_text_field( (string) Settings::get( 'voice_model', '' ) ) );
		$model         = '' !== $model ? $model : __( 'Not configured', 'whitestudio-ai-site-assistant' );
		$model_label   = sprintf(
			/* translators: %s: configured speech-to-text model identifier. */
			__( 'STT model: %s', 'whitestudio-ai-site-assistant' ),
			$model
		);

		Ui::grad_defs();
		?>
		<div class="wrap sp-app" data-sp-answer-desk data-sp-answer-tab="voice" data-sp-voice-settings data-sp-voice-enabled="<?php echo $voice_enabled ? '1' : '0'; ?>" data-sp-voice-auto="<?php echo $voice_auto ? '1' : '0'; ?>">
			<section class="sp-screen">
			<?php
			Ui::page_header(
				__( 'Answer Desk', 'whitestudio-ai-site-assistant' ),
				__( 'The support chat on your site, and every conversation it handled.', 'whitestudio-ai-site-assistant' ),
				array(
					'chip'    => ConnectionChip::derive(),
					'action'  => array(
						'label' => __( 'Widget settings', 'whitestudio-ai-site-assistant' ),
						'url'   => AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_WIDGET ),
					),
					'subtabs' => AnswerDeskNavigation::subtabs( AnswerDeskNavigation::TAB_VOICE ),
				)
			);
			?>
				<div class="sp-pagebody">
				<?php if ( ! $integration || empty( $widget['enabled'] ) ) : ?>
					<?php Ui::alert( 'warn', 'warning', esc_html__( 'You can configure voice here, but visitors cannot use it until Answer Desk and its Widget are both enabled.', 'whitestudio-ai-site-assistant' ) ); ?>
				<?php endif; ?>
				<?php if ( ! Settings::voice_input_supported() ) : ?>
					<?php Ui::alert( 'warn', 'warning', esc_html__( 'Visitors do not see the microphone, because the connected AI provider cannot turn recordings into text. Reading replies aloud still works. To offer voice input, choose a provider with a speech-to-text service, such as OpenAI, in Setup & Connection.', 'whitestudio-ai-site-assistant' ) ); ?>
				<?php endif; ?>
					<div class="sp-answer-voice">
						<section class="sp-card sp-answer-voice-card" data-sp-voice-engine-card aria-labelledby="sp-answer-voice-engine-title">
							<h2 class="sp-answer-voice-card__title" id="sp-answer-voice-engine-title"><?php esc_html_e( 'Voice input', 'whitestudio-ai-site-assistant' ); ?></h2>
							<p class="sp-answer-voice-card__intro" data-sp-voice-how><?php esc_html_e( 'How voice works: a visitor records a short question, your connected AI provider transcribes it, and the reply can be read aloud by the visitor’s browser speech engine.', 'whitestudio-ai-site-assistant' ); ?></p>
							<div class="sp-answer-voice-engines">
								<button class="sp-answer-voice-engine<?php echo $voice_enabled ? ' is-on' : ''; ?>" type="button" role="switch" aria-checked="<?php echo $voice_enabled ? 'true' : 'false'; ?>" data-sp-voice-engine="transcribe" aria-describedby="sp-answer-voice-transcribe-note">
									<span class="sp-answer-voice-engine__radio" aria-hidden="true"><span></span></span>
									<span class="sp-answer-voice-engine__body"><strong><?php esc_html_e( 'Transcribe + speak', 'whitestudio-ai-site-assistant' ); ?></strong><span id="sp-answer-voice-transcribe-note"><?php esc_html_e( 'A visitor records one short clip. It is sent once for transcription, never stored by the plugin, and the transcript is placed in the message field. Reply playback is configured below.', 'whitestudio-ai-site-assistant' ); ?></span></span>
									<span class="sp-answer-voice-engine__state" data-sp-voice-engine-state><?php echo esc_html( $voice_enabled ? __( 'On', 'whitestudio-ai-site-assistant' ) : __( 'Paused', 'whitestudio-ai-site-assistant' ) ); ?></span>
								</button>
							</div>
							<span class="sp-answer-voice-model" data-sp-voice-model><?php echo esc_html( $model_label ); ?></span>
						</section>

						<section class="sp-card sp-answer-voice-card" data-sp-voice-options aria-labelledby="sp-answer-voice-options-title">
							<h2 class="screen-reader-text" id="sp-answer-voice-options-title"><?php esc_html_e( 'Voice reply options', 'whitestudio-ai-site-assistant' ); ?></h2>
							<div class="sp-answer-voice-preferences">
								<div data-sp-voice-reply-voice>
									<h3><?php esc_html_e( 'Reply voice', 'whitestudio-ai-site-assistant' ); ?></h3>
									<p><?php esc_html_e( 'Replies use the speech voice of the visitor’s browser. The widget does not send reply text to a text-to-speech provider, but some browsers use their vendor’s online voices.', 'whitestudio-ai-site-assistant' ); ?></p>
								</div>
								<div data-sp-voice-language>
									<h3><?php esc_html_e( 'Language', 'whitestudio-ai-site-assistant' ); ?></h3>
									<p><?php esc_html_e( 'Transcription detects the spoken language, so visitors can speak in any language your AI provider understands.', 'whitestudio-ai-site-assistant' ); ?></p>
								</div>
							</div>

							<div class="sp-answer-voice-toggles">
								<div class="sp-answer-voice-toggle">
									<button class="sp-answer-voice-switch<?php echo $voice_auto ? ' is-on' : ''; ?>" type="button" role="switch" aria-checked="<?php echo $voice_auto ? 'true' : 'false'; ?>" data-sp-voice-auto-toggle aria-label="<?php esc_attr_e( 'Speak replies aloud', 'whitestudio-ai-site-assistant' ); ?>"<?php disabled( ! $voice_enabled ); ?>><span aria-hidden="true"></span></button>
									<div><strong><?php esc_html_e( 'Speak replies aloud', 'whitestudio-ai-site-assistant' ); ?></strong><p data-sp-voice-auto-note><?php echo esc_html( $voice_enabled ? __( 'Uses the visitor’s browser speech engine. Off keeps voice input but shows the answer as text only.', 'whitestudio-ai-site-assistant' ) : __( 'Turn on transcribe + speak first to have replies read aloud.', 'whitestudio-ai-site-assistant' ) ); ?></p></div>
								</div>
							</div>

							<div class="sp-answer-voice-test-row">
								<button class="sp-btn sp-btn--ghost sp-btn--r8 sp-answer-voice-test" type="button" data-sp-voice-test<?php disabled( ! $voice_enabled ); ?>><?php echo wp_kses( Ui::icon( 'mic-full', 15, 'currentColor', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?><span><?php esc_html_e( 'Play a test phrase', 'whitestudio-ai-site-assistant' ); ?></span></button>
								<span><?php esc_html_e( 'Plays locally in this administrator’s browser; it does not contact a provider.', 'whitestudio-ai-site-assistant' ); ?></span>
							</div>
							<p class="sp-answer-voice-status" data-sp-voice-status role="status" aria-live="polite"></p>
						</section>
					</div>
				</div>
			</section>
			<?php Ui::overlays(); ?>
		</div>
		<?php
	}
}
