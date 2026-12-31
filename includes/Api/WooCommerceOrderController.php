<?php
declare(strict_types=1);
namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\WooCommerceOrderSkill;
/**
 * REST handler for GET /woocommerce/orders/recent, the read-only recent
 * orders list also rendered on the Store Assistant Orders tab.
 */
class WooCommerceOrderController {

	private WooCommerceOrderSkill $skill;

	public function __construct() {
		$this->skill = new WooCommerceOrderSkill();
	}

	/**
	 * GET /woocommerce/orders/recent
	 */
	public function recent( \WP_REST_Request $req ): \WP_REST_Response {
		$limit  = min( absint( $req->get_param( 'limit' ) ?? 10 ), 50 );
		$result = $this->skill->recent_orders( $limit );
		$status = $result['ok'] ? 200 : 400;
		return new \WP_REST_Response( array_merge( array( 'code' => $result['ok'] ? 'ok' : 'error' ), $result ), $status );
	}
}
