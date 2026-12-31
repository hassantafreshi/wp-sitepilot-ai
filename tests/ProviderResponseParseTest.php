<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Providers\OpenAiCompatibleProvider;
use WSAISA\Providers\ProviderException;

final class ProviderResponseParseTest extends TestCase {

	public function test_plain_json_object(): void {
		$out = OpenAiCompatibleProvider::extract_json( '{"intent":"create_form","form":{"title":"X"}}' );
		$this->assertSame( 'create_form', $out['intent'] );
		$this->assertSame( 'X', $out['form']['title'] );
	}

	public function test_fenced_json_block(): void {
		$content = "```json\n{\"a\": 1, \"b\": [1,2]}\n```";
		$out     = OpenAiCompatibleProvider::extract_json( $content );
		$this->assertSame( 1, $out['a'] );
		$this->assertSame( array( 1, 2 ), $out['b'] );
	}

	public function test_json_with_surrounding_prose(): void {
		$content = "Sure! Here is your form:\n{\"title\": \"Contact\"}\nHope that helps.";
		$out     = OpenAiCompatibleProvider::extract_json( $content );
		$this->assertSame( 'Contact', $out['title'] );
	}

	public function test_invalid_content_throws(): void {
		$this->expectException( ProviderException::class );
		OpenAiCompatibleProvider::extract_json( 'this is not json at all' );
	}

	public function test_only_a_named_unsupported_parameter_is_dropped_or_renamed(): void {
		$body  = array(
			'model'       => 'm',
			'max_tokens'  => 9,
			'temperature' => 0.2,
		);
		$error = static fn( string $message, ?string $param = null ): array => array(
			'error' => array(
				'message' => $message,
				'param'   => $param,
			),
		);
		$fix   = static fn( array $b, array $decoded ): ?array => OpenAiCompatibleProvider::without_rejected_parameter( $b, $decoded );

		$renamed = $fix( $body, $error( "Unsupported parameter: 'max_tokens'. Use 'max_completion_tokens' instead." ) );
		$this->assertSame( 9, $renamed['max_completion_tokens'] ?? null );
		$this->assertArrayNotHasKey( 'max_tokens', $renamed );
		$this->assertSame( 0.2, $renamed['temperature'] );

		$this->assertSame( array( 'model' => 'm', 'max_tokens' => 9 ), $fix( $body, $error( 'Only the default is not supported.', 'temperature' ) ) );
		foreach ( array( 'invalid temperature: only 1 is allowed for this model', '`temperature` may only be set to 1 when thinking is enabled' ) as $message ) {
			$this->assertSame( array( 'model' => 'm', 'max_tokens' => 9 ), $fix( $body, $error( $message ) ), $message );
		}
		$this->assertSame( array( 'max_tokens' => 9 ), $fix( array( 'max_completion_tokens' => 9 ), array( 'detail' => 'Unrecognized request argument supplied: max_completion_tokens' ) ) );
		$this->assertNull( $fix( $body, $error( 'max_tokens is too large: 9' ) ) );
		$this->assertNull( $fix( $body, $error( "Unsupported value for 'response_format', temperature aside", 'response_format' ) ) );
		$this->assertNull( $fix( $body, array() ) );
	}
}
