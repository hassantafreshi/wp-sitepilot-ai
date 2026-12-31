<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\TestCase;
use WSAISA\Providers\ProviderException;

/**
 * What the owner is told when a request to the AI fails.
 */
final class ProviderExceptionTest extends TestCase {

	private function message( string $code ): string {
		return ( new ProviderException( $code, 'technical detail' ) )->user_message();
	}

	/**
	 * The AI answered, so the owner must not be sent to the connection settings.
	 */
	public function test_an_answer_without_a_result_is_not_a_connection_error(): void {
		foreach ( array( 'invalid_ai_output', 'provider_refused', 'provider_empty_response', 'provider_bad_response' ) as $code ) {
			$message = $this->message( $code );
			$this->assertStringNotContainsString( 'base URL', $message, $code );
			$this->assertStringNotContainsString( 'connection', $message, $code );
			$this->assertStringContainsString( 'The AI ', $message, $code );
		}
		$this->assertNotSame( $this->message( 'invalid_ai_output' ), $this->message( 'provider_refused' ) );
	}

	public function test_an_unknown_failure_still_points_to_the_connection(): void {
		$this->assertStringContainsString( 'test the connection', $this->message( 'provider_error' ) );
	}

	public function test_the_technical_detail_stays_in_the_log(): void {
		foreach ( array( 'invalid_ai_output', 'provider_refused', 'provider_unauthorized', 'provider_error' ) as $code ) {
			$this->assertStringNotContainsString( 'technical detail', $this->message( $code ) );
		}
	}
}
