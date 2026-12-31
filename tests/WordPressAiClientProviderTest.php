<?php
declare(strict_types=1);

namespace WSAISA\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use WSAISA\Providers\ProviderException;
use WSAISA\Providers\WordPressAiClientProvider;

/**
 * The WordPress AI Client provider, driven by a fake wp_ai_client_prompt()
 * builder. Each test runs in its own process because the fake defines a
 * global function that would otherwise leak into the rest of the suite.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class WordPressAiClientProviderTest extends TestCase {

	private function install_fake( bool $supported, $result = 'unused' ): void {
		require_once __DIR__ . '/fixtures/fake-wp-ai-client.php';
		$GLOBALS['wsaisa_fake_ai'] = array(
			'supported' => $supported,
			'result'    => $result,
			'calls'     => array(),
		);
	}

	private function fake_result( string $text, int $prompt, int $completion ): object {
		require_once __DIR__ . '/fixtures/fake-wp-ai-client.php';

		return new \WSAISA_Fake_Ai_Result( $text, $prompt, $completion );
	}

	public function test_unavailable_before_wordpress_7(): void {
		$this->assertFalse( WordPressAiClientProvider::is_available() );
		$health = ( new WordPressAiClientProvider() )->health_check();
		$this->assertFalse( $health['ok'] );
		$this->assertSame( 'wp_ai_unavailable', $health['code'] );
	}

	public function test_not_configured_when_no_provider_is_connected(): void {
		$this->install_fake( false, 'unused' );
		$this->assertTrue( WordPressAiClientProvider::is_available() );
		$this->assertFalse( WordPressAiClientProvider::is_ready() );

		$health = ( new WordPressAiClientProvider() )->health_check();
		$this->assertFalse( $health['ok'] );
		$this->assertSame( 'wp_ai_not_configured', $health['code'] );

		$this->expectException( ProviderException::class );
		( new WordPressAiClientProvider() )->generate_text( 'sys', 'hello' );
	}

	public function test_text_generation_passes_system_instruction_model_and_usage(): void {
		$this->install_fake( true, $this->fake_result( 'Hello there', 12, 3 ) );

		$out = ( new WordPressAiClientProvider( 'claude-sonnet-4-6', 0.4 ) )->generate_text( 'Be brief.', 'Say hi' );

		$this->assertSame( 'Hello there', $out['content'] );
		$this->assertSame( 12, $out['usage']['prompt_tokens'] );
		$this->assertSame( 3, $out['usage']['completion_tokens'] );
		$this->assertSame( 15, $out['usage']['total_tokens'] );

		$calls = $GLOBALS['wsaisa_fake_ai']['calls'];
		$this->assertContains( array( 'prompt', 'Say hi' ), $calls );
		$this->assertContains( array( 'using_system_instruction', 'Be brief.' ), $calls );
		$this->assertContains( array( 'using_temperature', 0.4 ), $calls );
		$this->assertContains( array( 'using_model_preference', 'claude-sonnet-4-6' ), $calls );
		$this->assertNotContains( array( 'as_json_response', null ), $calls );
	}

	public function test_site_default_model_sets_no_preference(): void {
		$this->install_fake( true, $this->fake_result( 'ok', 1, 1 ) );

		( new WordPressAiClientProvider( WordPressAiClientProvider::SITE_DEFAULT_MODEL ) )->generate_text( 'sys', 'q' );

		$names = array_column( $GLOBALS['wsaisa_fake_ai']['calls'], 0 );
		$this->assertNotContains( 'using_model_preference', $names );
	}

	public function test_structured_output_requests_json_and_decodes_it(): void {
		$this->install_fake( true, $this->fake_result( "```json\n{\"title\":\"Contact\",\"fields\":[]}\n```", 5, 5 ) );

		$plan = ( new WordPressAiClientProvider() )->generate_structured_output( 'Design a form.', 'contact form' );

		$this->assertSame( 'Contact', $plan['title'] );
		$this->assertContains( array( 'as_json_response', null ), $GLOBALS['wsaisa_fake_ai']['calls'] );
	}

	public function test_wp_error_becomes_a_provider_exception(): void {
		require_once __DIR__ . '/fixtures/fake-wp-ai-client.php';
		$this->install_fake( true, new \WP_Error( 'prompt_prevented', 'AI is disabled on this site.' ) );

		try {
			( new WordPressAiClientProvider() )->generate_text( 'sys', 'q' );
			$this->fail( 'Expected a ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'provider_error', $e->error_code() );
			$this->assertStringContainsString( 'AI is disabled', $e->getMessage() );
		}
	}

	public function test_embeddings_are_refused_without_a_separate_provider(): void {
		$this->install_fake( true, 'unused' );

		$this->expectException( ProviderException::class );
		( new WordPressAiClientProvider() )->generate_embedding( 'text' );
	}

	public function test_health_check_makes_one_bounded_call_when_ready(): void {
		$this->install_fake( true, $this->fake_result( 'pong', 1, 1 ) );

		$health = ( new WordPressAiClientProvider() )->health_check();

		$this->assertTrue( $health['ok'] );
		$this->assertSame( 'connected', $health['code'] );
		$this->assertContains( array( 'using_max_tokens', WordPressAiClientProvider::HEALTH_CHECK_TOKENS ), $GLOBALS['wsaisa_fake_ai']['calls'] );
	}

	public function test_a_refused_temperature_is_left_out_of_one_more_attempt(): void {
		$this->install_fake( true );
		$GLOBALS['wsaisa_fake_ai']['result'] = array(
			new \WP_Error( 'prompt_client_error', "Unsupported value: 'temperature' does not support 0.2 with this model.", array( 'status' => 400 ) ),
			$this->fake_result( 'fine', 1, 1 ),
		);

		$this->assertSame( 'fine', ( new WordPressAiClientProvider() )->generate_text( 'sys', 'q' )['content'] );
		$this->assertCount( 1, array_keys( array_column( $GLOBALS['wsaisa_fake_ai']['calls'], 0 ), 'using_temperature', true ) );
	}

	public function test_a_model_without_temperature_support_is_still_found(): void {
		$this->install_fake( true, $this->fake_result( 'fine', 1, 1 ) );
		$GLOBALS['wsaisa_fake_ai']['supported'] = array( false, true );

		$this->assertSame( 'fine', ( new WordPressAiClientProvider() )->generate_text( 'sys', 'q' )['content'] );
	}

	public function test_an_error_keeps_the_provider_status_and_hides_a_key(): void {
		$this->install_fake( true );
		$GLOBALS['wsaisa_fake_ai']['result'] = new \WP_Error( 'prompt_client_error', 'Bad key sk-abcdefghijkl', array( 'status' => 401 ) );

		try {
			( new WordPressAiClientProvider() )->generate_text( 'sys', 'q' );
			$this->fail( 'Expected a ProviderException.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 401, $e->provider_status() );
			$this->assertStringNotContainsString( 'sk-abcdefghijkl', $e->getMessage() );
		}
	}
}
