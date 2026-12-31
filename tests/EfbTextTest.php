<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Efb\EfbCustomizeSkill;
use WSAISA\Efb\EfbFormConverter;
use WSAISA\Efb\EfbFormModel;
use WSAISA\Efb\EfbFormSkill;
use WSAISA\Efb\EfbText;
use WSAISA\Providers\ProviderInterface;

/**
 * No text may reach an Easy Form Builder form that EFB's own Save cannot store.
 */
final class EfbTextTest extends TestCase {

	private const HOSTILE = 'The "x" 5 < 6 > 4 27" r1 " onfocus="a(1)" &quot;q&quot; end\\';

	/** What EFB's editor does on Save: \" becomes " again, then the server decodes it. */
	private function saved_by_efb( array $items ): ?array {
		return json_decode( str_replace( '\\"', '"', (string) json_encode( $items, JSON_UNESCAPED_UNICODE ) ), true );
	}

	private function assert_safe( array $items, string $path ): void {
		array_walk_recursive(
			$items,
			function ( $value ) use ( $path ): void {
				if ( is_string( $value ) ) {
					$this->assertDoesNotMatchRegularExpression( '/["<>]|&(?:quot|lt|gt);|\\\\$/', $value, $path );
				}
			}
		);
		$this->assertSame( $items, $this->saved_by_efb( $items ), $path );
	}

	/** @dataProvider texts */
	public function test_text_reads_the_same_without_forbidden_characters( string $in, string $out ): void {
		$this->assertSame( $out, EfbText::plain( $in ) );
		$this->assertSame( $out, EfbText::plain( $out ), 'Running it twice changes nothing.' );
	}

	public static function texts(): array {
		return array(
			'pair'                => array( 'Your "full" name', 'Your “full” name' ),
			'whole text'          => array( '"Quoted"', '“Quoted”' ),
			'inches'              => array( '15" screen', '15″ screen' ),
			'inches both'         => array( '27" or 32" monitor', '27″ or 32″ monitor' ),
			'inches in a pair'    => array( 'the "15" screen" model', 'the “15″ screen” model' ),
			'number in a pair'    => array( 'Size "12" only', 'Size “12” only' ),
			'persian digits'      => array( 'مانیتور ۲۷" بزرگ', 'مانیتور ۲۷″ بزرگ' ),
			'persian word'        => array( 'فرم "تماس" ما', 'فرم “تماس” ما' ),
			'after a bracket'     => array( '("A")', '(“A”)' ),
			'entities'            => array( 'A &quot;b&quot; &#34;c&#x22; &lt;d&gt;', 'A “b” “c” ‹d›' ),
			'comparison'          => array( '5 < 6 and 7 > 2', '5 ‹ 6 and 7 › 2' ),
			'age options'         => array( '<18', '‹18' ),
			'at least'            => array( '>=18 <= 30', '≥18 ≤ 30' ),
			'arrow'               => array( 'Home -> Office', 'Home → Office' ),
			'tags are removed'    => array( '<b>Bold</b> text', 'Bold text' ),
			'unfinished tag'      => array( 'a <b c', 'a ‹b c' ),
			'closing backslash'   => array( 'Folder C:\\', 'Folder C:' ),
			'inner backslash'     => array( 'C:\\new', 'C:\\new' ),
			'untouched'           => array( "It's 100% «fine» & “good”", "It's 100% «fine» & “good”" ),
		);
	}

	public function test_cutting_a_text_cannot_leave_a_closing_backslash(): void {
		$this->assertSame( 'ab', EfbText::plain( 'ab\\cd', 3 ) );
	}

	public function test_no_field_type_keeps_markup(): void {
		$items = EfbText::structure(
			array(
				array( 'type' => 'html', 'name' => '<i>a</i>', 'value' => '<p class="x">Hi</p>' ),
				array( 'type' => 'text', 'value' => '<p class="x">Hi</p>', 'required' => true, 'size' => 50 ),
			)
		);

		// EFB may hold raw HTML; this plugin never writes any into it.
		$this->assertSame( 'Hi', $items[0]['value'] );
		$this->assertSame( 'a', $items[0]['name'] );
		$this->assertSame( 'Hi', $items[1]['value'] );
		$this->assertTrue( $items[1]['required'] );
		$this->assertSame( 50, $items[1]['size'] );
		$this->assertNotNull( $this->saved_by_efb( $items ) );
	}

