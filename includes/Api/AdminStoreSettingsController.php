<?php
declare(strict_types=1);

namespace WSAISA\Api;

use WSAISA\Connectors\WooCommerceConnector;
use WSAISA\Core\Settings;

/**
 * Restricted updates for the two real Store Assistant preferences.
 *
 * This route is intentionally available to a site administrator even when
 * WooCommerce is currently unavailable. It stores a preference only; it never
 * installs, activates, queries, or changes a WooCommerce product or order.
 */
final class AdminStoreSettingsController {

	public function update( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $request->has_param( 'enabled' ) || ! $request->has_param( 'enable_search' ) ) {
			return $this->error(
				'store_settings_incomplete',
				__( 'Both Store Assistant settings are required.', 'whitestudio-ai-site-assistant' )
			);
		}

		Settings::update(
			array(
				'woocommerce' => array(
					'enabled'       => rest_sanitize_boolean( $request->get_param( 'enabled' ) ),
					'auto_draft'    => true,
					'enable_search' => rest_sanitize_boolean( $request->get_param( 'enable_search' ) ),
					'enable_edit'   => false,
				),
			)
		);

		$settings = WooCommerceConnector::get_settings();

		return new \WP_REST_Response(
			array(
				'ok'       => true,
				'code'     => 'store_settings_updated',
				'settings' => $settings,
			)
		);
	}

	private function error( string $code, string $message ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ok'      => false,
				'code'    => $code,
				'message' => $message,
			),
			400
		);
	}
}
