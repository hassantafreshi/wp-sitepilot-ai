<?php
declare(strict_types=1);

namespace WSAISA\Admin;

/**
 * Hidden compatibility alias for bookmarked legacy WooCommerce AI URLs.
 *
 * The old screen promised editing and bulk operations that Phase 1 does not
 * ship. It now opens the canonical Store Assistant capability tab instead.
 */
final class WooCommerceSettings {

	public const SLUG = 'wsaisa-woocommerce';

	public function render(): void {
		( new StoreCopilotPage() )->render_tab( 'capabilities' );
	}
}
