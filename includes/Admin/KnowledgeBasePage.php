<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Content\ContentIndexer;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Core\Settings;
use WSAISA\Providers\ProviderManager;

/**
 * Knowledge Base — index the site content AI Site Assistant may quote from.
 */
final class KnowledgeBasePage {


	public const SLUG = 'wsaisa-kb';

	/**
	 * Grid template for the indexed-content table.
	 */
	private const COLS = '2.2fr .9fr 1fr .8fr 1fr 84px';

	/**
	 * How many posts of one type there are, and how many of them the AI reads.
	 *
	 * @param array{slug:string, label:string, count:int, hidden:int} $type
	 */
	private static function counts( array $type, int $indexed ): string {
		if ( $type['hidden'] > 0 ) {
			return sprintf(
				/* translators: 1: published content count, 2: indexed content count, 3: count of published content that was skipped because visitors cannot read it. */
				__( '%1$s published · %2$s indexed · %3$s not readable by visitors', 'whitestudio-ai-site-assistant' ),
				number_format_i18n( $type['count'] ),
				number_format_i18n( $indexed ),
				number_format_i18n( $type['hidden'] )
			);
		}

		return sprintf(
			/* translators: 1: published content count, 2: indexed content count. */
			__( '%1$s published · %2$s indexed', 'whitestudio-ai-site-assistant' ),
			number_format_i18n( $type['count'] ),
			number_format_i18n( $indexed )
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$kb         = new KnowledgeBase();
		$indexer    = new ContentIndexer();
		$manager    = new ProviderManager();
		$configured = $manager->is_configured();

		$stats = $kb->table_exists()
		? $kb->get_stats()
		: array(
			'total'         => 0,
			'indexed'       => 0,
			'pending'       => 0,
			'post_types'    => array(),
			'content_types' => array(),
			'last_indexed'  => null,
		);

		$total_posts  = $indexer->get_total_posts();
		$type_options = $indexer->get_indexable_types_with_counts();
		$categories   = get_categories(
			array(
				'hide_empty' => false,
				'number'     => 200,
			)
		);
		$ct_labels    = self::content_type_labels();
		$type_labels  = wp_list_pluck( $type_options, 'label', 'slug' );
		foreach ( array_keys( (array) $stats['post_types'] ) as $slug ) {
			// Entries of a type that is no longer read keep its label for as long as it is registered.
			$type_labels[ $slug ] ??= get_post_type_object( (string) $slug )->labels->name ?? (string) $slug;
		}
		$settings_url = admin_url( 'admin.php?page=' . AdminMenu::SLUG_SETUP );
		$auto_index   = (bool) Settings::get( 'kb_auto_index', true );
		$tab          = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
		if ( ! in_array( $tab, array( 'overview', 'collections', 'sources', 'ask', 'entries' ), true ) ) {
			$tab = 'overview';
		}

		Ui::grad_defs();
		?>
		<div class="wrap sp-app" data-sp-kb>
			<section class="sp-screen">
		<?php
		Ui::page_header(
			__( 'Site Knowledge', 'whitestudio-ai-site-assistant' ),
			__( 'Everything the AI is allowed to read when it answers.', 'whitestudio-ai-site-assistant' ),
			array(
				'chip'    => ConnectionChip::derive(),
				// Like the other index buttons, it cannot do anything without an AI provider.
				'action'  => $configured ? array(
					'label' => __( 'Re-index everything', 'whitestudio-ai-site-assistant' ),
					'url'   => '#',
					'id'    => 'sp-kb-header-reindex',
				) : array(),
				'subtabs' => $this->subtabs( $tab ),
			),
		);
		?>
		<div class="sp-pagebody">

		<?php if ( ! $configured ) : ?>
			<?php
			Ui::alert(
				'warn',
				'warning',
				esc_html( $manager->missing_message() ) . ' <a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Open Setup', 'whitestudio-ai-site-assistant' ) . '</a>'
			);
			?>
		<?php endif; ?>

		<?php $this->render_session_progress(); ?>

		<?php if ( 'overview' === $tab ) : ?>
				<section class="sp-kb-overview" data-sp-kb-overview>
			<?php if ( 0 === (int) $stats['total'] ) : ?>
					<div class="sp-kb-empty" data-sp-kb-empty>
						<div class="sp-kb-empty__icon">
				<?php echo wp_kses( Ui::icon( 'book', 22, '#5c5f80', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
						</div>
						<h2 class="sp-kb-empty__title"><?php esc_html_e( 'Nothing has been read yet', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-kb-empty__copy">
				<?php
				if ( $total_posts > 0 ) {
					printf(
						/* translators: %s: published post count. */
						esc_html__( 'A first pass can read the %s published items currently available to Site Knowledge. While it runs, keep this browser tab open.', 'whitestudio-ai-site-assistant' ),
						esc_html( number_format_i18n( $total_posts ) )
					);
				} else {
					esc_html_e( 'There are no published posts or pages available to read yet. Publish content, then start the first pass.', 'whitestudio-ai-site-assistant' );
				}
				?>
						</p>
						<button type="button" id="sp-kb-start-index" class="sp-btn sp-btn--gradient sp-btn--r8 sp-kb-empty__action" <?php disabled( ! $configured || 0 === $total_posts ); ?>>
				<?php esc_html_e( 'Start the first pass', 'whitestudio-ai-site-assistant' ); ?>
						</button>
					</div>
			<?php else : ?>
					<div class="sp-row-wrap sp-mb16" data-sp-kb-links>
						<a class="sp-btn sp-btn--ghost sp-btn--r8" href="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG_KB . '&tab=entries' ) ); ?>"><?php esc_html_e( 'Browse indexed content', 'whitestudio-ai-site-assistant' ); ?></a>
						<a class="sp-btn sp-btn--ghost sp-btn--r8" href="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG_CHAT ) ); ?>"><?php esc_html_e( 'Ask your knowledge base', 'whitestudio-ai-site-assistant' ); ?></a>
					</div>
					<div class="sp-kb-overview__grid">
						<section class="sp-kb-card" data-sp-kb-coverage>
							<h2 class="sp-kb-card__title"><?php esc_html_e( 'What has been read', 'whitestudio-ai-site-assistant' ); ?></h2>
							<div class="sp-kb-coverage">
				<?php foreach ( $type_options as $type ) : ?>
					<?php
					$slug      = (string) $type['slug'];
					$indexed   = (int) ( $stats['post_types'][ $slug ] ?? 0 );
					$available = max( 0, (int) $type['count'] - (int) $type['hidden'] ); // Only what a pass can read.
					$percent   = $available > 0 ? min( 100, (int) round( ( $indexed / $available ) * 100 ) ) : 0;
					?>
								<div class="sp-kb-coverage__row" data-sp-kb-coverage-row="<?php echo esc_attr( $slug ); ?>">
									<div class="sp-kb-coverage__head">
										<span><?php echo esc_html( (string) $type['label'] ); ?></span>
										<span><bdi>
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: indexed item count, 2: published item count. */
												__( '%1$s of %2$s', 'whitestudio-ai-site-assistant' ),
												number_format_i18n( $indexed ),
												number_format_i18n( $available )
											)
										);
										?>
										</bdi></span>
									</div>
									<div class="sp-kb-coverage__track" aria-hidden="true">
										<span class="sp-kb-coverage__fill" style="width:<?php echo esc_attr( (string) $percent ); ?>%"></span>
									</div>
								</div>
				<?php endforeach; ?>
				<?php if ( empty( $type_options ) ) : ?>
								<p class="sp-kb-card__empty"><?php esc_html_e( 'No readable content types are currently available.', 'whitestudio-ai-site-assistant' ); ?></p>
			<?php endif; ?>
							</div>
						</section>

						<section class="sp-kb-card sp-kb-card--sources" data-sp-kb-sources>
							<h2 class="sp-kb-card__title"><?php esc_html_e( 'Where it reads from', 'whitestudio-ai-site-assistant' ); ?></h2>
				<?php foreach ( $type_options as $type ) : ?>
					<?php
					$slug    = (string) $type['slug'];
					$indexed = (int) ( $stats['post_types'][ $slug ] ?? 0 );
					?>
								<div class="sp-kb-source-row" data-sp-kb-source="<?php echo esc_attr( $slug ); ?>">
									<div class="sp-kb-source-row__body">
										<strong><?php echo esc_html( (string) $type['label'] ); ?></strong>
										<span><bdi>
					<?php
					echo esc_html( self::counts( $type, $indexed ) );
					?>
										</bdi></span>
									</div>
									<span class="sp-kb-source-row__state <?php echo esc_attr( $auto_index ? 'is-on' : 'is-manual' ); ?>">
					<bdi><?php echo esc_html( $auto_index ? __( 'Auto-sync on publish', 'whitestudio-ai-site-assistant' ) : __( 'Manual sync', 'whitestudio-ai-site-assistant' ) ); ?></bdi>
									</span>
									<button type="button" class="sp-kb-source-row__action" data-sp-kb-open-picker="<?php echo esc_attr( $slug ); ?>" <?php disabled( ! $configured ); ?>><bdi><?php esc_html_e( 'Index', 'whitestudio-ai-site-assistant' ); ?></bdi></button>
								</div>
				<?php endforeach; ?>
				<?php if ( empty( $type_options ) ) : ?>
								<p class="sp-kb-card__empty"><?php esc_html_e( 'No sources are available yet.', 'whitestudio-ai-site-assistant' ); ?></p>
			<?php endif; ?>
						</section>
					</div>
			<?php endif; ?>

					<?php // Unanswered questions and saved answers also show before anything is indexed: a visitor can ask then, and a saved answer needs no index. ?>
					<section id="sp-kb-gaps" class="sp-kb-gaps" data-sp-kb-gaps hidden>
						<div class="sp-kb-gaps__head">
							<div>
								<div class="sp-kb-gaps__title-row">
									<h2 class="sp-kb-card__title"><?php esc_html_e( 'Questions your site could not answer', 'whitestudio-ai-site-assistant' ); ?></h2>
									<span id="sp-kb-gaps-count" class="sp-kb-gaps__count">0</span>
								</div>
								<p><?php esc_html_e( 'Give a question a saved answer the assistant uses when it is asked again, or write a page about it in Content Studio. Dismiss a question once it is covered.', 'whitestudio-ai-site-assistant' ); ?></p>
							</div>
							<div class="sp-kb-gaps__tools">
								<div class="sp-kb-window" role="group" aria-label="<?php esc_attr_e( 'When the question was last asked', 'whitestudio-ai-site-assistant' ); ?>">
									<button type="button" class="sp-kb-window__btn is-on" data-sp-kb-gaps-window="all" aria-pressed="true"><?php esc_html_e( 'All time', 'whitestudio-ai-site-assistant' ); ?></button>
									<button type="button" class="sp-kb-window__btn" data-sp-kb-gaps-window="7d" aria-pressed="false"><?php esc_html_e( 'Last 7 days', 'whitestudio-ai-site-assistant' ); ?></button>
								</div>
								<button type="button" id="sp-kb-gaps-clear" class="sp-btn sp-btn--ghost sp-btn--xs"><?php esc_html_e( 'Clear all', 'whitestudio-ai-site-assistant' ); ?></button>
							</div>
						</div>
						<div id="sp-kb-gaps-list" class="sp-kb-gaps__list"></div>
						<p id="sp-kb-gaps-empty" class="sp-kb-card__empty" hidden><?php esc_html_e( 'No unanswered questions have been recorded yet. When a visitor asks something your content does not cover, it appears here.', 'whitestudio-ai-site-assistant' ); ?></p>
					</section>

					<section class="sp-kb-gaps sp-kb-answers" data-sp-kb-answers aria-labelledby="sp-kb-answers-title">
						<div class="sp-kb-gaps__head">
							<div>
								<div class="sp-kb-gaps__title-row">
									<h2 class="sp-kb-card__title" id="sp-kb-answers-title" tabindex="-1"><?php esc_html_e( 'Saved answers', 'whitestudio-ai-site-assistant' ); ?></h2>
									<span class="sp-kb-gaps__count" data-sp-kb-answers-count hidden>0</span>
								</div>
								<p><?php esc_html_e( 'When a visitor asks one of these questions, the assistant replies with your text and makes no AI request. Case, spacing and punctuation are ignored, but a question worded differently is not matched.', 'whitestudio-ai-site-assistant' ); ?></p>
							</div>
							<button type="button" class="sp-btn sp-btn--ghost sp-btn--xs" data-sp-kb-answer-add aria-expanded="false"><?php esc_html_e( 'Add an answer', 'whitestudio-ai-site-assistant' ); ?></button>
						</div>
						<div class="sp-kb-answers__new" data-sp-kb-answer-new hidden></div>
						<div class="sp-kb-gaps__list" data-sp-kb-answers-list></div>
						<p class="sp-kb-card__empty" data-sp-kb-answers-empty hidden><?php esc_html_e( 'No saved answers yet. Answer a question above, or add one for something visitors often ask.', 'whitestudio-ai-site-assistant' ); ?></p>
						<p class="sp-kb-card__empty sp-kb-answers__error" data-sp-kb-answers-error role="alert" hidden><?php esc_html_e( 'Saved answers could not be loaded. Reload the page to try again.', 'whitestudio-ai-site-assistant' ); ?></p>
					</section>
				</section>
		<?php endif; ?>

		<?php if ( 'collections' === $tab ) : ?>
					<section class="sp-kb-panel" data-sp-kb-collections>
						<header class="sp-kb-panel__head">
							<div>
								<h2><?php esc_html_e( 'Collections', 'whitestudio-ai-site-assistant' ); ?></h2>
								<p><?php esc_html_e( 'Groups of content the AI is allowed to read.', 'whitestudio-ai-site-assistant' ); ?></p>
							</div>
							<span class="sp-kb-panel__note"><?php esc_html_e( 'Derived from the index', 'whitestudio-ai-site-assistant' ); ?></span>
						</header>
			<?php foreach ( $type_options as $type ) : ?>
				<?php
				$slug    = (string) $type['slug'];
				$indexed = (int) ( $stats['post_types'][ $slug ] ?? 0 );
				?>
						<div class="sp-kb-collection-row" data-sp-kb-collection="<?php echo esc_attr( $slug ); ?>">
							<span class="sp-kb-collection-row__marker" aria-hidden="true"></span>
							<div class="sp-kb-collection-row__body">
								<strong><?php echo esc_html( (string) $type['label'] ); ?></strong>
								<span>
				<?php
				echo esc_html( self::counts( $type, $indexed ) );
				?>
								</span>
							</div>
							<span class="sp-kb-collection-row__state <?php echo esc_attr( $indexed > 0 ? 'is-indexed' : 'is-empty' ); ?>">
				<?php echo esc_html( $indexed > 0 ? __( 'Indexed', 'whitestudio-ai-site-assistant' ) : __( 'Not read yet', 'whitestudio-ai-site-assistant' ) ); ?>
							</span>
							<span class="sp-kb-collection-row__note"><?php esc_html_e( 'Managed by index scope', 'whitestudio-ai-site-assistant' ); ?></span>
						</div>
			<?php endforeach; ?>
			<?php if ( empty( $type_options ) ) : ?>
						<div class="sp-kb-panel__empty"><?php esc_html_e( 'No readable collections are available yet.', 'whitestudio-ai-site-assistant' ); ?></div>
			<?php endif; ?>
					</section>
		<?php endif; ?>

		<?php if ( 'sources' === $tab ) : ?>
					<section class="sp-kb-panel sp-kb-panel--sources" data-sp-kb-sync-sources>
						<header class="sp-kb-panel__head">
							<div>
								<h2><?php esc_html_e( 'Sync sources', 'whitestudio-ai-site-assistant' ); ?></h2>
								<p><?php esc_html_e( 'Where content comes from, and how it is re-read.', 'whitestudio-ai-site-assistant' ); ?></p>
							</div>
						</header>
			<?php foreach ( $type_options as $type ) : ?>
				<?php
				$slug    = (string) $type['slug'];
				$indexed = (int) ( $stats['post_types'][ $slug ] ?? 0 );
				?>
						<div class="sp-kb-source-row" data-sp-kb-source="<?php echo esc_attr( $slug ); ?>">
							<div class="sp-kb-source-row__body">
								<strong><?php echo esc_html( (string) $type['label'] ); ?></strong>
								<span><bdi>
				<?php
				echo esc_html( self::counts( $type, $indexed ) );
				?>
								</bdi></span>
							</div>
							<span class="sp-kb-source-row__state <?php echo esc_attr( $auto_index ? 'is-on' : 'is-manual' ); ?>">
				<bdi><?php echo esc_html( $auto_index ? __( 'Auto-sync on publish', 'whitestudio-ai-site-assistant' ) : __( 'Manual sync', 'whitestudio-ai-site-assistant' ) ); ?></bdi>
							</span>
							<button type="button" class="sp-kb-source-row__action" data-sp-kb-open-picker="<?php echo esc_attr( $slug ); ?>" <?php disabled( ! $configured ); ?>><bdi><?php esc_html_e( 'Index', 'whitestudio-ai-site-assistant' ); ?></bdi></button>
						</div>
			<?php endforeach; ?>
			<?php if ( empty( $type_options ) ) : ?>
						<div class="sp-kb-panel__empty"><?php esc_html_e( 'No sources are available yet.', 'whitestudio-ai-site-assistant' ); ?></div>
			<?php endif; ?>
						<p class="sp-kb-panel__foot"><?php esc_html_e( 'The WordPress post types listed above are the sources the assistant reads.', 'whitestudio-ai-site-assistant' ); ?></p>
					</section>
		<?php endif; ?>

		<?php if ( 'ask' === $tab ) : ?>
					<div class="sp-card sp-card--24" style="margin-bottom:16px">
						<h2 class="sp-h2 sp-h2--md"><?php esc_html_e( 'Ask your knowledge base', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-sub"><?php esc_html_e( 'Use the internal chat console to test how AI Site Assistant answers from indexed site knowledge.', 'whitestudio-ai-site-assistant' ); ?></p>
						<a class="sp-btn sp-btn--r8" href="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG_CHAT ) ); ?>"><?php esc_html_e( 'Open admin chat console', 'whitestudio-ai-site-assistant' ); ?></a>
					</div>
		<?php endif; ?>

		<?php if ( 'entries' === $tab ) : ?>
				<p class="sp-mb16"><a data-sp-kb-back href="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG_KB ) ); ?>"><?php esc_html_e( 'Back to Site Knowledge', 'whitestudio-ai-site-assistant' ); ?></a></p>
				<div id="sp-kb-gaps" class="sp-card sp-card--24" hidden style="margin-bottom:16px">
					<div class="sp-card__split">
						<h2 class="sp-h2 sp-h2--md sp-mb0" style="display:flex;align-items:center;gap:9px">
			<?php echo wp_kses( Ui::icon( 'warning', 18, '#d97706', 1.8 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
							<span><?php esc_html_e( 'Questions Without Answers', 'whitestudio-ai-site-assistant' ); ?></span>
							<span id="sp-kb-gaps-count" class="sp-pill sp-pill--warn">0</span>
						</h2>
						<button type="button" id="sp-kb-gaps-clear" class="sp-btn sp-btn--ghost sp-btn--xs"><?php esc_html_e( 'Clear all', 'whitestudio-ai-site-assistant' ); ?></button>
					</div>
					<p class="sp-sub sp-sub--sm"><?php esc_html_e( 'These are questions visitors asked that your content does not answer yet. Write or index a page covering them to improve future answers.', 'whitestudio-ai-site-assistant' ); ?></p>
					<div id="sp-kb-gaps-list" class="sp-stack sp-stack--sm"></div>
				</div>

				<div class="sp-card sp-card--bare sp-card--flat">
					<div class="sp-filters">
						<input type="search" id="sp-kb-search" class="sp-input sp-input--filter sp-input--grow" placeholder="<?php esc_attr_e( 'Search indexed content', 'whitestudio-ai-site-assistant' ); ?>" aria-label="<?php esc_attr_e( 'Search indexed content', 'whitestudio-ai-site-assistant' ); ?>" />
						<select id="sp-kb-type-filter" class="sp-select sp-input--filter" style="width:auto" aria-label="<?php esc_attr_e( 'Filter by type', 'whitestudio-ai-site-assistant' ); ?>">
							<option value=""><?php esc_html_e( 'All types', 'whitestudio-ai-site-assistant' ); ?></option>
			<?php foreach ( (array) $stats['post_types'] as $type => $count ) : ?>
								<option value="<?php echo esc_attr( (string) $type ); ?>"><?php echo esc_html( $type_labels[ $type ] . ' (' . $count . ')' ); ?></option>
			<?php endforeach; ?>
						</select>
			<?php if ( ! empty( $stats['content_types'] ) ) : ?>
							<select id="sp-kb-ctype-filter" class="sp-select sp-input--filter" style="width:auto" aria-label="<?php esc_attr_e( 'Filter by category', 'whitestudio-ai-site-assistant' ); ?>">
								<option value=""><?php esc_html_e( 'All categories', 'whitestudio-ai-site-assistant' ); ?></option>
				<?php foreach ( (array) $stats['content_types'] as $ctype => $count ) : ?>
									<option value="<?php echo esc_attr( (string) $ctype ); ?>"><?php echo esc_html( ( $ct_labels[ $ctype ] ?? ucfirst( (string) $ctype ) ) . ' (' . $count . ')' ); ?></option>
				<?php endforeach; ?>
							</select>
		<?php endif; ?>
					</div>

					<div class="sp-tr sp-tr--head" style="--sp-cols:<?php echo esc_attr( self::COLS ); ?>">
						<span><?php esc_html_e( 'Title', 'whitestudio-ai-site-assistant' ); ?></span>
						<span><?php esc_html_e( 'Type', 'whitestudio-ai-site-assistant' ); ?></span>
						<span><?php esc_html_e( 'Category', 'whitestudio-ai-site-assistant' ); ?></span>
						<span><?php esc_html_e( 'Status', 'whitestudio-ai-site-assistant' ); ?></span>
						<span><?php esc_html_e( 'Last read', 'whitestudio-ai-site-assistant' ); ?></span>
						<span class="sp-sr"><?php esc_html_e( 'Actions', 'whitestudio-ai-site-assistant' ); ?></span>
					</div>
					<div id="sp-kb-rows" data-cols="<?php echo esc_attr( self::COLS ); ?>">
						<div class="sp-empty"><?php esc_html_e( 'Loading…', 'whitestudio-ai-site-assistant' ); ?></div>
					</div>
					<div id="sp-kb-pagination" class="sp-row-wrap sp-kb-pagination"></div>
				</div>
				<section class="sp-kb-danger" data-sp-kb-danger aria-labelledby="sp-kb-danger-title">
					<div class="sp-kb-danger__body">
						<h2 class="sp-kb-danger__title" id="sp-kb-danger-title"><?php esc_html_e( 'Start over', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p><?php esc_html_e( 'Clears everything AI Site Assistant has read, then reads it again. Your posts and pages are not touched.', 'whitestudio-ai-site-assistant' ); ?></p>
					</div>
					<button type="button" id="sp-kb-reindex" class="sp-btn sp-kb-danger__btn" <?php disabled( ! $configured ); ?>><?php esc_html_e( 'Clear and re-index', 'whitestudio-ai-site-assistant' ); ?></button>
				</section>
		<?php endif; ?>

		</div>
			</section>

				<!-- Pre-index picker, outside the animated screen so that it covers the whole window. -->
				<div id="sp-kb-modal" class="sp-modal" hidden>
					<div class="sp-modal__dialog sp-modal__dialog--lg" role="dialog" aria-modal="true" aria-labelledby="sp-kb-modal-title">
						<h2 class="sp-modal__title" id="sp-kb-modal-title"><?php esc_html_e( 'What should AI Site Assistant index?', 'whitestudio-ai-site-assistant' ); ?></h2>
						<p class="sp-modal__text"><?php esc_html_e( 'Choose which content to read and learn from. You can re-run this any time.', 'whitestudio-ai-site-assistant' ); ?></p>

						<div style="max-height:46vh;overflow-y:auto;margin-bottom:16px">
							<div class="sp-h3" style="font-size:13px"><?php esc_html_e( 'Content types', 'whitestudio-ai-site-assistant' ); ?></div>
							<div class="sp-tiles sp-tiles--250" style="margin:8px 0 18px">
								<?php foreach ( $type_options as $type ) : ?>
									<label class="sp-check sp-check--card">
										<input type="checkbox" class="sp-kb-type-opt" value="<?php echo esc_attr( (string) $type['slug'] ); ?>" checked />
										<span class="sp-check__body" style="flex:1"><?php echo esc_html( (string) $type['label'] ); ?></span>
										<span class="sp-tag"><?php echo esc_html( (string) $type['count'] ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>

			<?php if ( ! empty( $categories ) ) : ?>
								<div class="sp-h3" style="font-size:13px"><?php esc_html_e( 'Post categories', 'whitestudio-ai-site-assistant' ); ?></div>
								<label class="sp-check" style="margin:8px 0">
									<input type="checkbox" id="sp-kb-cat-all" checked />
									<span><?php esc_html_e( 'All categories', 'whitestudio-ai-site-assistant' ); ?></span>
								</label>
								<div class="sp-tiles sp-tiles--250" id="sp-kb-cat-list" hidden>
				<?php foreach ( $categories as $cat ) : ?>
										<label class="sp-check sp-check--card">
											<input type="checkbox" class="sp-kb-cat-opt" value="<?php echo esc_attr( (string) $cat->term_id ); ?>" />
											<span class="sp-check__body" style="flex:1"><?php echo esc_html( $cat->name ); ?></span>
											<span class="sp-tag"><?php echo esc_html( (string) $cat->count ); ?></span>
										</label>
				<?php endforeach; ?>
								</div>
			<?php endif; ?>
						</div>

						<p id="sp-kb-modal-error" class="sp-status-text is-err sp-mb16" role="alert" hidden></p>
						<div class="sp-modal__foot">
							<button type="button" class="sp-btn sp-btn--ghost" data-close="1"><?php esc_html_e( 'Cancel', 'whitestudio-ai-site-assistant' ); ?></button>
							<button type="button" id="sp-kb-modal-start" class="sp-btn"><?php esc_html_e( 'Start Indexing', 'whitestudio-ai-site-assistant' ); ?></button>
						</div>
					</div>
				</div>
		<?php Ui::overlays(); ?>
		</div>
		<?php
		Ui::json_script( 'sp-kb-ctype-labels', $ct_labels );
		Ui::json_script( 'sp-kb-type-labels', $type_labels );
		Ui::json_script(
			'sp-kb-i18n',
			array(
				'indexed'        => __( 'Indexed', 'whitestudio-ai-site-assistant' ),
				'pending'        => __( 'Pending', 'whitestudio-ai-site-assistant' ),
				'loading'        => __( 'Loading…', 'whitestudio-ai-site-assistant' ),
				'empty'          => __( 'No indexed content yet.', 'whitestudio-ai-site-assistant' ),
				'emptyHint'      => __( 'Use “Re-index everything” above to build your knowledge base.', 'whitestudio-ai-site-assistant' ),
				'noMatch'        => __( 'No indexed item matches your search or filter.', 'whitestudio-ai-site-assistant' ),
				'loadFailed'     => __( 'Failed to load data.', 'whitestudio-ai-site-assistant' ),
				'readingIndex'   => __( 'Reading the index…', 'whitestudio-ai-site-assistant' ),
				'listFailed'     => __( 'The list could not be loaded', 'whitestudio-ai-site-assistant' ),
				'listFailedBody' => __( 'The request to your site failed. Nothing was removed from the index.', 'whitestudio-ai-site-assistant' ),
				'tryAgain'       => __( 'Try again', 'whitestudio-ai-site-assistant' ),
				'remove'         => __( 'Remove from knowledge base', 'whitestudio-ai-site-assistant' ),
				'confirmOne'     => __( 'Remove this item from the knowledge base?', 'whitestudio-ai-site-assistant' ),
				'removeBody'     => __( 'The page stays on your site. AI Site Assistant stops using it in answers until it is read again.', 'whitestudio-ai-site-assistant' ),
				'removeCta'      => __( 'Remove from index', 'whitestudio-ai-site-assistant' ),
				'removeShort'    => __( 'Remove', 'whitestudio-ai-site-assistant' ),
				/* translators: %s: title of the indexed item. */
				'removeNamed'    => __( 'Remove “%s” from the index', 'whitestudio-ai-site-assistant' ),
				'previousPage'   => __( 'Previous page', 'whitestudio-ai-site-assistant' ),
				'nextPage'       => __( 'Next page', 'whitestudio-ai-site-assistant' ),
				'reindexBody'    => __( 'Everything read so far is cleared and read again from scratch. Answers may say they do not know until reading finishes. Your content is not touched.', 'whitestudio-ai-site-assistant' ),
				'reindexCta'     => __( 'Clear and re-index', 'whitestudio-ai-site-assistant' ),
				'gapsBody'       => __( 'The list of questions your site could not answer is emptied. New questions are recorded again as visitors ask them.', 'whitestudio-ai-site-assistant' ),
				'gapsCta'        => __( 'Clear the list', 'whitestudio-ai-site-assistant' ),
				'confirmAll'     => __( 'This will clear all indexed data and re-index everything. Continue?', 'whitestudio-ai-site-assistant' ),
				'confirmGaps'    => __( 'Clear all logged questions?', 'whitestudio-ai-site-assistant' ),
				'pickOneType'    => __( 'Please select at least one content type to index.', 'whitestudio-ai-site-assistant' ),
				/* translators: 1: current page number, 2: total number of pages. */
				'page'           => __( 'Page %1$d of %2$d', 'whitestudio-ai-site-assistant' ),
				'reading'        => __( 'Reading your content…', 'whitestudio-ai-site-assistant' ),
				'analysing'      => __( 'Analysing the text…', 'whitestudio-ai-site-assistant' ),
				'summarising'    => __( 'Summarising key points…', 'whitestudio-ai-site-assistant' ),
				'keywords'       => __( 'Extracting keywords…', 'whitestudio-ai-site-assistant' ),
				'organising'     => __( 'Organising information…', 'whitestudio-ai-site-assistant' ),
				'done'           => __( 'Indexing complete. Your knowledge base is ready.', 'whitestudio-ai-site-assistant' ),
				'doneWithErrors' => __( 'The indexing pass finished, but some items could not be read. Review the messages above before leaving this page.', 'whitestudio-ai-site-assistant' ),
				'failed'         => __( 'Indexing failed.', 'whitestudio-ai-site-assistant' ),
				'paused'         => __( 'Indexing paused.', 'whitestudio-ai-site-assistant' ),
				'resuming'       => __( 'Resuming the indexing pass…', 'whitestudio-ai-site-assistant' ),
				'dismiss'        => __( 'Dismiss', 'whitestudio-ai-site-assistant' ),
				'writeIt'        => __( 'Write it', 'whitestudio-ai-site-assistant' ),
				'openDraft'      => __( 'Open draft', 'whitestudio-ai-site-assistant' ),
				'draftReady'     => __( 'Draft ready', 'whitestudio-ai-site-assistant' ),
				'answerIt'       => __( 'Answer it', 'whitestudio-ai-site-assistant' ),
				'gapsEmpty7d'    => __( 'No unanswered questions were asked in the last 7 days.', 'whitestudio-ai-site-assistant' ),
				'answerQuestion' => __( 'Question visitors ask', 'whitestudio-ai-site-assistant' ),
				'answerLabel'    => __( 'Answer visitors get', 'whitestudio-ai-site-assistant' ),
				'answerHint'     => __( 'Up to 2,000 characters. The assistant sends your text unchanged when this question is asked again. Simple formatting such as **bold** or a list with - is shown as bold text or a list.', 'whitestudio-ai-site-assistant' ),
				'answerSave'     => __( 'Save answer', 'whitestudio-ai-site-assistant' ),
				'cancel'         => __( 'Cancel', 'whitestudio-ai-site-assistant' ),
				'saving'         => __( 'Saving…', 'whitestudio-ai-site-assistant' ),
				'answerNeedText' => __( 'Write the answer first.', 'whitestudio-ai-site-assistant' ),
				'answerNeedAsk'  => __( 'Enter the question first.', 'whitestudio-ai-site-assistant' ),
				'answerFailed'   => __( 'Could not save the answer. Please try again.', 'whitestudio-ai-site-assistant' ),
				'answerSavedGap' => __( 'Answer saved. The question moved to Saved answers.', 'whitestudio-ai-site-assistant' ),
				'replaceTitle'   => __( 'Replace the saved answer?', 'whitestudio-ai-site-assistant' ),
				/* translators: %s: the saved answer visitors get now. */
				'replaceBody'    => __( 'This question already has a saved answer: “%s” Your new text takes its place, and the old text cannot be restored.', 'whitestudio-ai-site-assistant' ),
				'replaceCta'     => __( 'Replace answer', 'whitestudio-ai-site-assistant' ),
				'answerSaved'    => __( 'Answer saved.', 'whitestudio-ai-site-assistant' ),
				'edit'           => __( 'Edit', 'whitestudio-ai-site-assistant' ),
				'delete'         => __( 'Delete', 'whitestudio-ai-site-assistant' ),
				'deleteTitle'    => __( 'Delete this saved answer?', 'whitestudio-ai-site-assistant' ),
				'deleteBody'     => __( 'The assistant goes back to answering this question from your site content. You can save a new answer at any time.', 'whitestudio-ai-site-assistant' ),
				'deleteCta'      => __( 'Delete answer', 'whitestudio-ai-site-assistant' ),
				'deleted'        => __( 'Saved answer deleted.', 'whitestudio-ai-site-assistant' ),
				'deleteFailed'   => __( 'Could not delete the saved answer. Please try again.', 'whitestudio-ai-site-assistant' ),
				'dismissFailed'  => __( 'Could not remove this from the list. Please try again.', 'whitestudio-ai-site-assistant' ),
				'usedNever'      => __( 'Not used yet', 'whitestudio-ai-site-assistant' ),
				/* translators: %s: how many times a saved answer was sent. */
				'usedOne'        => _n( 'Used %s time', 'Used %s times', 1, 'whitestudio-ai-site-assistant' ),
				/* translators: %s: how many times a saved answer was sent. */
				'usedMany'       => _n( 'Used %s time', 'Used %s times', 2, 'whitestudio-ai-site-assistant' ),
			)
		);
	}

	/**
	 * Render the only progress surface backed by the current batch API.
	 *
	 * The batch remains browser-session work: only the current tab retains its
	 * cursor. A token-cap pause can be resumed in that tab after the cap changes;
	 * there is no persistent job or cross-session retry state.
	 */
	private function render_session_progress(): void {
		?>
		<section id="sp-kb-progress" class="sp-kb-session" data-sp-kb-session hidden aria-live="polite">
			<div class="sp-kb-session__head">
				<div>
					<strong id="sp-kb-progress-text"><?php esc_html_e( 'Preparing the indexing pass…', 'whitestudio-ai-site-assistant' ); ?></strong>
					<span><?php esc_html_e( 'This pass continues only while this browser tab stays open. If your monthly token budget (set in Usage & Cost) pauses it, raise or reset the budget there, then resume here.', 'whitestudio-ai-site-assistant' ); ?></span>
				</div>
				<span id="sp-kb-progress-percent" class="sp-kb-session__percent">0%</span>
			</div>
			<div class="sp-kb-session__track" aria-hidden="true"><span id="sp-kb-progress-bar" class="sp-kb-session__fill" style="width:0%"></span></div>
			<div id="sp-kb-progress-log" class="sp-kb-session__log"></div>
			<div class="sp-kb-session__actions">
				<button type="button" id="sp-kb-resume" class="sp-btn sp-btn--ghost" data-sp-kb-resume hidden disabled><?php esc_html_e( 'Resume indexing', 'whitestudio-ai-site-assistant' ); ?></button>
			</div>
		</section>
		<?php
	}

	/**
	 * Sub-tab definitions for the header bar (mockup order, G-20 + G-04).
	 *
	 * @return array<int, array{id:string,label:string,url:string,active:bool}>
	 */
	private function subtabs( string $current ): array {
		$base  = admin_url( 'admin.php?page=' . AdminMenu::SLUG_KB );
		$items = array(
			'overview'    => __( 'Overview', 'whitestudio-ai-site-assistant' ),
			'collections' => __( 'Collections', 'whitestudio-ai-site-assistant' ),
			'sources'     => __( 'Sync Sources', 'whitestudio-ai-site-assistant' ),
		);
		$tabs  = array();
		foreach ( $items as $key => $label ) {
			$tabs[] = array(
				'id'     => $key,
				'label'  => $label,
				'url'    => add_query_arg( 'tab', $key, $base ),
				'active' => $current === $key,
			);
		}
		return $tabs;
	}

	/**
	 * Friendly, translatable labels for the automatic content-type slugs.
	 *
	 * @return array<string, string>
	 */
	private static function content_type_labels(): array {
		return array(
			'tutorial' => __( 'Tutorial / Guide', 'whitestudio-ai-site-assistant' ),
			'product'  => __( 'Product', 'whitestudio-ai-site-assistant' ),
			'service'  => __( 'Service', 'whitestudio-ai-site-assistant' ),
			'article'  => __( 'Article', 'whitestudio-ai-site-assistant' ),
			'page'     => __( 'Page', 'whitestudio-ai-site-assistant' ),
			'faq'      => __( 'FAQ', 'whitestudio-ai-site-assistant' ),
			'news'     => __( 'News', 'whitestudio-ai-site-assistant' ),
			'other'    => __( 'Other', 'whitestudio-ai-site-assistant' ),
		);
	}
}
