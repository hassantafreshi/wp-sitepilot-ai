<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\NativeFormConnector;
use WSAISA\Core\Settings;

/**
 * "Your forms": the simple forms made with Form Studio (native connector).
 *
 * Submissions are emailed and never stored, so the delivery address and its
 * test live on the same screen as the list.
 */
final class NativeFormsPage {

	/** Forms shown per page of the list. */
	public const PER_PAGE = 50;

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$paged       = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list pagination.
		$args        = array(
			'post_type'           => NativeFormConnector::POST_TYPE,
			'post_status'         => array( 'publish', 'draft', 'private', 'pending', 'future' ),
			'posts_per_page'      => self::PER_PAGE,
			'paged'               => $paged,
			// The ID settles ties; without it a form could be missing from every page of the list.
			'orderby'             => array(
				'modified' => 'DESC',
				'ID'       => 'DESC',
			),
			'ignore_sticky_posts' => true,
		);
		$query       = new \WP_Query( $args );
		$forms       = $query->posts;
		$total_pages = (int) $query->max_num_pages;
		if ( array() === $forms && $paged > 1 ) {
			// A stale page number past the end. WP_Query reports no totals for an
			// empty page, so count from the first page, then show the last real one.
			$query       = new \WP_Query( array_merge( $args, array( 'paged' => 1 ) ) );
			$total_pages = (int) $query->max_num_pages;
			$paged       = max( 1, $total_pages );
			if ( $paged > 1 ) {
				$query = new \WP_Query( array_merge( $args, array( 'paged' => $paged ) ) );
			}
			$forms = $query->posts;
		}
		$pagination = $total_pages > 1
			? paginate_links(
				array(
					'base'      => add_query_arg( 'paged', '%#%', admin_url( 'admin.php?page=' . AdminMenu::SLUG_FORMS ) ),
					'format'    => '',
					'current'   => $paged,
					'total'     => $total_pages,
					'prev_text' => __( 'Previous', 'whitestudio-ai-site-assistant' ),
					'next_text' => __( 'Next', 'whitestudio-ai-site-assistant' ),
				)
			)
			: '';

		$recipient    = Settings::form_notification_email();
		$settings_url = admin_url( 'admin.php?page=' . AdminMenu::SLUG_SETTINGS );

		Ui::grad_defs();
		?>
		<div class="wrap sp-app" data-sp-native-forms>
			<section class="sp-screen">
				<?php
				Ui::page_header(
					__( 'Your forms', 'whitestudio-ai-site-assistant' ),
					__( 'Forms made with Form Studio. Submissions are emailed to you and never stored here.', 'whitestudio-ai-site-assistant' ),
					array(
						'chip'   => ConnectionChip::derive(),
						'action' => array(
							'label' => __( 'Create a form', 'whitestudio-ai-site-assistant' ),
							'url'   => ContentStudioNavigation::forms_url(),
						),
					)
				);
				?>
				<div class="sp-pagebody sp-native-forms">

					<?php if ( '' === $recipient ) : ?>
						<div class="sp-native-forms__notice" data-sp-form-delivery-missing>
							<span class="sp-native-forms__icon sp-native-forms__icon--warn" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'triangle', 17, 'currentColor', 2.1 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
							<div class="sp-native-forms__notice-body">
								<strong><?php esc_html_e( 'No one receives submissions yet', 'whitestudio-ai-site-assistant' ); ?></strong>
								<span><?php esc_html_e( 'Forms are not stored here, so set an email address before you publish a form.', 'whitestudio-ai-site-assistant' ); ?></span>
							</div>
							<a class="sp-btn sp-btn--ghost sp-native-forms__notice-action" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Set email', 'whitestudio-ai-site-assistant' ); ?></a>
						</div>
					<?php else : ?>
						<div class="sp-native-forms__delivery" data-sp-form-delivery>
							<span class="sp-native-forms__icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'mail', 16, 'currentColor', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
							<div class="sp-native-forms__delivery-body">
								<strong>
									<?php
									printf(
										/* translators: %s: the email address that receives form submissions. */
										esc_html__( 'Submissions email to %s', 'whitestudio-ai-site-assistant' ),
										'<bdi class="sp-native-forms__email">' . esc_html( $recipient ) . '</bdi>'
									);
									?>
								</strong>
								<span><?php esc_html_e( 'Only completed entries are sent. They are not saved in WordPress.', 'whitestudio-ai-site-assistant' ); ?></span>
								<span class="sp-native-forms__status" data-sp-form-delivery-status role="status" aria-live="polite"></span>
							</div>
							<button type="button" class="sp-btn sp-btn--ghost sp-native-forms__test" data-sp-form-delivery-test><?php esc_html_e( 'Send a test email', 'whitestudio-ai-site-assistant' ); ?></button>
							<a class="sp-native-forms__change" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Change', 'whitestudio-ai-site-assistant' ); ?></a>
						</div>
					<?php endif; ?>

