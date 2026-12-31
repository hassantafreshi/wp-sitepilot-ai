<?php
declare(strict_types=1);
namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\WooCommerceAnalyticsSkill;

/**
 * REST handler for GET /woocommerce/analytics/dashboard, the store insights
 * summary also rendered on the Store Assistant overview.
 */
class WooCommerceAnalyticsController {

	private WooCommerceAnalyticsSkill $skill;

	public function __construct() {
		$this->skill = new WooCommerceAnalyticsSkill();
	}

	/**
	 * GET /woocommerce/analytics/dashboard
	 */
	public function dashboard(): \WP_REST_Response {
		$result = $this->skill->dashboard();
		$status = $result['ok'] ? 200 : 400;
		return new \WP_REST_Response( array_merge( array( 'code' => $result['ok'] ? 'ok' : 'error' ), $result ), $status );
	}
}
