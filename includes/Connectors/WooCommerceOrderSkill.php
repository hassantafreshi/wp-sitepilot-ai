<?php
declare(strict_types=1);
namespace WSAISA\Connectors;

defined( 'ABSPATH' ) || exit;

use WSAISA\Logging\Logger;

/**
 * Read-only WooCommerce order lookup for Store Assistant.
 *
 * Lists recent orders (number, date, status, total, customer name) for a
 * store manager. It never changes an order.
 */
class WooCommerceOrderSkill {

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
	 * List orders, newest first by default.
	 *
	 * @param array $args Optional limit, page, orderby and order.
	 * @return array{ok:bool, orders?:array, count?:int, error?:string}
	 */
	public function search_orders( array $args = array() ): array {
		if ( ! $this->is_available() ) {
			return array(
				'ok'    => false,
				'error' => __( 'WooCommerce is not active.', 'whitestudio-ai-site-assistant' ),
			);
		}

		try {
			$order  = strtoupper( (string) ( $args['order'] ?? 'DESC' ) );
			$orders = wc_get_orders(
				array(
					// Refunds are orders of their own type, and the block checkout keeps an
					// unfinished order while a visitor is still filling it in.
					'type'    => 'shop_order',
					'status'  => array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) ),
					'limit'   => min( max( 1, (int) ( $args['limit'] ?? 20 ) ), 100 ),
					'page'    => max( 1, (int) ( $args['page'] ?? 1 ) ),
					'orderby' => sanitize_key( (string) ( $args['orderby'] ?? 'date' ) ),
					'order'   => in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'DESC',
				)
			);
			$result = array();

			foreach ( (array) $orders as $item ) {
				if ( $item instanceof \WC_Order ) {
					$result[] = $this->format_order( $item );
				}
			}

			return array(
				'ok'     => true,
				'orders' => $result,
				'count'  => count( $result ),
			);

		} catch ( \Throwable $e ) {
			$this->logger->error( 'wc_order_search', $e->getMessage() );
			return array(
				'ok'    => false,
				'error' => $e->getMessage(),
			);
		}
	}

	/**
	 * Get the most recent orders.
	 *
	 * @return array{ok:bool, orders?:array, count?:int, error?:string}
	 */
	public function recent_orders( int $limit = 10 ): array {
		return $this->search_orders(
			array(
				'limit'   => $limit,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);
	}

	/**
	 * Format an order for the Store Assistant order list and REST response.
	 *
	 * @return array{id:int,number:string,status:string,total:float,currency:string,date_created:string,timestamp:int,edit_url:string,customer:array{id:int,name:string}}
	 */
	private function format_order( \WC_Order $order ): array {
		return array(
			'id'           => $order->get_id(),
			'number'       => $order->get_order_number(),
			'status'       => $order->get_status(),
			'total'        => (float) $order->get_total(),
			'currency'     => $order->get_currency(),
			'date_created' => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i' ) : '',
			'timestamp'    => $order->get_date_created() ? (int) $order->get_date_created()->getTimestamp() : 0,
			'edit_url'     => $order->get_edit_order_url(),
			'customer'     => array(
				'id'   => $order->get_customer_id(),
				'name' => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			),
		);
	}
}
