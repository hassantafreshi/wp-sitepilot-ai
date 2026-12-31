<?php
declare(strict_types=1);

namespace WSAISA\Core;

defined( 'ABSPATH' ) || exit;

use WSAISA\Content\ContentHooks;

/**
 * Runs on plugin deactivation. Keeps user data; only clears scheduled/transient state.
 */
final class Deactivator {

	public static function deactivate(): void {
		ContentHooks::put_queue_away();
		flush_rewrite_rules();
	}
}
