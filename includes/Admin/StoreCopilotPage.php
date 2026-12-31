<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\WooCommerceAnalyticsSkill;
use WSAISA\Connectors\WooCommerceConnector;
use WSAISA\Connectors\WooCommerceOrderSkill;
use WSAISA\Providers\ProviderManager;

/**
 * Canonical Store Assistant surface.
 *
 * Four tabs: propose a simple product and save it as a draft after review;
 * what Store Assistant does, with status, settings and store insights; a
 * read-only list of recent products; and a read-only list of recent orders.
 */
final class StoreCopilotPage {

	private const TABS = array(
		'newproduct'   => 'New product',
		'capabilities' => 'What it can do',
		'products'     => 'Products',
		'orders'       => 'Orders',
	);

	/** Tab to show regardless of the request, set by an alias screen. */
	private ?string $forced_tab = null;

	/**
	 * Render a fixed tab, used by the WooCommerce settings alias screen.
	 */
	public function render_tab( string $tab ): void {
		$this->forced_tab = $tab;
		$this->render();
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'whitestudio-ai-site-assistant' ) );
		}

		$tab            = $this->current_tab();
		$health         = WooCommerceConnector::get_health();
		$settings       = WooCommerceConnector::get_settings();
		$active         = ! empty( $health['active'] );
		$can_manage     = ! empty( $health['can_manage'] );
		$enabled        = ! empty( $settings['enabled'] );
		$provider_ready = ( new ProviderManager() )->is_configured();
		$proposal_ready = $active && $can_manage && $enabled && $provider_ready;

		Ui::grad_defs();
		?>
		<div
			class="wrap sp-app"
			data-sp-wc-dashboard
			data-sp-store-copilot
			data-sp-store-tab="<?php echo esc_attr( $tab ); ?>"
			data-sp-store-active="<?php echo $active ? '1' : '0'; ?>"
			data-sp-store-enabled="<?php echo $enabled ? '1' : '0'; ?>"
			data-sp-store-provider="<?php echo $provider_ready ? '1' : '0'; ?>"
			data-sp-store-can-manage="<?php echo $can_manage ? '1' : '0'; ?>"
		>
			<section class="sp-screen">
				<?php
				Ui::page_header(
					__( 'Store Assistant', 'whitestudio-ai-site-assistant' ),
					__( 'Propose one product at a time. You review it, AI Site Assistant saves a draft.', 'whitestudio-ai-site-assistant' ),
					array(
						'chip'    => ConnectionChip::derive(),
						'subtabs' => $this->subtabs( $tab ),
					)
				);
				?>
				<div class="sp-pagebody sp-store-page">
					<?php $this->render_availability_notice( $active, $can_manage, $enabled ); ?>

					<?php
					switch ( $tab ) {
						case 'capabilities':
							$this->render_capabilities( $health, $settings, $provider_ready );
							break;
						case 'products':
							$this->render_products( $active, $enabled );
							break;
						case 'orders':
							$this->render_orders( $active, $enabled, $can_manage );
							break;
						case 'newproduct':
						default:
							$this->render_new_product( $proposal_ready, $active, $enabled, $can_manage, $provider_ready );
							break;
					}
					?>
				</div>
			</section>
			<?php Ui::overlays(); ?>
		</div>
		<?php
		Ui::json_script(
			'sp-store-i18n',
			array(
				'proposing'        => __( 'Writing the proposal...', 'whitestudio-ai-site-assistant' ),
				'proposal_ready'   => __( 'Read the proposal before creating the draft.', 'whitestudio-ai-site-assistant' ),
				'creating'         => __( 'Creating the WooCommerce draft...', 'whitestudio-ai-site-assistant' ),
				'draft_created'    => __( 'Draft created. Publishing remains a manual WooCommerce step.', 'whitestudio-ai-site-assistant' ),
				'network_error'    => __( 'Network error. Please try again.', 'whitestudio-ai-site-assistant' ),
				'prompt_required'  => __( 'Describe the product you want to draft.', 'whitestudio-ai-site-assistant' ),
				'proposal_expired' => __( 'This proposal expired before it was approved. Nothing was created.', 'whitestudio-ai-site-assistant' ),
				'not_managed'      => __( 'Not managed', 'whitestudio-ai-site-assistant' ),
				'settings_saved'   => __( 'Store Assistant settings saved.', 'whitestudio-ai-site-assistant' ),
				'settings_failed'  => __( 'The Store Assistant settings could not be saved.', 'whitestudio-ai-site-assistant' ),
				/* translators: %s: time left before the proposal expires, as m:ss. */
				'expires_in'       => __( 'Expires in %s', 'whitestudio-ai-site-assistant' ),
				'review_draft'     => __( 'Review product draft', 'whitestudio-ai-site-assistant' ),
				'note_simple'      => __( 'Simple product', 'whitestudio-ai-site-assistant' ),
				'note_draft'       => __( 'Saved as a draft', 'whitestudio-ai-site-assistant' ),
			)
		);
	}

	private function current_tab(): string {
		if ( null !== $this->forced_tab ) {
			return array_key_exists( $this->forced_tab, self::TABS ) ? $this->forced_tab : 'newproduct';
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'newproduct'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
		return array_key_exists( $tab, self::TABS ) ? $tab : 'newproduct';
	}

	/**
	 * Sub-tab definitions preserve the exact Store order from the mockup.
	 *
	 * @return array<int,array{id:string,label:string,url:string,active:bool}>
	 */
	private function subtabs( string $current ): array {
		$base  = admin_url( 'admin.php?page=' . AdminMenu::SLUG_WC_DASHBOARD );
		$items = array(
			'newproduct'   => __( 'New product', 'whitestudio-ai-site-assistant' ),
			'capabilities' => __( 'What it can do', 'whitestudio-ai-site-assistant' ),
			'products'     => __( 'Products', 'whitestudio-ai-site-assistant' ),
			'orders'       => __( 'Orders', 'whitestudio-ai-site-assistant' ),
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

	private function render_availability_notice( bool $active, bool $can_manage, bool $enabled ): void {
		if ( ! $active ) {
			if ( Ui::can_activate( 'WooCommerce' ) ) {
				Ui::alert(
					'warn',
					'warning',
					sprintf(
						/* translators: %s: address of the Plugins screen. */
						__( 'WooCommerce is not active. Store Assistant cannot read products, orders, or create drafts until it is active. <a href="%s">Activate WooCommerce</a>.', 'whitestudio-ai-site-assistant' ),
						esc_url( admin_url( 'plugins.php?s=woocommerce' ) )
					)
				);
				return;
			}
			if ( ! current_user_can( 'install_plugins' ) ) {
				Ui::alert( 'warn', 'warning', esc_html( __( 'WooCommerce is not active. Store Assistant cannot read products, orders, or create drafts until it is active.', 'whitestudio-ai-site-assistant' ) . ' ' . Ui::plugin_manager_note( 'WooCommerce' ) ) );
				return;
			}
			$install_url = admin_url( 'plugin-install.php?s=woocommerce&tab=search&type=term' );
			Ui::alert(
				'warn',
				'warning',
				sprintf(
					/* translators: %s: WooCommerce installation URL. */
					__( 'WooCommerce is not active. Store Assistant cannot read products, orders, or create drafts until it is active. <a href="%s">Install WooCommerce</a>.', 'whitestudio-ai-site-assistant' ),
					esc_url( $install_url )
				)
			);
			return;
		}

		if ( ! $can_manage ) {
			Ui::alert(
				'warn',
				'warning',
				esc_html__( 'Your account does not have WooCommerce management access. Store Assistant needs an account that can manage the store.', 'whitestudio-ai-site-assistant' )
			);
			return;
		}

		if ( ! $enabled ) {
			Ui::alert(
				'warn',
				'warning',
				esc_html__( 'The WooCommerce AI connector is paused. It cannot read store data or create a draft until you turn it on in What it can do.', 'whitestudio-ai-site-assistant' )
			);
		}
	}

	private function render_new_product( bool $proposal_ready, bool $active, bool $enabled, bool $can_manage, bool $provider_ready ): void {
		?>
		<div class="sp-store-compose-wrap" data-sp-store-new-product>
			<section class="sp-card sp-card--24 sp-store-compose" id="sp-woo-compose">
				<h2 class="sp-h2 sp-h2--md"><?php esc_html_e( 'Describe the product', 'whitestudio-ai-site-assistant' ); ?></h2>
				<p class="sp-sub"><?php esc_html_e( 'One product at a time. AI Site Assistant writes a proposal, you read it, and only then does it create a draft in WooCommerce.', 'whitestudio-ai-site-assistant' ); ?></p>
				<label class="sp-sr" for="sp-woo-prompt"><?php esc_html_e( 'Product draft prompt', 'whitestudio-ai-site-assistant' ); ?></label>
				<textarea id="sp-woo-prompt" class="sp-textarea" rows="5" maxlength="2000" placeholder="<?php esc_attr_e( 'A linen camp collar shirt for summer, 89 euros, in Shirts...', 'whitestudio-ai-site-assistant' ); ?>" <?php disabled( ! $proposal_ready ); ?>></textarea>
				<div class="sp-store-compose__actions">
					<button type="button" id="sp-woo-plan" class="sp-btn sp-btn--r8" <?php disabled( ! $proposal_ready ); ?>><?php esc_html_e( 'Write proposal', 'whitestudio-ai-site-assistant' ); ?></button>
					<span class="sp-status-text" id="sp-woo-plan-status" role="status" aria-live="polite"></span>
					<span class="sp-store-compose__note"><?php esc_html_e( 'Nothing is written to your store at this step.', 'whitestudio-ai-site-assistant' ); ?></span>
				</div>
				<?php if ( ! $proposal_ready ) : ?>
					<p class="sp-help sp-help--12 sp-store-compose__blocked">
						<?php echo esc_html( $this->proposal_block_reason( $active, $enabled, $can_manage, $provider_ready ) ); ?>
					</p>
				<?php endif; ?>
				<div class="sp-store-examples" aria-label="<?php esc_attr_e( 'Product examples', 'whitestudio-ai-site-assistant' ); ?>">
					<span class="sp-store-examples__label"><?php esc_html_e( 'Try one of these', 'whitestudio-ai-site-assistant' ); ?></span>
					<button type="button" class="sp-store-example" data-sp-store-example="<?php esc_attr_e( 'A simple 500g organic Arabic coffee, with a short description, SKU and introductory price.', 'whitestudio-ai-site-assistant' ); ?>"><?php esc_html_e( 'A simple 500g organic Arabic coffee with a SKU and introductory price', 'whitestudio-ai-site-assistant' ); ?></button>
					<button type="button" class="sp-store-example" data-sp-store-example="<?php esc_attr_e( 'A linen camp collar shirt for summer, 89 euros, in Shirts.', 'whitestudio-ai-site-assistant' ); ?>"><?php esc_html_e( 'A linen camp collar shirt for summer, 89 euros, in Shirts', 'whitestudio-ai-site-assistant' ); ?></button>
					<button type="button" class="sp-store-example" data-sp-store-example="<?php esc_attr_e( 'A simple ceramic travel mug, with a short description and stock status.', 'whitestudio-ai-site-assistant' ); ?>"><?php esc_html_e( 'A simple ceramic travel mug with stock status', 'whitestudio-ai-site-assistant' ); ?></button>
				</div>
			</section>

			<section class="sp-card sp-store-proposal" id="sp-woo-review" data-sp-store-proposal hidden>
				<div class="sp-store-proposal__head">
					<h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'Proposal - read it before approving', 'whitestudio-ai-site-assistant' ); ?></h2>
					<?php echo wp_kses( Ui::pill( __( 'Not created yet', 'whitestudio-ai-site-assistant' ), 'info', false, 'sp-pill--xs' ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
					<span class="sp-store-proposal__ttl" id="sp-woo-ttl" aria-live="polite"></span>
				</div>
				<div class="sp-store-proposal__summary" id="sp-woo-review-summary"></div>
				<div class="sp-kv sp-store-proposal__fields" id="sp-woo-review-fields"></div>
				<div class="sp-store-proposal__actions">
					<button type="button" id="sp-woo-approve" class="sp-btn sp-btn--r8"><?php esc_html_e( 'Approve - create the draft', 'whitestudio-ai-site-assistant' ); ?></button>
					<button type="button" id="sp-woo-regenerate" class="sp-btn sp-btn--ghost sp-btn--r8"><?php esc_html_e( 'Propose again', 'whitestudio-ai-site-assistant' ); ?></button>
					<button type="button" id="sp-woo-cancel" class="sp-btn sp-btn--ghost sp-btn--r8"><?php esc_html_e( 'Discard', 'whitestudio-ai-site-assistant' ); ?></button>
					<span class="sp-store-proposal__note"><?php esc_html_e( 'Creates a draft only. You publish it yourself.', 'whitestudio-ai-site-assistant' ); ?></span>
				</div>
			</section>

			<section class="sp-store-result" id="sp-woo-result" data-sp-store-result hidden aria-live="polite"></section>
		</div>
		<?php
	}

	private function proposal_block_reason( bool $active, bool $enabled, bool $can_manage, bool $provider_ready ): string {
		if ( ! $active ) {
			return __( 'Activate WooCommerce before Store Assistant can make a proposal.', 'whitestudio-ai-site-assistant' );
		}
		if ( ! $can_manage ) {
			return __( 'WooCommerce management access is required before a proposal can be approved.', 'whitestudio-ai-site-assistant' );
		}
		if ( ! $enabled ) {
			return __( 'Turn on the WooCommerce AI connector in What it can do before writing a proposal.', 'whitestudio-ai-site-assistant' );
		}
		if ( ! $provider_ready ) {
			return __( 'Connect an AI provider in Setup before Store Assistant can write a proposal.', 'whitestudio-ai-site-assistant' );
		}
		return '';
	}

	/** @param array<string,mixed> $health @param array<string,bool> $settings */
	private function render_capabilities( array $health, array $settings, bool $provider_ready ): void {
		$capabilities = (array) ( $health['capabilities'] ?? array() );
		$active       = ! empty( $health['active'] );
		$can_manage   = ! empty( $health['can_manage'] );
		$enabled      = ! empty( $settings['enabled'] );
		$woo_status   = $active
			? sprintf(
				/* translators: %s: active WooCommerce version. */
				__( 'Active · %s', 'whitestudio-ai-site-assistant' ),
				(string) ( $health['version'] ?: '-' )
			)
			: __( 'Not active', 'whitestudio-ai-site-assistant' );
		?>
		<div class="sp-store-grid" data-sp-store-capabilities>
			<div class="sp-store-main">
				<section class="sp-card sp-store-panel sp-store-capabilities">
					<div class="sp-store-panel__head">
						<h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'What Store Assistant does', 'whitestudio-ai-site-assistant' ); ?></h2>
						<span class="sp-store-panel__sub"><?php esc_html_e( 'A tick means it is ready for your account', 'whitestudio-ai-site-assistant' ); ?></span>
					</div>
					<?php
					$this->capability_group(
						__( 'Products', 'whitestudio-ai-site-assistant' ),
						array(
							array( __( 'Read your products and categories', 'whitestudio-ai-site-assistant' ), ! empty( $capabilities['products']['read'] ) ),
							array( __( 'Propose one simple product and save it as a draft', 'whitestudio-ai-site-assistant' ), ! empty( $capabilities['products']['create_draft'] ) && $provider_ready ),
						)
					);
					$this->capability_group(
						__( 'Orders', 'whitestudio-ai-site-assistant' ),
						array(
							array( __( 'List recent orders for a store manager', 'whitestudio-ai-site-assistant' ), ! empty( $capabilities['orders']['read'] ) ),
						)
					);
					$this->capability_group(
						__( 'Analytics', 'whitestudio-ai-site-assistant' ),
						array(
							array( __( 'Read store analytics', 'whitestudio-ai-site-assistant' ), ! empty( $capabilities['analytics']['read'] ) ),
						)
					);
					?>
				</section>

				<?php $this->render_insights( ! empty( $capabilities['analytics']['read'] ) ); ?>
			</div>

			<aside class="sp-store-side">
				<section class="sp-card sp-store-panel" data-sp-store-status>
					<div class="sp-store-panel__head"><h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'Status', 'whitestudio-ai-site-assistant' ); ?></h2></div>
					<div class="sp-kv sp-store-status-list">
						<?php $this->status_row( __( 'WooCommerce', 'whitestudio-ai-site-assistant' ), $woo_status, $active ? 'ok' : 'err' ); ?>
						<?php $this->status_row( __( 'Your access', 'whitestudio-ai-site-assistant' ), $active ? $this->access_label( $can_manage ) : '-', $can_manage ? 'ok' : 'err' ); ?>
						<?php $this->status_row( __( 'Products', 'whitestudio-ai-site-assistant' ), $active ? number_format_i18n( (int) ( $health['product_count'] ?? 0 ) ) : '-' ); ?>
						<?php $this->status_row( __( 'Categories', 'whitestudio-ai-site-assistant' ), $active ? number_format_i18n( (int) ( $health['category_count'] ?? 0 ) ) : '-' ); ?>
						<?php $this->status_row( __( 'Product tags', 'whitestudio-ai-site-assistant' ), $active ? number_format_i18n( (int) ( $health['tag_count'] ?? 0 ) ) : '-' ); ?>
						<?php $this->status_row( __( 'Draft workflow', 'whitestudio-ai-site-assistant' ), $enabled ? __( 'Always saves as draft', 'whitestudio-ai-site-assistant' ) : __( 'Connector paused', 'whitestudio-ai-site-assistant' ), $enabled ? 'ok' : 'err' ); ?>
					</div>
				</section>

				<section class="sp-card sp-store-panel" data-sp-store-settings>
					<div class="sp-store-panel__head"><h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'Settings', 'whitestudio-ai-site-assistant' ); ?></h2></div>
					<div class="sp-store-settings-list">
						<?php $this->setting_toggle( 'enabled', __( 'WooCommerce AI connector', 'whitestudio-ai-site-assistant' ), __( 'Off means no proposals, drafts, or Store Assistant reads.', 'whitestudio-ai-site-assistant' ), $enabled ); ?>
						<p class="sp-help sp-help--12" data-sp-store-draft-rule><?php esc_html_e( 'New products are always saved as drafts, so you review and publish them in WooCommerce.', 'whitestudio-ai-site-assistant' ); ?></p>
					</div>
					<p class="sp-status-text" data-sp-store-settings-status role="status" aria-live="polite"></p>
				</section>
			</aside>
		</div>
		<?php
	}

	/**
	 * Store insights from WooCommerce: sales and paid orders this month, best
	 * sellers this month and products with low stock.
	 */
	private function render_insights( bool $can_read ): void {
		$dashboard = array();
		$failed    = false;
		if ( $can_read && WooCommerceConnector::is_active() ) {
			$result    = ( new WooCommerceAnalyticsSkill() )->dashboard();
			$failed    = empty( $result['ok'] );
			$dashboard = $failed ? array() : (array) ( $result['dashboard'] ?? array() );
		}
		$sales    = is_array( $dashboard['sales'] ?? null ) ? $dashboard['sales'] : array();
		$currency = (string) ( $dashboard['currency'] ?? '' );
		$top      = is_array( $dashboard['top_products'] ?? null ) ? $dashboard['top_products'] : array();
		$low      = is_array( $dashboard['low_stock'] ?? null ) ? $dashboard['low_stock'] : array();
		?>
		<section class="sp-card sp-store-panel sp-store-insights" data-sp-store-insights>
			<div class="sp-store-panel__head">
				<h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'Store insights', 'whitestudio-ai-site-assistant' ); ?></h2>
				<span class="sp-store-panel__sub"><?php esc_html_e( 'This month, from WooCommerce', 'whitestudio-ai-site-assistant' ); ?></span>
			</div>
			<?php if ( ! $can_read ) : ?>
				<p class="sp-empty sp-store-empty"><?php esc_html_e( 'Store insights appear here when WooCommerce is active, the AI connector is on, and your account can manage the store.', 'whitestudio-ai-site-assistant' ); ?></p>
			<?php elseif ( $failed ) : ?>
				<p class="sp-empty sp-store-empty"><?php esc_html_e( 'Store insights could not be loaded. Please reload the page.', 'whitestudio-ai-site-assistant' ); ?></p>
			<?php else : ?>
				<div class="sp-kv sp-store-status-list">
					<?php $this->insight_row( __( 'Sales this month', 'whitestudio-ai-site-assistant' ), $this->money( (float) ( $sales['total_revenue'] ?? 0 ), $currency ) ); ?>
					<?php $this->insight_row( __( 'Paid orders this month', 'whitestudio-ai-site-assistant' ), esc_html( number_format_i18n( (int) ( $sales['total_orders'] ?? 0 ) ) ) ); ?>
					<?php $this->insight_row( __( 'Average order', 'whitestudio-ai-site-assistant' ), $this->money( (float) ( $sales['avg_order'] ?? 0 ), $currency ) ); ?>
				</div>
				<?php $other = (int) ( $sales['other_currency_orders'] ?? 0 ); ?>
				<?php if ( $other > 0 ) : ?>
					<p class="sp-help sp-store-insights__empty" data-sp-store-insight-currency>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: number of orders, 2: store currency code, such as USD. */
								_n( 'These figures are in %2$s. %1$s paid order in another currency is left out.', 'These figures are in %2$s. %1$s paid orders in other currencies are left out.', $other, 'whitestudio-ai-site-assistant' ),
								number_format_i18n( $other ),
								$currency
							)
						);
						?>
					</p>
				<?php endif; ?>
				<h3 class="sp-store-capability-group__title"><?php esc_html_e( 'Best sellers this month', 'whitestudio-ai-site-assistant' ); ?></h3>
				<?php if ( array() === $top ) : ?>
					<p class="sp-help sp-store-insights__empty"><?php esc_html_e( 'No paid orders this month yet.', 'whitestudio-ai-site-assistant' ); ?></p>
				<?php else : ?>
					<?php foreach ( $top as $product ) : ?>
						<div class="sp-store-product-row" data-sp-store-insight-top>
							<div class="sp-store-product-row__body">
								<strong><?php echo esc_html( (string) ( $product['name'] ?? '' ) ); ?></strong>
								<span>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: number of units sold this month. */
											_n( '%s sold', '%s sold', (int) ( $product['quantity'] ?? 0 ), 'whitestudio-ai-site-assistant' ),
											number_format_i18n( (int) ( $product['quantity'] ?? 0 ) )
										)
									);
									?>
								</span>
							</div>
							<span class="sp-store-row-value"><?php echo $this->money( (float) ( $product['revenue'] ?? 0 ), $currency ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() returns wp_kses() output. ?></span>
						</div>
					<?php endforeach; ?>
				<?php endif; ?>
				<h3 class="sp-store-capability-group__title"><?php esc_html_e( 'Low stock', 'whitestudio-ai-site-assistant' ); ?></h3>
				<?php if ( array() === $low ) : ?>
					<p class="sp-help sp-store-insights__empty"><?php esc_html_e( 'No published product with managed stock is at or below your WooCommerce low stock threshold.', 'whitestudio-ai-site-assistant' ); ?></p>
				<?php else : ?>
					<?php foreach ( array_slice( $low, 0, 5 ) as $product ) : ?>
						<?php $product_sku = (string) ( $product['sku'] ?? '' ); ?>
						<div class="sp-store-product-row" data-sp-store-insight-low>
							<div class="sp-store-product-row__body">
								<strong><?php echo esc_html( (string) ( $product['name'] ?? '' ) ); ?></strong>
								<span>
									<?php
									echo esc_html(
										'' !== $product_sku
											/* translators: %s: product SKU. */
											? sprintf( __( 'SKU %s', 'whitestudio-ai-site-assistant' ), $product_sku )
											: __( 'No SKU', 'whitestudio-ai-site-assistant' )
									);
									?>
								</span>
							</div>
							<?php
							$stock = (int) ( $product['stock'] ?? 0 );
							echo wp_kses(
								Ui::pill(
									$stock <= 0
										? __( 'Out of stock', 'whitestudio-ai-site-assistant' )
										: sprintf(
											/* translators: %s: units left in stock. */
											__( '%s in stock', 'whitestudio-ai-site-assistant' ),
											number_format_i18n( $stock )
										),
									$stock <= 0 ? 'err' : 'warn',
									false,
									'sp-pill--xs'
								),
								\WSAISA\Security\Kses::rules(),
								\WSAISA\Security\Kses::protocols()
							);
							?>
						</div>
					<?php endforeach; ?>
					<?php if ( count( $low ) > 5 ) : ?>
						<p class="sp-help sp-store-insights__empty">
							<?php
							$more = count( $low ) - 5;
							echo esc_html(
								sprintf(
									/* translators: %s: number of further low-stock products. */
									_n( '%s more product is low on stock.', '%s more products are low on stock.', $more, 'whitestudio-ai-site-assistant' ),
									number_format_i18n( $more )
								)
							);
							?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>
			<div class="sp-store-panel__foot">
				<?php if ( $can_read ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-admin&path=/analytics/overview' ) ); ?>"><?php esc_html_e( 'Open WooCommerce Analytics for full reports', 'whitestudio-ai-site-assistant' ); ?></a>
				<?php else : ?>
					<?php esc_html_e( 'Insights are read from WooCommerce and never change your store.', 'whitestudio-ai-site-assistant' ); ?>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/** @param string $value Already-escaped HTML value. */
	private function insight_row( string $label, string $value ): void {
		?>
		<div class="sp-kv__row sp-kv__row--ruled" data-sp-store-insight-row>
			<span class="sp-kv__k"><?php echo esc_html( $label ); ?></span>
			<span class="sp-kv__v sp-store-status--ok"><?php echo wp_kses( $value, self::PRICE_HTML ); ?></span>
		</div>
		<?php
	}

	/** Markup that wc_price() returns (bdi keeps the currency symbol in place in RTL). */
	private const PRICE_HTML = array(
		'span' => array( 'class' => true ),
		'bdi'  => array(),
	);

	/** Format an amount with WooCommerce's own price format; returns safe HTML. */
	private function money( float $amount, string $currency = '' ): string {
		if ( function_exists( 'wc_price' ) ) {
			$args = '' !== $currency ? array( 'currency' => $currency ) : array();
			return wp_kses( wc_price( $amount, $args ), self::PRICE_HTML );
		}
		return esc_html( number_format_i18n( $amount, 2 ) );
	}

	/** @param array<int,array{0:string,1:bool}> $rows */
	private function capability_group( string $title, array $rows ): void {
		?>
		<div class="sp-store-capability-group">
			<h3 class="sp-store-capability-group__title"><?php echo esc_html( $title ); ?></h3>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				list( $label, $available ) = $row;
				$state                     = $available ? 'ready' : 'unavailable';
				?>
				<div class="sp-store-capability-row" data-sp-store-capability-state="<?php echo esc_attr( $state ); ?>">
					<span class="sp-store-capability-row__icon"><?php echo wp_kses( Ui::icon( $available ? 'tick' : 'dash', 13, 'currentColor', 2.4 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
					<span class="sp-store-capability-row__label"><?php echo esc_html( $label ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private function status_row( string $label, string $value, string $tone = '' ): void {
		?>
		<div class="sp-kv__row sp-kv__row--ruled" data-sp-store-status-row>
			<span class="sp-kv__k"><?php echo esc_html( $label ); ?></span>
			<span class="sp-kv__v<?php echo '' !== $tone ? ' sp-store-status--' . esc_attr( $tone ) : ''; ?>"><?php echo esc_html( $value ); ?></span>
		</div>
		<?php
	}

	private function access_label( bool $can_manage ): string {
		if ( ! $can_manage ) {
			return __( 'No store-management access', 'whitestudio-ai-site-assistant' );
		}
		return current_user_can( 'manage_woocommerce' ) ? 'manage_woocommerce' : 'manage_options';
	}

	private function setting_toggle( string $setting, string $title, string $note, bool $on ): void {
		// The switch is icon-only: its name and description are the visible title and note beside it (T17).
		$id = 'sp-store-setting-' . sanitize_key( $setting );
		?>
		<div class="sp-store-setting">
			<button type="button" class="sp-store-switch<?php echo $on ? ' is-on' : ''; ?>" role="switch" aria-checked="<?php echo $on ? 'true' : 'false'; ?>" aria-labelledby="<?php echo esc_attr( $id . '-title' ); ?>" aria-describedby="<?php echo esc_attr( $id . '-note' ); ?>" data-sp-store-setting="<?php echo esc_attr( $setting ); ?>">
				<span class="sp-store-switch__knob"></span>
			</button>
			<div class="sp-store-setting__body"><strong id="<?php echo esc_attr( $id . '-title' ); ?>"><?php echo esc_html( $title ); ?></strong><p id="<?php echo esc_attr( $id . '-note' ); ?>"><?php echo esc_html( $note ); ?></p></div>
		</div>
		<?php
	}

	private function render_products( bool $active, bool $enabled ): void {
		$products = $active && $enabled ? WooCommerceConnector::recent_products() : array();
		?>
		<section class="sp-card sp-store-panel sp-store-products" data-sp-store-products>
			<div class="sp-store-panel__head">
				<h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'Products', 'whitestudio-ai-site-assistant' ); ?></h2>
				<span class="sp-store-panel__sub"><?php esc_html_e( 'Your most recently changed products', 'whitestudio-ai-site-assistant' ); ?></span>
			</div>
			<?php if ( ! $active || ! $enabled ) : ?>
				<p class="sp-empty sp-store-empty"><?php esc_html_e( 'Products become available here when WooCommerce and its AI connector are active.', 'whitestudio-ai-site-assistant' ); ?></p>
			<?php elseif ( array() === $products ) : ?>
				<p class="sp-empty sp-store-empty"><?php esc_html_e( 'No WooCommerce products were found yet. Drafts created by AI Site Assistant will be marked here.', 'whitestudio-ai-site-assistant' ); ?></p>
			<?php else : ?>
				<?php foreach ( $products as $product ) : ?>
					<?php $product_status = strtolower( (string) $product['status'] ); ?>
					<div class="sp-store-product-row" data-sp-store-product-row data-sp-store-product-generated="<?php echo ! empty( $product['generated'] ) ? '1' : '0'; ?>">
						<div class="sp-store-product-row__body">
							<strong><?php echo esc_html( $product['name'] ); ?></strong>
							<span><?php echo esc_html( $product['category'] . ' - ' . $product['origin'] ); ?></span>
						</div>
						<?php echo wp_kses( Ui::pill( (string) $product['status'], 'draft' === $product_status ? 'warn' : 'off', false, 'sp-pill--xs' ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>
			<div class="sp-store-panel__foot">
				<?php esc_html_e( 'Drafts created by AI Site Assistant are marked.', 'whitestudio-ai-site-assistant' ); ?>
				<?php if ( $active ) : ?>
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>" data-sp-store-all-products><?php esc_html_e( 'View all products in WooCommerce', 'whitestudio-ai-site-assistant' ); ?></a>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	private function render_orders( bool $active, bool $enabled, bool $can_manage ): void {
		$can_read = $active && $enabled && $can_manage;
		$orders   = array();
		$failed   = false;
		if ( $can_read ) {
			$result = ( new WooCommerceOrderSkill() )->recent_orders( 10 );
			$failed = empty( $result['ok'] );
			$orders = $failed ? array() : (array) ( $result['orders'] ?? array() );
		}
		$datetime_format = trim( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ) );
		?>
		<section class="sp-card sp-store-panel sp-store-orders" data-sp-store-orders>
			<div class="sp-store-panel__head">
				<h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'Recent orders', 'whitestudio-ai-site-assistant' ); ?></h2>
				<span class="sp-store-panel__sub"><?php esc_html_e( 'Open an order in WooCommerce to work on it', 'whitestudio-ai-site-assistant' ); ?></span>
			</div>
			<?php if ( ! $can_read ) : ?>
				<p class="sp-empty sp-store-empty"><?php esc_html_e( 'Recent orders appear here when WooCommerce is active, the AI connector is on, and your account can manage the store.', 'whitestudio-ai-site-assistant' ); ?></p>
			<?php elseif ( $failed ) : ?>
				<p class="sp-empty sp-store-empty"><?php esc_html_e( 'Recent orders could not be loaded. Please reload the page.', 'whitestudio-ai-site-assistant' ); ?></p>
			<?php elseif ( array() === $orders ) : ?>
				<p class="sp-empty sp-store-empty"><?php esc_html_e( 'No orders yet. New WooCommerce orders will appear here.', 'whitestudio-ai-site-assistant' ); ?></p>
			<?php else : ?>
				<?php foreach ( $orders as $order ) : ?>
					<?php
					$order        = (array) $order;
					$order_status = (string) ( $order['status'] ?? '' );
					$status_label = function_exists( 'wc_get_order_status_name' ) ? (string) wc_get_order_status_name( $order_status ) : ucfirst( $order_status );
					$customer     = trim( (string) ( $order['customer']['name'] ?? '' ) );
					if ( '' === $customer ) {
						$customer = (int) ( $order['customer']['id'] ?? 0 ) > 0
							? __( 'Registered customer', 'whitestudio-ai-site-assistant' )
							: __( 'Guest', 'whitestudio-ai-site-assistant' );
					}
					$timestamp      = (int) ( $order['timestamp'] ?? 0 );
					$order_date     = $timestamp > 0 ? (string) wp_date( $datetime_format, $timestamp ) : '-';
					$order_edit_url = (string) ( $order['edit_url'] ?? '' );
					$order_label    = sprintf(
						/* translators: %s: WooCommerce order number. */
						__( 'Order #%s', 'whitestudio-ai-site-assistant' ),
						(string) ( $order['number'] ?? '' )
					);
					?>
					<div class="sp-store-product-row" data-sp-store-order-row data-sp-store-order-status="<?php echo esc_attr( $order_status ); ?>">
						<div class="sp-store-product-row__body">
							<strong>
								<?php if ( '' !== $order_edit_url ) : ?>
									<a href="<?php echo esc_url( $order_edit_url ); ?>"><?php echo esc_html( $order_label ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $order_label ); ?>
								<?php endif; ?>
							</strong>
							<span><?php echo esc_html( $order_date . ' - ' . $customer ); ?></span>
						</div>
						<span class="sp-store-row-value"><?php echo $this->money( (float) ( $order['total'] ?? 0 ), (string) ( $order['currency'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- money() returns wp_kses() output. ?></span>
						<?php echo wp_kses( Ui::pill( $status_label, $this->order_tone( $order_status ), false, 'sp-pill--xs' ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>
			<div class="sp-store-panel__foot">
				<?php esc_html_e( 'Store Assistant reads the order number, date, status, total and customer name. It does not change orders.', 'whitestudio-ai-site-assistant' ); ?>
				<?php if ( $active ) : ?>
					<a href="<?php echo esc_url( $this->orders_url() ); ?>" data-sp-store-all-orders><?php esc_html_e( 'View all orders in WooCommerce', 'whitestudio-ai-site-assistant' ); ?></a>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	private function order_tone( string $status ): string {
		switch ( $status ) {
			case 'completed':
				return 'ok';
			case 'processing':
				return 'info';
			case 'on-hold':
			case 'pending':
				return 'warn';
			case 'failed':
			case 'cancelled':
			case 'refunded':
				return 'err';
			default:
				return 'off';
		}
	}

	/** WooCommerce's own order list, on either order storage. */
	private function orders_url(): string {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return admin_url( 'admin.php?page=wc-orders' );
		}
		return admin_url( 'edit.php?post_type=shop_order' );
	}
}
