<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Core\Schema;

/**
 * A table's schema version is recorded only after the table was verified
 * (WordPress.org review, December 2026). dbDelta() does not report a refused
 * statement, so recording the version right after it hides the failure for good.
 */
final class SchemaTest extends TestCase {

	private const OPTION = 'wsaisa_test_schema';

	protected function setUp(): void {
		$GLOBALS['wsaisa_test_updated_options'] = array();
	}

	public function test_version_is_not_recorded_when_the_table_was_not_created(): void {
		$this->assertFalse( Schema::ensure( self::OPTION, '1', static fn(): bool => false ) );
		$this->assertArrayNotHasKey( self::OPTION, $GLOBALS['wsaisa_test_updated_options'] );
	}

	public function test_version_is_recorded_after_the_table_was_verified(): void {
		$this->assertTrue( Schema::ensure( self::OPTION, '1', static fn(): bool => true ) );
		$this->assertSame( '1', $GLOBALS['wsaisa_test_updated_options'][ self::OPTION ] );
	}

	/** @return array<string,string> File name => source of every class in includes/ that defines a table. */
	private static function table_classes(): array {
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( __DIR__ . '/../includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$code = 'php' === $file->getExtension() ? (string) file_get_contents( $file->getPathname() ) : '';
			if ( str_contains( $code, '"CREATE TABLE ' ) ) {
				$found[ $file->getBasename() ] = $code;
			}
		}
		return $found;
	}

	public function test_every_table_is_created_through_the_verified_path(): void {
		$classes = self::table_classes();
		$this->assertCount( 4, $classes, 'Add a new table to Schema::ensure_all() and Schema::missing_tables(), then update this number.' );
		$schema = (string) file_get_contents( __DIR__ . '/../includes/Core/Schema.php' );
		foreach ( $classes as $name => $code ) {
			$class = basename( $name, '.php' );
			$this->assertStringNotContainsString( 'dbDelta(', $code, "{$name} must use Schema::create_table()." );
			$this->assertStringContainsString( 'return Schema::create_table(', $code, $name );
			$this->assertStringContainsString( "{$class}::ensure_schema( \$force )", $schema );
			$this->assertStringContainsString( "new {$class}()", $schema );
		}
	}

	/** dbDelta() needs two spaces between PRIMARY KEY and its column list. */
	public function test_table_statements_use_the_format_dbdelta_requires(): void {
		foreach ( self::table_classes() as $name => $code ) {
			$this->assertStringContainsString( 'PRIMARY KEY  (id)', $code, $name );
			$this->assertStringContainsString( 'get_charset_collate()', $code, $name );
		}
	}

	/** The verified column list must name every column of the statement it checks. */
	public function test_verified_columns_match_the_table_statement(): void {
		foreach ( self::table_classes() as $name => $code ) {
			$this->assertSame( 1, preg_match( '/"CREATE TABLE [^(]+\((.*?)PRIMARY KEY/s', $code, $sql ), $name );
			preg_match_all( '/^\s*([a-z_]+) [A-Z]/m', $sql[1], $columns );
			$this->assertSame( 1, preg_match( '/const COLUMNS\s*=\s*(.*?);/', $code, $list ), $name );
			preg_match_all( '/[a-z_]{2,}/', str_replace( 'array(', '', $list[1] ), $declared );
			$this->assertSame( $columns[1], $declared[0], $name );
		}
	}
}
