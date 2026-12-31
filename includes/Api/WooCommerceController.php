<?php
declare(strict_types=1);
namespace WSAISA\Api;

defined( 'ABSPATH' ) || exit;

use WSAISA\Connectors\WooCommerceConnector;
use WSAISA\Connectors\WooCommerceProductSkill;
use WSAISA\Security\PlainText;

/**
 * REST controller for WooCommerce AI operations.
 */
final class WooCommerceController {

	/**
	 * GET /woocommerce/check — Check WooCommerce status.
	 */
	public function check(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ok'     => true,
				'code'   => 'ok',
				'health' => WooCommerceConnector::get_health(),
			)
		);
	}

	/**
	 * POST /woocommerce/plan — Generate a product plan via AI.
	 */
	public function plan( \WP_REST_Request $req ): \WP_REST_Response {
		// As typed: sanitize_text_field() would drop everything after a "<", as in "height <10 cm".
		$prompt = PlainText::clean( $req->get_param( 'prompt' ) );
		if ( '' === $prompt ) {
			return new \WP_REST_Response(
				array(
					'ok'     => false,
					'code'   => 'empty',
					'errors' => array( __( 'Please describe the product draft you want to create.', 'whitestudio-ai-site-assistant' ) ),
				),
				400
			);
		}
		if ( mb_strlen( $prompt ) > 2000 ) {
			return new \WP_REST_Response(
				array(
					'ok'     => false,
					'code'   => 'prompt_too_long',
					'errors' => array( __( 'Your product request is too long.', 'whitestudio-ai-site-assistant' ) ),
				),
				400
			);
		}
		$skill = new WooCommerceProductSkill();
		$r     = $skill->plan( $prompt );

		$status = ! empty( $r['ok'] ) ? 200 : ( 'usage_cap_reached' === (string) ( $r['code'] ?? '' ) ? 429 : 400 );

		return new \WP_REST_Response( $r, $status );
	}

	/**
	 * POST /woocommerce/execute — Execute an approved product plan.
	 */
	public function execute( \WP_REST_Request $req ): \WP_REST_Response {
		$action_id = sanitize_text_field( $req->get_param( 'action_id' ) ?? '' );
		if ( '' === trim( $action_id ) ) {
			return new \WP_REST_Response(
				array(
					'ok'     => false,
					'code'   => 'empty',
					'errors' => array( 'Action ID required.' ),
				),
				400
			);
		}

		$skill = new WooCommerceProductSkill();
		$r     = $skill->execute( $action_id );

		return new \WP_REST_Response( $r, $r['ok'] ? 200 : 400 );
	}

	/**
	 * GET /woocommerce/categories — Get product categories.
	 */
	public function categories(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ok'         => true,
				'code'       => 'ok',
				'categories' => WooCommerceConnector::get_categories(),
			)
		);
	}
}
