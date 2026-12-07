<?php
/**
 * Minimal stand-in for the WordPress 7.0 AI Client, for unit tests only.
 *
 * Records every builder call in $GLOBALS['wsaisa_fake_ai']['calls'] and returns
 * the configured result from generate_text_result().
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error { // phpcs:ignore
		private string $message;

		public function __construct( string $code = '', string $message = '' ) {
			unset( $code );
			$this->message = $message;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}
}

final class WSAISA_Fake_Ai_Usage { // phpcs:ignore
	public function __construct( private int $prompt, private int $completion ) {}

	public function getPromptTokens(): int {
		return $this->prompt;
	}

	public function getCompletionTokens(): int {
		return $this->completion;
	}

	public function getTotalTokens(): int {
		return 0;
	}
}

final class WSAISA_Fake_Ai_Result { // phpcs:ignore
	public function __construct( private string $text, private int $prompt, private int $completion ) {}

	public function toText(): string {
		return $this->text;
	}

	public function getTokenUsage(): WSAISA_Fake_Ai_Usage {
		return new WSAISA_Fake_Ai_Usage( $this->prompt, $this->completion );
	}
}

final class WSAISA_Fake_Ai_Builder { // phpcs:ignore
	/** @param array<int,mixed> $args */
	public function __call( string $name, array $args ) {
		$GLOBALS['wsaisa_fake_ai']['calls'][] = array( $name, $args[0] ?? null );

		if ( 'is_supported_for_text_generation' === $name ) {
			return (bool) $GLOBALS['wsaisa_fake_ai']['supported'];
		}
		if ( 'generate_text_result' === $name ) {
			return $GLOBALS['wsaisa_fake_ai']['result'];
		}

		return $this;
	}
}

if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
	function wp_ai_client_prompt( string $prompt = '' ): WSAISA_Fake_Ai_Builder {
		$GLOBALS['wsaisa_fake_ai']['calls'][] = array( 'prompt', $prompt );

		return new WSAISA_Fake_Ai_Builder();
	}
}
