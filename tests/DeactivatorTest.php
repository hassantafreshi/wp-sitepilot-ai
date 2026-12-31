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
	function flush_rewrite_rules(): void {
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
			Wsaisa_Network::$options   = array();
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
			// The waiting index jobs of each site are kept for the next activation.
			$jobs = array( 'wsaisa_index_queue' => array( array( 100, array( 5 ) ) ) );
			$this->assertSame( array( 1 => $jobs, 2 => $jobs, 3 => $jobs ), Wsaisa_Network::$options );
		}

		public function test_one_site_of_a_network_leaves_the_others_alone(): void {
			Deactivator::deactivate( false );
			$this->assertSame( array( array(), 1, 1 ), array( Wsaisa_Network::$values[1], count( Wsaisa_Network::$values[2] ), count( Wsaisa_Network::$values[3] ) ) );
			$this->assertCount( 3, Wsaisa_Network::$cron[2][100] );
		}

		public function test_a_single_site_is_cleaned(): void {
			Wsaisa_Network::$multisite = false;
			Deactivator::deactivate();
			$this->assertSame( array(), Wsaisa_Network::$values[1] );
			$this->assertSame( array( 'wp_version_check' ), array_keys( Wsaisa_Network::$cron[1][100] ) );
		}
	}
}
