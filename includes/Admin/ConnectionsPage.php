<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical Health page.
 *
 * The mockup intentionally gives Health one compact, ordered diagnostic list.
 * Its seven rows are supplied by HealthDiagnostics, whose provider result is
 * always tied to the saved configuration rather than a Settings draft.
 */
final class ConnectionsPage {

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$report = ( new HealthDiagnostics() )->report();
		$checks = $report['checks'];

		Ui::grad_defs();
		?>
		<div class="wrap sp-app" data-sp-connections data-sp-health-check-count="<?php echo esc_attr( (string) count( $checks ) ); ?>">
			<section class="sp-screen">
				<?php
				Ui::page_header(
					__( 'Health', 'whitestudio-ai-site-assistant' ),
					__( 'Checks that explain any problem before your visitors find it.', 'whitestudio-ai-site-assistant' ),
					array(
						'chip'   => ConnectionChip::derive(),
						'action' => array(
							'label' => __( 'Run all checks', 'whitestudio-ai-site-assistant' ),
							'type'  => 'button',
							'id'    => 'sp-run-diagnostics',
						),
					)
				);
				OverviewNavigation::render( OverviewNavigation::TAB_HEALTH );
				?>
				<div class="sp-pagebody">
					<p class="screen-reader-text" id="sp-health-status" role="status" aria-live="polite"></p>
					<div class="sp-health-card" id="sp-health-list" data-sp-health-list aria-live="polite">
						<?php foreach ( $checks as $check ) : ?>
							<?php
							$tone = (string) $check['tone'];
							if ( ! in_array( $tone, array( 'ok', 'warn', 'bad', 'idle' ), true ) ) {
								$tone = 'idle';
							}
							?>
							<div class="sp-health-check sp-health-check--<?php echo esc_attr( $tone ); ?>" data-sp-health-row data-sp-health-id="<?php echo esc_attr( $check['id'] ); ?>">
								<span class="sp-health-check__dot" aria-hidden="true"></span>
								<div class="sp-health-check__body">
									<div class="sp-health-check__label"><?php echo esc_html( $check['label'] ); ?></div>
									<div class="sp-health-check__detail" data-sp-health-detail><?php echo esc_html( $check['detail'] ); ?></div>
								</div>
								<span class="sp-health-check__state" data-sp-health-state><?php echo esc_html( $check['state'] ); ?></span>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			</section>
			<?php Ui::overlays(); ?>
		</div>
		<?php
		Ui::json_script(
			'sp-conn-i18n',
			array(
				'button'    => __( 'Run all checks', 'whitestudio-ai-site-assistant' ),
				'busy'      => __( 'Checking…', 'whitestudio-ai-site-assistant' ),
				'checking'  => __( 'Checking…', 'whitestudio-ai-site-assistant' ),
				'queued'    => __( 'Queued', 'whitestudio-ai-site-assistant' ),
				'waiting'   => __( 'Waiting', 'whitestudio-ai-site-assistant' ),
				'completed' => __( 'All checks finished.', 'whitestudio-ai-site-assistant' ),
				'failed'    => __( 'Health checks could not be completed. Please try again.', 'whitestudio-ai-site-assistant' ),
			)
		);
	}
}
