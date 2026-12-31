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
			'false'               => array( false, '' ),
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

	/** @dataProvider currencies */
	public function test_another_currency_is_never_read_as_the_stores_own( string $raw, string $value ): void {
		$price = new ProductPrice( 2, '.', ',', array( 'USD', '$', 'US$' ), array( 'EUR', '€', 'CAD', 'C$', 'GBP', '£', 'IRT', 'تومان', 'SEK', 'kr' ), 'USD' );
		$this->assertSame( array( 'value' => $value, 'error' => '' === $value ? ProductPrice::FOREIGN : '' ), $price->parse( $raw ) );
	}

	public static function currencies(): array {
		return array(
			array( '$89', '89' ),
			array( '89 USD', '89' ),
			array( 'US$89', '89' ),
			array( '$29.99 USD', '29.99' ),
			array( '＄89', '89' ),
			array( '89', '89' ),
			array( '89 EUR', '' ),
			array( 'eur 89', '' ),
			array( '€89', '' ),
			array( '29,99 €', '' ),
			array( '￡10', '' ),
			array( 'CA$20', '' ),
			array( 'A$20', '' ),
			array( '$20 CAD', '' ),
			array( '500000 تومان', '' ),
			array( '100 kr', '' ),
			array( '₿1', '' ),
		);
	}

	public function test_an_unknown_word_beside_a_price_is_refused_and_not_ignored(): void {
		$price = new ProductPrice( 2, '.', ',', array( 'USD', '$' ), array( 'EUR', '€' ), 'USD' );
		$this->assertSame( ProductPrice::INVALID, $price->parse( '89 VAT' )['error'] );
		$this->assertSame( ProductPrice::INVALID, $price->parse( '1.5K' )['error'] );
	}

	/** @dataProvider plans */
	public function test_the_plan_has_one_regular_price( array $raw, array $expected, int $warnings ): void {
		$price  = new ProductPrice( 2, '.', ',', array( 'USD', '$' ), array( 'EUR', '€' ), 'USD' );
		$result = ( new \WSAISA\Skills\ProductPlanValidator( $price ) )->normalize( $raw + array( 'name' => 'Cable <2m <b>black</b>' ) );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 'Cable <2m black', $result['plan']['name'] );
		$this->assertSame( $expected, array( $result['plan']['regular_price'], $result['plan']['sale_price'] ) );
		$this->assertCount( $warnings, $result['warnings'] );
	}

	public static function plans(): array {
		return array(
			'regular 0 beside a price'    => array( array( 'regular_price' => 0, 'price' => 29.99 ), array( '29.99', '' ), 0 ),
			'regular 0.00'                => array( array( 'regular_price' => '0.00', 'price' => '29.99' ), array( '29.99', '' ), 0 ),
			'only a price'                => array( array( 'price' => '29.99' ), array( '29.99', '' ), 0 ),
			'free'                        => array( array( 'regular_price' => 0 ), array( '0', '' ), 0 ),
			'sale false'                  => array( array( 'regular_price' => 20, 'sale_price' => false ), array( '20', '' ), 0 ),
			'sale null'                   => array( array( 'regular_price' => 20, 'sale_price' => null ), array( '20', '' ), 0 ),
			'sale none'                   => array( array( 'regular_price' => 20, 'sale_price' => 'None' ), array( '20', '' ), 0 ),
			'sale n/a'                    => array( array( 'regular_price' => 20, 'sale_price' => ' N/A ' ), array( '20', '' ), 0 ),
			'sale dash'                   => array( array( 'regular_price' => 20, 'sale_price' => '-' ), array( '20', '' ), 0 ),
			'another currency'            => array( array( 'regular_price' => '89 EUR', 'price' => '89 EUR' ), array( '', '' ), 1 ),
			'the number without its word' => array( array( 'regular_price' => '89 EUR', 'price' => 89, 'sale_price' => 79 ), array( '', '' ), 1 ),
			'sale in another currency'    => array( array( 'regular_price' => '$89', 'sale_price' => '€79' ), array( '89', '' ), 1 ),
		);
	}

	public function test_a_warning_names_both_currencies(): void {
		$price  = new ProductPrice( 2, '.', ',', array( 'USD', '$' ), array( 'EUR', '€' ), 'USD' );
		$result = ( new \WSAISA\Skills\ProductPlanValidator( $price ) )->normalize( array( 'name' => 'Shirt', 'regular_price' => '€89' ) );
		$this->assertStringContainsString( '“€89”', $result['warnings'][0] );
		$this->assertStringContainsString( 'USD', $result['warnings'][0] );
	}

	public function test_unreadable_sale_prices_are_still_refused(): void {
		$result = ( new \WSAISA\Skills\ProductPlanValidator( new ProductPrice() ) )->normalize( array( 'name' => 'Shirt', 'regular_price' => 20, 'sale_price' => 'soon' ) );
		$this->assertCount( 1, $result['errors'] );
	}

	public function test_currency_words_of_the_store_are_ignored(): void {
		$price = new ProductPrice( 0, '.', ',', array( 'IRT', 'تومان', 'ر.س', 'R$', 'KD' ) );

		$this->assertSame( '250000', $price->parse( '۲۵۰,۰۰۰ تومان' )['value'] );
		$this->assertSame( '120', $price->parse( 'ر.س 120' )['value'] );
		$this->assertSame( '99', $price->parse( 'R$ 99' )['value'] );
		$this->assertSame( ProductPrice::INVALID, $price->parse( '۲۵۰ هزار تومان' )['error'] );
	}
}
