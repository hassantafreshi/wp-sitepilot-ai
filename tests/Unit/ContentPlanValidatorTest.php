<?php
declare(strict_types=1);

namespace WSAISA\Tests\Unit;

use WSAISA\Skills\ContentPlanValidator;
use PHPUnit\Framework\TestCase;

final class ContentPlanValidatorTest extends TestCase {

	private ContentPlanValidator $validator;

	protected function setUp(): void {
		$this->validator = new ContentPlanValidator();
	}

	public function test_valid_post_plan_is_normalised_and_draft_only(): void {
		$result = $this->validator->validate(
			array(
				'content' => array(
					'post_type'        => 'post',
					'title'            => '<b>Solar consultation</b>',
					'body'             => '<p>A useful introduction.</p>',
					'meta_description' => 'A short description.',
				),
			)
		);
		$this->assertTrue( $result->ok );
		$this->assertSame( 'content_draft', $result->plan['intent'] );
		$this->assertTrue( $result->plan['requires_approval'] );
		$this->assertFalse( $result->plan['publish_permitted'] );
		$this->assertSame( 'Solar consultation', $result->plan['title'] );
	}

	public function test_rejects_unsupported_post_type_and_empty_body(): void {
		$result = $this->validator->validate(
			array(
				'content' => array(
					'post_type' => 'product',
					'title'     => 'Unsafe target',
					'body'      => '<script>alert(1)</script>',
				),
			)
		);
		$this->assertFalse( $result->ok );
		$this->assertNotEmpty( $result->errors );
	}

	/** @param array<string,mixed> $content */
	private function plan( array $content, array $raw = array() ): \WSAISA\Skills\ValidationResult {
		return $this->validator->validate(
			$raw + array( 'content' => $content + array( 'title' => 'About us', 'body' => '<p>Text</p>' ) )
		);
	}

	public function test_a_body_that_is_too_long_is_refused_and_not_cut(): void {
		$this->assertTrue( $this->plan( array( 'body' => '<p>' . str_repeat( 'ش', 29993 ) . '</p>' ) )->ok, 'Exactly 30,000 characters.' );
		$result = $this->plan( array( 'body' => '<p>' . str_repeat( 'ش', 29994 ) . '</p>' ) );
		$this->assertFalse( $result->ok );
		$this->assertStringContainsString( '30,000', $result->errors[0] );
	}

	public function test_a_lone_less_than_sign_does_not_cut_the_text(): void {
		$result = $this->plan(
			array( 'title' => '10 best laptops <$500 in <i>2026</i>', 'excerpt' => 'Price <5 and more', 'meta_description' => 'I <3 it', 'body' => '<p>Width <5 cm and height >3 cm</p>' ),
			array( 'notes' => array( 'Check <10 items', 'Add a photo' ) )
		);
		$this->assertSame( '10 best laptops <$500 in 2026', $result->plan['title'] );
		$this->assertSame( 'Price <5 and more', $result->plan['excerpt'] );
		$this->assertSame( 'I <3 it', $result->plan['meta_description'] );
		$this->assertSame( 'Check <10 items Add a photo', $result->plan['notes'], 'a list of notes is one text' );
		$this->assertStringContainsString( 'Width &lt;5 cm and height', $result->plan['body'] );
	}

	/**
	 * A list where a text belongs counts as missing; it must not become the word "Array".
	 */
	public function test_lists_are_missing_values(): void {
		$bad    = array( 'x' => array( 'y' ) );
		$result = $this->plan( array( 'title' => $bad, 'body' => $bad, 'post_type' => $bad ) );
		$this->assertCount( 3, $result->errors );

		$result = $this->plan(
			array( 'excerpt' => $bad, 'meta_description' => $bad, 'slug' => $bad ),
			array( 'risk_level' => $bad, 'notes' => $bad )
		);
		$this->assertTrue( $result->ok );
		$this->assertSame( '', $result->plan['excerpt'] );
		$this->assertSame( '', $result->plan['meta_description'] );
		$this->assertSame( '', $result->plan['notes'] );
		$this->assertSame( 'medium', $result->plan['risk_level'] );
		$this->assertSame( sanitize_title( 'About us' ), $result->plan['slug'] );
	}
}
