<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Forms\NativeFormSubmission;

final class NativeFormSubmissionTest extends TestCase {

	private function fields(): array {
		return array(
			array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ),
			array( 'key' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true ),
			array( 'key' => 'topic', 'type' => 'select', 'label' => 'Topic', 'required' => true, 'options' => array( 'Sales', 'Support' ) ),
			array( 'key' => 'consent', 'type' => 'checkbox', 'label' => 'Consent', 'required' => true ),
		);
	}

	public function test_valid_submission_is_normalized_for_email_only(): void {
		$result = ( new NativeFormSubmission() )->validate(
			$this->fields(),
			array( 'sp_field_name' => '<b>Ada</b>', 'sp_field_email' => 'ada@example.test', 'sp_field_topic' => 'Support', 'sp_field_consent' => '1' )
		);
		self::assertTrue( $result['ok'] );
		// The email is text/plain: markup is ordinary text there and is delivered as typed.
		self::assertSame( '<b>Ada</b>', $result['values']['name'] );
		self::assertSame( 'Yes', $result['values']['consent'] );
	}

	public function test_tampered_choice_and_invalid_email_are_rejected(): void {
		$result = ( new NativeFormSubmission() )->validate(
			$this->fields(),
			array( 'sp_field_name' => 'Ada', 'sp_field_email' => 'not an email', 'sp_field_topic' => 'Admin access', 'sp_field_consent' => '1' )
		);
		self::assertFalse( $result['ok'] );
		self::assertContains( 'invalid_email', $result['errors'] );
		self::assertContains( 'invalid_topic', $result['errors'] );
	}

	public function test_required_fields_cannot_be_omitted(): void {
		$result = ( new NativeFormSubmission() )->validate( $this->fields(), array() );
		self::assertFalse( $result['ok'] );
		self::assertContains( 'required_name', $result['errors'] );
		self::assertContains( 'required_consent', $result['errors'] );
		self::assertSame( 'required', $result['fields']['name'] );
	}

	/** @return array<int, array<string,mixed>> */
	private function text_fields(): array {
		return array(
			array( 'key' => 'name', 'type' => 'text', 'label' => 'Name' ),
			array( 'key' => 'message', 'type' => 'textarea', 'label' => 'Message' ),
		);
	}

	public function test_visitor_text_reaches_the_email_as_typed(): void {
		$message = "My budget is <5000 EUR, 3<4 & \"5 > 4\".\n\n\tI <3 your shop &amp; C:\\new\\0  <b>bold</b> سلام 😀";
		$result  = ( new NativeFormSubmission() )->validate(
			$this->text_fields(),
			array( 'sp_field_name' => 'I <3 this, call me at 5', 'sp_field_message' => str_replace( "\n", "\r\n", $message ) )
		);
		self::assertTrue( $result['ok'] );
		self::assertSame( 'I <3 this, call me at 5', $result['values']['name'] );
		self::assertSame( $message, $result['values']['message'] );
	}

	public function test_only_control_characters_and_broken_bytes_are_removed(): void {
		$result = ( new NativeFormSubmission() )->validate(
			$this->text_fields(),
			array( 'sp_field_name' => "Ada\r\nBcc: x@example.test\0", 'sp_field_message' => "a\x00b\x1Bc \xC3\x28 d\x80e\rf" )
		);
		self::assertSame( 'Ada Bcc: x@example.test', $result['values']['name'], 'a one-line value never holds a line break' );
		self::assertSame( "abc ( de\nf", $result['values']['message'] );
	}

	public function test_a_long_value_is_refused_and_never_cut(): void {
		$submission = new NativeFormSubmission();
		$longest    = str_repeat( 'é', NativeFormSubmission::max_length( 'textarea' ) );
		$accepted   = $submission->validate( $this->text_fields(), array( 'sp_field_message' => $longest ) );
		self::assertSame( $longest, $accepted['values']['message'] );

		$input   = array( 'sp_field_name' => str_repeat( 'x', NativeFormSubmission::max_length( 'text' ) + 1 ), 'sp_field_message' => $longest . '!' );
		$refused = $submission->validate( $this->text_fields(), $input );
		self::assertFalse( $refused['ok'] );
		self::assertSame( array( 'name' => 'too_long', 'message' => 'too_long' ), $refused['fields'] );
		self::assertSame( $longest . '!', $submission->typed_values( $this->text_fields(), $input )['message'], 'the visitor gets the whole text back' );
	}

	public function test_a_choice_is_compared_the_way_a_browser_posts_it(): void {
		$options = array( 'Sales &amp; Marketing', 'A & B', '<18', 'Under <25' );
		$fields  = array(
			array( 'key' => 'one', 'type' => 'radio', 'label' => 'One', 'required' => true, 'options' => $options ),
			array( 'key' => 'many', 'type' => 'checkbox', 'label' => 'Many', 'required' => true, 'options' => $options ),
		);
		$result  = ( new NativeFormSubmission() )->validate(
			$fields,
			array( 'sp_field_one' => 'Sales & Marketing', 'sp_field_many' => array( 'A & B', '<18', 'Under <25' ) )
		);
		self::assertTrue( $result['ok'], implode( ' ', $result['errors'] ) );
		self::assertSame( 'Sales & Marketing', $result['values']['one'] );
		self::assertSame( 'A & B, <18, Under <25', $result['values']['many'] );

		$wrong = ( new NativeFormSubmission() )->validate( $fields, array( 'sp_field_one' => 'Under', 'sp_field_many' => array( 'Under' ) ) );
		self::assertSame( array( 'one' => 'invalid', 'many' => 'invalid' ), $wrong['fields'] );
	}
}
