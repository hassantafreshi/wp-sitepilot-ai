<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Efb\EfbCustomizeSkill;
use WSAISA\Skills\AiValue;

/**
 * The owner must be told about every change of an AI reply that is not made.
 */
final class EfbCustomizeReportTest extends TestCase {

	private const FIELDS = array(
		array( 'id' => 'topic', 'label' => 'Topic', 'type' => 'select' ),
		array( 'id' => 'section', 'label' => 'Section', 'type' => 'heading' ),
	);

	public function test_one_operation_object_is_a_list_with_one_item(): void {
		$op = array( 'op' => 'set_form_name', 'value' => 'Contact' );

		$this->assertSame( array( $op ), EfbCustomizeSkill::ops_list( $op ) );
		$this->assertSame( array( $op ), EfbCustomizeSkill::ops_list( array( $op ) ) );
		$this->assertSame( array(), EfbCustomizeSkill::ops_list( 'none' ) );
	}

	public function test_an_empty_label_does_not_wipe_the_field_label(): void {
		foreach ( array( '', '  ', '<b></b>', array( 'x' ) ) as $value ) {
			$result = EfbCustomizeSkill::validate_ops_verbose( array( array( 'op' => 'set_field', 'target' => 'Topic', 'prop' => 'label', 'value' => $value ) ), self::FIELDS );
			$this->assertSame( array(), $result['ops'] );
			$this->assertSame( array( array( 'op' => 'set_field', 'reason' => 'empty_value', 'target' => 'Topic' ) ), $result['dropped'] );
		}

		// A placeholder or a help text may be cleared.
		$result = EfbCustomizeSkill::validate_ops_verbose( array( array( 'op' => 'set_field', 'target' => 'Topic', 'prop' => 'help', 'value' => '' ) ), self::FIELDS );
		$this->assertSame( '', $result['ops'][0]['value'] );
	}

	public function test_a_heading_can_be_renamed_but_not_made_required(): void {
		$result = EfbCustomizeSkill::validate_ops_verbose(
			array(
				array( 'op' => 'set_field', 'target' => 'Section', 'prop' => 'label', 'value' => 'Section two' ),
				array( 'op' => 'set_field', 'target' => 'Section', 'prop' => 'required', 'value' => true ),
			),
			self::FIELDS
		);

		$this->assertCount( 1, $result['ops'] );
		$this->assertSame( 'label', $result['ops'][0]['prop'] );
		$this->assertSame( 'property_not_available_for_type:required:heading', $result['dropped'][0]['reason'] );
		$this->assertSame( 'Section', $result['dropped'][0]['target'] );
	}

	public function test_lists_in_place_of_text_are_missing_values_without_warnings(): void {
		$bad    = array( 'x' );
		$result = EfbCustomizeSkill::validate_ops_verbose(
			array(
				array( 'op' => $bad ),
				array( 'op' => 'set_form_name', 'value' => $bad ),
				array( 'op' => 'set_field', 'target' => $bad, 'prop' => $bad ),
				array( 'op' => 'set_field', 'target' => 'Topic', 'prop' => 'width', 'value' => $bad ),
				array( 'op' => 'set_field_property', 'target' => 'Topic', 'property' => $bad ),
				array( 'op' => 'set_form_property', 'property' => $bad ),
				array( 'op' => 'add_field', 'step_ref' => $bad, 'field' => array( 'type' => $bad, 'label' => $bad, 'width' => $bad ) ),
				array( 'op' => 'add_step', 'label' => $bad, 'step_ref' => $bad ),
				array( 'op' => 'add_option', 'target' => 'Topic', 'value' => $bad ),
			),
			self::FIELDS
		);

		$this->assertSame( array(), $result['ops'] );
		$this->assertCount( 9, $result['dropped'] );
	}

	public function test_ai_values_are_read_by_type(): void {
		$this->assertSame( '', AiValue::text( array( 'a' ) ) );
		$this->assertSame( '', AiValue::text( new \stdClass() ) );
		$this->assertSame( '', AiValue::text( null ) );
		$this->assertSame( '', AiValue::text( true ) );
		$this->assertSame( '5', AiValue::text( 5 ) );
		$this->assertSame( '29.99', AiValue::text( 29.99 ) );
		$this->assertTrue( AiValue::flag( true ) );
		$this->assertTrue( AiValue::flag( 'True' ) );
		$this->assertTrue( AiValue::flag( 1 ) );
		$this->assertFalse( AiValue::flag( 'false' ) );
		$this->assertFalse( AiValue::flag( array( 'x' ) ) );
	}
}
