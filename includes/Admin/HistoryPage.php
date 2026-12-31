<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Content\ContentStudioReadModel;

/**
 * Canonical Content Studio History surface.
 *
 * This is intentionally separate from Activity Log. It shows only durable
 * WordPress output actually created by Content Studio, never proposals or
 * operational events from other AI Site Assistant products.
 */
final class HistoryPage {

	public const PER_PAGE = 50;

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$model       = new ContentStudioReadModel();
		$total_pages = $model->history_pages( self::PER_PAGE );
		$paged       = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list pagination.
		$paged       = min( $paged, max( 1, $total_pages ) );
		$rows        = $model->history( self::PER_PAGE, $paged );
		$pagination  = $total_pages > 1
			? paginate_links(
				array(
					'base'      => add_query_arg( 'paged', '%#%', ContentStudioNavigation::url( ContentStudioNavigation::TAB_HISTORY ) ),
					'format'    => '',
					'current'   => $paged,
					'total'     => $total_pages,
					'prev_text' => __( 'Previous', 'whitestudio-ai-site-assistant' ),
					'next_text' => __( 'Next', 'whitestudio-ai-site-assistant' ),
				)
			)
			: '';

		Ui::grad_defs();
		?>
		<div class="wrap sp-app sp-app--narrow" data-sp-content-studio data-sp-content-tab="history">
			<section class="sp-screen" data-sp-history>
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
						'subtabs' => ContentStudioNavigation::subtabs( ContentStudioNavigation::TAB_HISTORY ),
					)
				);
				?>
				<div class="sp-pagebody">
					<section class="sp-card sp-content-history" data-content-history aria-labelledby="wsaisa-content-history-title">
						<div class="sp-content-history__head">
							<div class="sp-content-history__heading">
								<h2 id="wsaisa-content-history-title"><?php esc_html_e( 'History', 'whitestudio-ai-site-assistant' ); ?></h2>
								<p><?php esc_html_e( 'Recent saved output and its WordPress destination', 'whitestudio-ai-site-assistant' ); ?></p>
							</div>
							<a class="sp-btn sp-btn--plain sp-content-history__export" href="<?php echo esc_url( ContentStudioHistoryExport::url() ); ?>">
								<?php esc_html_e( 'Export CSV', 'whitestudio-ai-site-assistant' ); ?>
							</a>
						</div>
						<div class="sp-content-history__rows">
							<?php if ( array() === $rows ) : ?>
								<div class="sp-content-history__empty" data-content-history-empty>
									<strong><?php esc_html_e( 'Nothing written yet', 'whitestudio-ai-site-assistant' ); ?></strong>
									<p><?php esc_html_e( 'Content Studio drafts appear here after you explicitly create them.', 'whitestudio-ai-site-assistant' ); ?></p>
								</div>
							<?php else : ?>
								<?php foreach ( $rows as $row ) : ?>
									<?php
									$edit_url          = (string) $row['edit_url'];
									$destination_label = sprintf(
										/* translators: %s: WordPress content type. */
										__( 'Open %s in WordPress', 'whitestudio-ai-site-assistant' ),
										(string) $row['kind']
									);
									?>
									<article class="sp-content-history__row" data-content-history-row>
										<time class="sp-content-history__when" datetime="<?php echo esc_attr( (string) $row['created_at_iso'] ); ?>">
											<?php echo esc_html( (string) $row['when'] ); ?>
										</time>
										<div class="sp-content-history__body">
											<?php if ( '' !== $edit_url ) : ?>
												<a class="sp-content-history__title" href="<?php echo esc_url( $edit_url ); ?>" aria-label="<?php echo esc_attr( $destination_label ); ?>">
													<?php echo esc_html( (string) $row['title'] ); ?>
												</a>
											<?php else : ?>
												<span class="sp-content-history__title"><?php echo esc_html( (string) $row['title'] ); ?></span>
											<?php endif; ?>
										</div>
										<div class="sp-content-history__state">
											<span class="sp-content-history__destination"><?php echo esc_html( (string) $row['kind'] ); ?></span>
											<?php echo wp_kses( Ui::pill( (string) $row['state'], (string) $row['tone'], false, 'sp-pill--sm' ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
										</div>
									</article>
								<?php endforeach; ?>
							<?php endif; ?>
						</div>
					</section>
					<?php if ( is_string( $pagination ) && '' !== $pagination ) : ?>
						<nav class="sp-native-forms__pages" data-content-history-pages aria-label="<?php esc_attr_e( 'History', 'whitestudio-ai-site-assistant' ); ?>">
							<?php echo wp_kses_post( $pagination ); ?>
						</nav>
					<?php endif; ?>
				</div>
			</section>
			<?php Ui::overlays(); ?>
		</div>
		<?php
	}
}
