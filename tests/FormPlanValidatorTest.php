<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Skills\FormPlanSchema;
use WSAISA\Skills\FormPlanValidator;

final class FormPlanValidatorTest extends TestCase {

	private FormPlanValidator $validator;

	protected function setUp(): void {
		$this->validator = new FormPlanValidator();
	}

	public function test_valid_contact_form_passes_and_normalizes(): void {
		$raw = array(
			'form'       => array(
				'title'  => 'Contact form',
				'fields' => array(
					array(
						'type'     => 'text',
						'label'    => 'Full Name',
						'required' => true,
					),
					array(
						'type'  => 'email',
						'label' => 'Email',
					),
					array(
						'type'    => 'select',
						'label'   => 'Topic',
						'options' => array( 'Sales', 'Support', 'Support' ),
					),
				),
			),
			'risk_level' => 'medium',
		);

		$result = $this->validator->validate( $raw );

		$this->assertTrue( $result->ok, implode( ' ', $result->errors ) );
		$this->assertSame( 'Contact form', $result->plan['title'] );
		$this->assertCount( 3, $result->plan['fields'] );
		$this->assertSame( 'full_name', $result->plan['fields'][0]['key'] );
		$this->assertTrue( $result->plan['fields'][0]['required'] );
		// Options deduped.
		$this->assertSame( array( 'Sales', 'Support' ), $result->plan['fields'][2]['options'] );
		// Always requires approval.
		$this->assertTrue( $result->plan['requires_approval'] );
	}

	public function test_missing_title_fails(): void {
		$result = $this->validator->validate(
			array( 'fields' => array( array( 'type' => 'text', 'label' => 'Name' ) ) )
		);
		$this->assertFalse( $result->ok );
		$this->assertNotEmpty( $result->errors );
	}

	public function test_no_fields_fails(): void {
		$result = $this->validator->validate( array( 'title' => 'Empty', 'fields' => array() ) );
		$this->assertFalse( $result->ok );
	}

	public function test_forbidden_payment_field_is_rejected(): void {
		$result = $this->validator->validate(
			array(
				'title'  => 'Donate',
				'fields' => array(
					array( 'type' => 'text', 'label' => 'Name' ),
					array( 'type' => 'payment', 'label' => 'Card' ),
				),
			)
		);
		$this->assertFalse( $result->ok );
		$this->assertStringContainsStringIgnoringCase( 'forbidden', implode( ' ', $result->errors ) );
	}

	public function test_password_field_is_rejected(): void {
		$result = $this->validator->validate(
			array(
				'title'  => 'Login',
				'fields' => array( array( 'type' => 'password', 'label' => 'Password' ) ),
			)
		);
		$this->assertFalse( $result->ok );
	}

	public function test_unsupported_type_is_rejected(): void {
		$result = $this->validator->validate(
			array(
				'title'  => 'Weird',
				'fields' => array( array( 'type' => 'signature', 'label' => 'Sign here' ) ),
			)
		);
		$this->assertFalse( $result->ok );
	}

	public function test_select_without_options_is_rejected(): void {
		$result = $this->validator->validate(
			array(
				'title'  => 'Pick',
				'fields' => array( array( 'type' => 'select', 'label' => 'Choose' ) ),
			)
		);
		$this->assertFalse( $result->ok );
	}

	public function test_duplicate_labels_get_unique_keys(): void {
		$result = $this->validator->validate(
			array(
				'title'  => 'Dupes',
				'fields' => array(
					array( 'type' => 'text', 'label' => 'Name' ),
					array( 'type' => 'text', 'label' => 'Name' ),
				),
			)
		);
		$this->assertTrue( $result->ok, implode( ' ', $result->errors ) );
		$this->assertSame( 'name', $result->plan['fields'][0]['key'] );
		$this->assertSame( 'name_2', $result->plan['fields'][1]['key'] );
	}

	public function test_invalid_risk_defaults_to_medium(): void {
		$result = $this->validator->validate(
			array(
				'title'      => 'X',
				'fields'     => array( array( 'type' => 'text', 'label' => 'Name' ) ),
				'risk_level' => 'banana',
			)
		);
		$this->assertTrue( $result->ok );
		$this->assertSame( 'medium', $result->plan['risk_level'] );
	}

