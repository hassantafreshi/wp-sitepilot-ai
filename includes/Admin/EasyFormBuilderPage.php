<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\EasyFormBuilderConnector;
use WSAISA\Core\Settings;
use WSAISA\Efb\EfbCustomizeSkill;
use WSAISA\Efb\EfbEdition;
use WSAISA\Logging\Logger;

/**
 * Easy Form Builder assistant details: what the assistant may change in the form open in the
 * Easy Form Builder editor, what it may never touch, and the last change it applied.
 *
 * Proposals live in the Easy Form Builder editor, never on this page. The operation list is the
 * one the customise skill executes, and the counts and refused areas come from the capability
 * catalog the server checks every proposal against.
 */
final class EasyFormBuilderPage {

	private const CATALOG = 'includes/Efb/efb-capability-catalog.json';

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$health    = ( new EasyFormBuilderConnector() )->get_health();
		$ready     = ! empty( $health['available'] );
		$active    = ! empty( $health['active'] );
		$enabled   = (bool) Settings::get( 'efb_copilot_enabled', true );
		$installed = $active || file_exists( WP_PLUGIN_DIR . '/easy-form-builder/emsfb.php' );
		$catalog   = $this->catalog_summary();
		$writable  = $catalog['field_properties'] + $catalog['form_properties'];
		$last      = $this->last_apply();
		$check     = '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m5 13 4.5 4.5L19 7"/></svg>';

		Ui::grad_defs();
		?>
		<div class="wrap sp-app" data-sp-efb data-sp-efb-state="<?php echo esc_attr( $ready ? ( $enabled ? 'available' : 'off' ) : 'unavailable' ); ?>">
			<section class="sp-screen">
				<?php
				Ui::page_header(
					__( 'Easy Form Builder assistant', 'whitestudio-ai-site-assistant' ),
					__( 'What the assistant may change in the form open in the Easy Form Builder editor, and what it applied last.', 'whitestudio-ai-site-assistant' ),
					array(
						'chip'   => ConnectionChip::derive(),
						'action' => array(
							'label' => __( 'Back to Integrations', 'whitestudio-ai-site-assistant' ),
							'url'   => admin_url( 'admin.php?page=' . AdminMenu::SLUG_INTEGRATIONS ),
						),
					)
				);
				?>
				<div class="sp-pagebody">
				<div class="sp-efbx">

