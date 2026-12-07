<?php
declare(strict_types=1);

namespace WSAISA\Admin;

use WSAISA\Connectors\WooCommerceConnector;
use WSAISA\Providers\ProviderManager;

/**
 * Canonical Store Assistant surface.
 *
 * Phase 1 deliberately has four mockup-aligned tabs: proposal to reviewed
 * draft, capability/status settings, a read-only product list, and an honest
 * order-access contract. Publishing, editing, bulk work and order mutations
 * are never rendered as usable actions.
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
			data-sp-store-search="<?php echo ! empty( $settings['enable_search'] ) ? '1' : '0'; ?>"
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
				'draft_only'       => __( 'Draft only', 'whitestudio-ai-site-assistant' ),
				'not_managed'      => __( 'Not managed', 'whitestudio-ai-site-assistant' ),
				'settings_saved'   => __( 'Store Assistant settings saved.', 'whitestudio-ai-site-assistant' ),
				'settings_failed'  => __( 'The Store Assistant settings could not be saved.', 'whitestudio-ai-site-assistant' ),
				/* translators: %s: time left before the proposal expires, as m:ss. */
				'expires_in'       => __( 'Expires in %s', 'whitestudio-ai-site-assistant' ),
				'review_draft'     => __( 'Review product draft', 'whitestudio-ai-site-assistant' ),
				'lock_simple'      => __( 'Phase 1 creates simple products only', 'whitestudio-ai-site-assistant' ),
				'lock_draft'       => __( 'Phase 1 always creates a draft', 'whitestudio-ai-site-assistant' ),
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
				esc_html__( 'Your account does not have WooCommerce management access. Store Assistant remains read-only and cannot create a proposal.', 'whitestudio-ai-site-assistant' )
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
			<section class="sp-card sp-store-panel sp-store-capabilities">
				<div class="sp-store-panel__head">
					<h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'Phase 1 capabilities', 'whitestudio-ai-site-assistant' ); ?></h2>
					<span class="sp-store-panel__sub"><?php esc_html_e( 'What the connector is allowed to do today', 'whitestudio-ai-site-assistant' ); ?></span>
				</div>
				<?php
				$this->capability_group(
					__( 'Products', 'whitestudio-ai-site-assistant' ),
					array(
						array( __( 'Read your products and categories', 'whitestudio-ai-site-assistant' ), ! empty( $capabilities['products']['read'] ), '' ),
						array( __( 'Propose one simple product as a draft', 'whitestudio-ai-site-assistant' ), ! empty( $capabilities['products']['create_draft'] ) && $provider_ready, '' ),
						array( __( 'Publish a product', 'whitestudio-ai-site-assistant' ), false, __( 'Phase 2', 'whitestudio-ai-site-assistant' ) ),
						array( __( 'Edit a product that already exists', 'whitestudio-ai-site-assistant' ), false, __( 'Phase 2', 'whitestudio-ai-site-assistant' ) ),
						array( __( 'Change many products at once', 'whitestudio-ai-site-assistant' ), false, __( 'Phase 2', 'whitestudio-ai-site-assistant' ) ),
					)
				);
				$this->capability_group(
					__( 'Orders', 'whitestudio-ai-site-assistant' ),
					array(
						array( __( 'Read a recent order summary as a store manager', 'whitestudio-ai-site-assistant' ), ! empty( $capabilities['orders']['read'] ), '' ),
						array( __( 'Change an order', 'whitestudio-ai-site-assistant' ), false, __( 'Phase 2', 'whitestudio-ai-site-assistant' ) ),
						array( __( 'Issue a refund', 'whitestudio-ai-site-assistant' ), false, __( 'Phase 2', 'whitestudio-ai-site-assistant' ) ),
					)
				);
				$this->capability_group(
					__( 'Analytics', 'whitestudio-ai-site-assistant' ),
					array(
						array( __( 'Read store analytics', 'whitestudio-ai-site-assistant' ), ! empty( $capabilities['analytics']['read'] ), '' ),
					)
				);
				?>
			</section>

			<aside class="sp-store-side">
				<section class="sp-card sp-store-panel" data-sp-store-status>
					<div class="sp-store-panel__head"><h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'Status', 'whitestudio-ai-site-assistant' ); ?></h2></div>
					<div class="sp-kv sp-store-status-list">
						<?php $this->status_row( __( 'WooCommerce', 'whitestudio-ai-site-assistant' ), $woo_status, $active ? 'ok' : 'err' ); ?>
						<?php $this->status_row( __( 'Your access', 'whitestudio-ai-site-assistant' ), $active ? $this->access_label( $can_manage ) : '-', $can_manage ? 'ok' : 'err' ); ?>
						<?php $this->status_row( __( 'Products', 'whitestudio-ai-site-assistant' ), $active ? number_format_i18n( (int) ( $health['product_count'] ?? 0 ) ) : '-' ); ?>
						<?php $this->status_row( __( 'Categories', 'whitestudio-ai-site-assistant' ), $active ? number_format_i18n( (int) ( $health['category_count'] ?? 0 ) ) : '-' ); ?>
						<?php $this->status_row( __( 'Product tags', 'whitestudio-ai-site-assistant' ), $active ? number_format_i18n( (int) ( $health['tag_count'] ?? 0 ) ) : '-' ); ?>
						<?php $this->status_row( __( 'Draft workflow', 'whitestudio-ai-site-assistant' ), $enabled ? __( 'Always draft (fixed in Phase 1)', 'whitestudio-ai-site-assistant' ) : __( 'Connector paused', 'whitestudio-ai-site-assistant' ), $enabled ? 'ok' : 'err' ); ?>
					</div>
				</section>

				<section class="sp-card sp-store-panel" data-sp-store-settings>
					<div class="sp-store-panel__head"><h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'Settings', 'whitestudio-ai-site-assistant' ); ?></h2></div>
					<div class="sp-store-settings-list">
						<?php $this->setting_toggle( 'enabled', __( 'WooCommerce AI connector', 'whitestudio-ai-site-assistant' ), __( 'Off means no proposals, drafts, or Store Assistant reads.', 'whitestudio-ai-site-assistant' ), $enabled ); ?>
						<?php $this->setting_toggle( 'enable_search', __( 'Smart product search', 'whitestudio-ai-site-assistant' ), __( 'Controls the protected Store search endpoint. It does not add a visitor-facing search interface.', 'whitestudio-ai-site-assistant' ), ! empty( $settings['enable_search'] ) ); ?>
						<?php $this->locked_toggle( __( 'Product editing by AI', 'whitestudio-ai-site-assistant' ), __( 'Reserved for Phase 2. It cannot be switched on yet.', 'whitestudio-ai-site-assistant' ), false ); ?>
						<?php $this->locked_toggle( __( 'Always create as draft', 'whitestudio-ai-site-assistant' ), __( 'Fixed in Phase 1. Publishing stays a manual step.', 'whitestudio-ai-site-assistant' ), true ); ?>
					</div>
					<p class="sp-status-text" data-sp-store-settings-status role="status" aria-live="polite"></p>
				</section>
			</aside>
		</div>
		<?php
	}

	/** @param array<int,array{0:string,1:bool,2:string}> $rows */
	private function capability_group( string $title, array $rows ): void {
		?>
		<div class="sp-store-capability-group">
			<h3 class="sp-store-capability-group__title"><?php echo esc_html( $title ); ?></h3>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				list( $label, $available, $phase ) = $row;
				$state                             = '' !== $phase ? 'locked' : ( $available ? 'ready' : 'unavailable' );
				?>
				<div class="sp-store-capability-row" data-sp-store-capability-state="<?php echo esc_attr( $state ); ?>">
					<span class="sp-store-capability-row__icon"><?php echo wp_kses( Ui::icon( $available ? 'tick' : 'dash', 13, 'currentColor', 2.4 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?></span>
					<span class="sp-store-capability-row__label"><?php echo esc_html( $label ); ?></span>
					<?php
					if ( '' !== $phase ) :
						?>
						<span class="sp-store-phase"><?php echo esc_html( $phase ); ?></span><?php endif; ?>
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

	private function locked_toggle( string $title, string $note, bool $on ): void {
		?>
		<div class="sp-store-setting is-locked" aria-disabled="true">
			<span class="sp-store-switch<?php echo $on ? ' is-on' : ''; ?>" aria-hidden="true"><span class="sp-store-switch__knob"></span></span>
			<div class="sp-store-setting__body"><strong><?php echo esc_html( $title ); ?></strong><p><?php echo esc_html( $note ); ?></p></div>
		</div>
		<?php
	}

	private function render_products( bool $active, bool $enabled ): void {
		$products = $active && $enabled ? WooCommerceConnector::recent_products() : array();
		?>
		<section class="sp-card sp-store-panel sp-store-products" data-sp-store-products>
			<div class="sp-store-panel__head">
				<h2 class="sp-h2 sp-h2--md sp-mb0"><?php esc_html_e( 'Products', 'whitestudio-ai-site-assistant' ); ?></h2>
				<span class="sp-store-panel__sub"><?php esc_html_e( 'Read-only in Phase 1 - AI Site Assistant cannot edit what already exists', 'whitestudio-ai-site-assistant' ); ?></span>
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
			<div class="sp-store-panel__foot"><?php esc_html_e( 'Drafts AI Site Assistant created are marked. Everything else it can read but not touch until Phase 2.', 'whitestudio-ai-site-assistant' ); ?></div>
		</section>
		<?php
	}

	private function render_orders( bool $active, bool $enabled, bool $can_manage ): void {
		$manager_read = $active && $enabled && $can_manage;
		?>
		<section class="sp-card sp-store-orders" data-sp-store-orders>
			<h2 class="sp-h2 sp-h2--md"><?php esc_html_e( 'What it may read from an order', 'whitestudio-ai-site-assistant' ); ?></h2>
			<p class="sp-sub sp-store-orders__intro"><?php esc_html_e( 'The current order route is protected for a store manager. A visitor-facing order lookup is not registered in this release.', 'whitestudio-ai-site-assistant' ); ?></p>
			<div class="sp-store-order-permissions">
				<?php $this->order_permission_row( __( 'Recent order summary for a store manager', 'whitestudio-ai-site-assistant' ), $manager_read, $manager_read ? __( 'Read only', 'whitestudio-ai-site-assistant' ) : __( 'Unavailable', 'whitestudio-ai-site-assistant' ) ); ?>
				<?php $this->order_permission_row( __( 'Customer-facing order lookup', 'whitestudio-ai-site-assistant' ), false, __( 'Not registered', 'whitestudio-ai-site-assistant' ) ); ?>
				<?php $this->order_permission_row( __( 'Order items, notes, or personal details', 'whitestudio-ai-site-assistant' ), false, __( 'Not registered', 'whitestudio-ai-site-assistant' ) ); ?>
				<?php $this->order_permission_row( __( 'Change status, cancel, or refund', 'whitestudio-ai-site-assistant' ), false, __( 'Phase 2', 'whitestudio-ai-site-assistant' ) ); ?>
			</div>
			<div class="sp-store-orders__privacy">
				<?php echo wp_kses( Ui::icon( 'lock', 16, 'currentColor', 2 ), \WSAISA\Security\Kses::rules(), \WSAISA\Security\Kses::protocols() ); ?>
				<p><?php esc_html_e( 'Changing an order status, cancelling, and refunding are not registered as Store Assistant routes in Phase 1. No prompt in this UI can trigger them.', 'whitestudio-ai-site-assistant' ); ?></p>
			</div>
		</section>
		<?php
	}

	private function order_permission_row( string $label, bool $on, string $note ): void {
		?>
		<div class="sp-store-order-permission" data-sp-store-order-permission="<?php echo $on ? 'on' : 'off'; ?>">
			<span class="sp-store-switch<?php echo $on ? ' is-on' : ''; ?>" aria-hidden="true"><span class="sp-store-switch__knob"></span></span>
			<span class="sp-store-order-permission__label"><?php echo esc_html( $label ); ?></span>
			<span class="sp-store-order-permission__note"><?php echo esc_html( $note ); ?></span>
		</div>
		<?php
	}
}
