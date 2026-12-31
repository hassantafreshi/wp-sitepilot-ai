<?php

declare(strict_types=1);

namespace WSAISA\Tests;

defined( 'ABSPATH' ) || exit;

use PHPUnit\Framework\TestCase;
use WSAISA\Core\Settings;

final class WidgetColorsTest extends TestCase {

	private static function contrast( string $a, string $b ): float {
		$light = array_map(
			static function ( string $hex ): float {
				$sum = 0.0;
				foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
					$part = hexdec( substr( $hex, 1 + 2 * $i, 2 ) ) / 255;
					$sum += $weight * ( $part <= 0.04045 ? $part / 12.92 : ( ( $part + 0.055 ) / 1.055 ) ** 2.4 );
				}
				return $sum;
			},
			array( $a, $b )
		);

		return ( max( $light ) + 0.05 ) / ( min( $light ) + 0.05 );
	}

	/** A palette saved with the light theme keeps its light backgrounds under the dark one, and the other way round. */
	public function test_text_is_readable_on_every_colour_an_owner_can_save(): void {
		$steps = array( '00', '33', '66', '77', '80', '99', 'cc', 'ff' );
		foreach ( array( 'light', 'dark' ) as $theme ) {
			foreach ( $steps as $r ) {
				foreach ( $steps as $g ) {
					foreach ( $steps as $b ) {
						$background = "#$r$g$b";
						$colors     = array_merge( Settings::widget_derived_colors( '#202a8d', $theme ), array_fill_keys( array( 'panel', 'msgs', 'input', 'user', 'head_from', 'head_to', 'handoff', 'send', 'bubble' ), $background ) );
						$text       = Settings::widget_text_colors( $colors, $theme );
						foreach ( array( 'user_text', 'head_text', 'handoff_text', 'panel_text', 'msgs_text', 'input_text', 'input_secondary', 'input_faint', 'msgs_faint', 'panel_faint' ) as $role ) {
							$this->assertGreaterThanOrEqual( 4.5, self::contrast( $text[ $role ], $background ), "$role on $background, $theme" );
						}
					}
				}
			}
		}
	}

	public function test_a_widget_that_follows_its_theme_keeps_the_colours_of_the_stylesheet(): void {
		$light = Settings::widget_text_colors( Settings::widget_derived_colors( '#202a8d', 'light' ), 'light' );
		$dark  = Settings::widget_text_colors( Settings::widget_derived_colors( '#202a8d', 'dark' ), 'dark' );
		foreach ( array( 'panel', 'msgs', 'input' ) as $part ) {
			$this->assertSame( array( '#1f2937', '#5b5e7d', '#686b8a', '#202a8d' ), array( $light[ $part . '_text' ], $light[ $part . '_secondary' ], $light[ $part . '_faint' ], $light[ $part . '_accent' ] ) );
			$this->assertSame( array( '#f3f4f6', '#9ca3af', '#9098a6', '#e5e7eb' ), array( $dark[ $part . '_text' ], $dark[ $part . '_secondary' ], $dark[ $part . '_faint' ], $dark[ $part . '_accent' ] ) );
		}
		$this->assertSame( array( '#ffffff', '#ffffff' ), array( $light['user_text'], $dark['user_text'] ) );
	}

	/** Links, buttons and icons in the owner's brand colour, on the standard light and dark widget. */
	public function test_every_brand_colour_stays_readable(): void {
		foreach ( array( '#ffe14d', '#ffffff', '#25d366', '#0ea5e9', '#ff455f', '#202a8d', '#000000' ) as $brand ) {
			foreach ( array( 'light', 'dark' ) as $theme ) {
				$colors = Settings::widget_derived_colors( $brand, $theme );
				$text   = Settings::widget_text_colors( $colors, $theme );
				foreach ( array( 'panel', 'msgs', 'input' ) as $part ) {
					$this->assertGreaterThanOrEqual( 4.5, self::contrast( $text[ $part . '_accent' ], $colors[ $part ] ), "$part link, $brand, $theme" );
				}
				$this->assertGreaterThanOrEqual( 4.5, self::contrast( $text['head_text'], $colors['head_from'] ), "header, $brand, $theme" );
				$this->assertGreaterThanOrEqual( 4.5, self::contrast( $text['handoff_text'], $colors['handoff'] ), "button, $brand, $theme" );
				$this->assertGreaterThanOrEqual( 4.5, self::contrast( $text['chip_text'], '#ffffff' ), "suggestion, $brand, $theme" );
				$this->assertGreaterThanOrEqual( 3, self::contrast( $text['send_text'], $colors['send'] ), "send, $brand, $theme" );
				$this->assertGreaterThanOrEqual( 3, self::contrast( $text['bubble_text'], $colors['bubble'] ), "launcher, $brand, $theme" );
			}
		}
		$this->assertSame( '#ffffff', Settings::readable_color( array( '#202a8d', '#3b46b8' ), array( '#ffffff', '#1f2937' ) ) );
		$this->assertSame( '#1f2937', Settings::readable_color( array( '#ffe14d', '#ffffff' ), array( '#ffffff', '#1f2937' ) ) );
	}

	public function test_the_first_wanted_colour_with_enough_contrast_wins(): void {
		$this->assertSame( '#e5e7eb', Settings::readable_color( '#111827', array( '#202a8d', '#e5e7eb' ), 3 ) );
		$this->assertSame( '#000000', Settings::readable_color( '#fff', array( '#ffffff' ) ) );
		$this->assertSame( '#ffffff', Settings::readable_color( '#000', array() ) );
	}

	/** The nonce of a page dies with the login, so every request of every screen has to explain it in the same words. */
	public function test_every_request_of_an_admin_script_explains_an_ended_login(): void {
		$scripts = 0;
		foreach ( (array) glob( WSAISA_DIR . 'assets/admin/*.js' ) as $file ) {
			$code     = (string) file_get_contents( (string) $file );
			$requests = preg_match_all( '/\bfetch\s*\(/', $code );
			if ( $requests > 0 ) {
				++$scripts;
				$this->assertGreaterThanOrEqual( $requests, preg_match_all( '/WSAISAShell\.session\b|responseData\b/', $code ), basename( (string) $file ) );
			}
		}
		$this->assertGreaterThan( 10, $scripts );
	}
}
