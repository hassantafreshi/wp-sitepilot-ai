<?php
/**
 * Local WordPress integration checks for Store Assistant's four tabs.
 *
 * Creates one temporary product and one temporary order (deleted in finally)
 * so the read-only Orders list and the store insights render real rows. No
 * provider request occurs.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\xampp\htdocs\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Admin\StoreCopilotPage;
use WSAISA\Admin\WooCommerceSettings;
use WSAISA\Connectors\WooCommerceConnector;
use WSAISA\Core\Settings;

$missing           = new stdClass();
$original_settings = get_option( Settings::OPTION, $missing );
$original_get      = $_GET;
$original_user_id  = get_current_user_id();
$checks            = array();
$product_id        = 0;
$order_id          = 0;

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

$render = static function ( string $tab ): string {
	$_GET['tab'] = $tab;
	ob_start();
	( new StoreCopilotPage() )->render();
	return (string) ob_get_clean();
};

// Wording that reads as a locked, phased, or withheld feature must never ship.
$forbidden = array( 'Phase 1', 'Phase 2', 'Not registered', 'in this release', 'Reserved for', 'cannot be switched on', 'is-locked', 'sp-store-phase', 'sp-store-field-lock', 'data-sp-store-order-permission', 'Smart product search', 'enable_search', 'Product editing by AI', 'Always create as draft', 'not available', 'until Phase' );
$has_forbidden = static function ( string $html ) use ( $forbidden ): array {
	return array_values( array_filter( $forbidden, static fn( string $needle ): bool => false !== stripos( $html, $needle ) ) );
};

try {
	wp_set_current_user( 1 );
	Settings::update( array( 'woocommerce' => array( 'enabled' => true ) ) );
	$woo_active = WooCommerceConnector::is_active();

	if ( $woo_active ) {
		$product = new \WC_Product_Simple();
		$product->set_name( 'WSAISA Store Page Fixture ' . wp_generate_password( 8, false, false ) );
		$product->set_status( 'publish' );
		$product->set_regular_price( '25.00' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 2 );
		$product_id = (int) $product->save();

		$order = wc_create_order();
		if ( ! is_wp_error( $order ) ) {
			$order->add_product( wc_get_product( $product_id ), 2 );
			$order->set_billing_first_name( 'Ada' );
			$order->set_billing_last_name( 'Fixture' );
			$order->set_billing_email( 'ada.fixture@example.test' );
			$order->set_billing_address_1( '12 Secret Lane' );
			$order->set_billing_city( 'Privacyville' );
			$order->calculate_totals();
			$order->set_status( 'processing' );
			$order_id = (int) $order->save();
		}
	}

	$new_product  = $render( 'newproduct' );
	$capabilities = $render( 'capabilities' );
	$products     = $render( 'products' );
	$orders       = $render( 'orders' );

	// The links to install WooCommerce, on this page and in the setup wizard, are for people who may install plugins.
	$print = static function ( object $page, string $method, array $args ): string {
		ob_start();
		( new ReflectionMethod( $page, $method ) )->invoke( $page, ...$args );
		return (string) ob_get_clean();
	};
	$card      = array( 'id' => 'store', 'name' => 'Store Assistant', 'icon' => 'cart', 'desc' => '', 'field' => 'woocommerce_enabled', 'on' => false, 'requires' => 'WooCommerce', 'install' => admin_url( 'plugin-install.php?s=woocommerce' ) );
	$notices   = static fn(): array => array( $print( new StoreCopilotPage(), 'render_availability_notice', array( false, true, true ) ), $print( new \WSAISA\Admin\SettingsPage(), 'render_wizard_integration', array( $card ) ) );
	$no_plugins = static fn( array $caps ): array => array_merge( $caps, array( 'install_plugins' => false, 'activate_plugins' => false ) );
	// Installed but not active, on a host that blocks file changes: whoever may activate plugins needs nobody else.
	$inactive = static fn() => array();
	$no_files = static fn( array $caps ): array => array_merge( $caps, array( 'install_plugins' => false ) );
	add_filter( 'pre_option_active_plugins', $inactive );
	add_filter( 'user_has_cap', $no_files );
	$can_start = $notices();
	remove_filter( 'user_has_cap', $no_files );
	remove_filter( 'pre_option_active_plugins', $inactive );
	foreach ( array( 'Store Assistant', 'The setup wizard' ) as $i => $screen ) {
		$check(
			str_contains( $can_start[ $i ], 'plugins.php?s=woocommerce' ) && str_contains( $can_start[ $i ], 'Activate WooCommerce' ) && ! str_contains( $can_start[ $i ], 'Ask the person' ),
			$screen . ' offers to activate an installed WooCommerce'
		);
	}
	$allowed   = $notices();
	add_filter( 'user_has_cap', $no_plugins );
	$refused = $notices();
	remove_filter( 'user_has_cap', $no_plugins );
	foreach ( array( 'Store Assistant', 'The setup wizard' ) as $i => $screen ) {
		$check(
			str_contains( $allowed[ $i ], 'plugin-install.php' ) && ! str_contains( $refused[ $i ], 'plugin-install.php' ) && str_contains( $refused[ $i ], 'Ask the person who manages the plugins of this site to install and activate WooCommerce.' ),
			$screen . ' offers to install WooCommerce only where WordPress allows it, and otherwise says who can'
		);
	}

	$new_at  = strpos( $new_product, 'data-sp-subtab="newproduct"' );
	$caps_at = strpos( $new_product, 'data-sp-subtab="capabilities"' );
	$prod_at = strpos( $new_product, 'data-sp-subtab="products"' );
	$ord_at  = strpos( $new_product, 'data-sp-subtab="orders"' );
	$check(
		false !== $new_at && false !== $caps_at && false !== $prod_at && false !== $ord_at
		&& $new_at < $caps_at && $caps_at < $prod_at && $prod_at < $ord_at,
		'Store Assistant keeps the four tabs in canonical New product, capabilities, products, orders order'
	);
	$check(
		false !== strpos( $new_product, 'data-sp-store-copilot' )
		&& false !== strpos( $new_product, 'data-sp-store-tab="newproduct"' )
		&& false !== strpos( $new_product, 'data-sp-store-new-product' )
		&& false !== strpos( $new_product, 'data-sp-store-example' )
		&& false !== strpos( $new_product, 'data-sp-store-proposal' )
		&& false !== strpos( $new_product, 'id="sp-woo-ttl"' )
		&& false === strpos( $new_product, 'data-sp-store-search' )
		&& false !== strpos( $new_product, '"note_simple":"Simple product"' )
		&& false !== strpos( $new_product, '"note_draft":"Saved as a draft"' )
		&& false === strpos( $new_product, 'lock_simple' )
		&& false === strpos( $new_product, 'lock_draft' )
		&& false === strpos( $new_product, '"draft_only"' ),
		'New product renders the proposal controls and neutral field notes, with no lock keys or search flag'
	);
	$check(
		false !== strpos( $capabilities, 'data-sp-store-capabilities' )
		&& 4 === substr_count( $capabilities, 'data-sp-store-capability-state=' )
		&& 0 === substr_count( $capabilities, 'data-sp-store-capability-state="locked"' )
		&& 6 === substr_count( $capabilities, 'data-sp-store-status-row' )
		&& 1 === substr_count( $capabilities, 'data-sp-store-setting=' )
		&& false !== strpos( $capabilities, 'data-sp-store-setting="enabled"' )
		&& false !== strpos( $capabilities, 'What Store Assistant does' )
		&& false !== strpos( $capabilities, 'Always saves as draft' )
		&& false !== strpos( $capabilities, 'data-sp-store-draft-rule' )
		&& false !== strpos( $capabilities, 'New products are always saved as drafts, so you review and publish them in WooCommerce.' )
		&& false === strpos( $capabilities, 'aria-disabled="true"' )
		&& false === strpos( $capabilities, 'Publish a product' )
		&& false === strpos( $capabilities, 'Issue a refund' )
		&& array() === $has_forbidden( $capabilities ),
		'What it can do lists only the four implemented capabilities, one live switch, and the draft rule as a plain sentence'
	);
	$check(
		false !== strpos( $capabilities, 'data-sp-store-insights' )
		&& false !== strpos( $capabilities, 'Store insights' )
		&& ( ! $woo_active || (
			3 === substr_count( $capabilities, 'data-sp-store-insight-row' )
			&& false !== strpos( $capabilities, 'Sales this month' )
			&& false !== strpos( $capabilities, 'page=wc-admin&#038;path=/analytics/overview' )
		) ),
		'What it can do renders server-side store insights with a link to WooCommerce Analytics'
	);
	if ( $woo_active && $product_id > 0 && $order_id > 0 ) {
		$product_name = (string) get_the_title( $product_id );
		$check(
			false !== strpos( $capabilities, 'data-sp-store-insight-top' )
			&& false !== strpos( $capabilities, 'data-sp-store-insight-low' )
			&& substr_count( $capabilities, esc_html( $product_name ) ) >= 2,
			'Store insights list the fixture product as a best seller and as low stock'
		);
	}
	$check(
		false !== strpos( $products, 'data-sp-store-products' )
		&& false !== strpos( $products, 'Your most recently changed products' )
		&& false !== strpos( $products, 'Drafts created by AI Site Assistant are marked.' )
		&& ( ! $woo_active || false !== strpos( $products, 'data-sp-store-all-products' ) )
		&& ( ! $woo_active || false !== strpos( $products, 'edit.php?post_type=product' ) )
		&& array() === $has_forbidden( $products ),
		'Products is the read-only recent list with a View all products in WooCommerce link and no phase wording'
	);
	$check(
		false !== strpos( $orders, 'data-sp-store-orders' )
		&& false !== strpos( $orders, 'Recent orders' )
		&& false !== strpos( $orders, 'Store Assistant reads the order number, date, status, total and customer name. It does not change orders.' )
		&& ( ! $woo_active || false !== strpos( $orders, 'data-sp-store-all-orders' ) )
		&& 0 === substr_count( $orders, 'role="switch"' )
		&& array() === $has_forbidden( $orders ),
		'Orders renders the read-only recent list, an accurate privacy sentence, and no switches or phase rows'
	);
	if ( $woo_active && $order_id > 0 ) {
		$order_object = wc_get_order( $order_id );
		$check(
			$order_object instanceof \WC_Order
			&& substr_count( $orders, 'data-sp-store-order-row' ) >= 1
			&& false !== strpos( $orders, 'Order #' . $order_object->get_order_number() )
			&& false !== strpos( $orders, esc_url( $order_object->get_edit_order_url() ) )
			&& false !== strpos( $orders, 'Ada Fixture' )
			&& false !== strpos( $orders, 'data-sp-store-order-status="processing"' )
			&& false === strpos( $orders, 'ada.fixture@example.test' )
			&& false === strpos( $orders, '12 Secret Lane' )
			&& false === strpos( $orders, 'Privacyville' ),
			'Orders lists the fixture order linked to its WooCommerce edit screen with the customer name but no email or address'
		);
		$recent_response = rest_do_request( new \WP_REST_Request( 'GET', '/wsaisa/v1/woocommerce/orders/recent' ) );
		$recent_data     = (array) $recent_response->get_data();
		$recent_json     = (string) wp_json_encode( $recent_data );
		$recent_first    = (array) ( $recent_data['orders'][0] ?? array() );
		$check(
			200 === $recent_response->get_status()
			&& array( 'id', 'number', 'status', 'total', 'currency', 'date_created', 'timestamp', 'edit_url', 'customer' ) === array_keys( $recent_first )
			&& array( 'id', 'name' ) === array_keys( (array) ( $recent_first['customer'] ?? array() ) )
			&& false === strpos( $recent_json, 'ada.fixture@example.test' )
			&& false === strpos( $recent_json, '12 Secret Lane' )
			&& false === strpos( $recent_json, 'Privacyville' ),
			'The recent-orders route returns only the fields the Orders tab describes (no billing email, address, or payment method)'
		);
	}

	$_GET['tab'] = 'newproduct';
	ob_start();
	( new WooCommerceSettings() )->render();
	$legacy = (string) ob_get_clean();
	$check(
		false !== strpos( $legacy, 'data-sp-store-tab="capabilities"' )
		&& false !== strpos( $legacy, 'data-sp-store-capabilities' )
		&& false === strpos( $legacy, 'AI-powered product management: create, edit, search, and bulk-update products' )
		&& false === strpos( $legacy, 'sp_woo_nonce' ),
		'Legacy WooCommerce alias opens canonical capabilities and no longer promises edit or bulk actions'
	);

	Settings::update( array( 'woocommerce' => array( 'enabled' => false ) ) );
	$paused_orders = $render( 'orders' );
	$paused_caps   = $render( 'capabilities' );
	$check(
		0 === substr_count( $paused_orders, 'data-sp-store-order-row' )
		&& false !== strpos( $paused_orders, 'Recent orders appear here when WooCommerce is active' )
		&& 0 === substr_count( $paused_caps, 'data-sp-store-insight-row' )
		&& 4 === substr_count( $paused_caps, 'data-sp-store-capability-state="unavailable"' ),
		'A paused connector reads no orders or insights and marks every capability as not ready'
	);
} finally {
	if ( $order_id > 0 ) {
		$order_object = wc_get_order( $order_id );
		if ( $order_object ) {
			$order_object->delete( true );
		}
	}
	if ( $product_id > 0 ) {
		$product_object = wc_get_product( $product_id );
		if ( $product_object ) {
			$product_object->delete( true );
		}
	}
	if ( $original_settings === $missing ) {
		delete_option( Settings::OPTION );
	} else {
		update_option( Settings::OPTION, $original_settings, false );
	}
	$_GET = $original_get;
	wp_set_current_user( $original_user_id );
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
