<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Content\KnowledgeBase;
use WSAISA\Providers\ProviderManager;

/**
 * Ask your knowledge base — the administrator console for testing grounded answers.
 *
 * Conversations belong to the signed-in administrator (ConversationManager scopes every
 * read and delete to the current user) and are never shown to visitors. Asking needs a
 * connected AI service and indexed content; until both are there the page says which is missing.
 */
final class ChatPage {

	public const SLUG = 'wsaisa-chat';

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$configured = ( new ProviderManager() )->is_configured();
		$kb         = new KnowledgeBase();
		$kb_total   = $kb->table_exists() ? (int) ( $kb->get_stats()['total'] ?? 0 ) : 0;
		$has_kb     = $kb_total > 0;
		$ready      = $configured && $has_kb;
		$chip       = ConnectionChip::derive();
		// What asking still needs: the AI service first, then indexed content.
		$needs = $ready ? '' : ( $configured ? 'knowledge' : 'provider' );

		$kb_url      = admin_url( 'admin.php?page=' . AdminMenu::SLUG_KB );
		$entries_url = admin_url( 'admin.php?page=' . AdminMenu::SLUG_KB . '&tab=entries' );
		$setup_url   = admin_url( 'admin.php?page=' . AdminMenu::SLUG_SETUP );

		$samples = array(
			__( 'What is this website about?', 'whitestudio-ai-site-assistant' ),
			__( 'How can I get in touch?', 'whitestudio-ai-site-assistant' ),
			__( 'What do you offer?', 'whitestudio-ai-site-assistant' ),
		);

		Ui::grad_defs();
		?>
		<div class="wrap sp-app" data-sp-chat data-sp-chat-ready="<?php echo esc_attr( $ready ? '1' : '0' ); ?>">
			<section class="sp-screen">
				<?php
				// A retained Site Knowledge sub-surface (the "Ask" console), so it uses the shared header.
				Ui::page_header(
					__( 'Ask your knowledge base', 'whitestudio-ai-site-assistant' ),
					__( 'Test what AI Site Assistant answers from your indexed content. Visitors never see these conversations.', 'whitestudio-ai-site-assistant' ),
					array(
						'chip'   => $chip,
						'action' => array(
							'label' => __( 'Back to Site Knowledge', 'whitestudio-ai-site-assistant' ),
							'url'   => $kb_url,
						),
					)
				);
				?>

