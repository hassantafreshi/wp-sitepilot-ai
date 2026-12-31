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

	/** EFB refuses to save a form with an empty step. */
	public function test_a_step_that_loses_all_its_fields_is_left_out_with_a_note(): void {
		$step = static fn( string $label, string $ref = '' ): array => array( 'op' => 'add_step', 'label' => $label, 'step_ref' => $ref );
		$add  = static fn( string $type, string $label, string $ref = '' ): array => array( 'op' => 'add_field', 'step_ref' => $ref, 'field' => array( 'type' => $type, 'label' => $label ) );

		// With a reference, without one, with an unknown one, and for a field no edition has.
		foreach ( array( array( 's', 's', 'esign' ), array( '', '', 'esign' ), array( 's', 'x', 'esign' ), array( 's', 's', 'html' ) ) as list( $a, $b, $type ) ) {
			$result = $this->validate( array( $step( 'Sign here', $a ), $add( $type, 'Signature', $b ) ), 1 );
			$this->assertSame( array(), $result['ops'] );
			$this->assertSame( array( 'op' => 'add_step', 'reason' => 'empty_step', 'target' => 'Sign here' ), $result['dropped'][1] );
		}

		// Its place goes to the next step, which then is not one too many.
		$next = $this->validate( array( $step( 'Sign here', 's' ), $add( 'esign', 'Signature', 's' ), $step( 'Address', 'a' ), $add( 'text', 'City', 'a' ) ), 1 );
		$this->assertSame( array( 'add_step', 'add_field' ), array_column( $next['ops'], 'op' ) );
		$this->assertSame( array( 'Address', 'a' ), array( $next['ops'][0]['label'], $next['ops'][1]['step_ref'] ) );
		$this->assertSame( array( 'edition_type:esign', 'empty_step' ), array_column( $next['dropped'], 'reason' ) );

		// Another field keeps the step, an unknown reference included; a step asked for on its own stays too.
		foreach ( array( 's', '', 'x' ) as $ref ) {
			$kept = $this->validate( array( $step( 'Sign here', 's' ), $add( 'esign', 'Signature', 's' ), $add( 'text', 'Place', $ref ) ), 1 );
			$this->assertSame( array( 'add_step', 'add_field' ), array_column( $kept['ops'], 'op' ) );
			$this->assertSame( 's' === $ref, isset( $kept['ops'][1]['step_ref'] ) );
			$this->assertCount( 1, $kept['dropped'] );
		}
		$this->assertSame( array(), $this->validate( array( $step( 'Later' ) ), 1 )['dropped'] );
		$this->assertCount( 1, $this->validate( array( $add( 'esign', 'Signature' ), $step( 'Later' ) ), 1 )['ops'] );
		$this->assertCount( 2, $this->validate( array( $step( 'Sign here', 's' ), $add( 'esign', 'Signature', 's' ) ), 1, null )['ops'] );
	}

	/** Otherwise the old field's step stays empty, or the owner loses a field for nothing. */
	public function test_a_replacement_is_one_change_or_none(): void {
		$rm   = static fn( string $target ): array => array( 'op' => 'remove_field', 'target' => $target );
		$add  = static fn( string $label, string $type = 'text', string $ref = '' ): array => array( 'op' => 'add_field', 'step_ref' => $ref, 'field' => array( 'type' => $type, 'label' => $label ) );
		$step = static fn( string $label, string $ref ): array => array( 'op' => 'add_step', 'label' => $label, 'step_ref' => $ref );
		$read = static fn( array $ops ): array => array_map(
			static fn( array $op ): string => ( $op['label'] ?? $op['target'] ?? $op['field']['label'] ) . ( isset( $op['replaces'] ) ? '<' . implode( ',', $op['replaces'] ) : '' ) . ( empty( $op['beside'] ) ? '' : '~' ),
			$ops
		);

		$cases = array(
			'in the order the prompt asks for' => array( array( 'New<Old' ), array( $rm( 'Old' ), $add( 'New' ) ) ),
			'in the other order'               => array( array( 'New<Old' ), array( $add( 'New' ), $rm( 'Old' ) ) ),
			'two at once'                      => array( array( 'C<A', 'D<B' ), array( $rm( 'A' ), $rm( 'B' ), $add( 'C' ), $add( 'D' ) ) ),
			'one after the other'              => array( array( 'C<A', 'D<B' ), array( $rm( 'A' ), $add( 'C' ), $rm( 'B' ), $add( 'D' ) ) ),
			'two become one'                   => array( array( 'C<A,B' ), array( $rm( 'A' ), $rm( 'B' ), $add( 'C' ) ) ),
			'a split, removal first'           => array( array( 'First<A', 'Last~' ), array( $rm( 'A' ), $add( 'First' ), $add( 'Last' ) ) ),
			'a split, removal last'            => array( array( 'First<A', 'Last~' ), array( $add( 'First' ), $add( 'Last' ), $rm( 'A' ) ) ),
			'a split, removal between'         => array( array( 'First<A', 'Last~' ), array( $add( 'First' ), $rm( 'A' ), $add( 'Last' ) ) ),
			'a split in three'                 => array( array( 'C<A', 'D~', 'E~' ), array( $add( 'C' ), $add( 'D' ), $rm( 'A' ), $add( 'E' ) ) ),
			'two splits, removals last'        => array( array( 'C<A', 'D~', 'E<B', 'F~' ), array( $add( 'C' ), $add( 'D' ), $rm( 'A' ), $add( 'E' ), $add( 'F' ), $rm( 'B' ) ) ),
			'two splits, removals first'       => array( array( 'C<A', 'D~', 'E<B', 'F~' ), array( $rm( 'A' ), $add( 'C' ), $add( 'D' ), $rm( 'B' ), $add( 'E' ), $add( 'F' ) ) ),
			'other changes in between'         => array( array( 'First<A', 'First', 'Last~', 'B' ), array( $add( 'First' ), array( 'op' => 'set_field', 'target' => 'First', 'prop' => 'required', 'value' => true ), $add( 'Last' ), array( 'op' => 'set_field', 'target' => 'B', 'prop' => 'required', 'value' => true ), $rm( 'A' ) ) ),
			'next to an extra field'           => array( array( 'Extra', 'C<A', 'D<B' ), array( $add( 'Extra' ), $rm( 'A' ), $rm( 'B' ), $add( 'C' ), $add( 'D' ) ) ),
			'a split before a new step'        => array( array( 'First<A', 'Last~', 'S', 'City' ), array( $add( 'First' ), $add( 'Last' ), $step( 'S', 's' ), $add( 'City', 'text', 's' ), $rm( 'A' ) ) ),
			'a split after a new step'         => array( array( 'S', 'City', 'First<A', 'Last~' ), array( $step( 'S', 's' ), $add( 'City', 'text', 's' ), $rm( 'A' ), $add( 'First' ), $add( 'Last' ) ) ),
			'a new step without a reference'   => array( array( 'S', 'City', 'Zip', 'C<A' ), array( $step( 'S', '' ), $add( 'City' ), $add( 'Zip' ), $rm( 'A' ), $add( 'C' ) ) ),
			'a split after such a step'        => array( array( 'S', 'City', 'First<A', 'Last~' ), array( $step( 'S', '' ), $add( 'City' ), $rm( 'A' ), $add( 'First' ), $add( 'Last' ) ) ),
			'a new step that needs the field'  => array( array( 'S', 'C<A' ), array( $step( 'S', '' ), $rm( 'A' ), $add( 'C' ) ) ),
			'a removal, then a new step'       => array( array( 'A', 'S', 'C', 'D' ), array( $rm( 'A' ), $step( 'S', '' ), $add( 'C' ), $add( 'D' ) ) ),
			'only the step has a reference'    => array( array( 'A', 'S', 'C', 'D' ), array( $rm( 'A' ), $step( 'S', 's' ), $add( 'C' ), $add( 'D' ) ) ),
			'a new step, then a removal'       => array( array( 'S', 'A', 'C', 'D' ), array( $step( 'S', '' ), $rm( 'A' ), $add( 'C' ), $add( 'D' ) ) ),
			'a filled new step, then a removal' => array( array( 'S', 'C', 'D', 'A' ), array( $step( 'S', '' ), $add( 'C' ), $add( 'D' ), $rm( 'A' ) ) ),
			'two removals, then a new step'    => array( array( 'A', 'B', 'S', 'C', 'D' ), array( $rm( 'A' ), $rm( 'B' ), $step( 'S', '' ), $add( 'C' ), $add( 'D' ) ) ),
			'a new step, the last of two runs' => array( array( 'C<A', 'S', 'D', 'E', 'B' ), array( $add( 'C' ), $rm( 'A' ), $step( 'S', '' ), $add( 'D' ), $add( 'E' ), $rm( 'B' ) ) ),
			'one of the step fields refused'   => array( array( 'A', 'S', 'C', 'D' ), array( $rm( 'A' ), $step( 'S', '' ), $add( 'X', 'esign' ), $add( 'C' ), $add( 'D' ) ) ),
			'the same with a reference'        => array( array( 'A', 'S', 'C', 'D' ), array( $rm( 'A' ), $step( 'S', 's' ), $add( 'X', 'esign', 's' ), $add( 'C', 'text', 's' ), $add( 'D', 'text', 's' ) ) ),
			'a new step after the split'       => array( array( 'First<A', 'Last~', 'S', 'City' ), array( $rm( 'A' ), $add( 'First' ), $add( 'Last' ), $step( 'S', '' ), $add( 'City' ) ) ),
			'a removal after a replacement'    => array( array( 'C<A', 'B' ), array( $rm( 'A' ), $add( 'C' ), $rm( 'B' ) ) ),
			'a step sent as a field between'   => array( array( 'C<A' ), array( $rm( 'A' ), $add( 'Step', 'step' ), $add( 'C' ) ) ),
			'the field without a step first'   => array( array( 'S', 'City', 'C<A' ), array( $step( 'S', 's' ), $rm( 'A' ), $add( 'City', 'text', 's' ), $add( 'C' ) ) ),
		);
		foreach ( $cases as $name => list( $expected, $ops ) ) {
			$this->assertSame( $expected, $read( $this->validate( $ops, 1 )['ops'] ), $name );
		}

		// The old field stays when its replacement is refused, for whatever reason.
		foreach ( array( $add( 'New', 'esign' ), $add( 'New', 'html' ), $add( 'New', 'select' ), $add( '' ) ) as $refused ) {
			$result = $this->validate( array( $rm( 'Old' ), $refused, array( 'op' => 'set_form_name', 'value' => 'X' ) ), 2 );
			$this->assertSame( array( 'set_form_name' ), array_column( $result['ops'], 'op' ) );
			$this->assertSame( array( 'op' => 'remove_field', 'reason' => 'replacement_refused', 'target' => 'Old' ), $result['dropped'][1] );
		}
		// The new fields of one split stay together in every order, also with a new step among the operations.
		$ops = array( $rm( 'A' ), $add( 'First' ), $add( 'Last' ), array( 'op' => 'set_form_name', 'value' => 'X' ), $step( 'S', 's' ), $add( 'City', 'text', 's' ) );
		foreach ( range( 0, 6 ** 6 - 1 ) as $n ) {
			$order = array_map( 'intval', str_split( str_pad( base_convert( (string) $n, 10, 6 ), 6, '0', STR_PAD_LEFT ) ) );
			if ( 6 !== count( array_unique( $order ) ) ) {
				continue;
			}
			$split = array();
			foreach ( $this->validate( array_map( static fn( int $i ): array => $ops[ $i ], $order ), 1 )['ops'] as $op ) {
				if ( in_array( $op['field']['label'] ?? '', array( 'First', 'Last' ), true ) ) {
					$split[] = array( $op['replaces'] ?? array(), ! empty( $op['beside'] ), $op['step_ref'] ?? '' );
				}
			}
			$this->assertSame( array( array( array( 'A' ), false, '' ), array( array(), true, '' ) ), $split, implode( ',', $order ) );
		}

		// A new step the edition refuses, written without a reference: it changes nothing for the split.
		$more  = array( $step( 'More', '' ), $add( 'Rating' ) );
		$parts = array( 'rm' => array( $rm( 'A' ) ), 'more' => $more, 'first' => array( $add( 'First' ) ), 'last' => array( $add( 'Last' ) ) );
		foreach ( array( 'more rm first last', 'rm first last more', 'first last rm more', 'first rm last more', 'first last more rm', 'first more rm last' ) as $order ) {
			$ops    = array_merge( ...array_map( static fn( string $part ): array => $parts[ $part ], explode( ' ', $order ) ) );
			$result = $read( $this->validate( $ops, 2 )['ops'] );
			$this->assertSame( array( 'First<A', 'Last~' ), array_values( array_diff( $result, array( 'Rating' ) ) ), $order );
			$this->assertContains( 'Rating', $result, $order );
		}
		$this->assertSame( array( 'First<A', 'Last~' ), $read( $this->validate( array( $step( 'More', '' ), $rm( 'A' ), $add( 'First' ), $add( 'Last' ) ), 2 )['ops'] ) );

		// Without the field that takes the old place there is nothing to stand beside.
		$split = $this->validate( array( $add( 'New', 'esign' ), $add( 'Other' ), $rm( 'Old' ) ), 2 );
		$this->assertSame( array( 'Other' ), $read( $split['ops'] ) );
		$this->assertSame( 'replacement_refused', $split['dropped'][1]['reason'] );
		$partly = $this->validate( array( $rm( 'A' ), $rm( 'B' ), $add( 'C' ), $add( 'D', 'esign' ) ), 2 );
		$this->assertSame( array( 'C<A' ), $read( $partly['ops'] ) );
		$this->assertSame( 'B', $partly['dropped'][1]['target'] );

		// So does the one whose replacement is beyond the number of changes per message.
		$long = array_merge( array_fill( 0, 19, array( 'op' => 'set_form_name', 'value' => 'X' ) ), array( $rm( 'Old' ), $add( 'New' ) ) );
		$this->assertNotContains( 'remove_field', array_column( $this->validate( $long, 1 )['ops'], 'op' ) );

		// A field moved to a step the edition does not allow goes into the last step, not back to its place.
		$moved = $this->validate( array( $step( 'Three', 't' ), $rm( 'Zip' ), $add( 'Zip', 'text', 't' ) ), 2 );
		$this->assertSame( array( 'Zip', 'Zip' ), $read( $moved['ops'] ) );
		$this->assertSame( array( 'remove_field' ), array_column( $this->validate( array( $rm( 'Old' ) ), 2 )['ops'], 'op' ) );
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