				<?php if ( $ready && ! $enabled ) : ?>
					<section class="sp-efbx-status is-off" data-sp-efb-status aria-labelledby="sp-efbx-status-title">
						<div class="sp-efbx-status__body">
							<h2 class="sp-efbx-status__title" id="sp-efbx-status-title"><?php esc_html_e( 'The Easy Form Builder assistant is turned off', 'whitestudio-ai-site-assistant' ); ?></h2>
							<p class="sp-efbx-status__text"><?php esc_html_e( 'Turn it on in Integrations to use it in the Easy Form Builder editor.', 'whitestudio-ai-site-assistant' ); ?></p>
						</div>
						<a class="sp-efbx-button is-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG_INTEGRATIONS ) ); ?>"><?php esc_html_e( 'Open Integrations', 'whitestudio-ai-site-assistant' ); ?></a>
					</section>
				<?php elseif ( $ready ) : ?>
					<section class="sp-efbx-status is-ready" data-sp-efb-status aria-labelledby="sp-efbx-status-title">
						<span class="sp-efbx-status__icon"><?php echo wp_kses( $check, \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
						<div class="sp-efbx-status__body">
							<h2 class="sp-efbx-status__title" id="sp-efbx-status-title">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: Easy Form Builder version. */
									__( 'Connected to Easy Form Builder %s', 'whitestudio-ai-site-assistant' ),
									(string) ( $health['version'] ?? '' )
								)
							);
							?>
							</h2>
							<div class="sp-efbx-chips">
								<span class="sp-efbx-chip is-brand" data-sp-efb-writable="<?php echo esc_attr( (string) $writable ); ?>">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: number of Easy Form Builder properties the AI may change. */
										_n( '%s AI-writable property', '%s AI-writable properties', $writable, 'whitestudio-ai-site-assistant' ),
										number_format_i18n( $writable )
									)
								);
								?>
								</span>
								<span class="sp-efbx-chip"><?php esc_html_e( 'Changes the open editor only', 'whitestudio-ai-site-assistant' ); ?></span>
							</div>
						</div>
						<a class="sp-efbx-button" href="<?php echo esc_url( admin_url( 'admin.php?page=Emsfb' ) ); ?>"><?php esc_html_e( 'Open EFB forms', 'whitestudio-ai-site-assistant' ); ?></a>
					</section>
				<?php else : ?>
					<section class="sp-efbx-status is-off" data-sp-efb-status aria-labelledby="sp-efbx-status-title">
						<div class="sp-efbx-status__body">
							<h2 class="sp-efbx-status__title" id="sp-efbx-status-title">
								<?php echo esc_html( $active ? __( 'Easy Form Builder needs attention', 'whitestudio-ai-site-assistant' ) : __( 'Easy Form Builder is not active', 'whitestudio-ai-site-assistant' ) ); ?>
							</h2>
							<?php if ( $active ) : ?>
								<p class="sp-efbx-status__text"><?php echo esc_html( (string) ( $health['notes'] ?? '' ) ); ?></p>
							<?php endif; ?>
							<p class="sp-efbx-status__text"><?php esc_html_e( 'The assistant works inside the Easy Form Builder editor, version 4.1 or newer. Simple forms still work with Form Studio.', 'whitestudio-ai-site-assistant' ); ?></p>
						</div>
						<?php if ( ! current_user_can( $installed || $active ? 'activate_plugins' : 'install_plugins' ) ) : ?>
							<p class="sp-efbx-status__text" data-sp-efb-no-install><?php echo esc_html( $active ? __( 'Ask the person who manages the plugins of this site to update Easy Form Builder.', 'whitestudio-ai-site-assistant' ) : Ui::plugin_manager_note( 'Easy Form Builder' ) ); ?></p>
						<?php elseif ( $active ) : ?>
							<a class="sp-efbx-button is-primary" href="<?php echo esc_url( admin_url( 'plugins.php?s=easy+form+builder' ) ); ?>"><?php esc_html_e( 'Open Plugins to update it', 'whitestudio-ai-site-assistant' ); ?></a>
						<?php elseif ( $installed ) : ?>
							<a class="sp-efbx-button is-primary" href="<?php echo esc_url( admin_url( 'plugins.php?s=easy+form+builder' ) ); ?>"><?php esc_html_e( 'Activate Easy Form Builder', 'whitestudio-ai-site-assistant' ); ?></a>
						<?php else : ?>
							<a class="sp-efbx-button is-primary" href="<?php echo esc_url( admin_url( 'plugin-install.php?s=easy+form+builder&tab=search&type=term' ) ); ?>"><?php esc_html_e( 'Install Easy Form Builder', 'whitestudio-ai-site-assistant' ); ?></a>
						<?php endif; ?>
					</section>
				<?php endif; ?>

					<div class="sp-efbx-grid">
						<section class="sp-efbx-card sp-efbx-ops<?php echo $ready && $enabled ? '' : ' is-muted'; ?>" aria-labelledby="sp-efbx-ops-title">
							<div class="sp-efbx-card__head">
								<h2 class="sp-efbx-card__title" id="sp-efbx-ops-title"><?php esc_html_e( 'What the AI may change', 'whitestudio-ai-site-assistant' ); ?></h2>
								<p class="sp-efbx-card__text"><?php esc_html_e( 'The server checks every proposal against this list before the editor shows it.', 'whitestudio-ai-site-assistant' ); ?></p>
							</div>
							<?php foreach ( $this->operation_groups( $catalog ) as $group ) : ?>
								<h3 class="sp-efbx-group"><?php echo esc_html( $group['title'] ); ?></h3>
								<ul class="sp-efbx-rows">
								<?php foreach ( $group['rows'] as $row ) : ?>
									<?php if ( $row['blocked'] ) : ?>
									<li class="sp-efbx-row" data-sp-efb-blocked>
									<?php else : ?>
									<li class="sp-efbx-row" data-sp-efb-op="<?php echo esc_attr( $row['op'] ); ?>">
										<code class="sp-efbx-row__op" dir="ltr"><?php echo esc_html( $row['op'] ); ?></code>
									<?php endif; ?>
										<span class="sp-efbx-row__label"><?php echo esc_html( $row['label'] ); ?></span>
										<span class="sp-efbx-tag is-<?php echo esc_attr( $row['tone'] ); ?>"><?php echo esc_html( $row['tag'] ); ?></span>
									</li>
								<?php endforeach; ?>
								</ul>
							<?php endforeach; ?>
						</section>

						<div class="sp-efbx-side">
							<section class="sp-efbx-card sp-efbx-last" aria-labelledby="sp-efbx-last-title" data-sp-efb-last>
								<h2 class="sp-efbx-card__title" id="sp-efbx-last-title"><?php esc_html_e( 'Last change applied', 'whitestudio-ai-site-assistant' ); ?></h2>
								<?php if ( $last['applied'] ) : ?>
									<p class="sp-efbx-last__message" dir="auto"><?php echo esc_html( $last['message'] ); ?></p>
									<p class="sp-efbx-last__meta">
										<span><?php echo esc_html( $last['when'] ); ?></span>
										<?php if ( '' !== $last['trace'] ) : ?>
											<code dir="ltr">
											<?php
											echo esc_html(
												sprintf(
													/* translators: %s: trace identifier of the applied change. */
													__( 'Trace %s', 'whitestudio-ai-site-assistant' ),
													$last['trace']
												)
											);
											?>
											</code>
										<?php endif; ?>
									</p>
								<?php else : ?>
									<p class="sp-efbx-last__empty"><?php esc_html_e( 'Nothing applied yet. Proposals are made from the chat button inside the Easy Form Builder editor.', 'whitestudio-ai-site-assistant' ); ?></p>
								<?php endif; ?>
								<a class="sp-efbx-button is-block" href="<?php echo esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG_LOGS ) ); ?>"><?php esc_html_e( 'Open activity log', 'whitestudio-ai-site-assistant' ); ?></a>
							</section>
							<section class="sp-efbx-card sp-efbx-note" aria-labelledby="sp-efbx-note-title">
								<h2 class="sp-efbx-note__title" id="sp-efbx-note-title"><?php esc_html_e( 'Nothing is saved on its own', 'whitestudio-ai-site-assistant' ); ?></h2>
								<p class="sp-efbx-note__text"><?php esc_html_e( 'The assistant only changes the form open in the editor. Your form is saved when you press Save in Easy Form Builder.', 'whitestudio-ai-site-assistant' ); ?></p>
							</section>
						</div>
					</div>
				</div>
				</div>
			</section>
			<?php Ui::overlays(); ?>
		</div>
		<?php
	}

	/**
	 * Counts and refused areas from the capability catalog the server checks proposals against.
	 *
	 * @return array{field_properties:int,form_properties:int,field_types:int,blocked:array<int,string>}
	 */
	private function catalog_summary(): array {
		$summary = array(
			'field_properties' => 0,
			'form_properties'  => 0,
			'field_types'      => 0,
			'blocked'          => array(),
		);
		$file    = WSAISA_DIR . self::CATALOG;
		if ( ! is_readable( $file ) ) {
			return $summary;
		}
		$catalog = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled plugin asset, not a remote request.
		if ( ! is_array( $catalog ) ) {
			return $summary;
		}
		$limits   = EfbEdition::limits();
		$left_out = array_merge( $limits['types'], $limits['properties'] );
		foreach ( array(
			'field_properties' => 'ai_writable',
			'form_properties'  => 'ai_writable',
			'field_types'      => 'ai_create',
		) as $section => $flag ) {
			foreach ( (array) ( $catalog[ $section ] ?? array() ) as $key => $entry ) {
				if ( is_array( $entry ) && true === ( $entry[ $flag ] ?? false ) && ! in_array( $key, $left_out, true ) ) {
					++$summary[ $section ];
				}
			}
		}
		$blocked            = (array) ( $catalog['safe_ai_contract']['blocked'] ?? array() );
		$summary['blocked'] = array_values( array_filter( array_map( 'strval', $blocked ) ) );

		return $summary;
	}

	/**
	 * Operations the assistant executes, grouped for reading, followed by the areas it never touches.
	 *
	 * @param array{field_properties:int,form_properties:int,field_types:int,blocked:array<int,string>} $catalog
	 * @return array<int, array{title:string, rows:array<int, array{op:string,label:string,tag:string,tone:string,blocked:bool}>}>
	 */
	private function operation_groups( array $catalog ): array {
		$allowed = __( 'Allowed', 'whitestudio-ai-site-assistant' );
		$checked = __( 'Checked', 'whitestudio-ai-site-assistant' );
		$labels  = array(
			'set_form_name'      => array( 'form', __( 'Rename the form', 'whitestudio-ai-site-assistant' ), $checked ),
			'set_confirmation'   => array( 'form', __( 'Change the message shown after sending', 'whitestudio-ai-site-assistant' ), $checked ),
			'set_form_property'  => array(
				'form',
				sprintf(
					/* translators: %s: number of form settings the AI may change. */
					_n( 'Change the %s form setting marked AI-writable', 'Change one of %s form settings marked AI-writable', $catalog['form_properties'], 'whitestudio-ai-site-assistant' ),
					number_format_i18n( $catalog['form_properties'] )
				),
				$checked,
			),
			'add_step'           => array( 'form', __( 'Add a step to a multi-step form', 'whitestudio-ai-site-assistant' ), $allowed ),
			'add_field'          => array(
				'fields',
				sprintf(
					/* translators: %s: number of field types the AI may create. */
					_n( 'Add a field of the %s allowed type', 'Add a field of one of %s allowed types', $catalog['field_types'], 'whitestudio-ai-site-assistant' ),
					number_format_i18n( $catalog['field_types'] )
				),
				$allowed,
			),
			'set_field'          => array( 'fields', __( 'Change a field’s label, placeholder, help text, width or whether it is required', 'whitestudio-ai-site-assistant' ), $checked ),
			'set_field_property' => array(
				'fields',
				sprintf(
					/* translators: %s: number of field settings the AI may change. */
					_n( 'Change the %s field setting marked AI-writable', 'Change one of %s field settings marked AI-writable', $catalog['field_properties'], 'whitestudio-ai-site-assistant' ),
					number_format_i18n( $catalog['field_properties'] )
				),
				$checked,
			),
			'remove_field'       => array( 'fields', __( 'Remove a field and its settings', 'whitestudio-ai-site-assistant' ), $checked ),
			'add_option'         => array( 'choices', __( 'Add a choice to a select, radio or checkbox', 'whitestudio-ai-site-assistant' ), $allowed ),
			'remove_option'      => array( 'choices', __( 'Remove a choice', 'whitestudio-ai-site-assistant' ), $checked ),
		);
		$groups  = array(
			'form'    => array(
				'title' => __( 'Form', 'whitestudio-ai-site-assistant' ),
				'rows'  => array(),
			),
			'fields'  => array(
				'title' => __( 'Fields', 'whitestudio-ai-site-assistant' ),
				'rows'  => array(),
			),
			'choices' => array(
				'title' => __( 'Choices', 'whitestudio-ai-site-assistant' ),
				'rows'  => array(),
			),
		);

		foreach ( EfbCustomizeSkill::OPS as $op ) {
			// $labels covers every operation the skill executes; static analysis flags a new one without a label.
			list( $group, $label, $tag ) = $labels[ $op ];
			$groups[ $group ]['rows'][]  = array(
				'op'      => $op,
				'label'   => $label,
				'tag'     => $tag,
				'tone'    => $allowed === $tag ? 'ok' : 'warn',
				'blocked' => false,
			);
		}

		$never = array(
			'title' => __( 'Only in Easy Form Builder', 'whitestudio-ai-site-assistant' ),
			'rows'  => array(),
		);
		foreach ( $catalog['blocked'] as $item ) {
			$never['rows'][] = array(
				'op'      => '',
				'label'   => $this->blocked_label( $item ),
				'tag'     => __( 'Never', 'whitestudio-ai-site-assistant' ),
				'tone'    => 'err',
				'blocked' => true,
			);
		}

		$groups = array_values( $groups );
		if ( array() !== $never['rows'] ) {
			$groups[] = $never;
		}

		return $groups;
	}

	private function blocked_label( string $item ): string {
		$labels = array(
			'global settings'                         => __( 'Easy Form Builder global settings', 'whitestudio-ai-site-assistant' ),
			'add-on activation'                       => __( 'Turning add-ons on or off', 'whitestudio-ai-site-assistant' ),
			'credentials and API keys'                => __( 'Credentials and API keys', 'whitestudio-ai-site-assistant' ),
			'payment gateway and price configuration' => __( 'Payment gateways and prices', 'whitestudio-ai-site-assistant' ),
			'raw HTML'                                => __( 'Raw HTML', 'whitestudio-ai-site-assistant' ),
			'unallowlisted URLs'                      => __( 'Links to addresses that are not allowed', 'whitestudio-ai-site-assistant' ),
			'conditional-logic rules'                 => __( 'Conditional logic rules', 'whitestudio-ai-site-assistant' ),
			'submission data'                         => __( 'Submitted entries', 'whitestudio-ai-site-assistant' ),
		);

		return $labels[ $item ] ?? $item;
	}

	/**
	 * The change the editor applied last. The browser reports it to the activity
	 * log together with what it did, in the words of the chat.
	 *
	 * @return array{applied:bool,message:string,when:string,trace:string}
	 */
	private function last_apply(): array {
		foreach ( ( new Logger() )->recent( Logger::MAX ) as $entry ) {
			if ( 'efb.client.apply_completed' !== ( $entry['event'] ?? '' ) ) {
				continue;
			}
			$context   = is_array( $entry['context'] ?? null ) ? $entry['context'] : array();
			$timestamp = strtotime( (string) ( $entry['time'] ?? '' ) );
			$changes   = array_filter( is_array( $context['applied'] ?? null ) ? $context['applied'] : array(), 'is_string' );

			return array(
				'applied' => true,
				'message' => array() !== $changes ? implode( ' · ', $changes ) : __( 'A change was applied in the editor.', 'whitestudio-ai-site-assistant' ),
				'when'    => false !== $timestamp ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ) : '',
				'trace'   => (string) ( $context['trace_id'] ?? '' ),
			);
		}

		return array(
			'applied' => false,
			'message' => '',
			'when'    => '',
			'trace'   => '',
		);
	}
}
