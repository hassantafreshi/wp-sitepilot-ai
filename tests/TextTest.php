<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Security\PlainText;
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

	/** wp_check_invalid_utf8() may return false for such a text before WordPress 6.9. */
	public function test_invalid_utf8_loses_only_the_bad_bytes(): void {
		$this->assertSame( 'caf ok', PlainText::clean( "caf\xE9 ok" ) );
		$this->assertSame( '3<4 & a &lt; %20 &amp;amp; "\'سلام', PlainText::clean( '3<4 & a &lt; %20 &amp;amp; "\'سلام' ) );
		$this->assertSame( '', PlainText::clean( "\xE9" ) );
		$this->assertDoesNotMatchRegularExpression( '/\bwp_check_invalid_utf8\( [^;]*, true \)/', (string) file_get_contents( self::ROOT . '/includes/Security/PlainText.php' ) . file_get_contents( self::ROOT . '/includes/Content/SavedAnswers.php' ) );
	}

	/** @dataProvider texts_with_less_than_signs */
	public function test_without_tags_keeps_a_less_than_sign_that_starts_no_tag( string $text, string $expected ): void {
		$this->assertSame( $expected, Text::without_tags( $text ) );
	}

	public static function texts_with_less_than_signs(): array {
		return array(
			array( '10 best laptops <$500 in 2026', '10 best laptops <$500 in 2026' ),
			array( 'I <3 <b>WordPress</b>', 'I <3 WordPress' ),
			array( 'کابل <2m مشکی', 'کابل <2m مشکی' ),
			array( 'Width <5 and height >3', 'Width <5 and height >3' ),
			array( 'If a <b then', 'If a < b then' ),
			array( 'a<b <i>x</i>', 'a< b x' ),
			array( '<script>alert(1)</script>Name', 'Name' ),
			array( 'A<!-- <b>note</b> -->B', 'AB' ),
			array( '<<b>script>x', '< script>x' ),
			array( 'Photo <img src=x onerror=alert(1)', 'Photo < img src=x onerror=alert(1)' ),
			array( "a \x01b", 'a b' ),
			array( 'Tea &amp; &lt;b&gt;', 'Tea &amp; &lt;b&gt;' ),
		);
	}

	public function test_half_an_emoji_does_not_break_a_json_document(): void {
		$json = '{"a":"x\\ud83d","b":"\\ude00y","c":"\\ud83d\\ude00","d":"C:\\\\ud83d","e":"\\u0633"}';
		$this->assertNull( json_decode( $json ) );
		$this->assertSame(
			array( 'a' => 'x', 'b' => 'y', 'c' => '😀', 'd' => 'C:\\ud83d', 'e' => 'س' ),
			json_decode( Text::without_lone_surrogates( $json ), true )
		);
	}

	public function test_without_markdown(): void {
		foreach ( array(
			"## Hours\n* **Monday** to *Friday*\n+ `10` to 14"    => "Hours\n- Monday to Friday\n- 10 to 14",
			'See [our page](https://example.com/a_b) or __call__ us' => 'See our page or call us',
			'**ارسال** رایگان است'                                => 'ارسال رایگان است',
			'order_id_7 costs 2*3*4 and 5 * 6 * 7'               => 'order_id_7 costs 2*3*4 and 5 * 6 * 7',
			'Plain text.'                                        => 'Plain text.',
		) as $markdown => $plain ) {
			$this->assertSame( $plain, Text::without_markdown( $markdown ) );
		}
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
