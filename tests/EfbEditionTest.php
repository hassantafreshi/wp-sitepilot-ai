<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Efb\EfbCustomizeSkill;
use WSAISA\Efb\EfbEdition;
use WSAISA\Efb\EfbFormConverter;

/**
 * The free edition of Easy Form Builder allows two steps and refuses to save its paid fields.
 * Whatever does not fit is merged or left out, and the owner is told.
 */
final class EfbEditionTest extends TestCase {

	private const FREE = array(
		'max_steps'  => 2,
		'types'      => array( 'esign' ),
		'properties' => array( 'mobile_width', 'loading_color' ),
	);

	/** @param array<int,array<string,mixed>> $fields */
	private function fit( array $fields, ?array $limits = self::FREE ): array {
		return EfbEdition::fit_plan( array( 'title' => 'Booking', 'fields' => $fields ), $limits );
	}

	public function test_without_efb_there_are_no_limits(): void {
		$this->assertSame( array( 'max_steps' => 0, 'types' => array(), 'properties' => array() ), EfbEdition::limits() );
		$this->assertSame( '', EfbEdition::prompt_rules() );

		$fields = array(
			array( 'type' => 'text', 'label' => 'A' ),
			array( 'type' => 'steps', 'label' => 'Two' ),
			array( 'type' => 'esign', 'label' => 'B', 'settings' => array( 'mobile_width' => 'half' ) ),
			array( 'type' => 'steps', 'label' => 'Three' ),
			array( 'type' => 'text', 'label' => 'C' ),
		);
		$result = $this->fit( $fields, null );
		$this->assertSame( $fields, $result['plan']['fields'] );
		$this->assertSame( array(), $result['notes'] );
		$this->assertTrue( $result['usable'] );
	}

	public function test_steps_beyond_the_second_are_merged_into_it(): void {
		$result = $this->fit(
			array(
				// This first break only titles page one.
				array( 'type' => 'steps', 'label' => 'One' ),
				array( 'type' => 'text', 'label' => 'A' ),
				array( 'type' => 'steps', 'label' => 'Two' ),
				array( 'type' => 'text', 'label' => 'B' ),
				array( 'type' => 'steps', 'label' => 'Three' ),
				array( 'type' => 'text', 'label' => 'C' ),
				array( 'type' => 'steps', 'label' => 'Four' ),
				array( 'type' => 'text', 'label' => 'D' ),
			)
		);

		$this->assertSame( array( 'One', 'A', 'Two', 'B', 'C', 'D' ), array_column( $result['plan']['fields'], 'label' ) );
		$this->assertCount( 2, $result['notes'] );
		$this->assertStringContainsString( 'Three', $result['notes'][0] );
		$this->assertStringContainsString( '2 steps', $result['notes'][0] );

		$items = ( new EfbFormConverter() )->convert( $result['plan'] );
		$this->assertSame( '2', $items[0]['steps'] );
		$this->assertSame( '2', end( $items )['step'] );
		$this->assertSame( array(), $this->fit( $result['plan']['fields'] )['notes'], 'Fitting twice changes nothing more.' );
	}

	public function test_paid_fields_and_settings_are_left_out_and_named(): void {
		$result = $this->fit(
			array(
				array( 'type' => 'text', 'label' => 'Name', 'settings' => array( 'mobile_size' => 'half', 'maximum' => 20 ) ),
				array( 'type' => 'esign', 'label' => 'Signature' ),
			)
		);

		$this->assertSame( array( 'Name' ), array_column( $result['plan']['fields'], 'label' ) );
		$this->assertSame( array( 'maximum' => 20 ), $result['plan']['fields'][0]['settings'] );
		$this->assertStringContainsString( 'mobile width', $result['notes'][0] );
		$this->assertStringContainsString( 'Signature', $result['notes'][1] );
		$this->assertTrue( $result['usable'] );
	}

	public function test_a_form_without_a_question_is_not_proposed(): void {
		$this->assertFalse( $this->fit( array( array( 'type' => 'heading', 'label' => 'Sign here' ), array( 'type' => 'esign', 'label' => 'Signature' ) ) )['usable'] );
	}

	/** @param array<int,array<string,mixed>> $ops */
	private function validate( array $ops, int $steps, ?array $limits = self::FREE ): array {
		return EfbCustomizeSkill::validate_ops_verbose( $ops, array( array( 'id' => 'name', 'label' => 'Name', 'type' => 'text' ) ), $steps, $limits );
	}

	public function test_an_open_form_gets_no_third_step_and_its_fields_go_into_the_last_one(): void {
		$ops = array(
			array( 'op' => 'add_step', 'label' => 'Two', 'step_ref' => 'two' ),
			array( 'op' => 'add_step', 'label' => 'Three', 'step_ref' => 'three' ),
			array( 'op' => 'add_field', 'step_ref' => 'three', 'field' => array( 'type' => 'text', 'label' => 'City' ) ),
		);

		$one = $this->validate( $ops, 1 );
		$this->assertSame( array( 'add_step', 'add_field' ), array_column( $one['ops'], 'op' ) );
		$this->assertArrayNotHasKey( 'step_ref', $one['ops'][1] );
		$this->assertSame( array( array( 'op' => 'add_step', 'reason' => 'edition_steps:2', 'target' => 'Three' ) ), $one['dropped'] );

		// A form made with the paid edition keeps its three steps; only another one is refused.
		$three = $this->validate( array_merge( $ops, array( array( 'op' => 'set_field', 'target' => 'Name', 'prop' => 'required', 'value' => true ) ) ), 3 );
		$this->assertSame( array( 'add_field', 'set_field' ), array_column( $three['ops'], 'op' ) );
		$this->assertCount( 2, $three['dropped'] );

		$paid = $this->validate( $ops, 3, null );
		$this->assertCount( 3, $paid['ops'] );
		$this->assertSame( 'three', $paid['ops'][2]['step_ref'] );
	}

	public function test_paid_fields_and_settings_are_refused_in_an_open_form(): void {
		$ops    = array(
			array( 'op' => 'add_field', 'field' => array( 'type' => 'esign', 'label' => 'Signature' ) ),
			array( 'op' => 'set_field_property', 'target' => 'Name', 'property' => 'mobile_width', 'value' => 'half' ),
			array( 'op' => 'set_form_property', 'property' => 'loading_color', 'value' => '#ff0000' ),
		);
		$result = $this->validate( $ops, 1 );
		$this->assertSame( array(), $result['ops'] );
		$this->assertSame( array( 'edition_type:esign', 'edition_property:mobile_width', 'edition_property:loading_color' ), array_column( $result['dropped'], 'reason' ) );
		$this->assertSame( array( 'Signature', 'Name', '' ), array_column( $result['dropped'], 'target' ) );
		$this->assertCount( 3, $this->validate( $ops, 1, null )['ops'] );
	}
}
