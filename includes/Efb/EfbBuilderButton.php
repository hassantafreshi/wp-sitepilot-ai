<?php
declare(strict_types=1);

namespace WSAISA\Efb;

defined( 'ABSPATH' ) || exit;

use WSAISA\Admin\AdminMenu;
use WSAISA\Api\RestRoutes;
use WSAISA\Core\Settings;
use WSAISA\Core\SiteLanguage;
use WSAISA\Providers\ProviderManager;

/**
 * Injects a floating "Build with AI" button + modal onto the Easy Form Builder
 * admin pages (page=Emsfb and page=Emsfb_create).
 */
final class EfbBuilderButton {

	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_footer', array( $this, 'render' ) );
	}

	private function is_efb_page(): bool {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';

		return in_array( $page, array( 'Emsfb', 'Emsfb_create' ), true );
	}

	public function enqueue( string $hook ): void {
		unset( $hook );
		if ( ! $this->is_efb_page() || ! Settings::get( 'efb_copilot_enabled', true ) ) {
			return;
		}

		wp_enqueue_style( 'wsaisa-efb', WSAISA_URL . 'assets/admin/efb-copilot.css', array(), WSAISA_VERSION );
		AdminMenu::enqueue_shell();
		wp_enqueue_script( 'wsaisa-efb', WSAISA_URL . 'assets/admin/efb-copilot.js', array( 'wsaisa-shell' ), WSAISA_VERSION, true );

		wp_localize_script(
			'wsaisa-efb',
			'WSAISAEFB',
			array(
				'restUrl'         => esc_url_raw( rest_url( RestRoutes::NAMESPACE . '/' ) ),
				'nonce'           => wp_create_nonce( 'wp_rest' ),
				'configured'      => ( new ProviderManager() )->is_configured(),
				'settingsUrl'     => admin_url( 'admin.php?page=' . AdminMenu::SLUG_SETUP ),
				'logsUrl'         => admin_url( 'admin.php?page=' . AdminMenu::SLUG_LOGS ),
				'isRTL'           => is_rtl(),
				'language'        => SiteLanguage::primary( SiteLanguage::site() ),
				'voiceResponses'  => (bool) \WSAISA\Core\Settings::get( 'voice_responses_enabled', false ),
				// This is the allowlisted, browser-safe subset of the full EFB
				// capability catalog. It keeps the operation executor in lockstep
				// with the server validator without exposing credentials/settings.
				'fieldProperties' => EfbFormModel::client_field_properties(),
				'formProperties'  => EfbFormModel::client_form_properties(),
				'limits'          => EfbEdition::limits(),
				'i18n'            => array(
					'editingForm'                    => __( 'Editing the current form', 'whitestudio-ai-site-assistant' ),
					'designingForm'                  => __( 'Designing a new form', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: selected Easy Form Builder field label. */
					'workingOn'                      => __( 'Working on %s', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: selected Easy Form Builder field label. */
					'fieldIntro'                     => __( 'You selected “%s”. Tell me what to change — make it required, rename it, or add help text.', 'whitestudio-ai-site-assistant' ),
					'formIntro'                      => __( 'Hi! I can change this form, design a new one, or explain how to do something in Easy Form Builder.', 'whitestudio-ai-site-assistant' ),
					'newFormIntro'                   => __( 'Hi! Tell me what form you need and I will design a complete one, or ask me an Easy Form Builder question.', 'whitestudio-ai-site-assistant' ),
					'makeRequired'                   => __( 'Make Email required', 'whitestudio-ai-site-assistant' ),
					'renameForm'                     => __( 'Rename the form to Contact us', 'whitestudio-ai-site-assistant' ),
					'addOptionsHelp'                 => __( 'How do I add options to a dropdown?', 'whitestudio-ai-site-assistant' ),
					'buildContact'                   => __( 'Build a contact form', 'whitestudio-ai-site-assistant' ),
					'buildBooking'                   => __( 'A booking form for a dental clinic', 'whitestudio-ai-site-assistant' ),
					'buildJob'                       => __( 'Job application form', 'whitestudio-ai-site-assistant' ),
					'notificationHelp'               => __( 'How do I turn on email notifications?', 'whitestudio-ai-site-assistant' ),
					'label'                          => __( 'Label', 'whitestudio-ai-site-assistant' ),
					'type'                           => __( 'Type', 'whitestudio-ai-site-assistant' ),
					'requiredShort'                  => __( 'Req.', 'whitestudio-ai-site-assistant' ),
					'widthShort'                     => __( 'W', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: number of form fields. */
					'fieldsCount'                    => __( '%s fields', 'whitestudio-ai-site-assistant' ),
					'approveCreate'                  => __( 'Approve & create', 'whitestudio-ai-site-assistant' ),
					'discard'                        => __( 'Discard', 'whitestudio-ai-site-assistant' ),
					'creating'                       => __( 'Creating…', 'whitestudio-ai-site-assistant' ),
					'createdOpening'                 => __( 'Created! Opening the editor…', 'whitestudio-ai-site-assistant' ),
					'networkError'                   => __( 'Network error. Please try again.', 'whitestudio-ai-site-assistant' ),
					'voiceUnsupported'               => __( 'Voice recording is not supported by this browser. Please type your message.', 'whitestudio-ai-site-assistant' ),
					'noAudio'                        => __( 'No audio was captured.', 'whitestudio-ai-site-assistant' ),
					'audioLarge'                     => __( 'That recording is too large. Please record a shorter message.', 'whitestudio-ai-site-assistant' ),
					'transcribing'                   => __( 'Transcribing…', 'whitestudio-ai-site-assistant' ),
					'transcriptReady'                => __( 'Transcript ready. Review it, then send.', 'whitestudio-ai-site-assistant' ),
					'transcriptionFail'              => __( 'Voice transcription failed. Please try again.', 'whitestudio-ai-site-assistant' ),
					'recording'                      => __( 'Recording — the transcript appears in the message box when you stop. Stops after 45 seconds.', 'whitestudio-ai-site-assistant' ),
					'micDenied'                      => __( 'Microphone permission was denied. You can type your message instead.', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: Easy Form Builder steps style name, such as Pills. */
					'stepsStyleSet'                  => __( 'Steps style set to %s', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: Easy Form Builder progress bar style name, such as Ring. */
					'progressStyleSet'               => __( 'Progress bar style set to %s', 'whitestudio-ai-site-assistant' ),
					'stepsRowHidden'                 => __( 'Steps row hidden', 'whitestudio-ai-site-assistant' ),
					'stepsRowShown'                  => __( 'Steps row shown', 'whitestudio-ai-site-assistant' ),
					'progressBarHidden'              => __( 'Progress bar hidden', 'whitestudio-ai-site-assistant' ),
					'progressBarShown'               => __( 'Progress bar shown', 'whitestudio-ai-site-assistant' ),
					// Results, notes and fallbacks the Copilot builds in the browser (T03).
					'invalidResponse'                => __( 'Invalid server response.', 'whitestudio-ai-site-assistant' ),
					'genericError'                   => __( 'Sorry, something went wrong.', 'whitestudio-ai-site-assistant' ),
					'requestFailed'                  => __( 'The request could not be completed.', 'whitestudio-ai-site-assistant' ),
					'createFailed'                   => __( 'The form could not be created. Please try again.', 'whitestudio-ai-site-assistant' ),
					'openFormFirst'                  => __( 'Open a form in the editor first (create one here, or open Easy Form Builder → Forms and edit a form), then ask me to change it.', 'whitestudio-ai-site-assistant' ),
					'done'                           => __( 'Done.', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: new form name. */
					'formRenamed'                    => __( 'Renamed the form to “%s”', 'whitestudio-ai-site-assistant' ),
					'confirmationSet'                => __( 'Updated the confirmation message', 'whitestudio-ai-site-assistant' ),
					/* translators: 1: current field label or ID, 2: new field label. */
					'fieldRenamed'                   => __( 'Renamed “%1$s” to “%2$s”', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: field label or ID. */
					'fieldRequired'                  => __( 'Made “%s” required', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: field label or ID. */
					'fieldOptional'                  => __( 'Made “%s” optional', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: field label or ID. */
					'placeholderSet'                 => __( 'Set the placeholder of “%s”', 'whitestudio-ai-site-assistant' ),
					/* translators: 1: field label or ID, 2: width name, such as half width. */
					'widthSet'                       => __( 'Set the width of “%1$s” to %2$s', 'whitestudio-ai-site-assistant' ),
					'widthFull'                      => __( 'full width', 'whitestudio-ai-site-assistant' ),
					'widthHalf'                      => __( 'half width', 'whitestudio-ai-site-assistant' ),
					'widthThird'                     => __( 'one third', 'whitestudio-ai-site-assistant' ),
					'widthQuarter'                   => __( 'one quarter', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: field label or ID. */
					'helpTextSet'                    => __( 'Set the help text of “%s”', 'whitestudio-ai-site-assistant' ),
					/* translators: 1: Easy Form Builder setting key, such as button color, 2: field label or ID. */
					'fieldSettingSet'                => __( 'Updated %1$s for “%2$s”', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: Easy Form Builder form setting key, such as button color. */
					'formPropertyUpdated'            => __( 'Updated the form setting “%s”', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: label of the added field. */
					'fieldAdded'                     => __( 'Added “%s”', 'whitestudio-ai-site-assistant' ),
					'newFieldLabel'                  => __( 'New field', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: step title. */
					'stepAdded'                      => __( 'Added the step “%s”', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: step title. */
					'stepEmpty'                      => __( 'The step “%s” has no field now. Easy Form Builder does not save a form with an empty step: add a field to it or delete the step.', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: step number. */
					'stepDefaultName'                => __( 'Step %s', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: field label or ID. */
					'fieldRemoved'                   => __( 'Removed “%s”', 'whitestudio-ai-site-assistant' ),
					/* translators: 1: option text, 2: field label or ID. */
					'optionAdded'                    => __( 'Added the option “%1$s” to “%2$s”', 'whitestudio-ai-site-assistant' ),
					/* translators: 1: option text, 2: field label or ID. */
					'optionRemoved'                  => __( 'Removed the option “%1$s” from “%2$s”', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: reason the change was not applied. */
					'noChangeApplied'                => __( 'No change was applied: %s.', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: reason the change was not applied. */
					'notApplied'                     => __( 'Not applied: %s', 'whitestudio-ai-site-assistant' ),
					'appliedSaveNote'                => __( 'Applied to the canvas. Review it, then click Save at the top of the Easy Form Builder editor to keep the changes.', 'whitestudio-ai-site-assistant' ),
					/* translators: %s: trace ID to look up in the Activity Log. */
					'canvasRefreshFail'              => __( 'The Easy Form Builder canvas could not redraw, so the editor reloads now. Check the form before you save it; trace %s is in WhiteStudio AI Site Assistant → Activity Log.', 'whitestudio-ai-site-assistant' ),
					'reasonInvalidOperation'         => __( 'the operation was malformed', 'whitestudio-ai-site-assistant' ),
					'reasonFieldNotFound'            => __( 'the field was not found in this form', 'whitestudio-ai-site-assistant' ),
					'reasonUnsupportedFieldProperty' => __( 'that field setting cannot be changed here', 'whitestudio-ai-site-assistant' ),
					'reasonPropertyNotAvailable'     => __( 'that setting is not available for this field type', 'whitestudio-ai-site-assistant' ),
					'reasonInvalidColour'            => __( 'the colour or setting value is not valid', 'whitestudio-ai-site-assistant' ),
					'reasonFormPropertyNotAvailable' => __( 'that form setting is not available', 'whitestudio-ai-site-assistant' ),
					'reasonInvalidFormPropertyValue' => __( 'Easy Form Builder does not accept that value', 'whitestudio-ai-site-assistant' ),
					'reasonStepTemplateMissing'      => __( 'the step template was missing from the reply', 'whitestudio-ai-site-assistant' ),
					'reasonFieldTemplateMissing'     => __( 'the field template was missing from the reply', 'whitestudio-ai-site-assistant' ),
					'reasonInvalidFieldTemplate'     => __( 'the new field was invalid or its ID already exists', 'whitestudio-ai-site-assistant' ),
					'reasonNotChoiceField'           => __( 'options can only be added to a choice field', 'whitestudio-ai-site-assistant' ),
					'reasonEditionSteps'             => __( 'the free edition of Easy Form Builder allows no further step', 'whitestudio-ai-site-assistant' ),
					'reasonEditionType'              => __( 'the free edition of Easy Form Builder does not include this field type', 'whitestudio-ai-site-assistant' ),
					'reasonEditionProperty'          => __( 'the free edition of Easy Form Builder does not include this setting', 'whitestudio-ai-site-assistant' ),
					'reasonOptionNotFound'           => __( 'the option was not found', 'whitestudio-ai-site-assistant' ),
					'reasonUnsupportedOperation'     => __( 'this change is not supported', 'whitestudio-ai-site-assistant' ),
					'reasonNoOperation'              => __( 'the reply contained no change to apply', 'whitestudio-ai-site-assistant' ),
					'reasonException'                => __( 'an unexpected error stopped this change', 'whitestudio-ai-site-assistant' ),
					'reasonRender'                   => __( 'the Easy Form Builder canvas could not redraw', 'whitestudio-ai-site-assistant' ),
					'reasonUnknown'                  => __( 'this change could not be applied', 'whitestudio-ai-site-assistant' ),
				),
			)
		);
	}

	public function render(): void {
		if ( ! $this->is_efb_page() || ! Settings::get( 'efb_copilot_enabled', true ) ) {
			return;
		}
		?>
		<button type="button" id="wsaisa-efb-launch" class="wsaisa-efb-fab" title="<?php esc_attr_e( 'Chat with WhiteStudio AI Site Assistant', 'whitestudio-ai-site-assistant' ); ?>" aria-controls="wsaisa-efb-chat" aria-expanded="false">
			<span class="wsaisa-efb-brandmark" aria-hidden="true"><span class="dashicons dashicons-shield"></span></span>
			<span class="wsaisa-efb-fab__label"><?php esc_html_e( 'Ask AI Site Assistant', 'whitestudio-ai-site-assistant' ); ?></span>
		</button>

		<div id="wsaisa-efb-chat" class="wsaisa-efb-chat" hidden aria-hidden="true" role="dialog"
			aria-label="<?php esc_attr_e( 'WhiteStudio AI Site Assistant chat', 'whitestudio-ai-site-assistant' ); ?>">
			<div class="wsaisa-efb-chat__head">
				<div class="wsaisa-efb-chat__title">
					<span class="wsaisa-efb-brandmark" aria-hidden="true"><span class="dashicons dashicons-shield"></span></span>
					<span class="wsaisa-efb-chat__title-copy"><strong><?php esc_html_e( 'AI Site Assistant', 'whitestudio-ai-site-assistant' ); ?></strong><small id="wsaisa-efb-context"><?php esc_html_e( 'Editing the current form', 'whitestudio-ai-site-assistant' ); ?></small></span>
				</div>
				<div class="wsaisa-efb-chat__head-actions">
					<button type="button" id="wsaisa-efb-live-voice" class="wsaisa-efb-chat__icon" title="<?php esc_attr_e( 'Start voice input', 'whitestudio-ai-site-assistant' ); ?>" aria-label="<?php esc_attr_e( 'Start voice input', 'whitestudio-ai-site-assistant' ); ?>" aria-pressed="false"><span class="dashicons dashicons-microphone"></span></button>
					<button type="button" id="wsaisa-efb-reset" class="wsaisa-efb-chat__icon" title="<?php esc_attr_e( 'New chat', 'whitestudio-ai-site-assistant' ); ?>" aria-label="<?php esc_attr_e( 'New chat', 'whitestudio-ai-site-assistant' ); ?>"><span class="dashicons dashicons-plus-alt2"></span></button>
					<button type="button" id="wsaisa-efb-min" class="wsaisa-efb-chat__icon" title="<?php esc_attr_e( 'Close', 'whitestudio-ai-site-assistant' ); ?>" aria-label="<?php esc_attr_e( 'Close', 'whitestudio-ai-site-assistant' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
				</div>
			</div>

			<div id="wsaisa-efb-selection" class="wsaisa-efb-selection" hidden>
				<span class="dashicons dashicons-edit" aria-hidden="true"></span>
				<span id="wsaisa-efb-selection-label" class="wsaisa-efb-selection__label"></span>
				<button type="button" id="wsaisa-efb-selection-clear"><?php esc_html_e( 'Clear', 'whitestudio-ai-site-assistant' ); ?></button>
			</div>

			<div class="wsaisa-efb-chat__messages" id="wsaisa-efb-messages" aria-live="polite">
				<!-- messages rendered here (newest at the bottom) -->
			</div>

			<form class="wsaisa-efb-chat__composer" id="wsaisa-efb-form">
				<textarea id="wsaisa-efb-input" class="wsaisa-efb-chat__input" rows="1" maxlength="2000"
					placeholder="<?php esc_attr_e( 'Ask about this form…', 'whitestudio-ai-site-assistant' ); ?>" aria-label="<?php esc_attr_e( 'Message AI Site Assistant', 'whitestudio-ai-site-assistant' ); ?>"></textarea>
				<button type="button" id="wsaisa-efb-voice" class="wsaisa-efb-chat__voice" aria-label="<?php esc_attr_e( 'Speak a message', 'whitestudio-ai-site-assistant' ); ?>"><span class="dashicons dashicons-microphone"></span></button>
				<button type="submit" id="wsaisa-efb-send" class="wsaisa-efb-chat__send" aria-label="<?php esc_attr_e( 'Send', 'whitestudio-ai-site-assistant' ); ?>">
					<span class="dashicons dashicons-arrow-up-alt"></span>
				</button>
			</form>
			<div id="wsaisa-efb-voice-status" class="wsaisa-efb-voice-status" aria-live="polite"></div>
		</div>
		<?php
	}
}
