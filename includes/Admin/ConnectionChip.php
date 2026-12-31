<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Core\Settings;
use WSAISA\Providers\ProviderManager;
use WSAISA\Usage\UsageTracker;

/**
 * Derives the header-bar connection chip (mockup `connChip`) from real state.
 *
 * Tones map 1:1 to the mockup: green "{provider} · {model}" when configured,
 * amber "Generation paused — monthly budget used up" when the admin's monthly token budget is used up, red
 * "No AI service yet" or "API key missing" while setup is incomplete.
 */
final class ConnectionChip {

	/**
	 * @return array{tone:string,label:string}
	 */
	public static function derive(): array {
		$missing = ( new ProviderManager() )->missing();
		if ( '' !== $missing ) {
			return array(
				'tone'  => 'err',
				'label' => in_array( $missing, array( 'key', 'connector_key', 'stored_key', 'server_key' ), true ) ? __( 'API key missing', 'whitestudio-ai-site-assistant' ) : __( 'No AI service yet', 'whitestudio-ai-site-assistant' ),
			);
		}

		$tracker = new UsageTracker();
		if ( $tracker->is_exhausted() ) {
			return array(
				'tone'  => 'warn',
				'label' => __( 'Generation paused — monthly budget used up', 'whitestudio-ai-site-assistant' ),
			);
		}

		$preset = Settings::preset( Settings::saved_provider() );
		$label  = (string) ( $preset['label'] ?? '' );
		$model  = (string) Settings::get( 'model', '' );
		$text   = '' !== $model ? $label . ' · ' . $model : $label;

		return array(
			'tone'  => 'ok',
			'label' => $text,
		);
	}
}