	public function test_html_in_labels_is_stripped(): void {
		$result = $this->validator->validate(
			array(
				'title'  => '<b>Contact</b>',
				'fields' => array( array( 'type' => 'text', 'label' => '<script>x</script>Name' ) ),
			)
		);
		$this->assertTrue( $result->ok );
		$this->assertSame( 'Contact', $result->plan['title'] );
		$this->assertStringNotContainsString( '<', $result->plan['fields'][0]['label'] );
	}

	public function test_entities_and_a_lone_less_than_sign_are_kept_as_text(): void {
		$result = $this->validator->validate(
			array(
				'title'  => 'Sales &amp; Marketing <18',
				'fields' => array(
					array( 'type' => 'radio', 'label' => 'Budget (<5000)', 'options' => array( 'Sales &amp; Marketing', 'A & B', '<18', '18-65' ) ),
					array( 'type' => 'text', 'label' => '<<b>script>x &lt;img src=x onerror=y' ),
				),
			)
		);
		$this->assertTrue( $result->ok, implode( ' ', $result->errors ) );
		$this->assertSame( 'Sales & Marketing <18', $result->plan['title'] );
		$this->assertSame( 'Budget (<5000)', $result->plan['fields'][0]['label'] );
		$this->assertSame( array( 'Sales & Marketing', 'A & B', '<18', '18-65' ), $result->plan['fields'][0]['options'] );
		$this->assertSame( '< script>x < img src=x onerror=y', $result->plan['fields'][1]['label'], 'nothing that could start a tag is left' );
	}

	public function test_list_values_from_the_ai_are_ignored_without_a_warning(): void {
		$result = $this->validator->validate(
			array(
				'title'                => 'Contact',
				'notes'                => array(),
				'risk_level'           => array( 'low' ),
				'description'          => array( 'a' ),
				'confirmation_message' => array( 'text' => 'Thanks' ),
				'fields'               => array( array( 'type' => 'text', 'label' => 'Name', 'placeholder' => array( 'x' ), 'width' => array() ) ),
			)
		);
		$this->assertTrue( $result->ok, implode( ' ', $result->errors ) );
		$this->assertStringNotContainsString( 'Array', (string) json_encode( $result->plan ) );
		$this->assertSame( '', $result->plan['notes'] );
		$this->assertSame( 'medium', $result->plan['risk_level'] );
	}

	public function test_phone_alias_normalizes_to_tel(): void {
		$result = $this->validator->validate(
			array(
				'title'  => 'Call me',
				'fields' => array( array( 'type' => 'phone', 'label' => 'Phone' ) ),
			)
		);
		$this->assertTrue( $result->ok, implode( ' ', $result->errors ) );
		$this->assertSame( 'tel', $result->plan['fields'][0]['type'] );
	}

	public function test_default_field_bound_accepts_fifty_fields_and_explains_more(): void {
		$this->assertSame( 50, FormPlanSchema::MAX_FIELDS );
		$this->assertSame( 50, FormPlanSchema::max_fields() );

		$fields = array();
		for ( $i = 1; $i <= 51; $i++ ) {
			$fields[] = array( 'type' => 'text', 'label' => 'Question ' . $i );
		}

		$fifty = $this->validator->validate( array( 'title' => 'Survey', 'fields' => array_slice( $fields, 0, 50 ) ) );
		$this->assertTrue( $fifty->ok, implode( ' ', $fifty->errors ) );
		$this->assertCount( 50, $fifty->plan['fields'] );

		$too_many = $this->validator->validate( array( 'title' => 'Survey', 'fields' => $fields ) );
		$this->assertFalse( $too_many->ok );
		$message = implode( ' ', $too_many->errors );
		$this->assertStringContainsString( 'The plan has 51 fields; one form accepts up to 50.', $message );
		$this->assertStringNotContainsString( 'max', $message );
	}

	public function test_file_upload_is_not_available_in_independent_forms(): void {
		$result = $this->validator->validate(
			array(
				'title'  => 'Upload',
				'fields' => array( array( 'type' => 'file', 'label' => 'Attachment' ) ),
			)
		);
		$this->assertFalse( $result->ok );
	}
}
