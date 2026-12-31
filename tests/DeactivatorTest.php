<?php
declare(strict_types=1);

// WordPress as Deactivator and FormShortcode see it: a network of three sites with their own cron lists.
namespace WSAISA\Tests {

	final class Wsaisa_Network {
		public static bool $multisite = true;
		public static int $current    = 1;
		/** @var array<int,array<int,array<string,mixed>>> */
		public static array $cron = array();
		/** @var array<int,string[]> */
		public static array $values = array();
		/** @var array<int,array<string,mixed>> */
		public static array $options = array();
		/** @var int[] Sites that turned the plugin on for themselves. */
		public static array $active        = array();
		public static bool $network_active = false;
	}
}

namespace WSAISA\Content {
	use WSAISA\Tests\Wsaisa_Network;

	function _get_cron_array(): array {
		return Wsaisa_Network::$cron[ Wsaisa_Network::$current ];
	}
	function update_option( string $name, mixed $value, bool $autoload = true ): void {
		Wsaisa_Network::$options[ Wsaisa_Network::$current ][ $name ] = $value;
	}
	function wp_unschedule_hook( string $hook ): void {
		\WSAISA\Core\wp_unschedule_hook( $hook );
	}
}

namespace WSAISA\Core {
	use WSAISA\Tests\Wsaisa_Network;

	function is_multisite(): bool {
		return Wsaisa_Network::$multisite;
	}
	function get_sites( array $args ): array {
		return 0 === $args['number'] && 'ids' === $args['fields'] ? array_keys( Wsaisa_Network::$cron ) : array();
	}
	function switch_to_blog( int $site ): void {
		Wsaisa_Network::$current = $site;
	}
	function restore_current_blog(): void {
		Wsaisa_Network::$current = 1;
	}
	function get_option( string $name, mixed $fallback = false ): mixed {
		return 'active_plugins' === $name && in_array( Wsaisa_Network::$current, Wsaisa_Network::$active, true ) ? array( 'a/a.php', WSAISA_BASENAME ) : $fallback;
	}
	function delete_option( string $name ): void {
		unset( Wsaisa_Network::$options[ Wsaisa_Network::$current ][ $name ] );
	}
	function is_plugin_active_for_network( string $plugin ): bool {
		return WSAISA_BASENAME === $plugin && Wsaisa_Network::$network_active;
	}
	function wp_unschedule_hook( string $hook ): void {
		foreach ( Wsaisa_Network::$cron[ Wsaisa_Network::$current ] as $time => $hooks ) {
			unset( Wsaisa_Network::$cron[ Wsaisa_Network::$current ][ $time ][ $hook ] );
		}
	}
}

namespace WSAISA\Frontend {
	use WSAISA\Tests\Wsaisa_Network;

	function _get_cron_array(): array {
		return Wsaisa_Network::$cron[ Wsaisa_Network::$current ];
	}
	function delete_transient( string $key ): void {
		Wsaisa_Network::$values[ Wsaisa_Network::$current ] = array_values( array_diff( Wsaisa_Network::$values[ Wsaisa_Network::$current ], array( $key ) ) );
	}
	function wp_unschedule_hook( string $hook ): void {
		\WSAISA\Core\wp_unschedule_hook( $hook );
	}
}

namespace WSAISA\Tests {
	use PHPUnit\Framework\TestCase;
	use WSAISA\Content\ContentHooks;
	use WSAISA\Core\Deactivator;
	use WSAISA\Frontend\FormShortcode;

	/** Deactivation leaves no unsent form values behind, on one site and on every site of a network. */
	final class DeactivatorTest extends TestCase {

		protected function setUp(): void {
			Wsaisa_Network::$multisite = true;
			Wsaisa_Network::$options   = array_fill( 1, 3, array( 'rewrite_rules' => array( 'wsaisa_form/x' => 'y' ) ) );
			Wsaisa_Network::$active    = array();

			Wsaisa_Network::$network_active = false;
			foreach ( array( 1, 2, 3 ) as $site ) {
				$key                            = 'wsaisa_form_retry_' . $site;
				Wsaisa_Network::$values[ $site ] = array( $key );
				Wsaisa_Network::$cron[ $site ]   = array(
					100 => array(
						FormShortcode::FORGET_ACTION => array( 'a' => array( 'args' => array( $key ) ) ),
						ContentHooks::CRON_ACTION    => array( 'b' => array( 'args' => array( 5 ) ) ),
						'wp_version_check'           => array( 'c' => array( 'args' => array() ) ),
					),
				);
			}
		}

		public function test_every_site_of_a_network_is_cleaned(): void {
			Deactivator::deactivate( true );
			$this->assertSame( array( 1 => array(), 2 => array(), 3 => array() ), Wsaisa_Network::$values );
			foreach ( Wsaisa_Network::$cron as $events ) {
				$this->assertSame( array( 'wp_version_check' ), array_keys( $events[100] ) );
			}
			$this->assertSame( 1, Wsaisa_Network::$current );
			// The waiting index jobs of each site are kept for the next activation; the rewrite rules are not.
			$jobs = array( 'wsaisa_index_queue' => array( array( 100, array( 5 ) ) ) );
			$this->assertSame( array( 1 => $jobs, 2 => $jobs, 3 => $jobs ), Wsaisa_Network::$options );
		}

		public function test_one_site_of_a_network_leaves_the_others_alone(): void {
			Deactivator::deactivate( false );
			$this->assertSame( array( array(), 1, 1 ), array( Wsaisa_Network::$values[1], count( Wsaisa_Network::$values[2] ), count( Wsaisa_Network::$values[3] ) ) );
			$this->assertCount( 3, Wsaisa_Network::$cron[2][100] );
		}

		public function test_a_site_that_keeps_the_plugin_keeps_its_jobs(): void {
			Wsaisa_Network::$active = array( 2 );
			Deactivator::deactivate( true );
			$this->assertSame( array( 1 => 1, 2 => 3, 3 => 1 ), array_map( static fn( array $events ): int => count( $events[100] ), Wsaisa_Network::$cron ) );
			$this->assertSame( array( 'rewrite_rules' ), array_keys( Wsaisa_Network::$options[2] ) );
			$this->assertCount( 1, Wsaisa_Network::$values[2] );

			// The other way round: switched off for one site, but still on for the network.
			$this->setUp();
			Wsaisa_Network::$active         = array( 1 );
			Wsaisa_Network::$network_active = true;
			Deactivator::deactivate( false );
			$this->assertCount( 3, Wsaisa_Network::$cron[1][100] );
		}

		public function test_a_single_site_is_cleaned(): void {
			Wsaisa_Network::$multisite = false;
			Wsaisa_Network::$active    = array( 1 ); // WordPress takes it off the list after the hook.
			Deactivator::deactivate();
			$this->assertSame( array(), Wsaisa_Network::$values[1] );
			$this->assertSame( array( 'wp_version_check' ), array_keys( Wsaisa_Network::$cron[1][100] ) );
		}
	}
}
