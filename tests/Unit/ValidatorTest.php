<?php
declare(strict_types=1);

namespace WSAISA\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WSAISA\Skills\ProductPlanValidator;
use WSAISA\Skills\ProductPrice;

/**
 * Unit tests for ProductPlanValidator.
 */
class ValidatorTest extends TestCase {

	private ProductPlanValidator $validator;

	protected function setUp(): void {
		$this->validator = new ProductPlanValidator();
	}

	/**
	 * Test valid plan passes validation.
	 */
	public function test_valid_plan(): void {
		$plan = array(
			'name'   => 'Test Product',
			'price'  => '29.99',
			'status' => 'draft',
		);

		$result = $this->validator->validate( $plan );

		$this->assertTrue( $result['ok'] );
		$this->assertEmpty( $result['errors'] );
	}

	/**
	 * Test plan without name fails.
	 */
	public function test_invalid_plan_no_name(): void {
		$plan = array(
			'price'  => '29.99',
			'status' => 'draft',
		);

		$result = $this->validator->validate( $plan );

		$this->assertFalse( $result['ok'] );
		$this->assertNotEmpty( $result['errors'] );
	}

	/**
	 * Test plan with invalid price fails.
	 */
	public function test_invalid_plan_bad_price(): void {
		$plan = array(
			'name'   => 'Test Product',
			'price'  => 'abc',
			'status' => 'draft',
		);

		$result = $this->validator->validate( $plan );

		$this->assertFalse( $result['ok'] );
	}

	/**
	 * Test plan with invalid status fails.
	 */
	public function test_invalid_plan_bad_status(): void {
		$plan = array(
			'name'   => 'Test Product',
			'price'  => '29.99',
			'status' => 'invalid_status',
		);

		$result = $this->validator->validate( $plan );

		$this->assertFalse( $result['ok'] );
		$this->assertContains( 'New products are always saved as drafts.', $result['errors'] );
		foreach ( $result['errors'] as $error ) {
			$this->assertStringNotContainsString( 'Phase', $error );
		}
	}

	/**
	 * Test plan with invalid type fails.
	 */
	public function test_invalid_plan_bad_type(): void {
		$plan = array(
			'name'   => 'Test Product',
			'price'  => '29.99',
			'status' => 'draft',
			'type'   => 'invalid_type',
		);

		$result = $this->validator->validate( $plan );

		$this->assertFalse( $result['ok'] );
		$this->assertContains( 'Store Assistant creates simple products only.', $result['errors'] );
	}

	/**
	 * Test sanitize removes HTML.
	 */
	public function test_sanitize_html(): void {
		$raw = array(
			'name' => '<script>alert(1)</script>Test Product',
		);

		$clean = $this->validator->sanitize( $raw );

		$this->assertEquals( 'Test Product', $clean['name'] );
		$this->assertStringNotContainsString( '<script>', $clean['name'] );
	}

	/**
	 * Test sanitize trims price.
	 */
	public function test_sanitize_price(): void {
		$raw = array(
			'price' => '  29.99  ',
		);

		$clean = $this->validator->sanitize( $raw );

		$this->assertEquals( '29.99', $clean['price'] );
	}

	/**
	 * Test sanitize filters categories.
	 */
	public function test_sanitize_categories(): void {
		$raw = array(
			'categories' => array( '1', 'abc', '3' ),
		);

		$clean = $this->validator->sanitize( $raw );

		$this->assertEquals( array( 1, 3 ), $clean['categories'] );
	}

	/**
	 * Sanitize returns only fields that the draft creation applies.
	 */
	public function test_sanitize_drops_unapplied_fields(): void {
		$clean = $this->validator->sanitize(
			array(
				'name'       => 'Mug',
				'tags'       => array( 4 ),
				'image_url'  => 'https://example.test/a.png',
				'dimensions' => array( 'length' => '3' ),
			)
		);

		$this->assertArrayNotHasKey( 'tags', $clean );
		$this->assertArrayNotHasKey( 'image_url', $clean );
		$this->assertArrayNotHasKey( 'dimensions', $clean );
		$this->assertSame( 'draft', $clean['status'] );
		$this->assertSame( 'simple', $clean['type'] );
	}

	/** @return array<string,mixed> */
	private function normalize( array $fields ): array {
		return $this->validator->normalize( array_merge( array( 'name' => 'Mug', 'regular_price' => '29.99' ), $fields ) );
	}

