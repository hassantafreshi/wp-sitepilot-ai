<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Chat\VisitorConversationStore;
use WSAISA\Core\Settings;
use WSAISA\Support\Text;

/**
 * Read-only administrator view of conversations retained via explicit setting.
 */
final class AnswerConversationsPage {

	/** Conversations shown per page; older ones are reached with the pagination links. */
	private const PER_PAGE = 50;

	/** @var \Closure(int, int): array<int,array<string,mixed>>|null */
	private ?\Closure $conversation_lister;

	/** Total recorded conversations and the current page, set by render(). */
	private int $total = 0;
	private int $page  = 1;

	/**
	 * @param \Closure(int, int): array<int,array<string,mixed>>|null $conversation_lister Receives the page size and offset.
	 */
	public function __construct( ?\Closure $conversation_lister = null ) {
		$this->conversation_lister = $conversation_lister;
	}

	public function render(): void {
		$requested_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : AnswerDeskNavigation::TAB_CONVERSATIONS; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
		if ( AnswerDeskNavigation::TAB_WIDGET === $requested_tab ) {
			( new AnswerDeskWidgetPage() )->render();
			return;
		}
		if ( AnswerDeskNavigation::TAB_HANDOFF === $requested_tab ) {
			( new AnswerDeskHandoffPage() )->render();
			return;
		}
		if ( AnswerDeskNavigation::TAB_VOICE === $requested_tab ) {
			( new AnswerDeskVoicePage() )->render();
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}
		$widget = array_merge( Settings::widget_defaults(), (array) Settings::get( 'widget', array() ) );
		$items  = $this->load_page();
		$state  = $this->screen_state( $widget, $items );
		Ui::grad_defs();
		?>
		<div class="wrap sp-app" data-sp-answer-desk data-sp-answer-tab="conversations" data-sp-answer-state="<?php echo esc_attr( $state ); ?>"><section class="sp-screen">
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
				'subtabs' => AnswerDeskNavigation::subtabs( AnswerDeskNavigation::TAB_CONVERSATIONS ),
			)
		);
		?>
		<div class="sp-pagebody">
		<?php
		switch ( $state ) {
			case 'widget-hidden':
				$this->render_widget_hidden( $widget );
				break;
			case 'logging-off':
				$this->render_logging_off();
				break;
			case 'empty':
				$this->render_empty();
				break;
			default:
				if ( ! Settings::answer_desk_enabled() ) {
					$this->render_widget_hidden_notice();
				} elseif ( empty( $widget['conversation_logging_enabled'] ) ) {
					$this->render_logging_off_notice( ' <a href="' . esc_url( self::recording_url() ) . '">' . esc_html__( 'Review recording settings', 'whitestudio-ai-site-assistant' ) . '</a>' );
				}
				$this->render_conversations( $items, $widget );
				break;
		}
		?>
		</div>
		</section><?php Ui::overlays(); ?></div>
		<?php
	}

	/**
	 * Loads one page of recorded conversations (newest first) and sets the total and page number.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function load_page(): array {
		$requested = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page number.
		$requested = max( 1, $requested );

		if ( null !== $this->conversation_lister ) {
			$offset      = ( $requested - 1 ) * self::PER_PAGE;
			$items       = (array) call_user_func( $this->conversation_lister, self::PER_PAGE, $offset );
			$this->page  = $requested;
			$this->total = $offset + count( $items );
			return $items;
		}

		$store       = new VisitorConversationStore();
		$this->total = $store->count();
		$last_page   = max( 1, (int) ceil( $this->total / self::PER_PAGE ) );
		$this->page  = min( $requested, $last_page );

		return $this->total > 0 ? $store->list( self::PER_PAGE, ( $this->page - 1 ) * self::PER_PAGE ) : array();
	}

	/**
	 * @param array<string,mixed>       $widget
	 * @param array<int,array<string,mixed>> $items
	 */
	private function screen_state( array $widget, array $items ): string {
		// What is already stored stays readable after recording or the widget is turned off.
		if ( array() !== $items ) {
			return 'ready';
		}
		if ( ! Settings::answer_desk_enabled() ) {
			return 'widget-hidden';
		}
		if ( empty( $widget['conversation_logging_enabled'] ) ) {
			return 'logging-off';
		}

		return 'empty';
	}

	private function render_widget_hidden_notice(): void {
		$message = ! empty( Settings::get( 'public_assistant_enabled', false ) )
			? __( 'The Answer Desk integration is on, but its widget is hidden from visitors.', 'whitestudio-ai-site-assistant' )
			: __( 'Answer Desk is turned off in Integrations, so no visitor conversation can be recorded.', 'whitestudio-ai-site-assistant' );
		Ui::alert( 'warn', 'warning', esc_html( $message ) );
	}

	/** @param string $link_html Escaped link to append. */
	private function render_logging_off_notice( string $link_html = '' ): void {
		Ui::alert( 'info', 'shield', esc_html__( 'Conversation recording is off. Enable it only after reviewing your visitor notice and privacy obligations.', 'whitestudio-ai-site-assistant' ) . $link_html );
	}

	private static function recording_url(): string {
		return admin_url( 'admin.php?page=' . AdminMenu::SLUG_WIDGET . '#sp-wz-recording' );
	}

	/** @param array<string,mixed> $widget */
	private function render_widget_hidden( array $widget ): void {
		$integration_on = ! empty( Settings::get( 'public_assistant_enabled', false ) );
		$url            = $integration_on
			? AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_WIDGET )
			: admin_url( 'admin.php?page=' . AdminMenu::SLUG_INTEGRATIONS );
		$label          = $integration_on
			? __( 'Open Widget settings', 'whitestudio-ai-site-assistant' )
			: __( 'Open Integrations', 'whitestudio-ai-site-assistant' );
		$this->render_widget_hidden_notice();
		?>
		<section class="sp-card sp-answer-empty" aria-labelledby="sp-answer-hidden-title">
			<span class="sp-answer-empty__icon"><?php echo wp_kses( Ui::icon( 'chat', 22, '#5c5f80', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
			<h2 class="sp-answer-empty__title" id="sp-answer-hidden-title"><?php esc_html_e( 'No visitor widget is live yet', 'whitestudio-ai-site-assistant' ); ?></h2>
			<p><?php esc_html_e( 'Turn on Answer Desk and its widget before expecting visitor conversations here. Recording remains an explicit privacy choice.', 'whitestudio-ai-site-assistant' ); ?></p>
			<a class="sp-btn sp-btn--ghost sp-btn--r8" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
		</section>
		<?php
	}

	private function render_logging_off(): void {
		$this->render_logging_off_notice();
		?>
		<section class="sp-card sp-answer-empty" aria-labelledby="sp-answer-logging-title">
			<span class="sp-answer-empty__icon"><?php echo wp_kses( Ui::icon( 'shield', 22, '#5c5f80', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
			<h2 class="sp-answer-empty__title" id="sp-answer-logging-title"><?php esc_html_e( 'Conversation recording is optional', 'whitestudio-ai-site-assistant' ); ?></h2>
			<p><?php esc_html_e( 'The widget can answer visitors without keeping their threads. Turn on recording if you need this private inbox, and make the notice visible to visitors.', 'whitestudio-ai-site-assistant' ); ?></p>
			<a class="sp-btn sp-btn--ghost sp-btn--r8" href="<?php echo esc_url( self::recording_url() ); ?>"><?php esc_html_e( 'Review recording settings', 'whitestudio-ai-site-assistant' ); ?></a>
		</section>
		<?php
	}

	private function render_empty(): void {
		?>
		<section class="sp-card sp-answer-empty" aria-labelledby="sp-answer-empty-title">
			<span class="sp-answer-empty__icon"><?php echo wp_kses( Ui::icon( 'chat', 22, '#5c5f80', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
			<h2 class="sp-answer-empty__title" id="sp-answer-empty-title"><?php esc_html_e( 'No conversations yet', 'whitestudio-ai-site-assistant' ); ?></h2>
			<p><?php esc_html_e( 'The widget is ready to record conversations. As soon as a visitor asks a question, its private thread and any saved sources appear here.', 'whitestudio-ai-site-assistant' ); ?></p>
		</section>
		<?php
	}

	/**
	 * @param array<int,array<string,mixed>> $items
	 * @param array<string,mixed>             $widget
	 */
	private function render_conversations( array $items, array $widget ): void {
		$total       = max( $this->total, count( $items ) );
		$count_label = sprintf(
			/* translators: %s: number of recorded conversations. */
			_n( '%s recorded thread', '%s recorded threads', $total, 'whitestudio-ai-site-assistant' ),
			number_format_i18n( $total )
		);
		?>
		<div class="sp-answer-grid">
			<section class="sp-card sp-answer-conversation-list" data-sp-answer-conversation-list aria-labelledby="sp-answer-conversations-title">
				<header class="sp-answer-panel-head">
					<div>
						<h2 class="sp-h3 sp-mb0" id="sp-answer-conversations-title"><?php esc_html_e( 'Recorded conversations', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-sub sp-mb0"><?php esc_html_e( 'Latest visitor threads kept with their opted-in recording setting.', 'whitestudio-ai-site-assistant' ); ?></p>
					</div>
					<span class="sp-answer-count"><?php echo esc_html( $count_label ); ?></span>
				</header>
				<div class="sp-answer-conversation-list__items">
				<?php foreach ( $items as $item ) : ?>
					<?php $this->render_conversation( $item ); ?>
				<?php endforeach; ?>
				</div>
				<?php $this->render_pagination( count( $items ), $total ); ?>
			</section>

			<aside class="sp-answer-side">
				<?php $this->render_widget_preview( $widget ); ?>
				<?php $this->render_cannot_answer(); ?>
			</aside>
		</div>
		<?php
	}

	/** Newer/older links when the recorded conversations do not fit on one page. */
	private function render_pagination( int $shown, int $total ): void {
		if ( $total <= self::PER_PAGE ) {
			return;
		}
		$first     = ( $this->page - 1 ) * self::PER_PAGE + 1;
		$last      = $first + max( 0, $shown - 1 );
		$last_page = (int) ceil( $total / self::PER_PAGE );
		$base      = AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_CONVERSATIONS );
		?>
		<nav class="sp-answer-pagination" data-sp-answer-pagination aria-label="<?php esc_attr_e( 'Recorded conversations pages', 'whitestudio-ai-site-assistant' ); ?>">
			<span class="sp-answer-pagination__range">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: first conversation shown, 2: last conversation shown, 3: total recorded conversations. */
					__( 'Showing %1$s–%2$s of %3$s', 'whitestudio-ai-site-assistant' ),
					number_format_i18n( $first ),
					number_format_i18n( $last ),
					number_format_i18n( $total )
				)
			);
			?>
			</span>
			<?php if ( $this->page > 1 ) : ?>
				<a class="sp-btn sp-btn--ghost sp-btn--r8" data-sp-answer-page="newer" href="<?php echo esc_url( add_query_arg( 'paged', $this->page - 1, $base ) ); ?>"><?php esc_html_e( 'Newer conversations', 'whitestudio-ai-site-assistant' ); ?></a>
			<?php endif; ?>
			<?php if ( $this->page < $last_page ) : ?>
				<a class="sp-btn sp-btn--ghost sp-btn--r8" data-sp-answer-page="older" href="<?php echo esc_url( add_query_arg( 'paged', $this->page + 1, $base ) ); ?>"><?php esc_html_e( 'Older conversations', 'whitestudio-ai-site-assistant' ); ?></a>
			<?php endif; ?>
		</nav>
		<?php
	}

	/** @param array<string,mixed> $item */
	private function render_conversation( array $item ): void {
		$summary = $this->conversation_summary( $item );
		$title   = sprintf(
			/* translators: %d: Conversation ID. */
			__( 'Conversation #%d', 'whitestudio-ai-site-assistant' ),
			(int) ( $item['id'] ?? 0 )
		);
		$updated = (string) ( $item['updated_at'] ?? '' );
		?>
		<article class="sp-answer-conversation" data-sp-answer-conversation>
			<div class="sp-answer-conversation__meta">
				<h3 class="sp-answer-conversation__title"><?php echo esc_html( $title ); ?></h3>
				<span class="sp-answer-conversation__time" data-sp-answer-time dir="ltr"><bdi title="<?php echo esc_attr( $updated ); ?>"><?php echo esc_html( $this->format_time( $updated ) ); ?></bdi></span>
			</div>
			<p class="sp-answer-conversation__question" dir="auto"><?php echo esc_html( $this->excerpt( $summary['question'], 240 ) ); ?></p>
			<?php if ( '' !== $summary['reply'] ) : ?>
				<p class="sp-answer-conversation__reply" dir="auto"><?php echo esc_html( $this->excerpt( Text::without_markdown( $summary['reply'] ), 280 ) ); ?></p>
			<?php endif; ?>
			<?php $this->render_sources( $summary['sources'] ); ?>
			<?php $this->render_transcript( $summary['messages'] ); ?>
		</article>
		<?php
	}

	/**
	 * @param array<string,mixed> $item
	 * @return array{question:string,reply:string,sources:array<int,mixed>,messages:array<int,mixed>}
	 */
	private function conversation_summary( array $item ): array {
		$question = '';
		$reply    = '';
		$sources  = array();
		$messages = array_values( array_filter( (array) ( $item['messages'] ?? array() ), 'is_array' ) );

		foreach ( $messages as $message ) {
			$role    = (string) ( $message['role'] ?? '' );
			$content = trim( (string) ( $message['content'] ?? '' ) );
			if ( 'user' === $role && '' !== $content ) {
				$question = $content;
			}
			if ( 'assistant' === $role && '' !== $content ) {
				$reply   = $content;
				$sources = (array) ( $message['sources'] ?? array() );
			}
		}

		if ( '' === $question ) {
			$question = __( 'No visitor message was retained for this thread.', 'whitestudio-ai-site-assistant' );
		}

		return array(
			'question' => $question,
			'reply'    => $reply,
			'sources'  => $sources,
			'messages' => array_slice( $messages, -12 ),
		);
	}

	/** @param array<int,mixed> $sources */
	private function render_sources( array $sources ): void {
		$valid = array();
		foreach ( array_slice( $sources, 0, 6 ) as $source ) {
			if ( ! is_array( $source ) ) {
				continue;
			}
			$url   = esc_url( (string) ( $source['url'] ?? '' ) );
			$title = trim( (string) ( $source['title'] ?? '' ) );
			if ( '' !== $url && '' !== $title ) {
				$valid[] = array(
					'url'   => $url,
					'title' => $title,
				);
			}
		}
		if ( array() === $valid ) {
			return;
		}
		?>
		<div class="sp-answer-sources">
			<?php echo wp_kses( Ui::icon( 'book', 14, 'currentColor', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
			<span><?php esc_html_e( 'Answered from', 'whitestudio-ai-site-assistant' ); ?></span>
			<span class="sp-answer-sources__links">
			<?php foreach ( $valid as $source ) : ?>
				<a href="<?php echo esc_url( $source['url'] ); ?>" target="_blank" rel="noopener noreferrer nofollow" data-sp-answer-source><?php echo esc_html( $source['title'] ); ?></a>
			<?php endforeach; ?>
			</span>
		</div>
		<?php
	}

	/** @param array<int,mixed> $messages */
	private function render_transcript( array $messages ): void {
		if ( array() === $messages ) {
			return;
		}
		?>
		<details class="sp-answer-transcript">
			<summary><?php esc_html_e( 'View recorded thread', 'whitestudio-ai-site-assistant' ); ?></summary>
			<div class="sp-answer-transcript__items">
			<?php foreach ( $messages as $message ) : ?>
				<?php
				$role    = 'assistant' === ( $message['role'] ?? '' ) ? 'assistant' : 'visitor';
				$content = trim( (string) ( $message['content'] ?? '' ) );
				if ( '' === $content ) {
					continue;
				}
				if ( 'assistant' === $role ) {
					$content = Text::without_markdown( $content );
				}
				?>
				<div class="sp-answer-transcript__turn sp-answer-transcript__turn--<?php echo esc_attr( $role ); ?>">
					<strong><?php echo esc_html( 'assistant' === $role ? __( 'Assistant', 'whitestudio-ai-site-assistant' ) : __( 'Visitor', 'whitestudio-ai-site-assistant' ) ); ?></strong>
					<p dir="auto"><?php echo esc_html( $content ); ?></p>
				</div>
			<?php endforeach; ?>
			</div>
		</details>
		<?php
	}

	/** @param array<string,mixed> $widget */
	private function render_widget_preview( array $widget ): void {
		$brand       = sanitize_hex_color( (string) ( $widget['color'] ?? '' ) ) ?: '#202a8d';
		$copy        = Settings::widget_copy( $widget );
		$title       = $copy['title'];
		$subtitle    = $copy['subtitle'];
		$greeting    = $copy['greeting'];
		$suggestions = array_filter( (array) ( $widget['suggestions'] ?? array() ), 'is_string' );
		$preview_dir = is_rtl() ? 'rtl' : 'ltr';
		$palette     = Ui::widget_palette( $widget );
		?>
		<section class="sp-card sp-answer-preview" data-sp-answer-preview aria-labelledby="sp-answer-preview-title">
			<div class="sp-answer-side__head">
				<h2 class="sp-h3 sp-mb0" id="sp-answer-preview-title"><?php esc_html_e( 'How it looks on your site', 'whitestudio-ai-site-assistant' ); ?></h2>
				<a href="<?php echo esc_url( AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_WIDGET ) ); ?>"><?php esc_html_e( 'Settings', 'whitestudio-ai-site-assistant' ); ?></a>
			</div>
			<div class="sp-answer-preview__widget<?php echo '' !== $palette ? ' sp-widget-palette' : ''; ?>" dir="<?php echo esc_attr( $preview_dir ); ?>" style="--sp-answer-accent:<?php echo esc_attr( $brand . ';' . $palette . '--sp-wp-head-text:' . Settings::widget_text_colors( Settings::widget_colors( $widget ), (string) ( $widget['theme'] ?? 'light' ) )['head_text'] . ';' ); ?>">
				<?php /* F15-2 (T17): copy the owner typed may be in another script than the admin; dir="auto" keeps its punctuation in place, as the widget itself does. */ ?>
				<div class="sp-answer-preview__header">
					<strong dir="auto"><?php echo esc_html( '' !== $title ? $title : __( 'Answer Desk', 'whitestudio-ai-site-assistant' ) ); ?></strong>
					<span dir="auto"><?php echo esc_html( $subtitle ); ?></span>
				</div>
				<div class="sp-answer-preview__body">
					<p class="sp-answer-preview__greeting" dir="auto"><?php echo esc_html( $greeting ); ?></p>
					<?php if ( array() !== $suggestions ) : ?>
						<span class="sp-answer-preview__suggestion" dir="auto"><?php echo esc_html( (string) reset( $suggestions ) ); ?></span>
					<?php endif; ?>
				</div>
				<div class="sp-answer-preview__input"><?php esc_html_e( 'Type your question…', 'whitestudio-ai-site-assistant' ); ?></div>
			</div>
		</section>
		<?php
	}

	private function render_cannot_answer(): void {
		$handoff_ready = Settings::answer_desk_handoff_available();
		$handoff_url   = AnswerDeskNavigation::url( AnswerDeskNavigation::TAB_HANDOFF );
		$gaps_url      = admin_url( 'admin.php?page=' . AdminMenu::SLUG_KB );
		?>
		<section class="sp-card sp-answer-cannot-answer" aria-labelledby="sp-answer-cannot-title">
			<h2 class="sp-h3" id="sp-answer-cannot-title"><?php esc_html_e( 'When it cannot answer', 'whitestudio-ai-site-assistant' ); ?></h2>
			<p>
			<?php
			echo esc_html(
				$handoff_ready
					? __( 'It does not guess. Unanswered questions become content gaps, and visitors can use a configured human handoff channel.', 'whitestudio-ai-site-assistant' )
					: __( 'It does not guess. Unanswered questions become content gaps; connect a handoff channel if you want visitors to reach a person.', 'whitestudio-ai-site-assistant' )
			);
			?>
			</p>
			<div class="sp-answer-cannot-answer__actions">
				<a href="<?php echo esc_url( $gaps_url ); ?>"><?php esc_html_e( 'View content gaps', 'whitestudio-ai-site-assistant' ); ?></a>
				<?php if ( ! $handoff_ready ) : ?>
					<a href="<?php echo esc_url( $handoff_url ); ?>"><?php esc_html_e( 'Configure handoff', 'whitestudio-ai-site-assistant' ); ?></a>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	private function format_time( string $raw ): string {
		$timestamp = strtotime( $raw . ' UTC' );
		if ( false === $timestamp ) {
			return $raw;
		}

		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	private function excerpt( string $text, int $limit ): string {
		$text = trim( $text );
		if ( mb_strlen( $text ) <= $limit ) {
			return $text;
		}

		return rtrim( mb_substr( $text, 0, $limit - 1 ) ) . '…';
	}
}
