<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Content\HtmlText;

/** Sloppy and hostile HTML has the text that a browser shows; tests/html_text_browser_check.cjs checks the samples in Chromium. */
final class HtmlTextTest extends TestCase {

	/** @return array<string,array{0:string,1:string}> */
	public static function samples(): array {
		$samples = array();
		foreach ( json_decode( (string) file_get_contents( __DIR__ . '/fixtures/html-samples.json' ), true ) as $sample ) {
			$samples[ $sample['name'] ] = array( $sample['html'], $sample['text'] );
		}
		return $samples;
	}

	/** @dataProvider samples */
	public function test_text_is_what_a_browser_shows( string $html, string $text ): void {
		$this->assertSame( $text, implode( ' ', HtmlText::lines( $html ) ) );
	}

	public function test_block_tags_start_a_new_line(): void {
		$this->assertSame( array( 'One two', 'three', 'four &amp; five', 'six' ), HtmlText::lines( "<h2>One <i>two</i></h2>three<br>four &amp; five\r\n<li class=\"\"\">six" ) );
		$this->assertSame( array(), HtmlText::lines( " <p>\n</p><!-- x -->" ) );
	}

	public function test_scripts_are_those_a_browser_runs(): void {
		$html = '<META a="x>y"><!--<script>1</script>--><noscript><meta b></noscript><template><script>2</script></template><script type=a>3<b></SCRIPT ><textarea><script>4</script></textarea><script>5';
		$this->assertSame( array( array( '<META a="x>y">', '' ), array( '<script type=a>', '3<b>' ), array( '<script>', '5' ) ), HtmlText::scripts( $html ) );
	}

	/** @return array<string,array{0:string}> */
	public static function huge_pages(): array {
		$n = 200000;
		return array(
			'text'            => array( str_repeat( 'word <3 ', $n ) ),
			'long word'       => array( str_repeat( 'x', 10 * $n ) ),
			'comments'        => array( str_repeat( '<!-- a > b -->', $n ) ),
			'one comment'     => array( '<!--' . str_repeat( ' - -- <p> ', $n ) . '-->' ),
			'scripts'         => array( str_repeat( '<script>if(a<b)"<\/p>"</script>', $n ) ),
			'one script'      => array( '<script><!--' . str_repeat( ' <script> </script> ', $n ) . '--></script>' ),
			'open tags'       => array( str_repeat( '<a ', $n ) . '>' ),
			'odd quotes'      => array( str_repeat( '<a title=\'Bob\'s "x>', $n ) ),
			'no end tag'      => array( str_repeat( '<svg><title><svg><style>', 2000 ) . '</svg><p>' ),
			'nested elements' => array( str_repeat( '<div><b>', $n ) ),
		);
	}

	/** @dataProvider huge_pages */
	public function test_huge_pages_need_neither_the_compiler_nor_the_limits_of_pcre( string $html ): void {
		$before = array( ini_set( 'pcre.jit', '0' ), ini_set( 'pcre.backtrack_limit', '1000' ) );
		$start  = microtime( true );
		$lines  = HtmlText::lines( $html . '<p>The last words</p>' );
		ini_set( 'pcre.jit', (string) $before[0] );
		ini_set( 'pcre.backtrack_limit', (string) $before[1] );
		$this->assertSame( 'The last words', end( $lines ) );
		$this->assertLessThan( 5, microtime( true ) - $start );
	}
}
