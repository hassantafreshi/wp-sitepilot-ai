<?php
/**
 * PHPStan stub for the AI Client added in WordPress 7.0. The installed
 * php-stubs/wordpress-stubs release predates it. Scanned, never executed.
 *
 * @phpcs:disable
 */

/**
 * Fluent builder returned by wp_ai_client_prompt(). Only the methods this
 * plugin calls are declared.
 */
class WP_AI_Client_Prompt_Builder {
	public function using_system_instruction( string $instruction ): self {}
	public function using_temperature( float $temperature ): self {}
	public function using_max_tokens( int $max_tokens ): self {}
	public function using_model_preference( string ...$models ): self {}
	/** @param array<string,mixed>|null $schema */
	public function as_json_response( ?array $schema = null ): self {}
	public function is_supported_for_text_generation(): bool {}
	/** @return object|\WP_Error */
	public function generate_text_result() {}
}

/**
 * @param string $prompt Prompt text.
 */
function wp_ai_client_prompt( string $prompt = '' ): WP_AI_Client_Prompt_Builder {}