				<div class="sp-chat" data-sp-chat-console>
					<aside class="sp-chat__aside" aria-labelledby="sp-chat-list-title">
						<div class="sp-chat__aside-head">
							<h2 class="sp-chat__aside-title" id="sp-chat-list-title"><?php esc_html_e( 'Conversations', 'whitestudio-ai-site-assistant' ); ?></h2>
							<button type="button" id="sp-chat-new" class="sp-chat__new" title="<?php esc_attr_e( 'New conversation', 'whitestudio-ai-site-assistant' ); ?>" aria-label="<?php esc_attr_e( 'New conversation', 'whitestudio-ai-site-assistant' ); ?>">
								<?php echo wp_kses( Ui::icon( 'plus', 14, 'currentColor', 2.4 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							</button>
						</div>
						<div id="sp-chat-list" class="sp-chat__list" aria-busy="true">
							<p class="sp-chat__list-note"><?php esc_html_e( 'Loading…', 'whitestudio-ai-site-assistant' ); ?></p>
						</div>
						<p class="sp-chat__aside-foot"><?php esc_html_e( 'Only administrators see this console. Visitors use the widget.', 'whitestudio-ai-site-assistant' ); ?></p>
					</aside>

					<section class="sp-chat__main" aria-label="<?php esc_attr_e( 'Conversation', 'whitestudio-ai-site-assistant' ); ?>">
						<div class="sp-chat__meta" data-sp-chat-meta>
							<?php echo wp_kses( Ui::icon( 'book', 14, '#202a8d', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							<span><?php echo esc_html( $this->meta_line( $configured, $kb_total, $chip ) ); ?></span>
						</div>

						<?php if ( '' !== $needs ) : ?>
							<div class="sp-chat__notice" data-sp-chat-notice="<?php echo esc_attr( $needs ); ?>">
								<span class="sp-chat__notice-icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'provider' === $needs ? 'plug' : 'database', 16, 'currentColor', 2.1 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
								<div class="sp-chat__notice-body">
									<strong class="sp-chat__notice-title"><?php echo esc_html( 'provider' === $needs ? __( 'No AI service connected yet', 'whitestudio-ai-site-assistant' ) : __( 'No indexed content yet', 'whitestudio-ai-site-assistant' ) ); ?></strong>
									<p class="sp-chat__notice-text"><?php echo esc_html( $this->setup_reason( $needs, $kb_total ) ); ?></p>
								</div>
								<?php if ( 'provider' === $needs ) : ?>
									<a class="sp-chat__notice-btn" href="<?php echo esc_url( $setup_url ); ?>"><?php esc_html_e( 'Open Setup & Connection', 'whitestudio-ai-site-assistant' ); ?></a>
								<?php else : ?>
									<a class="sp-chat__notice-btn" href="<?php echo esc_url( $kb_url ); ?>"><?php esc_html_e( 'Open Site Knowledge', 'whitestudio-ai-site-assistant' ); ?></a>
								<?php endif; ?>
							</div>
						<?php endif; ?>

						<div id="sp-chat-messages" class="sp-chat__msgs" role="log" aria-live="polite" aria-label="<?php esc_attr_e( 'Messages', 'whitestudio-ai-site-assistant' ); ?>">
							<div class="sp-chat__welcome<?php echo '' !== $needs ? ' is-waiting' : ''; ?>" data-sp-chat-welcome>
								<span class="sp-chat__welcome-icon" aria-hidden="true">
									<?php echo wp_kses( Ui::icon( '' !== $needs ? ( 'provider' === $needs ? 'plug' : 'database' ) : 'chat', 22, '' !== $needs ? 'currentColor' : '#202a8d', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
								</span>
								<h2 class="sp-chat__welcome-title"><?php echo esc_html( $this->welcome_title( $needs ) ); ?></h2>
								<p class="sp-chat__welcome-text"><?php echo esc_html( $this->welcome_text( $needs ) ); ?></p>
								<?php if ( 'provider' === $needs ) : ?>
									<div class="sp-chat__welcome-actions" data-sp-chat-setup-actions>
										<a class="sp-btn sp-btn--r8" href="<?php echo esc_url( $setup_url ); ?>"><?php esc_html_e( 'Open Setup & Connection', 'whitestudio-ai-site-assistant' ); ?></a>
										<?php if ( $has_kb ) : ?>
											<a class="sp-btn sp-btn--ghost sp-btn--r8" href="<?php echo esc_url( $entries_url ); ?>"><?php esc_html_e( 'See what is indexed', 'whitestudio-ai-site-assistant' ); ?></a>
										<?php endif; ?>
									</div>
								<?php elseif ( 'knowledge' === $needs ) : ?>
									<div class="sp-chat__welcome-actions" data-sp-chat-setup-actions>
										<a class="sp-btn sp-btn--r8" href="<?php echo esc_url( $kb_url ); ?>"><?php esc_html_e( 'Open Site Knowledge', 'whitestudio-ai-site-assistant' ); ?></a>
									</div>
								<?php endif; ?>
								<div class="sp-chat__chips">
									<?php foreach ( $samples as $sample ) : ?>
										<button type="button" class="sp-chat__chip" data-question="<?php echo esc_attr( $sample ); ?>" <?php disabled( ! $ready ); ?>>
											<?php echo esc_html( $sample ); ?>
										</button>
									<?php endforeach; ?>
								</div>
								<?php if ( '' !== $needs ) : ?>
									<p class="sp-chat__chips-note">
									<?php
									echo esc_html(
										'provider' === $needs
											? __( 'These suggestions work once an AI service is connected.', 'whitestudio-ai-site-assistant' )
											: __( 'These suggestions work once your content is indexed.', 'whitestudio-ai-site-assistant' )
									);
									?>
									</p>
								<?php endif; ?>
							</div>
						</div>

						<div class="sp-chat__composer">
							<p id="sp-chat-status" class="sp-chat__status" role="status" aria-live="polite"></p>
							<div class="sp-chat__field<?php echo $ready ? '' : ' is-disabled'; ?>">
								<label class="sp-sr" for="sp-chat-input"><?php esc_html_e( 'Your question', 'whitestudio-ai-site-assistant' ); ?></label>
								<textarea id="sp-chat-input" rows="1" maxlength="2000" placeholder="<?php echo esc_attr( $this->placeholder( $needs ) ); ?>" aria-describedby="sp-chat-foot" <?php disabled( ! $ready ); ?>></textarea>
								<button type="button" id="sp-mic-btn" class="sp-mic" aria-pressed="false" aria-label="<?php esc_attr_e( 'Record a question', 'whitestudio-ai-site-assistant' ); ?>" title="<?php esc_attr_e( 'Record a question', 'whitestudio-ai-site-assistant' ); ?>" <?php disabled( ! $ready ); ?>>
									<?php echo wp_kses( Ui::icon( 'mic', 16, 'currentColor', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
								</button>
								<button type="button" id="sp-chat-send" class="sp-send" aria-label="<?php esc_attr_e( 'Send', 'whitestudio-ai-site-assistant' ); ?>" title="<?php esc_attr_e( 'Send', 'whitestudio-ai-site-assistant' ); ?>" disabled>
									<?php echo wp_kses( Ui::icon( 'send', 16, 'currentColor', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
								</button>
							</div>
							<p id="sp-chat-foot" class="sp-chat__foot">
							<?php
							echo esc_html(
								'' !== $needs
									? __( 'Nothing is sent until setup is complete.', 'whitestudio-ai-site-assistant' )
									: __( 'Each question uses AI tokens, shown in Usage & Cost.', 'whitestudio-ai-site-assistant' )
							);
							?>
							</p>
						</div>
					</section>
				</div>
				<?php
				Ui::json_script(
					'sp-chat-config',
					array(
						'ready'     => $ready,
						'gapsUrl'   => $kb_url . '#sp-kb-gaps',
						'healthUrl' => admin_url( 'admin.php?page=' . AdminMenu::SLUG_CONNECTIONS ),
						'usageUrl'  => admin_url( 'admin.php?page=' . AdminMenu::SLUG_USAGE ),
					)
				);
				Ui::json_script( 'sp-chat-i18n', $this->strings() );
				?>
			</section>
			<?php Ui::overlays(); ?>
		</div>
		<?php
	}

	/**
	 * One truthful line about what answers are drawn from right now.
	 *
	 * @param array{tone:string,label:string} $chip Connection chip state.
	 */
	private function meta_line( bool $configured, int $kb_total, array $chip ): string {
		if ( ! $configured ) {
			return __( 'Not connected — answers are paused', 'whitestudio-ai-site-assistant' );
		}
		if ( 'warn' === $chip['tone'] ) {
			return $chip['label'];
		}
		if ( $kb_total <= 0 ) {
			return __( 'No indexed content yet — answers need something to read', 'whitestudio-ai-site-assistant' );
		}

		return sprintf(
			/* translators: 1: number of indexed items, 2: AI service and model. */
			_n( 'Answers from %1$s indexed item · %2$s', 'Answers from %1$s indexed items · %2$s', $kb_total, 'whitestudio-ai-site-assistant' ),
			number_format_i18n( $kb_total ),
			$chip['label']
		);
	}

	/**
	 * What asking still needs, with the real indexed count when content is already there.
	 */
	private function setup_reason( string $needs, int $kb_total ): string {
		if ( 'knowledge' === $needs ) {
			return __( 'Nothing has been indexed yet, so there is nothing to answer from. Index your content in Site Knowledge first.', 'whitestudio-ai-site-assistant' );
		}
		if ( $kb_total > 0 ) {
			return sprintf(
				/* translators: %s: number of indexed items. */
				_n( 'No AI service is connected, so nothing can answer yet. Your content is ready — %s item is indexed.', 'No AI service is connected, so nothing can answer yet. Your content is ready — %s items are indexed.', $kb_total, 'whitestudio-ai-site-assistant' ),
				number_format_i18n( $kb_total )
			);
		}

		return __( 'No AI service is connected and nothing has been indexed yet, so nothing can answer.', 'whitestudio-ai-site-assistant' );
	}

	private function welcome_title( string $needs ): string {
		if ( 'provider' === $needs ) {
			return __( 'Connect an AI service to start asking', 'whitestudio-ai-site-assistant' );
		}
		if ( 'knowledge' === $needs ) {
			return __( 'Index your content to start asking', 'whitestudio-ai-site-assistant' );
		}

		return __( 'Ask what your visitors would ask', 'whitestudio-ai-site-assistant' );
	}

	private function welcome_text( string $needs ): string {
		if ( 'provider' === $needs ) {
			return __( 'The message box, the microphone and the suggestions below start working once a service is connected. Connect one in Setup & Connection, then come back here.', 'whitestudio-ai-site-assistant' );
		}
		if ( 'knowledge' === $needs ) {
			return __( 'The message box, the microphone and the suggestions below start working once content is indexed. Index your content in Site Knowledge, then come back here.', 'whitestudio-ai-site-assistant' );
		}

		return __( 'Answers come only from indexed content, with the pages they used. It is the quickest way to spot a missing page.', 'whitestudio-ai-site-assistant' );
	}

	private function placeholder( string $needs ): string {
		if ( 'provider' === $needs ) {
			return __( 'Connect an AI service to ask a question', 'whitestudio-ai-site-assistant' );
		}
		if ( 'knowledge' === $needs ) {
			return __( 'Index your content to ask a question', 'whitestudio-ai-site-assistant' );
		}

		return __( 'Ask anything about your site…', 'whitestudio-ai-site-assistant' );
	}

	/**
	 * Copy for chat.js and voice.js, so both scripts read translated text.
	 *
	 * @return array<string,string>
	 */
	private function strings(): array {
		return array(
			'noConversations'  => __( 'No conversations yet. Your questions appear here.', 'whitestudio-ai-site-assistant' ),
			'listFailed'       => __( 'Could not load conversations.', 'whitestudio-ai-site-assistant' ),
			'older'            => __( 'Older conversations', 'whitestudio-ai-site-assistant' ),
			'untitled'         => __( 'New conversation', 'whitestudio-ai-site-assistant' ),
			'today'            => __( 'Today', 'whitestudio-ai-site-assistant' ),
			'yesterday'        => __( 'Yesterday', 'whitestudio-ai-site-assistant' ),
			/* translators: %s: conversation title. */
			'deleteLabel'      => __( 'Delete “%s”', 'whitestudio-ai-site-assistant' ),
			'deleteTitle'      => __( 'Delete this conversation?', 'whitestudio-ai-site-assistant' ),
			'deleteBody'       => __( 'It is removed from this console for good. Nothing on your site changes.', 'whitestudio-ai-site-assistant' ),
			'deleteCta'        => __( 'Delete conversation', 'whitestudio-ai-site-assistant' ),
			'deleted'          => __( 'Conversation deleted.', 'whitestudio-ai-site-assistant' ),
			'deleteFailed'     => __( 'Could not delete the conversation. Please try again.', 'whitestudio-ai-site-assistant' ),
			'openFailed'       => __( 'Could not open this conversation. Please try again.', 'whitestudio-ai-site-assistant' ),
			'sources'          => __( 'From:', 'whitestudio-ai-site-assistant' ),
			'notFound'         => __( 'Not in your content', 'whitestudio-ai-site-assistant' ),
			'seeGaps'          => __( 'See questions your site could not answer', 'whitestudio-ai-site-assistant' ),
			'handoffNote'      => __( 'Visitors are offered a person at this point.', 'whitestudio-ai-site-assistant' ),
			'thinking'         => __( 'Finding an answer…', 'whitestudio-ai-site-assistant' ),
			'answerFailed'     => __( 'Could not get an answer. Please try again.', 'whitestudio-ai-site-assistant' ),
			'networkError'     => __( 'Network error. Please try again.', 'whitestudio-ai-site-assistant' ),
			'errorTitle'       => __( 'No answer came back', 'whitestudio-ai-site-assistant' ),
			'errorProvider'    => __( 'The AI service did not return an answer. Ask again, or check the connection in Health.', 'whitestudio-ai-site-assistant' ),
			'askAgain'         => __( 'Ask again', 'whitestudio-ai-site-assistant' ),
			'openHealth'       => __( 'Open Health', 'whitestudio-ai-site-assistant' ),
			'openUsage'        => __( 'Open Usage & Cost', 'whitestudio-ai-site-assistant' ),
			'listen'           => __( 'Listen', 'whitestudio-ai-site-assistant' ),
			'stopAudio'        => __( 'Stop audio', 'whitestudio-ai-site-assistant' ),
			'recordStart'      => __( 'Record a question', 'whitestudio-ai-site-assistant' ),
			'recordStop'       => __( 'Stop recording', 'whitestudio-ai-site-assistant' ),
			'listening'        => __( 'Listening… Select the microphone again when you are finished.', 'whitestudio-ai-site-assistant' ),
			'transcribing'     => __( 'Transcribing your question…', 'whitestudio-ai-site-assistant' ),
			'transcriptReady'  => __( 'Transcript ready — check it, then send. Nothing is sent on its own.', 'whitestudio-ai-site-assistant' ),
			'transcribeFailed' => __( 'Voice transcription failed. Please try again.', 'whitestudio-ai-site-assistant' ),
			'noAudio'          => __( 'No audio was captured. Please try again.', 'whitestudio-ai-site-assistant' ),
			'maxDuration'      => __( 'Maximum recording time reached. Transcribing…', 'whitestudio-ai-site-assistant' ),
			'micUnsupported'   => __( 'Voice recording is not supported in this browser.', 'whitestudio-ai-site-assistant' ),
			'micDenied'        => __( 'Microphone access was denied. Allow it in your browser, then try again.', 'whitestudio-ai-site-assistant' ),
			'recorderFailed'   => __( 'This browser cannot create a supported voice recording.', 'whitestudio-ai-site-assistant' ),
		);
	}
}
