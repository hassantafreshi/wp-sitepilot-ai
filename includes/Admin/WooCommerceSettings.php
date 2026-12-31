<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Hidden alias for the legacy wsaisa-woocommerce URL; opens the Store
 * Assistant "What it can do" tab.
 */
final class WooCommerceSettings {

	public const SLUG = 'wsaisa-woocommerce';

	public function render(): void {
		( new StoreCopilotPage() )->render_tab( 'capabilities' );
	}
}