	public function test_a_designed_form_survives_efb_save(): void {
		$plan  = array(
			'title'                => self::HOSTILE,
			'confirmation_message' => self::HOSTILE,
			'fields'               => array(
				array( 'type' => 'steps', 'label' => self::HOSTILE ),
				array( 'type' => 'heading', 'label' => self::HOSTILE ),
				array( 'type' => 'textarea', 'label' => self::HOSTILE, 'placeholder' => self::HOSTILE, 'settings' => array( 'help' => self::HOSTILE ) ),
				array( 'type' => 'steps', 'label' => self::HOSTILE ),
				array( 'type' => 'radio', 'label' => self::HOSTILE, 'options' => array( self::HOSTILE, '27" monitor' ) ),
			),
		);
		$items = ( new EfbFormConverter() )->convert( $plan );

		$this->assert_safe( $items, 'convert' );
		$this->assertContains( '27″ monitor', array_column( $items, 'value' ) );

		$converter = new EfbFormConverter();
		$this->assert_safe( array( $converter->build_step( self::HOSTILE ) ), 'build_step' );
		foreach ( $plan['fields'] as $field ) {
			$this->assert_safe( $converter->build_field( $field ), 'build_field ' . $field['type'] );
		}
	}

	public function test_storage_encoding_is_safe_for_any_structure(): void {
		$stored  = EfbFormConverter::encode_for_storage( array( array( 'type' => 'form', 'formName' => self::HOSTILE ), array( 'type' => 'text', 'message' => self::HOSTILE ) ) );
		$decoded = json_decode( str_replace( '\\"', '"', $stored ), true );

		$this->assertIsArray( $decoded );
		$this->assert_safe( $decoded, 'encode_for_storage' );
	}

	public function test_the_reviewed_plan_shows_the_text_that_is_saved(): void {
		$provider = $this->createMock( ProviderInterface::class );
		$provider->method( 'generate_structured_output' )->willReturn(
			array(
				'title'  => 'Survey "A"',
				'fields' => array( array( 'type' => 'radio', 'label' => 'Age < 30?', 'options' => array( '<18', '27" monitor' ) ) ),
			)
		);
		$result = ( new EfbFormSkill( $provider ) )->plan( 'x' );

		$this->assertTrue( $result->ok, implode( ' ', $result->errors ) );
		$this->assertSame( 'Survey “A”', $result->plan['title'] );
		$this->assertSame( 'Age ‹ 30?', $result->plan['fields'][0]['label'] );
		$this->assertSame( array( '‹18', '27″ monitor' ), $result->plan['fields'][0]['options'] );
	}

	public function test_every_edit_operation_is_safe(): void {
		$fields = array(
			array( 'id' => 'a', 'label' => 'Your "full" name', 'type' => 'text' ),
			array( 'id' => 'b', 'label' => 'Topic', 'type' => 'select' ),
		);
		$ops    = array(
			array( 'op' => 'set_form_name', 'value' => self::HOSTILE ),
			array( 'op' => 'set_confirmation', 'value' => self::HOSTILE ),
			array( 'op' => 'set_field', 'target' => 'Your "full" name', 'prop' => 'label', 'value' => self::HOSTILE ),
			array( 'op' => 'set_field', 'target' => 'a', 'prop' => 'placeholder', 'value' => self::HOSTILE ),
			array( 'op' => 'set_field', 'target' => 'a', 'prop' => 'help', 'value' => self::HOSTILE ),
			array( 'op' => 'add_field', 'field' => array( 'type' => 'radio', 'label' => self::HOSTILE, 'placeholder' => self::HOSTILE, 'options' => array( self::HOSTILE ) ) ),
			array( 'op' => 'add_step', 'label' => self::HOSTILE ),
			array( 'op' => 'add_option', 'target' => 'b', 'value' => self::HOSTILE ),
			array( 'op' => 'remove_option', 'target' => 'b', 'value' => self::HOSTILE ),
		);
		$result = EfbCustomizeSkill::validate_ops_verbose( $ops, $fields );

		$this->assertSame( array(), $result['dropped'] );
		$this->assertCount( count( $ops ), $result['ops'] );
		$this->assert_safe( $result['ops'], 'operations' );

		// The label in the open form may still hold straight quotes: it is found all the same.
		$result = EfbCustomizeSkill::validate_ops_verbose( array( array( 'op' => 'set_field_property', 'target' => 'Your "full" name', 'property' => 'hidden', 'value' => true ) ), $fields );
		$this->assertCount( 1, $result['ops'] );
	}

	public function test_every_writable_setting_is_safe(): void {
		$catalog = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/includes/Efb/efb-capability-catalog.json' ), true );
		$seen    = 0;
		foreach ( array( 'set_field_property' => 'field_properties', 'set_form_property' => 'form_properties' ) as $op => $group ) {
			foreach ( array_keys( $catalog[ $group ] ) as $property ) {
				$result = EfbCustomizeSkill::validate_ops_verbose( array( array( 'op' => $op, 'target' => 'a', 'property' => $property, 'value' => self::HOSTILE ) ) );
				$this->assert_safe( $result['ops'], $op . ' ' . $property );
				$seen += count( $result['ops'] );
			}
		}
		$this->assertGreaterThan( 5, $seen, 'The free-text settings accept the cleaned text.' );

		foreach ( EfbFormModel::designable_types() as $type ) {
			$this->assert_safe( EfbCustomizeSkill::settings_for_new_field( array_fill_keys( array_keys( $catalog['field_properties'] ), self::HOSTILE ), $type ), $type );
		}
	}
}
