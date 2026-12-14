<?php
declare(strict_types=1);
namespace WSAISA\Skills;

/**
 * Allowed values for AI-generated product plans, enforced by
 * ProductPlanValidator.
 */
final class ProductPlanSchema {

	/**
	 * Allowed stock statuses.
	 */
	public const ALLOWED_STOCK = array( 'instock', 'outofstock', 'onbackorder' );
}
