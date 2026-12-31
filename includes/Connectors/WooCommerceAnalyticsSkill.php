<?php
declare(strict_types=1);
namespace WSAISA\Connectors;

defined( 'ABSPATH' ) || exit;

use WSAISA\Logging\Logger;

/**
 * Read-only WooCommerce store insights for Store Assistant.
 *
 * Builds the store insights summary: sales this month, the best-selling
 * products this month, and products with low stock. Full reports stay in
 * WooCommerce > Analytics.
 */
class WooCommerceAnalyticsSkill {

	/** How long the store insights summary is cached: ten minutes, in seconds. */
	private const CACHE_TTL = 600;

	/** Transient that holds the cached summary. */
	private const CACHE_KEY = 'wsaisa_store_insights';

	private Logger $logger;

	public function __construct() {
		$this->logger = new Logger();
	}

	/**
	 * Check if WooCommerce is active.
	 */
	public function is_available(): bool {
		return WooCommerceConnector::is_active();
	}

	/**
	 * Get the sales report for the current month: paid orders (processing and
	 * completed) in the store currency, minus what was refunded.
	 *
	 * @return array{ok:bool, report?:array, error?:string}
	 */
	public function sales_report(): array {
		if ( ! $this->is_available() ) {
			return array(
				'ok'    => false,
				'error' => __( 'WooCommerce is not active.', 'whitestudio-ai-site-assistant' ),
			);
		}

		try {
			$now = current_datetime()->getTimestamp();
			$p   = array(
				'from'  => wp_date( 'Y-m-01', $now ),
				'to'    => wp_date( 'Y-m-d', $now ),
				'label' => __( 'This month', 'whitestudio-ai-site-assistant' ),
			);

			// Get all paid orders this month. Without a type WooCommerce also returns
			// every refund, as an order of its own with a negative total.
			$orders = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'date_created' => $p['from'] . '...' . $p['to'],
					'limit'        => -1,
					'status'       => array( 'processing', 'completed' ),
				)
			);

			$total_revenue = 0;
			$total_orders  = 0;
			$total_items   = 0;
			$avg_order     = 0;
			$daily_sales   = array();
			$currency      = get_woocommerce_currency();
			$left_out      = 0;

			foreach ( $orders as $order ) {
				// Amounts in different currencies cannot be added up.
				if ( $order->get_currency() !== $currency ) {
					++$left_out;
					continue;
				}
				$total          = (float) $order->get_total() - (float) $order->get_total_refunded();
				$total_revenue += $total;
				++$total_orders;
				$total_items += (int) $order->get_item_count() - (int) $order->get_item_count_refunded();

				$day = $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d' ) : 'unknown';
				if ( ! isset( $daily_sales[ $day ] ) ) {
					$daily_sales[ $day ] = array(
						'revenue' => 0,
						'orders'  => 0,
					);
				}
				$daily_sales[ $day ]['revenue'] += $total;
				++$daily_sales[ $day ]['orders'];
			}

			$avg_order = $total_orders > 0 ? round( $total_revenue / $total_orders, 2 ) : 0;