	/**
	 * A model answers with JSON numbers as often as with text.
	 */
	public function test_numbers_are_read_like_text(): void {
		$result = $this->normalize( array( 'price' => 29.99, 'regular_price' => 30, 'sale_price' => 19.5, 'stock_quantity' => '10', 'manage_stock' => 'true', 'sku' => 12345, 'weight' => 0.5 ) );

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( '29.99', $result['plan']['price'] );
		$this->assertSame( '30', $result['plan']['regular_price'] );
		$this->assertSame( '19.5', $result['plan']['sale_price'] );
		$this->assertSame( 10, $result['plan']['stock_quantity'] );
		$this->assertTrue( $result['plan']['manage_stock'] );
		$this->assertSame( '12345', $result['plan']['sku'] );
		$this->assertSame( '0.5', $result['plan']['weight'] );
		$this->assertTrue( $this->validator->validate( $result['plan'] )['ok'], 'The stored plan passes the second check.' );
	}

	public function test_a_sale_price_of_zero_means_no_sale(): void {
		foreach ( array( 0, 0.0, '0', '0.00', '', null ) as $sale ) {
			$result = $this->normalize( array( 'sale_price' => $sale ) );
			$this->assertSame( array(), $result['errors'] );
			$this->assertSame( array(), $result['warnings'] );
			$this->assertSame( '', $result['plan']['sale_price'] );
		}
	}

	public function test_a_sale_price_that_is_not_lower_is_left_out_with_a_warning(): void {
		$result = $this->normalize( array( 'sale_price' => '29.99' ) );
		$this->assertSame( '', $result['plan']['sale_price'] );
		$this->assertCount( 1, $result['warnings'] );
		$this->assertStringContainsString( '29.99', $result['warnings'][0] );
	}

	public function test_an_ambiguous_price_is_refused_with_the_text_in_question(): void {
		$result = $this->normalize( array( 'regular_price' => '1.250' ) );
		$this->assertCount( 1, $result['errors'] );
		$this->assertStringContainsString( '1.250', $result['errors'][0] );
	}

	public function test_a_store_with_three_decimals_keeps_them(): void {
		$validator = new ProductPlanValidator( new ProductPrice( 3, '.', ',' ) );
		$result    = $validator->normalize( array( 'name' => 'Oud', 'regular_price' => '1.250' ) );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( '1.250', $result['plan']['regular_price'] );
		$this->assertTrue( $validator->validate( $result['plan'] )['ok'] );
	}

	/**
	 * A list where a single value belongs is an error of the reply, not of PHP.
	 */
	public function test_lists_are_missing_values(): void {
		$bad    = array( 'x' );
		$result = $this->normalize( array( 'name' => $bad, 'description' => $bad, 'short_description' => $bad, 'price' => $bad, 'sku' => $bad, 'weight' => $bad, 'stock_status' => $bad, 'stock_quantity' => $bad, 'type' => $bad ) );

		$this->assertSame( '', $result['plan']['name'] );
		$this->assertSame( '', $result['plan']['description'] );
		$this->assertSame( '', $result['plan']['sku'] );
		$this->assertContains( 'Product name is required.', $result['errors'] );
		$this->assertContains( 'Price must be a valid number (e.g. 29.99).', $result['errors'] );
		$this->assertContains( 'Stock quantity must be a non-negative integer.', $result['errors'] );
		$this->assertFalse( $this->validator->validate( array( 'name' => 'Mug', 'price' => $bad ) )['ok'] );
	}

	public function test_a_name_of_markup_only_is_missing(): void {
		$this->assertContains( 'Product name is required.', $this->normalize( array( 'name' => '<b></b>' ) )['errors'] );
	}

	public function test_what_the_reply_asks_for_is_still_refused(): void {
		$errors = $this->normalize( array( 'status' => 'publish', 'type' => 'variable', 'stock_status' => 'soon' ) )['errors'];
		$this->assertCount( 3, $errors );
	}

	public function test_a_weight_with_a_unit_is_never_read_in_another_one(): void {
		$this->assertSame( '0.5', $this->normalize( array( 'weight' => '500 g' ) )['plan']['weight'] );
		$this->assertSame( '0.5', $this->normalize( array( 'weight' => '0,5' ) )['plan']['weight'] );
	}
}
