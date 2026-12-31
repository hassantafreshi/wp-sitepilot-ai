<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\EasyFormBuilderConnector;
use WSAISA\Content\ContentStudioReadModel;
use WSAISA\Core\Settings;
use WSAISA\Providers\ProviderManager;
use WSAISA\Usage\UsageTracker;

/**
 * WP-02 / WP-03 / WP-04 — compose, review, result.
 *
 * Three mutually exclusive stages. JavaScript moves between them; only one is
 * ever visible, exactly like the wireframe's screen switch.
 */
final class CopilotPage {


	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}
		$view = ContentStudioNavigation::current_view();
		if ( ContentStudioNavigation::TAB_WRITE === $view ) {
			$this->render_content_drafts();
			return;
		}
		if ( ContentStudioNavigation::TAB_TEMPLATES === $view ) {
			$this->render_templates();
			return;
		}
		if ( ContentStudioNavigation::TAB_HISTORY === $view ) {
			( new HistoryPage() )->render();
			return;
		}

		$this->render_forms();
	}

	/**
	 * Form Studio (D-23, 2026-09-17; formerly the "Form Composer" mockup name).
	 *
	 * Registered directly as the Form Studio top-level page and also reached
	 * as Content Studio's `mode=forms` deep link via `render()` above, so old
	 * bookmarks and generated links keep resolving unchanged. Three mutually
	 * exclusive stages — compose, review, result. JavaScript moves between
	 * them; only one is ever visible, exactly like the wireframe's screen switch.
	 */
	public function render_forms(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$configured   = ( new ProviderManager() )->is_configured();
		$recipient    = Settings::form_notification_email();
		$efb_ready    = ( new EasyFormBuilderConnector() )->is_available();
		$form_enabled = (bool) Settings::get( 'form_composer_enabled', true );
		$ready        = $form_enabled && $configured && '' !== $recipient;

		$setup_url        = admin_url( 'admin.php?page=' . AdminMenu::SLUG_SETUP );
		// The notification email is a field of Advanced settings, not of Setup & Connection.
		$recipient_url    = admin_url( 'admin.php?page=' . AdminMenu::SLUG_SETTINGS . '#sp-form-notification-email' );
		$integrations_url = admin_url( 'admin.php?page=' . AdminMenu::SLUG_INTEGRATIONS );
		$efb_url          = admin_url( 'admin.php?page=' . AdminMenu::SLUG_EFB );
		$efb_install_url  = admin_url( 'plugin-install.php?s=easy+form+builder&tab=search&type=term' );
		$forms_url        = admin_url( 'admin.php?page=' . AdminMenu::SLUG_FORMS );
		$disabled_title   = ! $form_enabled
			? __( 'Form Studio is turned off', 'whitestudio-ai-site-assistant' )
			: ( $configured ? __( 'Form delivery is not configured', 'whitestudio-ai-site-assistant' ) : __( 'AI provider unavailable', 'whitestudio-ai-site-assistant' ) );
		$disabled_note    = ! $form_enabled
			? __( 'Turn it on in Integrations before building a form plan.', 'whitestudio-ai-site-assistant' )
			: ( $configured ? __( 'Set the notification email before a plan can be built.', 'whitestudio-ai-site-assistant' ) : __( 'Connect an AI provider before a preview can be built.', 'whitestudio-ai-site-assistant' ) );
		$disabled_url     = ! $form_enabled ? $integrations_url : ( $configured ? $recipient_url : $setup_url );
		$disabled_action  = ! $form_enabled
			? __( 'Open Integrations', 'whitestudio-ai-site-assistant' )
			: ( $configured ? __( 'Set email', 'whitestudio-ai-site-assistant' ) : __( 'Check connection', 'whitestudio-ai-site-assistant' ) );

		// A prompt handed over from the Home quick-start box.
		$seed = isset( $_GET['prompt'] ) ? sanitize_textarea_field( wp_unslash( $_GET['prompt'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only prefill of a textarea.

		$examples = array(
			__( 'Create a contact form with name, email, phone, and message.', 'whitestudio-ai-site-assistant' ),
			__( 'Build a job application form with full name, email, phone, and a cover letter.', 'whitestudio-ai-site-assistant' ),
			__( 'Make a newsletter signup with first name and email.', 'whitestudio-ai-site-assistant' ),
			__( 'Support request form with name, email, priority (low, medium, high) and details.', 'whitestudio-ai-site-assistant' ),
		);
		// Short chip labels (mockup) that still insert the full, reviewable prompt.
		$example_chips = array(
			array( __( 'A contact form', 'whitestudio-ai-site-assistant' ), __( 'Contact form', 'whitestudio-ai-site-assistant' ), $examples[0] ),
			array( __( 'A newsletter signup', 'whitestudio-ai-site-assistant' ), __( 'Newsletter signup', 'whitestudio-ai-site-assistant' ), $examples[2] ),
			array( __( 'A support request', 'whitestudio-ai-site-assistant' ), __( 'Support request', 'whitestudio-ai-site-assistant' ), $examples[3] ),
		);

		Ui::grad_defs();
		?>
		<div class="wrap sp-app sp-form-composer" data-wsaisa-copilot>
			<header class="sp-fc-header">
				<span class="sp-fc-header__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'form', 18, '#fff', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
				<div class="sp-fc-header__titles">
					<h1><?php esc_html_e( 'Form Studio', 'whitestudio-ai-site-assistant' ); ?></h1>
					<p><?php esc_html_e( 'Describe a form, review every field, then create it. Simple fields, emailed to you.', 'whitestudio-ai-site-assistant' ); ?></p>
				</div>
				<span class="sp-fc-header__badge"><?php esc_html_e( 'Native form · simple fields', 'whitestudio-ai-site-assistant' ); ?></span>
				<a class="sp-fc-header__forms" href="<?php echo esc_url( $forms_url ); ?>" data-sp-your-forms><?php esc_html_e( 'Your forms', 'whitestudio-ai-site-assistant' ); ?></a>
				<button type="button" class="sp-fc-header__new" data-sp-form-new><?php esc_html_e( 'New form', 'whitestudio-ai-site-assistant' ); ?></button>
			</header>

			<!-- ── WP-02 compose ─────────────────────────────────── -->
			<section id="wsaisa-compose-screen" class="sp-screen">
				<div class="sp-fc-layout">
					<main class="sp-fc-canvas" data-sp-form-canvas aria-labelledby="sp-fc-canvas-title">
						<div class="sp-fc-canvas__inner">
							<?php if ( '' !== $recipient ) : ?>
								<a class="sp-fc-delivery" data-sp-form-delivery href="<?php echo esc_url( $recipient_url ); ?>">
									<span class="sp-fc-delivery__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'mail', 17, '#202a8d', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
									<span><strong><?php /* translators: %s: configured form notification email. */ printf( esc_html__( 'Submissions email to %s', 'whitestudio-ai-site-assistant' ), esc_html( $recipient ) ); ?></strong><small><?php esc_html_e( 'The recipient is set by you and cannot be changed by the AI.', 'whitestudio-ai-site-assistant' ); ?></small></span>
									<b><?php esc_html_e( 'Change', 'whitestudio-ai-site-assistant' ); ?></b>
								</a>
							<?php endif; ?>
							<section class="sp-fc-empty" data-sp-form-empty>
								<span class="sp-fc-empty__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'form', 27, '#202a8d', 1.7 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
								<h2 id="sp-fc-canvas-title"><?php esc_html_e( 'Describe your form', 'whitestudio-ai-site-assistant' ); ?></h2>
								<p><?php esc_html_e( 'Say what you need in one line. The assistant drafts a plan here; you review every field before anything is created.', 'whitestudio-ai-site-assistant' ); ?></p>
								<div class="sp-fc-empty__examples" id="wsaisa-examples">
									<?php foreach ( $example_chips as $chip ) : ?>
										<button type="button" class="sp-chip" data-example="<?php echo esc_attr( $chip[2] ); ?>" title="<?php echo esc_attr( $chip[2] ); ?>"><?php echo esc_html( $chip[0] ); ?></button>
									<?php endforeach; ?>
								</div>
							</section>
							<div class="sp-fc-advanced">
								<span class="sp-fc-advanced__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'database', 16, '#5b5e7d', 1.8 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
								<span><strong><?php esc_html_e( 'Need file uploads, payments, multi-step or logic?', 'whitestudio-ai-site-assistant' ); ?></strong><small><?php esc_html_e( 'Those features belong in Easy Form Builder. Native forms stay simple and email-only.', 'whitestudio-ai-site-assistant' ); ?></small></span>
								<?php if ( $efb_ready ) : ?>
									<a href="<?php echo esc_url( $efb_url ); ?>"><?php esc_html_e( 'Open EFB', 'whitestudio-ai-site-assistant' ); ?></a>
								<?php elseif ( current_user_can( 'install_plugins' ) ) : ?>
									<a href="<?php echo esc_url( $efb_install_url ); ?>" data-sp-efb-install><?php esc_html_e( 'Install Easy Form Builder', 'whitestudio-ai-site-assistant' ); ?></a>
								<?php else : ?>
									<span class="sp-fc-advanced__note"><?php esc_html_e( 'Easy Form Builder is a separate plugin', 'whitestudio-ai-site-assistant' ); ?></span>
								<?php endif; ?>
							</div>
						</div>
					</main>

					<aside class="sp-fc-assistant" data-sp-form-assistant aria-labelledby="sp-fc-assistant-title">
						<header class="sp-fc-assistant__head">
							<span aria-hidden="true"><?php echo wp_kses( Ui::icon( 'shield', 19, '#fff', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
							<span><strong id="sp-fc-assistant-title"><?php esc_html_e( 'Form Assistant', 'whitestudio-ai-site-assistant' ); ?></strong><small><?php esc_html_e( 'New native form', 'whitestudio-ai-site-assistant' ); ?></small></span>
						</header>
						<div class="sp-fc-assistant__thread">
							<p><?php esc_html_e( 'Describe the form you need. I will build a reviewable plan and will not create anything until you approve it.', 'whitestudio-ai-site-assistant' ); ?></p>
							<?php if ( $ready ) : ?>
								<div class="sp-fc-assistant__chips" data-sp-fc-suggestions>
									<?php foreach ( $example_chips as $chip ) : ?>
										<button type="button" class="sp-chip" data-example="<?php echo esc_attr( $chip[2] ); ?>" title="<?php echo esc_attr( $chip[2] ); ?>"><?php echo esc_html( $chip[1] ); ?></button>
									<?php endforeach; ?>
								</div>
							<?php endif; ?>
						</div>
						<div class="sp-fc-assistant__footer">
						<div class="sp-fc-composer">

							<div class="sp-composer">
								<label class="sp-sr" for="wsaisa-prompt"><?php esc_html_e( 'Describe the form you want to create', 'whitestudio-ai-site-assistant' ); ?></label>
								<textarea id="wsaisa-prompt" placeholder="<?php esc_attr_e( 'Describe the form you need — fields, purpose and where it will be used.', 'whitestudio-ai-site-assistant' ); ?>" <?php disabled( ! $ready ); ?>><?php echo esc_textarea( $seed ); ?></textarea>
								<div class="sp-composer__bar">
									<button type="button" id="wsaisa-voice-toggle" class="sp-btn--icon" aria-pressed="false" aria-label="<?php esc_attr_e( 'Start voice command', 'whitestudio-ai-site-assistant' ); ?>" title="<?php esc_attr_e( 'Start voice command', 'whitestudio-ai-site-assistant' ); ?>" <?php disabled( ! $ready ); ?>>
										<?php echo wp_kses( Ui::icon( 'mic', 16, '#1d2327' ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
										<span class="sp-sr wsaisa-voice-button__label"><?php esc_html_e( 'Speak', 'whitestudio-ai-site-assistant' ); ?></span>
									</button>
									<span id="wsaisa-status" class="sp-composer__hint" role="status" aria-live="polite"><?php esc_html_e( 'Ctrl + Enter to submit', 'whitestudio-ai-site-assistant' ); ?></span>
					<button type="button" id="wsaisa-generate" class="sp-fc-send" <?php disabled( ! $ready ); ?>><?php echo wp_kses( Ui::icon( 'send', 17, '#fff', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?><span class="sp-sr"><?php esc_html_e( 'Generate preview', 'whitestudio-ai-site-assistant' ); ?></span></button>
								</div>
							</div>

		<?php if ( ! $ready ) : ?>
								<div class="sp-notice sp-notice--err" style="margin-top:11px">
			<?php echo wp_kses( Ui::icon( 'alert-circle', 16, '#dc2626', 1.8 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
									<div class="sp-notice__body">
										<div class="sp-notice__title" style="color:#b91c1c">
			<?php echo esc_html( $disabled_title ); ?>
										</div>
										<div class="sp-notice__text">
			<?php echo esc_html( $disabled_note ); ?>
										</div>
									</div>
									<a class="sp-btn sp-btn--danger sp-btn--xs" href="<?php echo esc_url( $disabled_url ); ?>"><?php echo esc_html( $disabled_action ); ?></a>
								</div>
		<?php endif; ?>
						</div>

						<div id="wsaisa-generation-progress" class="sp-gen" hidden aria-live="polite">
							<div class="sp-gen__head">
								<span class="sp-spinner sp-spinner--18"></span>
								<span><?php esc_html_e( 'Building a reviewable plan', 'whitestudio-ai-site-assistant' ); ?></span>
							</div>
							<div class="sp-stack sp-stack--md">
								<div class="sp-gen__step" data-gen-step="1"><span class="sp-mark">&bull;</span><span><?php esc_html_e( 'Analysing your request', 'whitestudio-ai-site-assistant' ); ?></span></div>
								<div class="sp-gen__step" data-gen-step="2"><span class="sp-mark">&bull;</span><span><?php esc_html_e( 'Running safety checks', 'whitestudio-ai-site-assistant' ); ?></span></div>
								<div class="sp-gen__step" data-gen-step="3"><span class="sp-mark">&bull;</span><span><?php esc_html_e( 'Building the preview', 'whitestudio-ai-site-assistant' ); ?></span></div>
							</div>
							<p class="sp-help sp-help--12" style="margin-top:14px"><?php esc_html_e( 'You can keep working; we’ll show the plan here when it’s ready.', 'whitestudio-ai-site-assistant' ); ?></p>
						</div>

						<p class="sp-fc-assistant__safety"><?php esc_html_e( 'Drafts a plan you approve. Nothing is created on its own.', 'whitestudio-ai-site-assistant' ); ?></p>
						</div>
					</aside>
				</div>
			</section>

			<!-- ── WP-03 review ──────────────────────────────────── -->
			<section id="wsaisa-review-screen" class="sp-screen" hidden>
				<div id="wsaisa-review-content"></div>
			</section>

			<!-- ── WP-04 result ──────────────────────────────────── -->
			<section id="wsaisa-result-screen" class="sp-screen" hidden>
				<div id="wsaisa-result-content"></div>
			</section>

			<!-- Publish confirmation, only for the higher-risk publish path. -->
			<div id="sp-confirm" class="sp-modal" hidden>
				<div class="sp-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="sp-confirm-title">
					<h2 class="sp-modal__title" id="sp-confirm-title"><?php esc_html_e( 'Publish this form immediately?', 'whitestudio-ai-site-assistant' ); ?></h2>
					<p class="sp-modal__text"><?php esc_html_e( 'The form becomes visible to site visitors as soon as you confirm. You can unpublish it later.', 'whitestudio-ai-site-assistant' ); ?></p>
					<label class="sp-modal__ack">
						<input type="checkbox" id="sp-confirm-ack" />
						<span>
			<?php
			printf(
			/* translators: %s: site host name. */
				esc_html__( 'I understand this creates a publicly visible form on %s', 'whitestudio-ai-site-assistant' ),
				esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) )
			);
			?>
						</span>
					</label>
					<div class="sp-modal__foot">
						<button type="button" class="sp-btn sp-btn--ghost" data-sp-confirm-cancel><?php esc_html_e( 'Cancel', 'whitestudio-ai-site-assistant' ); ?></button>
						<button type="button" class="sp-btn sp-btn--confirm" id="sp-confirm-go" disabled><?php esc_html_e( 'Approve & publish', 'whitestudio-ai-site-assistant' ); ?></button>
					</div>
				</div>
			</div>

		<?php Ui::overlays(); ?>
		</div>
		<?php
		Ui::json_script(
			'sp-copilot-boot',
			array(
				'historyUrl' => admin_url( 'admin.php?page=' . AdminMenu::SLUG_LOGS ),
				'i18n'       => self::strings(),
			)
		);
	}

	/**
	 * Content Studio’s safe post/page-draft flow, separate from native forms.
	 */
	private function render_content_drafts(): void {
		$content_enabled  = (bool) Settings::get( 'content_studio_enabled', true );
		$cap_reached      = ( new UsageTracker() )->is_exhausted();
		$ready            = $content_enabled && ! $cap_reached && ( new ProviderManager() )->is_configured();
		$drafts           = ( new ContentStudioReadModel() )->recent_drafts( 3 );
		$has_drafts       = array() !== $drafts;
		$brief            = ContentStudioNavigation::write_brief();
		$source_gap       = ContentStudioNavigation::write_source_gap();
		$gap              = '' !== $source_gap ? ( new \WSAISA\Content\KbGaps() )->get( $source_gap ) : null;
		$source_gap       = null !== $gap ? $source_gap : '';
		$integrations_url = admin_url( 'admin.php?page=' . AdminMenu::SLUG_INTEGRATIONS );
		$usage_url        = admin_url( 'admin.php?page=' . AdminMenu::SLUG_USAGE );
		$disabled_title   = ! $content_enabled
			? __( 'Content Studio is turned off', 'whitestudio-ai-site-assistant' )
			: ( $cap_reached ? __( 'Monthly token budget used up', 'whitestudio-ai-site-assistant' ) : __( 'AI provider unavailable', 'whitestudio-ai-site-assistant' ) );
		$disabled_note    = ! $content_enabled
			? __( 'Turn it on in Integrations before creating a reviewable draft.', 'whitestudio-ai-site-assistant' )
			: ( $cap_reached ? __( 'Your monthly token budget (set in Usage & Cost) is used up. Raise or reset it to build a draft.', 'whitestudio-ai-site-assistant' ) : __( 'Connect an AI provider before a draft can be built.', 'whitestudio-ai-site-assistant' ) );
		$disabled_url     = ! $content_enabled ? $integrations_url : ( $cap_reached ? $usage_url : admin_url( 'admin.php?page=' . AdminMenu::SLUG_SETUP ) );
		$disabled_action  = ! $content_enabled
			? __( 'Open Integrations', 'whitestudio-ai-site-assistant' )
			: ( $cap_reached ? __( 'Open Usage', 'whitestudio-ai-site-assistant' ) : __( 'Check connection', 'whitestudio-ai-site-assistant' ) );
		Ui::grad_defs();
		?>
		<div class="wrap sp-app sp-app--narrow" data-sp-content-studio data-sp-content-tab="write" data-wsaisa-content data-content-has-drafts="<?php echo $has_drafts ? 'true' : 'false'; ?>">
			<section class="sp-screen">
		<?php
		Ui::page_header(
			__( 'Content Studio', 'whitestudio-ai-site-assistant' ),
			__( 'Reviewable post and page drafts written from your brief.', 'whitestudio-ai-site-assistant' ),
			array(
				'chip'    => ConnectionChip::derive(),
				'action'  => array(
					'label' => __( 'New draft', 'whitestudio-ai-site-assistant' ),
					'url'   => ContentStudioNavigation::url( ContentStudioNavigation::TAB_WRITE ),
				),
				'subtabs' => ContentStudioNavigation::subtabs( ContentStudioNavigation::TAB_WRITE ),
			)
		);
		?>
		<div class="sp-pagebody sp-content-write">
				<div class="sp-content-empty" data-content-empty<?php echo $has_drafts ? ' hidden="hidden"' : ''; ?>>
					<div class="sp-content-empty__icon" aria-hidden="true">
						<?php echo wp_kses( Ui::icon( 'doc', 21, '#5c5f80', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
					</div>
					<h2 class="sp-content-empty__title"><?php esc_html_e( 'Nothing written yet', 'whitestudio-ai-site-assistant' ); ?></h2>
					<p class="sp-content-empty__copy"><?php esc_html_e( 'Describe what you need in the box below and Content Studio writes a first draft for you to review. Drafts are never published on their own.', 'whitestudio-ai-site-assistant' ); ?></p>
				</div>

				<div class="sp-card sp-content-compose" data-content-compose data-content-source-gap="<?php echo esc_attr( $source_gap ); ?>">
					<?php if ( null !== $gap ) : ?>
						<p class="sp-content-compose__source" data-content-source-note>
							<?php echo wp_kses( Ui::icon( 'chat', 14, 'currentColor', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							<span>
								<?php esc_html_e( 'Drafting an answer to:', 'whitestudio-ai-site-assistant' ); ?>
								<bdi dir="auto"><?php echo esc_html( $gap['question'] ); ?></bdi>
							</span>
						</p>
					<?php endif; ?>
					<label class="sp-content-compose__label" for="wsaisa-content-prompt"><?php esc_html_e( 'What should it write?', 'whitestudio-ai-site-assistant' ); ?></label>
					<textarea id="wsaisa-content-prompt" class="sp-textarea sp-content-compose__prompt" rows="4" maxlength="6000" placeholder="<?php esc_attr_e( 'A post about why multi-step forms convert better, for shop owners, around 900 words…', 'whitestudio-ai-site-assistant' ); ?>" <?php disabled( ! $ready ); ?>><?php echo esc_textarea( $brief ); ?></textarea>
					<div class="sp-content-compose__footer">
						<button type="button" class="sp-btn" id="wsaisa-content-plan" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Write a draft', 'whitestudio-ai-site-assistant' ); ?></button>
					</div>
					<span class="sp-help sp-help--12 sp-content-compose__status" id="wsaisa-content-status" role="status" aria-live="polite"></span>
					<?php if ( ! $ready ) : ?>
						<div class="sp-notice sp-notice--err sp-content-compose__notice">
							<?php echo wp_kses( Ui::icon( 'alert-circle', 16, '#dc2626', 1.8 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							<div class="sp-notice__body">
								<div class="sp-notice__title" style="color:#b91c1c"><?php echo esc_html( $disabled_title ); ?></div>
								<div class="sp-notice__text"><?php echo esc_html( $disabled_note ); ?></div>
							</div>
							<a class="sp-btn sp-btn--danger sp-btn--xs" href="<?php echo esc_url( $disabled_url ); ?>"><?php echo esc_html( $disabled_action ); ?></a>
						</div>
					<?php endif; ?>
				</div>

				<div class="sp-card sp-content-review" data-content-preview hidden>
					<div class="sp-card__split">
						<h2 class="sp-h2 sp-mb0"><?php esc_html_e( 'Review the draft before saving', 'whitestudio-ai-site-assistant' ); ?></h2>
						<?php echo wp_kses( Ui::pill( __( 'Draft only', 'whitestudio-ai-site-assistant' ), 'warn' ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
					</div>
					<div class="sp-stack sp-stack--md">
						<div><span class="sp-label"><?php esc_html_e( 'Content type', 'whitestudio-ai-site-assistant' ); ?></span><p data-content-type></p></div>
						<div><span class="sp-label"><?php esc_html_e( 'Title', 'whitestudio-ai-site-assistant' ); ?></span><p data-content-title dir="auto"></p></div>
						<div><span class="sp-label"><?php esc_html_e( 'URL slug', 'whitestudio-ai-site-assistant' ); ?></span><p class="sp-mono" data-content-slug></p></div>
						<div><span class="sp-label"><?php esc_html_e( 'Excerpt', 'whitestudio-ai-site-assistant' ); ?></span><p data-content-excerpt dir="auto"></p></div>
						<div data-content-meta-block>
							<span class="sp-label"><?php esc_html_e( 'Meta description', 'whitestudio-ai-site-assistant' ); ?></span><p data-content-meta dir="auto"></p>
							<p class="sp-help sp-help--12" data-content-meta-note>
								<?php
								printf(
									/* translators: %s: name of a hidden WordPress custom field. */
									esc_html__( 'This text is stored with the draft in the hidden field %s. SEO plugins do not read it, so copy it into your SEO plugin.', 'whitestudio-ai-site-assistant' ),
									'<bdi dir="ltr">_wsaisa_meta_description</bdi>'
								);
								?>
							</p>
						</div>
						<div><span class="sp-label"><?php esc_html_e( 'Body', 'whitestudio-ai-site-assistant' ); ?></span><div class="sp-content-preview" data-content-body dir="auto"></div></div>
						<div><span class="sp-label"><?php esc_html_e( 'Risk level', 'whitestudio-ai-site-assistant' ); ?></span><p data-content-risk></p></div>
						<div><span class="sp-label"><?php esc_html_e( 'Note from the AI', 'whitestudio-ai-site-assistant' ); ?></span><p data-content-notes dir="auto"></p></div>
					</div>
					<div class="sp-btn-group sp-content-review__actions"><button type="button" class="sp-btn" data-content-approve><?php esc_html_e( 'Approve & create draft', 'whitestudio-ai-site-assistant' ); ?></button><button type="button" class="sp-btn sp-btn--ghost" data-content-restart><?php esc_html_e( 'Start over', 'whitestudio-ai-site-assistant' ); ?></button></div>
					<span class="sp-help sp-help--12 sp-content-review__status" data-content-review-status role="status" aria-live="polite"></span>
				</div>

				<div class="sp-card sp-card--ok sp-content-result" data-content-result hidden></div>

				<section class="sp-content-recent" data-content-recent aria-labelledby="wsaisa-content-recent-heading"<?php echo $has_drafts ? '' : ' hidden'; ?>>
					<h2 class="sp-content-recent__heading" id="wsaisa-content-recent-heading"><?php esc_html_e( 'Recent drafts', 'whitestudio-ai-site-assistant' ); ?></h2>
					<div data-content-recent-list>
					<?php foreach ( $drafts as $draft ) : ?>
						<div class="sp-content-recent__row" data-content-recent-row>
							<div class="sp-content-recent__main">
								<div class="sp-content-recent__title" dir="auto"><?php echo esc_html( $draft['title'] ); ?></div>
								<div class="sp-content-recent__meta"><?php echo esc_html( $draft['kind'] . ' · ' . $draft['when'] ); ?></div>
							</div>
							<span class="sp-content-recent__state sp-content-recent__state--<?php echo esc_attr( $draft['tone'] ); ?>"><?php echo esc_html( $draft['state'] ); ?></span>
						</div>
					<?php endforeach; ?>
					</div>
				</section>
		</div>
			</section>
		</div>
		<?php
	}

	private function render_templates(): void {
		$templates = array(
			array(
				'name'  => __( 'Product description', 'whitestudio-ai-site-assistant' ),
				'body'  => __( 'Write 60–90 words for {product}. Lead with the material, then the use. No superlatives.', 'whitestudio-ai-site-assistant' ),
				'brief' => __( 'Write 60–90 words for {product}. Lead with the material, then the use. No superlatives.', 'whitestudio-ai-site-assistant' ),
			),
			array(
				'name'  => __( 'Blog post outline', 'whitestudio-ai-site-assistant' ),
				'body'  => __( 'Outline a post on {topic} for {audience}. Six headings, one sentence each.', 'whitestudio-ai-site-assistant' ),
				'brief' => __( 'Outline a post on {topic} for {audience}. Six headings, one sentence each.', 'whitestudio-ai-site-assistant' ),
			),
			array(
				'name'  => __( 'Meta description', 'whitestudio-ai-site-assistant' ),
				'body'  => __( 'Summarise {page} in under 155 characters. Say what the reader gets.', 'whitestudio-ai-site-assistant' ),
				'brief' => __( 'Summarise {page} in under 155 characters. Say what the reader gets.', 'whitestudio-ai-site-assistant' ),
			),
			array(
				'name'  => __( 'Support answer', 'whitestudio-ai-site-assistant' ),
				'body'  => __( 'Answer {question} using only {sources}. If the answer is not there, say so.', 'whitestudio-ai-site-assistant' ),
				'brief' => __( 'Answer {question} using only {sources}. If the answer is not there, say so.', 'whitestudio-ai-site-assistant' ),
			),
		);
		Ui::grad_defs();
		?>
		<div class="wrap sp-app sp-app--narrow" data-sp-content-studio data-sp-content-tab="templates">
			<section class="sp-screen">
		<?php
		Ui::page_header(
			__( 'Content Studio', 'whitestudio-ai-site-assistant' ),
			__( 'Reusable writing starting points.', 'whitestudio-ai-site-assistant' ),
			array(
				'chip'    => ConnectionChip::derive(),
				'action'  => array(
					'label' => __( 'New draft', 'whitestudio-ai-site-assistant' ),
					'url'   => ContentStudioNavigation::url( ContentStudioNavigation::TAB_WRITE ),
				),
				'subtabs' => ContentStudioNavigation::subtabs( ContentStudioNavigation::TAB_TEMPLATES ),
			)
		);
		?>
		<div class="sp-pagebody sp-content-templates">
				<div class="sp-content-template-grid">
		<?php foreach ( $templates as $template ) : ?>
						<article class="sp-card sp-content-template" data-content-template>
							<div class="sp-content-template__head">
								<h2 class="sp-content-template__title"><?php echo esc_html( $template['name'] ); ?></h2>
								<span class="sp-content-template__source"><?php esc_html_e( 'Built-in', 'whitestudio-ai-site-assistant' ); ?></span>
							</div>
							<div class="sp-content-template__body"><?php echo esc_html( $template['body'] ); ?></div>
							<a class="sp-btn sp-btn--plain sp-content-template__cta" href="<?php echo esc_url( ContentStudioNavigation::write_url( $template['brief'] ) ); ?>"><?php esc_html_e( 'Use template', 'whitestudio-ai-site-assistant' ); ?></a>
						</article>
		<?php endforeach; ?>
				</div>
		</div>
			</section>
		</div>
		<?php
	}

	/**
	 * Every string the review/result renderer needs, translated server-side.
	 *
	 * @return array<string, string>
	 */
	private static function strings(): array {
		return array(
			'formAssistant'   => __( 'Form Assistant', 'whitestudio-ai-site-assistant' ),
			'reviewReady'     => __( 'Your form plan is ready. Review every field and the final status below; nothing is created until you approve.', 'whitestudio-ai-site-assistant' ),
			/* translators: %d: number of fields in the proposed form. */
			'fieldCount'      => __( '%d fields ready to review', 'whitestudio-ai-site-assistant' ),
			'fieldCountOne'   => __( '1 field ready to review', 'whitestudio-ai-site-assistant' ),
			'createWithAi'    => __( 'Create with AI', 'whitestudio-ai-site-assistant' ),
			'waiting'         => __( 'Waiting for your approval', 'whitestudio-ai-site-assistant' ),
			'expired'         => __( 'Expired', 'whitestudio-ai-site-assistant' ),
			/* translators: %s: human-readable time remaining, e.g. "14 minutes". */
			'validFor'        => __( 'Valid for %s more', 'whitestudio-ai-site-assistant' ),
			'proposalExpired' => __( 'This proposal has expired', 'whitestudio-ai-site-assistant' ),
			'safeText'        => __( 'Nothing changes on your site until you approve.', 'whitestudio-ai-site-assistant' ),
			'expiredText'     => __( 'This action expired and can no longer be approved. Rebuild the request to continue.', 'whitestudio-ai-site-assistant' ),
			'preview'         => __( 'Preview', 'whitestudio-ai-site-assistant' ),
			'structure'       => __( 'Structure details', 'whitestudio-ai-site-assistant' ),
			'desktop'         => __( 'Desktop', 'whitestudio-ai-site-assistant' ),
			'mobile'          => __( 'Mobile', 'whitestudio-ai-site-assistant' ),
			'required'        => __( 'required', 'whitestudio-ai-site-assistant' ),
			'optional'        => __( 'optional', 'whitestudio-ai-site-assistant' ),
			'notCreated'      => __( 'What native forms never include', 'whitestudio-ai-site-assistant' ),
			'notCreatedNote'  => __( 'A native form cannot contain these, whatever the request says.', 'whitestudio-ai-site-assistant' ),
			'afterSubmit'     => __( 'Shown after sending', 'whitestudio-ai-site-assistant' ),
			'aiNote'          => __( 'Note from the AI', 'whitestudio-ai-site-assistant' ),
			'noPayment'       => __( 'Payment field — not allowed', 'whitestudio-ai-site-assistant' ),
			'noPassword'      => __( 'Password field — not allowed', 'whitestudio-ai-site-assistant' ),
			'noRegistration'  => __( 'User registration — not allowed', 'whitestudio-ai-site-assistant' ),
			'whenApprove'     => __( 'What happens when you approve', 'whitestudio-ai-site-assistant' ),
			'connector'       => __( 'Connector', 'whitestudio-ai-site-assistant' ),
			'destination'     => __( 'Destination', 'whitestudio-ai-site-assistant' ),
			'state'           => __( 'State', 'whitestudio-ai-site-assistant' ),
			'draftNotPublic'  => __( 'Draft — not public', 'whitestudio-ai-site-assistant' ),
			'publishedState'  => __( 'Published immediately', 'whitestudio-ai-site-assistant' ),
			'riskLevel'       => __( 'Risk level', 'whitestudio-ai-site-assistant' ),
			'notifications'   => __( 'Notifications', 'whitestudio-ai-site-assistant' ),
			'approveDraft'    => __( 'Approve & save as draft', 'whitestudio-ai-site-assistant' ),
			'approvePublish'  => __( 'Approve & publish', 'whitestudio-ai-site-assistant' ),
			'cannotApprove'   => __( 'Expired', 'whitestudio-ai-site-assistant' ),
			'backAndEdit'     => __( 'Back and edit', 'whitestudio-ai-site-assistant' ),
			'rejectProposal'  => __( 'Reject this proposal', 'whitestudio-ai-site-assistant' ),
			'approveNote'     => __( 'Single use · creates exactly the reviewed status', 'whitestudio-ai-site-assistant' ),
			'expiredNote'     => __( 'Rebuild the request to continue.', 'whitestudio-ai-site-assistant' ),
			'rejected'        => __( 'Proposal rejected. Nothing was created.', 'whitestudio-ai-site-assistant' ),
			'creating'        => __( 'Creating the form in WordPress', 'whitestudio-ai-site-assistant' ),
			'okTitle'         => __( 'The form was created as a draft.', 'whitestudio-ai-site-assistant' ),
			'okTitlePub'      => __( 'The form was created and published.', 'whitestudio-ai-site-assistant' ),
			/* translators: %s: the title of the form that was created. */
			/* translators: %s: title of the form that was created. */
			'okBodyDraft'     => __( '“%s” was saved as a draft. Open and publish it before its shortcode can show the form to visitors.', 'whitestudio-ai-site-assistant' ),
			/* translators: %s: title of the form that was created. */
			'okBodyPublished' => __( '“%s” was published. Place the shortcode on a page to show it to visitors.', 'whitestudio-ai-site-assistant' ),
			'failTitle'       => __( 'The form was not created', 'whitestudio-ai-site-assistant' ),
			'formCreated'     => __( 'Form created', 'whitestudio-ai-site-assistant' ),
			'creationFailed'  => __( 'Creation failed', 'whitestudio-ai-site-assistant' ),
			'createdInWp'     => __( 'Created in WordPress', 'whitestudio-ai-site-assistant' ),
			'entriesEmailTo'  => __( 'Entries email to', 'whitestudio-ai-site-assistant' ),
			'resultDraft'     => __( 'Done. The form was saved as a draft. Open and publish it before its shortcode can display it to visitors.', 'whitestudio-ai-site-assistant' ),
			'resultPublished' => __( 'Done. The reviewed form was published and its shortcode is ready to place.', 'whitestudio-ai-site-assistant' ),
			'resultFailed'    => __( 'The approved action could not be completed. Nothing new was created.', 'whitestudio-ai-site-assistant' ),
			'shortcode'       => __( 'Shortcode', 'whitestudio-ai-site-assistant' ),
			'copy'            => __( 'Copy', 'whitestudio-ai-site-assistant' ),
			'copied'          => __( 'Copied to clipboard', 'whitestudio-ai-site-assistant' ),
			'openDraft'       => __( 'Open the draft', 'whitestudio-ai-site-assistant' ),
			'openForm'        => __( 'Open the form', 'whitestudio-ai-site-assistant' ),
			'tryAgain'        => __( 'Try again', 'whitestudio-ai-site-assistant' ),
			'buildAnother'    => __( 'Build another form', 'whitestudio-ai-site-assistant' ),
			'viewInActivity'  => __( 'View in activity', 'whitestudio-ai-site-assistant' ),
			'low'             => __( 'Low', 'whitestudio-ai-site-assistant' ),
			'medium'          => __( 'Medium', 'whitestudio-ai-site-assistant' ),
			'high'            => __( 'High', 'whitestudio-ai-site-assistant' ),
			'emailToAdmin'    => __( 'Email to site admin', 'whitestudio-ai-site-assistant' ),
			'typeLabel'       => __( 'type', 'whitestudio-ai-site-assistant' ),
			/* translators: %d: number of choices in a select or radio field. */
			'optionsCount'    => __( '%d options', 'whitestudio-ai-site-assistant' ),
			'promptFirst'     => __( 'Type or speak a description of the form first.', 'whitestudio-ai-site-assistant' ),
			'building'        => __( 'Building a reviewable plan…', 'whitestudio-ai-site-assistant' ),
			'networkError'    => __( 'Network error. Please try again.', 'whitestudio-ai-site-assistant' ),
			'genericError'    => __( 'Could not generate a safe form.', 'whitestudio-ai-site-assistant' ),
			'submitHint'      => __( 'Ctrl + Enter to submit', 'whitestudio-ai-site-assistant' ),
			'recording'       => __( 'Recording — the transcript will land in the box, editable.', 'whitestudio-ai-site-assistant' ),
			'stop'            => __( 'Stop', 'whitestudio-ai-site-assistant' ),
			'speak'           => __( 'Speak', 'whitestudio-ai-site-assistant' ),
			'transcribing'    => __( 'Transcribing your voice command…', 'whitestudio-ai-site-assistant' ),
			'voiceAdded'      => __( 'Voice command added. Review the text, then generate the preview.', 'whitestudio-ai-site-assistant' ),
			'voiceFailed'     => __( 'Voice transcription failed. You can type the command instead.', 'whitestudio-ai-site-assistant' ),
			'noMic'           => __( 'This browser does not support voice recording. Please type the command.', 'whitestudio-ai-site-assistant' ),
			'micDenied'       => __( 'Microphone access was not granted. Please type the command.', 'whitestudio-ai-site-assistant' ),
		);
	}
}
