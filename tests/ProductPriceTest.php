<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Skills\ProductPrice;

/**
 * A price an AI wrote is read by one rule, and refused when it can mean two amounts.
 */
final class ProductPriceTest extends TestCase {

	/** @dataProvider readable */
	public function test_reads_what_an_ai_really_returns( $raw, string $expected ): void {
		$price = new ProductPrice();
		$this->assertSame( array( 'value' => $expected, 'error' => '' ), $price->parse( $raw ) );
		if ( '' !== $expected ) {
			$this->assertTrue( $price->is_canonical( $expected ) );
		}
	}

	public static function readable(): array {
		return array(
			'float'               => array( 29.99, '29.99' ),
			'float noise'         => array( 0.1 + 0.2, '0.3' ),
			'int'                 => array( 30, '30' ),
			'int ending in zero'  => array( 1200, '1200' ),
			'zero'                => array( 0, '0' ),
			'none'                => array( null, '' ),
			'empty'               => array( '  ', '' ),
			'text'                => array( '29.99', '29.99' ),
			'spaces around'       => array( '  29.99  ', '29.99' ),
			'symbol'              => array( '$29.99', '29.99' ),
			'letters and symbol'  => array( 'US$29.99', '29.99' ),
			'symbol and code'     => array( '$29.99 USD', '29.99' ),
			'symbol after'        => array( '29,99 €', '29.99' ),
			'code'                => array( 'USD 29.99', '29.99' ),
			'code after'          => array( '29.99 EUR', '29.99' ),
			'decimal comma'       => array( '29,99', '29.99' ),
			'one decimal'         => array( '29,9', '29.9' ),
			'english thousands'   => array( '1,299.00', '1299.00' ),
			'german thousands'    => array( '1.299,00', '1299.00' ),
			'store thousands'     => array( '1,250', '1250' ),
			'repeated comma'      => array( '1,250,000', '1250000' ),
			'repeated dot'        => array( '1.250.000', '1250000' ),
			'long whole part'     => array( '1299.000', '1299' ),
			'leading zero'        => array( '0.250', '0.25' ),
			'spaces in thousands' => array( "1\u{202f}299,50 €", '1299.50' ),
			'swiss'               => array( "1'299.50", '1299.50' ),
			'persian'             => array( '۱۲۹٬۰۰۰', '129000' ),
			'persian decimal'     => array( '۲۹٫۹۹', '29.99' ),
			'leading zeros'       => array( '007', '7' ),
		);
	}

	/** @dataProvider unreadable */
	public function test_refuses_everything_else( $raw ): void {
		$this->assertSame( array( 'value' => '', 'error' => ProductPrice::INVALID ), ( new ProductPrice() )->parse( $raw ) );
	}

	public static function unreadable(): array {
		return array(
			array( 'abc' ),
			array( array( '29.99' ) ),
			array( true ),
			array( -5 ),
			array( '-5' ),
			array( NAN ),
			array( 29.999 ),
			array( '1299.999' ),
			array( '1.5k' ),
			array( '10-20' ),
			array( '2 for 10' ),
			array( 'from 10' ),
			array( '۲۵۰ هزار تومان' ),
			array( '1,2,3' ),
			array( '12,34,567' ),
			array( '1,299.00.5' ),
			array( '29.' ),
			array( '$' ),
		);
	}

	/** @dataProvider three_digits */
	public function test_three_digits_after_one_separator_follow_the_store( int $decimals, string $decimal, string $thousand, string $raw, string $value ): void {
		$this->assertSame(
			array( 'value' => $value, 'error' => '' === $value ? ProductPrice::AMBIGUOUS : '' ),
			( new ProductPrice( $decimals, $decimal, $thousand ) )->parse( $raw )
		);
	}

	public static function three_digits(): array {
		return array(
			'us, comma'                       => array( 2, '.', ',', '1,250', '1250' ),
			'us, dot'                         => array( 2, '.', ',', '1.250', '' ),
			'german, dot'                     => array( 2, ',', '.', '1.250', '1250' ),
			'german, comma'                   => array( 2, ',', '.', '1,250', '' ),
			'french, comma'                   => array( 2, ',', ' ', '1,250', '' ),
			'no decimals, dot'                => array( 0, '.', ',', '1.250', '1250' ),
			'no decimals, comma'              => array( 0, ',', '.', '1,250', '1250' ),
			'three decimals, dot'             => array( 3, '.', ',', '1.250', '1.250' ),
			'three decimals, comma'           => array( 3, '.', ',', '1,250', '1250' ),
			'three decimals, decimal comma'   => array( 3, ',', '.', '1,250', '1.250' ),
			'three decimals, dot separates'   => array( 3, ',', '.', '1.250', '' ),
			'three decimals, no thousands'    => array( 3, '.', '', '1,250', '' ),
		);
	}

	public function test_currency_words_of_the_store_are_ignored(): void {
		$price = new ProductPrice( 0, '.', ',', array( 'IRT', 'تومان', 'ر.س', 'R$', 'KD' ) );

		$this->assertSame( '250000', $price->parse( '۲۵۰,۰۰۰ تومان' )['value'] );
		$this->assertSame( '120', $price->parse( 'ر.س 120' )['value'] );
		$this->assertSame( '99', $price->parse( 'R$ 99' )['value'] );
		$this->assertSame( ProductPrice::INVALID, $price->parse( '۲۵۰ هزار تومان' )['error'] );
	}
}