					<?php if ( array() === $forms ) : ?>
						<div class="sp-native-forms__empty" data-sp-native-forms-empty>
							<span class="sp-native-forms__empty-icon" aria-hidden="true"><?php echo wp_kses( Ui::icon( 'form-lines', 22, 'currentColor', 1.9 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
							<h2><?php esc_html_e( 'No forms yet', 'whitestudio-ai-site-assistant' ); ?></h2>
							<p><?php esc_html_e( 'Describe a form in one sentence. You review every field before anything is created.', 'whitestudio-ai-site-assistant' ); ?></p>
							<a class="sp-btn" href="<?php echo esc_url( ContentStudioNavigation::forms_url() ); ?>"><?php esc_html_e( 'Describe your first form', 'whitestudio-ai-site-assistant' ); ?></a>
						</div>
					<?php else : ?>
						<div class="sp-native-forms__table" role="table" aria-label="<?php esc_attr_e( 'Your forms', 'whitestudio-ai-site-assistant' ); ?>">
							<div class="sp-native-forms__row sp-native-forms__row--head" role="row">
								<span role="columnheader"><?php esc_html_e( 'Form', 'whitestudio-ai-site-assistant' ); ?></span>
								<span role="columnheader"><?php esc_html_e( 'Status', 'whitestudio-ai-site-assistant' ); ?></span>
								<span role="columnheader"><?php esc_html_e( 'Shortcode', 'whitestudio-ai-site-assistant' ); ?></span>
								<span role="columnheader"><?php esc_html_e( 'Updated', 'whitestudio-ai-site-assistant' ); ?></span>
								<span role="columnheader" class="sp-sr"><?php esc_html_e( 'Actions', 'whitestudio-ai-site-assistant' ); ?></span>
							</div>
							<?php foreach ( $forms as $form ) : ?>
								<?php
								$published = 'publish' === $form->post_status;
								$status    = get_post_status_object( $form->post_status );
								$shortcode = sprintf( '[wsaisa_form id="%d"]', (int) $form->ID );
								$fields    = $this->field_count( $form );
								$title     = get_the_title( $form );
								?>
								<div class="sp-native-forms__row" role="row" data-sp-native-form="<?php echo esc_attr( (string) $form->ID ); ?>">
									<span role="cell" class="sp-native-forms__name">
										<strong><?php echo esc_html( '' !== $title ? $title : __( '(no title)', 'whitestudio-ai-site-assistant' ) ); ?></strong>
										<small>
											<?php
											echo esc_html(
												sprintf(
													/* translators: %s: number of fields in the form. */
													_n( '%s field', '%s fields', $fields, 'whitestudio-ai-site-assistant' ),
													number_format_i18n( $fields )
												)
											);
											?>
										</small>
									</span>
									<span role="cell">
										<?php
										echo wp_kses_post(
											Ui::pill(
												$status ? (string) $status->label : $form->post_status,
												$published ? 'ok' : 'off',
												true,
												'sp-pill--sm'
											)
										);
										?>
									</span>
									<span role="cell" class="sp-native-forms__code">
										<code dir="ltr"><?php echo esc_html( $shortcode ); ?></code>
										<button type="button" class="sp-native-forms__copy" data-sp-form-copy="<?php echo esc_attr( $shortcode ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: form title. */ __( 'Copy the shortcode for %s', 'whitestudio-ai-site-assistant' ), $title ) ); ?>">
											<span data-sp-form-copy-label><?php esc_html_e( 'Copy', 'whitestudio-ai-site-assistant' ); ?></span>
										</button>
									</span>
									<span role="cell" class="sp-native-forms__date"><?php echo esc_html( (string) get_the_modified_date( '', $form ) ); ?></span>
									<span role="cell">
										<a class="sp-btn sp-btn--ghost sp-btn--xs" href="<?php echo esc_url( (string) get_edit_post_link( $form->ID, 'raw' ) ); ?>"><?php esc_html_e( 'Open', 'whitestudio-ai-site-assistant' ); ?></a>
									</span>
								</div>
							<?php endforeach; ?>
							<p class="sp-native-forms__foot"><?php esc_html_e( 'Paste a shortcode into any page or post. Open a form to rename, publish or delete it. To change its fields, create a new form.', 'whitestudio-ai-site-assistant' ); ?></p>
						</div>
						<?php if ( is_string( $pagination ) && '' !== $pagination ) : ?>
							<nav class="sp-native-forms__pages" data-sp-native-forms-pages aria-label="<?php esc_attr_e( 'Your forms pages', 'whitestudio-ai-site-assistant' ); ?>">
								<?php echo wp_kses_post( $pagination ); ?>
							</nav>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</section>
			<?php Ui::overlays(); ?>
		</div>
		<?php
	}

	/** Number of fields in the stored form plan; 0 when the plan is missing. */
	private function field_count( \WP_Post $form ): int {
		$plan = get_post_meta( $form->ID, NativeFormConnector::META_KEY, true );
		return is_array( $plan ) && isset( $plan['fields'] ) && is_array( $plan['fields'] ) ? count( $plan['fields'] ) : 0;
	}
}
