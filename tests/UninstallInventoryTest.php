<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Every option and table the plugin declares as a constant must be removed by
 * uninstall.php (T20). Visitor conversations and handoff requests hold personal
 * data, so a table added without an uninstall line would outlive the plugin.
 */
final class UninstallInventoryTest extends TestCase {

	private const ROOT = __DIR__ . '/..';

	/**
	 * Storage constants in includes/: option and table names, keyed by "File::CONST".
	 *
	 * @return array<string,string>
	 */
	private static function declared_storage(): array {
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$code = (string) file_get_contents( $file->getPathname() );
			preg_match_all( "/const\s+(\w*(?:OPTION|OPT|TABLE)\w*)\s*=\s*'(wsaisa_[a-z0-9_]+)'/", $code, $matches, PREG_SET_ORDER );
			foreach ( $matches as $match ) {
				$found[ $file->getBasename( '.php' ) . '::' . $match[1] ] = $match[2];
			}
		}
		return $found;
	}

	public function test_scan_finds_the_known_storage(): void {
		$declared = self::declared_storage();
		$this->assertContains( 'wsaisa_settings', $declared );
		$this->assertContains( 'wsaisa_handoffs', $declared );
		$this->assertContains( 'wsaisa_widget_chats', $declared );
		$this->assertGreaterThanOrEqual( 25, count( $declared ) );
	}

	public function test_uninstall_removes_every_declared_option_and_table(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		$missing   = array();
		foreach ( self::declared_storage() as $where => $name ) {
			if ( ! str_contains( $uninstall, "'" . $name . "'" ) && ! str_contains( $uninstall, '}' . $name . '"' ) ) {
				$missing[] = $where . ' = ' . $name;
			}
		}
		$this->assertSame( array(), $missing, 'uninstall.php does not remove: ' . implode( ', ', $missing ) );
	}

	/**
	 * T21: the explicit list cannot name every row. Earlier versions wrote options
	 * this one no longer declares, and transients are stored under a hashed key, so
	 * uninstall also sweeps both by prefix.
	 */
	public function test_uninstall_sweeps_transients_and_the_frozen_prefix(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		$this->assertStringContainsString( "esc_like( '_transient_wsaisa_' )", $uninstall );
		$this->assertStringContainsString( "esc_like( '_transient_timeout_wsaisa_' )", $uninstall );
		$this->assertStringContainsString( "esc_like( 'wsaisa_' ) . '%'", $uninstall );
	}

	public function test_visitor_data_tables_are_dropped(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS {$wpdb->prefix}wsaisa_widget_chats', $uninstall );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS {$wpdb->prefix}wsaisa_handoffs', $uninstall );
	}

	/** A database user may have the DELETE right and not the DROP right; visitors' contact details must go all the same. */
	public function test_every_table_is_emptied_before_it_is_dropped(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		preg_match_all( '/DROP TABLE IF EXISTS \{\$wpdb->prefix\}(\w+)/', $uninstall, $dropped, PREG_OFFSET_CAPTURE );
		$this->assertCount( 4, $dropped[1] );
		foreach ( $dropped[1] as [ $table, $offset ] ) {
			$emptied = strpos( $uninstall, '"DELETE FROM {$wpdb->prefix}' . $table . '"' );
			$this->assertIsInt( $emptied, $table );
			$this->assertLessThan( $offset, $emptied );
		}
	}

	/** Every cron hook the plugin schedules is unscheduled by uninstall.php and named in the readme. */
	public function test_every_scheduled_hook_is_unscheduled(): void {
		$hooks = array( \WSAISA\Content\ContentHooks::CRON_ACTION, \WSAISA\Frontend\FormShortcode::FORGET_ACTION );
		foreach ( $hooks as $hook ) {
			$this->assertStringContainsString( "wp_unschedule_hook( '" . $hook . "' )", (string) file_get_contents( self::ROOT . '/uninstall.php' ) );
			$this->assertStringContainsString( $hook, (string) file_get_contents( self::ROOT . '/readme.txt' ) );
		}
	}

	/** The readme promises "exactly this" list, so it has to name whatever uninstall.php names. */
	public function test_readme_lists_every_removed_option(): void {
		$readme = (string) file_get_contents( self::ROOT . '/readme.txt' );
		preg_match_all( "/delete_option\( '(wsaisa_[a-z_]+)' \)/", (string) file_get_contents( self::ROOT . '/uninstall.php' ), $matches );
		$this->assertGreaterThan( 25, count( $matches[1] ) );
		foreach ( $matches[1] as $option ) {
			$this->assertStringContainsString( $option, $readme );
		}
	}

	/** Post meta survives the options sweep, so the note about hidden posts needs a line of its own. */
	public function test_the_note_about_hidden_posts_is_removed(): void {
		$key = \WSAISA\Content\PageProbe::HIDDEN_META;
		$this->assertStringContainsString( "delete_post_meta_by_key( '" . $key . "' )", (string) file_get_contents( self::ROOT . '/uninstall.php' ) );
		$this->assertStringContainsString( $key, (string) file_get_contents( self::ROOT . '/readme.txt' ) );
	}

	/** wp_clear_scheduled_hook() without arguments leaves every index job in place, because each one carries its post ID. */
	public function test_index_jobs_are_unscheduled_with_any_arguments(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		$this->assertStringContainsString( "wp_unschedule_hook( 'wsaisa_index_post' )", $uninstall );
		$this->assertStringNotContainsString( "wp_clear_scheduled_hook( '", $uninstall );
	}

	/** Each site of a network has its own tables and options, and deleting one site must drop the same tables. */
	public function test_every_site_of_a_network_is_cleaned(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		$this->assertMatchesRegularExpression( '/get_sites\(.+?switch_to_blog\(.+?wsaisa_uninstall_site\(\);\s+restore_current_blog\(\)/s', $uninstall );
		$plugin = (string) file_get_contents( self::ROOT . '/includes/Core/Plugin.php' );
		$this->assertStringContainsString( "add_filter( 'wpmu_drop_tables', array( Schema::class, 'drop_with_site' ) )", $plugin );
	}
}