			return array(
				'ok'     => true,
				'report' => array(
					'period'                => 'month',
					'label'                 => $p['label'],
					'from'                  => $p['from'],
					'to'                    => $p['to'],
					'total_revenue'         => round( $total_revenue, 2 ),
					'total_orders'          => $total_orders,
					'total_items'           => $total_items,
					'avg_order'             => $avg_order,
					'daily_sales'           => $daily_sales,
					'currency'              => $currency,
					'other_currency_orders' => $left_out,
				),
			);

		} catch ( \Throwable $e ) {
			$this->logger->error( 'wc_analytics_sales', $e->getMessage() );
			return array(
				'ok'    => false,
				'error' => $e->getMessage(),
			);
		}
	}

	/**
	 * Get the best-selling products this month, by revenue in the store currency
	 * and net of refunds.
	 *
	 * @param int $limit Number of products.
	 * @return array{ok:bool, products?:array, error?:string}
	 */
	public function top_products( int $limit = 5 ): array {
		if ( ! $this->is_available() ) {
			return array(
				'ok'    => false,
				'error' => __( 'WooCommerce is not active.', 'whitestudio-ai-site-assistant' ),
			);
		}

		try {
			$from = wp_date( 'Y-m-01', current_datetime()->getTimestamp() );

			// Get completed/processing orders.
			$orders = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'date_created' => '>=' . $from,
					'limit'        => -1,
					'status'       => array( 'processing', 'completed' ),
				)
			);

			$product_stats = array();
			$currency      = get_woocommerce_currency();

			foreach ( $orders as $order ) {
				if ( $order->get_currency() !== $currency ) {
					continue;
				}
				foreach ( $order->get_items() as $item ) {
					if ( ! $item instanceof \WC_Order_Item_Product ) {
						continue;
					}
					$product_id = $item->get_product_id();
					if ( $product_id <= 0 ) {
						continue;
					}
					if ( ! isset( $product_stats[ $product_id ] ) ) {
						// The item of a variation is named after the variation, but the row
						// counts every variation of the product.
						$product                      = wc_get_product( $product_id );
						$product_stats[ $product_id ] = array(
							'id'       => $product_id,
							'name'     => $product ? $product->get_name() : $item->get_name(),
							'sku'      => $product ? $product->get_sku() : '',
							'quantity' => 0,
							'revenue'  => 0,
						);
					}
					// WooCommerce returns the refunded quantity as a negative number.
					$product_stats[ $product_id ]['quantity'] += $item->get_quantity() + $order->get_qty_refunded_for_item( $item->get_id() );
					$product_stats[ $product_id ]['revenue']  += (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item->get_id() );
				}
			}

			// A product whose sales were all refunded is not a best seller.
			$product_stats = array_filter( $product_stats, static fn( array $row ): bool => $row['quantity'] > 0 );

			// Sort by revenue descending.
			usort(
				$product_stats,
				function ( $a, $b ) {
					return $b['revenue'] <=> $a['revenue'];
				}
			);

			$top = array_slice( $product_stats, 0, min( $limit, 50 ) );

			return array(
				'ok'       => true,
				'products' => $top,
				'count'    => count( $top ),
				'period'   => 'month',
			);

		} catch ( \Throwable $e ) {
			$this->logger->error( 'wc_analytics_top', $e->getMessage() );
			return array(
				'ok'    => false,
				'error' => $e->getMessage(),
			);
		}
	}

	/**
	 * Get published products and variations at or below their low stock threshold:
	 * the product's own one, or else the store's.
	 *
	 * @return array{ok:bool, products?:array, error?:string}
	 */
	public function low_stock(): array {
		if ( ! $this->is_available() ) {
			return array(
				'ok'    => false,
				'error' => __( 'WooCommerce is not active.', 'whitestudio-ai-site-assistant' ),
			);
		}

		try {
			// Variations keep their own stock and are left out unless asked for.
			$products = wc_get_products(
				array(
					'type'         => array_merge( array_keys( wc_get_product_types() ), array( 'variation' ) ),
					'status'       => 'publish',
					'limit'        => -1,
					'manage_stock' => true,
				)
			);

			$low = array();
			foreach ( $products as $product ) {
				if ( $product->is_type( 'variation' ) && 'publish' !== get_post_status( $product->get_parent_id() ) ) {
					continue;
				}
				$stock     = $product->get_stock_quantity();
				$threshold = wc_get_low_stock_amount( $product );
				if ( null !== $stock && $stock <= $threshold ) {
					$low[] = array(
						'id'           => $product->get_id(),
						'name'         => $product->get_name(),
						'sku'          => $product->get_sku(),
						'stock'        => (int) $stock,
						'threshold'    => $threshold,
						'stock_status' => $product->get_stock_status(),
					);
				}
			}

			// Sort by stock ascending.
			usort(
				$low,
				function ( $a, $b ) {
					return $a['stock'] <=> $b['stock'];
				}
			);

			return array(
				'ok'       => true,
				'products' => $low,
				'count'    => count( $low ),
			);

		} catch ( \Throwable $e ) {
			$this->logger->error( 'wc_analytics_stock', $e->getMessage() );
			return array(
				'ok'    => false,
				'error' => $e->getMessage(),
			);
		}
	}

	/**
	 * Clear the cached store insights so the next Store Assistant view reads
	 * fresh numbers.
	 */
	public static function flush_cache(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Clear the cached insights whenever WooCommerce records an order or a
	 * stock change, so the summary never lags behind the store.
	 */
	public static function register_cache_hooks(): void {
		$hooks = array(
			'woocommerce_new_order',
			'woocommerce_update_order',
			'woocommerce_order_status_changed',
			'woocommerce_delete_order',
			'woocommerce_trash_order',
			'woocommerce_untrash_order',
			'woocommerce_order_refunded',
			'woocommerce_delete_order_refund',
			'woocommerce_product_set_stock',
			'woocommerce_variation_set_stock',
			'woocommerce_update_product',
			'woocommerce_update_product_variation',
			'woocommerce_new_product_variation',
		);
		foreach ( $hooks as $hook ) {
			add_action( $hook, array( self::class, 'flush_cache' ), 10, 0 );
		}
		// WooCommerce has no hook of its own for a product that is trashed, restored
		// or deleted from the products list.
		foreach ( array( 'trashed_post', 'untrashed_post', 'before_delete_post' ) as $hook ) {
			add_action( $hook, array( self::class, 'flush_cache_for_product' ), 10, 1 );
		}
	}

	/** Clear the cached insights when the post is a product or a variation. */
	public static function flush_cache_for_product( int $post_id ): void {
		if ( in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) ) {
			self::flush_cache();
		}
	}

	/**
	 * Get the store insights summary shown on the Store Assistant overview.
	 *
	 * @return array{ok:bool, dashboard?:array, error?:string}
	 */
	public function dashboard(): array {
		if ( ! $this->is_available() ) {
			return array(
				'ok'    => false,
				'error' => __( 'WooCommerce is not active.', 'whitestudio-ai-site-assistant' ),
			);
		}

		try {
			// Use the store's own "Low stock threshold" from WooCommerce > Settings > Products > Inventory.
			$threshold = max( 0, (int) get_option( 'woocommerce_notify_low_stock_amount', 2 ) );

			// The summary reads every paid order of the month, so it is cached for a
			// few minutes to keep the Store Assistant screen fast on busy stores.
			// A new or changed order or a stock change clears it (see flush_cache()).
			$signature = md5( wp_date( 'Y-m' ) . '|' . $threshold . '|' . get_woocommerce_currency() );
			$cached    = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) && ( $cached['signature'] ?? '' ) === $signature && isset( $cached['dashboard'] ) && is_array( $cached['dashboard'] ) ) {
				return array(
					'ok'        => true,
					'dashboard' => $cached['dashboard'],
				);
			}

			$sales = $this->sales_report();
			$top   = $this->top_products( 5 );
			$low   = $this->low_stock();

			$dashboard = array(
				'sales'        => $sales['ok'] ? $sales['report'] : null,
				'top_products' => $top['ok'] ? $top['products'] : array(),
				'low_stock'    => $low['ok'] ? $low['products'] : array(),
				'currency'     => get_woocommerce_currency(),
			);
			if ( $sales['ok'] && $top['ok'] && $low['ok'] ) {
				set_transient(
					self::CACHE_KEY,
					array(
						'signature' => $signature,
						'dashboard' => $dashboard,
					),
					self::CACHE_TTL
				);
			}

			return array(
				'ok'        => true,
				'dashboard' => $dashboard,
			);

		} catch ( \Throwable $e ) {
			$this->logger->error( 'wc_analytics_dashboard', $e->getMessage() );
			return array(
				'ok'    => false,
				'error' => $e->getMessage(),
			);
		}
	}
}
