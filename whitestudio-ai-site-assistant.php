<?php
/**
 * Plugin Name: WhiteStudio AI Site Assistant
 * Plugin URI: https://aiss.whitestudio.team
 * Description: Safe AI assistant for email forms, voice commands, Easy Form Builder, and WooCommerce product drafts.
 * Version: 0.0.1
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * Author: WhiteStudio
 * Author URI: https://whitestudio.team
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: whitestudio-ai-site-assistant
 * Domain Path: /languages
 *
 * @package WhiteStudio_AI_Site_Assistant
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WSAISA_VERSION', '0.0.1' );
define( 'WSAISA_FILE', __FILE__ );
define( 'WSAISA_DIR', plugin_dir_path( __FILE__ ) );
define( 'WSAISA_URL', plugin_dir_url( __FILE__ ) );
define( 'WSAISA_BASENAME', plugin_basename( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix   = 'WSAISA\\';
		$base_dir = WSAISA_DIR . 'includes/';
		if ( strncmp( $prefix, $class_name, strlen( $prefix ) ) !== 0 ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

// Composer fallback. The path is not held in a plugin-scope variable, which
// would land in the global namespace unprefixed.
if ( is_readable( WSAISA_DIR . 'vendor/autoload.php' ) ) {
	require WSAISA_DIR . 'vendor/autoload.php';
}

register_activation_hook( __FILE__, array( \WSAISA\Core\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \WSAISA\Core\Deactivator::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\WSAISA\Core\Plugin::instance()->boot();
	}
);
