<?php
/**
 * Local WordPress integration check for the Store Assistant insights and the
 * recent orders list: refunds, currencies, variations, own stock thresholds and
 * unfinished checkouts. Works with and without WooCommerce's order tables.
 *
 * It compares with the numbers before its own fixtures, and deletes every order
 * and product that it created in finally.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\xampp\htdocs\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Admin\StoreCopilotPage;
use WSAISA\Connectors\WooCommerceAnalyticsSkill;
use WSAISA\Connectors\WooCommerceConnector;
use WSAISA\Connectors\WooCommerceOrderSkill;

$original_user_id = get_current_user_id();
$original_get     = $_GET;
$products         = array();
$orders           = array();
$checks           = array();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

try {
	wp_set_current_user( 1 );

	if ( ! WooCommerceConnector::is_active() ) {
		$check( false === ( new WooCommerceAnalyticsSkill() )->dashboard()['ok'], 'Store insights report an error while WooCommerce is inactive' );
	} else {
		// No store e-mail may leave the site because of a fixture order.
		add_filter( 'pre_wp_mail', '__return_false' );
		$insights = new WooCommerceAnalyticsSkill();
		$sales    = static fn(): array => (array) ( $insights->dashboard()['dashboard']['sales'] ?? array() );
		$row      = static function ( array $rows, int $id ): ?array {
			foreach ( $rows as $candidate ) {
				if ( $id === (int) $candidate['id'] ) {
					return $candidate;
				}
			}
			return null;
		};
		$top      = static fn( int $id ): ?array => $row( $insights->top_products( 50 )['products'], $id );
		$low      = static fn( int $id ): ?array => $row( $insights->dashboard()['dashboard']['low_stock'], $id );
		$delta    = static fn( array $before, array $after ): array => array(
			round( $after['total_revenue'] - $before['total_revenue'], 2 ),
			$after['total_orders'] - $before['total_orders'],
			$after['total_items'] - $before['total_items'],
		);

		$mug = new WC_Product_Simple();
		$mug->set_name( 'Insights mug' );
		$mug->set_regular_price( '50' );
		$mug->set_status( 'publish' );
		$products[] = $mug->save();

		$size = new WC_Product_Attribute();
		$size->set_name( 'Size' );
		$size->set_options( array( 'S', 'M' ) );
		$size->set_variation( true );
		$shirt = new WC_Product_Variable();
		$shirt->set_name( 'Insights shirt' );
		$shirt->set_status( 'publish' );
		$shirt->set_attributes( array( $size ) );
		$products[] = $shirt->save();
		$variations = array();
		foreach ( array( 'S', 'M' ) as $value ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $shirt->get_id() );
			$variation->set_attributes( array( 'size' => $value ) );
			$variation->set_regular_price( '20' );
			$variation->set_status( 'publish' );
			$variation->save();
			$variations[] = $variation;
		}

		$order = static function ( WC_Product $product, int $quantity, string $status = 'completed', string $currency = '' ) use ( &$orders ): WC_Order {
			$new = wc_create_order();
			$new->add_product( $product, $quantity );
			if ( '' !== $currency ) {
				$new->set_currency( $currency );
			}
			$new->calculate_totals();
			$new->set_status( $status );
			$new->save();
			$orders[] = $new->get_id();
			return $new;
		};
		$refund = static function ( WC_Order $from, int $quantity, string $amount ): void {
			$items = array_values( $from->get_items() );
			wc_create_refund(
				array(
					'order_id'   => $from->get_id(),
					'amount'     => $amount,
					'line_items' => array(
						$items[0]->get_id() => array(
							'qty'          => $quantity,
							'refund_total' => (float) $amount,
						),
					),
				)
			);
		};

		$start = $sales();
		$full  = $order( $mug, 1 );
		$check( array( 50.0, 1, 1 ) === $delta( $start, $sales() ), 'A paid order adds its total, one order and its items' );
		$refund( $full, 1, '50' );
		$check( 'refunded' === wc_get_order( $full->get_id() )->get_status() && array( 0.0, 0, 0 ) === $delta( $start, $sales() ), 'A fully refunded order leaves no revenue, no order and no items' );
		$check( null === $top( $mug->get_id() ), 'A product with every sale refunded is not a best seller' );

		$partly = $order( $mug, 3 );
		$refund( $partly, 1, '50' );
		$check( array( 100.0, 1, 2 ) === $delta( $start, $sales() ), 'A partial refund is subtracted once and is not counted as an order' );
		$sold = $top( $mug->get_id() );
		$check( is_array( $sold ) && 2 === (int) $sold['quantity'] && 100.0 === (float) $sold['revenue'], 'Best sellers are net of refunds' );

		$foreign = 'EUR' === get_woocommerce_currency() ? 'USD' : 'EUR';
		$order( $mug, 10, 'completed', $foreign );
		$after = $sales();
		$check(
			array( 100.0, 1, 2 ) === $delta( $start, $after )
			&& (int) $start['other_currency_orders'] + 1 === (int) $after['other_currency_orders']
			&& 2 === (int) $top( $mug->get_id() )['quantity'],
			'An order in another currency is left out of every figure and counted as left out'
		);

		$order( $variations[0], 1 );
		$order( $variations[1], 4 );
		$sold = $top( $shirt->get_id() );
		$check( is_array( $sold ) && 'Insights shirt' === $sold['name'] && 5 === (int) $sold['quantity'], 'Sales of variations are listed once, under the name of the product' );

		$check( null === $low( $variations[0]->get_id() ), 'A variation without managed stock is not low on stock' );
		$variations[0]->set_manage_stock( true );
		$variations[0]->set_stock_quantity( 1 );
		$variations[0]->save();
		$check( 1 === (int) ( $low( $variations[0]->get_id() )['stock'] ?? 0 ), 'A variation with low stock is listed' );
		$mug->set_manage_stock( true );
		$mug->set_stock_quantity( 10 );
		$mug->save();
		$check( null === $low( $mug->get_id() ), 'A product above the store threshold is not listed' );
		$mug->set_low_stock_amount( 20 );
		$mug->save();
		$check( 20 === (int) ( $low( $mug->get_id() )['threshold'] ?? 0 ), 'The own threshold of a product decides' );
		wp_trash_post( $mug->get_id() );
		$check( null === $low( $mug->get_id() ), 'A trashed product leaves the cached list at once' );
		wp_untrash_post( $mug->get_id() );
		wp_update_post(
			array(
				'ID'          => $shirt->get_id(),
				'post_status' => 'draft',
			)
		);
		WooCommerceAnalyticsSkill::flush_cache();
		$check( null === $low( $variations[0]->get_id() ), 'A variation of an unpublished product is not listed' );

		$draft  = $order( $mug, 1, 'checkout-draft' );
		$paid   = $order( $mug, 1, 'on-hold' );
		$recent = array_column( ( new WooCommerceOrderSkill() )->recent_orders( 20 )['orders'], 'id' );
		$check( in_array( $paid->get_id(), $recent, true ) && ! in_array( $draft->get_id(), $recent, true ), 'Recent orders leave out the unfinished checkout of a visitor' );
		$limited = ( new WooCommerceOrderSkill() )->recent_orders( 3 );
		$check( 3 === $limited['count'], 'Refunds do not use up the places of the recent orders list' );

		$_GET['tab'] = 'capabilities';
		ob_start();
		( new StoreCopilotPage() )->render();
		$markup = (string) ob_get_clean();
		$check( str_contains( $markup, 'data-sp-store-insight-currency' ), 'The insights panel says that orders in other currencies are left out' );
	}
} finally {
	foreach ( $orders as $order_id ) {
		$stored = wc_get_order( $order_id );
		if ( $stored ) {
			$stored->delete( true );
		}
	}
	foreach ( $products as $product_id ) {
		$stored = wc_get_product( $product_id );
		if ( $stored ) {
			$stored->delete( true );
		}
	}
	WooCommerceAnalyticsSkill::flush_cache();
	$_GET = $original_get;
	wp_set_current_user( $original_user_id );
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
