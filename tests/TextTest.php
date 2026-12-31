<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Support\Text;

final class TextTest extends TestCase {

	private const ROOT = __DIR__ . '/..';

	public function test_lower(): void {
		$this->assertSame( 'straße ünïcode سلام', Text::lower( 'Straße ÜNÏCODE سلام' ) );
	}

	public function test_from_ai_never_prints_array(): void {
		$this->assertSame( 'a', Text::from_ai( ' a ' ) );
		$this->assertSame( '12.5', Text::from_ai( 12.5 ) );
		$this->assertSame( "one\n\ntwo", Text::from_ai( array( 'one', null, array( 'x' => 'y' ), 'two' ) ) );
		$this->assertSame( 'x, y', Text::from_ai( array( 'x', 'y' ), ', ' ) );
		$this->assertSame( 'Shipping', Text::from_ai( array( 'label' => 'Shipping' ) ) );
		$this->assertSame( '', Text::from_ai( array( 'a' => 1 ) ) );
		$this->assertSame( '', Text::from_ai( true ) );
		$this->assertSame( '', Text::from_ai( null ) );
	}

	public function test_words_of_a_question(): void {
		$this->assertSame( array( 'parking', 'permit', 'much', 'does', 'cost', 'how', '47' ), KnowledgeBase::words( 'How much does a PARKING permit cost? 47 permits' ) );
		$this->assertSame( array( 'مرجوع', 'کالا', 'روز', '۷' ), KnowledgeBase::words( 'کالا تا ۷ روز مرجوع؟ کالا' ) );
		$this->assertContains( '退货', KnowledgeBase::words( '如何退货？' ) );
		$this->assertSame( array(), KnowledgeBase::words( '?! a' ) );
		$this->assertCount( 16, KnowledgeBase::words( implode( ' ', range( 100, 200 ) ) ) );
	}

	/** WordPress has no fallback for these functions, so a host without mbstring would stop with a fatal error. */
	public function test_mbstring_functions_without_a_wordpress_fallback_are_guarded(): void {
		$bare  = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			foreach ( 'php' === $file->getExtension() ? file( $file->getPathname() ) : array() as $number => $line ) {
				if ( preg_match_all( '/\b(mb_\w+)\s*\(/', $line, $matches ) && ! str_contains( $line, 'function_exists' ) && ! preg_match( '/^\s*(?:\*|\/)/', $line )
					&& array() !== array_diff( $matches[1], array( 'mb_substr', 'mb_strlen' ) ) ) {
					$bare[] = $file->getFilename() . ':' . ( $number + 1 );
				}
			}
		}
		$this->assertSame( array(), $bare, 'Use Support\Text or function_exists() for: ' . implode( ', ', $bare ) );
	}
}
