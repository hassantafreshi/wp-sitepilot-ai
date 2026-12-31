<?php
declare(strict_types=1);

namespace WSAISA\Providers;

defined( 'ABSPATH' ) || exit;

/*
 * Exception messages here are never echoed: they travel back through the REST
 * layer as JSON, or are rendered by a caller with esc_html(). Escaping them at
 * the throw site would put HTML entities into the JSON payload, so the sniff is
 * disabled for this file rather than silenced line by line.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

use WSAISA\Security\Redactor;
use WSAISA\Usage\UsageTracker;

/**
 * Talks directly to any OpenAI-compatible Chat Completions API
 * (OpenAI, Gemini, DeepSeek, Qwen, Mistral, Groq, Perplexity, Azure OpenAI,
 * OpenRouter and the aggregator gateways, or a custom base URL).
 */
final class OpenAiCompatibleProvider implements ProviderInterface, ModelCatalogInterface {

	use SafeHttp;

	/** Statuses a provider uses for a request it does not accept as written. */
	public const REJECTED_STATUSES = array( 400, 422 );

	private string $base_url;
	private string $model;
	private string $api_key;
	private float $temperature;
	private int $timeout;
	private string $embedding_base_url;
	private string $embedding_model;
	private string $embedding_api_key;
	private string $auth;

	/**
	 * @param string $auth Which header carries the key: `bearer` (almost
	 *                     everyone), `api-key` (Azure OpenAI), or `x-api-key`.
	 */
	public function __construct(
		string $base_url,
		string $model,
		string $api_key,
		float $temperature = 0.2,
		int $timeout = 45,
		string $embedding_base_url = '',
		string $embedding_model = '',
		string $embedding_api_key = '',
		string $auth = 'bearer'
	) {
		$this->base_url    = rtrim( trim( $base_url ), '/' );
		$this->model       = trim( $model );
		$this->api_key     = trim( $api_key );
		$this->temperature = $temperature;
		$this->timeout     = $timeout;
		$this->auth        = in_array( $auth, array( 'bearer', 'api-key', 'x-api-key' ), true ) ? $auth : 'bearer';

		// Embeddings can point at a different endpoint/model/key; default to the chat provider's. Its key is
		// sent to its own host only: another host belongs to another company, which must not receive it.
		$this->embedding_base_url = '' !== trim( $embedding_base_url ) ? rtrim( trim( $embedding_base_url ), '/' ) : $this->base_url;
		$this->embedding_model    = '' !== trim( $embedding_model ) ? trim( $embedding_model ) : 'text-embedding-3-small';
		$this->embedding_api_key  = '' !== trim( $embedding_api_key ) ? trim( $embedding_api_key ) : ( self::host( $this->embedding_base_url ) === self::host( $this->base_url ) ? $this->api_key : '' );
	}

	public function generate_structured_output( string $system_prompt, string $user_prompt ): array {
		$body = $this->chat_options() + array(
			'response_format' => array( 'type' => 'json_object' ),
			'messages'        => array(
				array(
					'role'    => 'system',
					'content' => $system_prompt,
				),
				array(
					'role'    => 'user',
					'content' => $user_prompt,
				),
			),
		);

		return self::extract_json( $this->request_chat( $body, 'structured_output' )['content'] );
	}

	public function generate_text( string $system_prompt, string $user_prompt ): array {
		$body = $this->chat_options() + array(
			'messages' => array(
				array(
					'role'    => 'system',
					'content' => $system_prompt,
				),
				array(
					'role'    => 'user',
					'content' => $user_prompt,
				),
			),
		);

		return $this->request_chat( $body, 'text_generation' );
	}

	public function generate_embedding( string $text ): array {
		$text = trim( $text );
		if ( '' === $text ) {
			throw new ProviderException( 'empty_input', __( 'Cannot embed empty text.', 'whitestudio-ai-site-assistant' ) );
		}

		$endpoint = self::join_endpoint( $this->embedding_base_url, '/embeddings' );
		$response = $this->post_json(
			$endpoint,
			self::key_headers( $this->embedding_auth(), $this->embedding_api_key ),
			array(
				'model' => $this->embedding_model,
				'input' => $text,
			)
		);

		if ( is_wp_error( $response ) ) {
			$error_msg = $response->get_error_message();
			throw new ProviderException(
				'provider_unreachable',
				sprintf(
				/* translators: 1: error details */
					__( 'Could not reach the embedding endpoint (%1$s). Check the base URL and your connection.', 'whitestudio-ai-site-assistant' ),
					$error_msg
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code || 403 === $code ) {
			throw new ProviderException( 'provider_unauthorized', __( 'The embedding provider rejected your API key.', 'whitestudio-ai-site-assistant' ) );
		}
		if ( 404 === $code ) {
			throw new ProviderException( 'embeddings_unsupported', __( 'This provider does not offer an embeddings endpoint. Set an embedding provider that does (e.g. OpenAI).', 'whitestudio-ai-site-assistant' ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			throw new ProviderException( 'provider_error', sprintf( /* translators: %d: HTTP status code. */ __( 'The embedding provider returned an error (HTTP %d).', 'whitestudio-ai-site-assistant' ), $code ) );
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$vector  = $decoded['data'][0]['embedding'] ?? null;

		if ( ! is_array( $vector ) || empty( $vector ) ) {
			throw new ProviderException( 'provider_empty_response', __( 'The embedding provider returned no vector.', 'whitestudio-ai-site-assistant' ) );
		}

		$vector = array_map( 'floatval', $vector );

		$usage = array(
			'prompt_tokens' => (int) ( $decoded['usage']['prompt_tokens'] ?? 0 ),
			'total_tokens'  => (int) ( $decoded['usage']['total_tokens'] ?? 0 ),
		);
		if ( 0 === $usage['total_tokens'] ) {
			$usage['prompt_tokens'] = (int) ceil( mb_strlen( $text ) / 4 );
			$usage['total_tokens']  = $usage['prompt_tokens'];
		}

		$this->track_usage(
			array(
				'prompt_tokens'     => $usage['prompt_tokens'],
				'completion_tokens' => 0,
				'total_tokens'      => $usage['total_tokens'],
			),
			'embedding',
			$this->embedding_model
		);

		return array(
			'embedding' => $vector,
			'usage'     => $usage,
		);
	}

	public function embedding_model(): string {
		return $this->embedding_model;
	}

	public function health_check(): array {
		if ( '' === $this->api_key ) {
			return array(
				'ok'      => false,
				'code'    => 'no_api_key',
				'message' => __( 'No API key is set.', 'whitestudio-ai-site-assistant' ),
			);
		}
		if ( '' === $this->base_url || '' === $this->model ) {
			return array(
				'ok'      => false,
				'code'    => 'invalid_config',
				'message' => __( 'Base URL and model are required.', 'whitestudio-ai-site-assistant' ),
			);
		}

		try {
			$body = array(
				'model'                   => $this->model,
				$this->max_tokens_field() => self::HEALTH_CHECK_TOKENS,
				'messages'                => array(
					array(
						'role'    => 'user',
						'content' => 'ping',
					),
				),
			);
			$this->request_chat( $body );

			return array(
				'ok'      => true,
				'code'    => 'connected',
				'message' => __( 'Connection successful.', 'whitestudio-ai-site-assistant' ),
			);
		} catch ( ProviderException $e ) {
			$message = $e->getMessage();
			$code    = $e->error_code();

			if ( 'provider_unreachable' === $code ) {
				$message = sprintf(
					/* translators: 1: original error message, 2: base URL */
					__( 'Could not reach the AI provider (%1$s). Check the base URL (%2$s) and your network connection.', 'whitestudio-ai-site-assistant' ),
					$message,
					$this->base_url
				);
			} elseif ( 'model_not_found' === $code ) {
				$message = sprintf(
					/* translators: 1: provider error message, 2: model name */
					__( 'The model "%2$s" was not found or is not available on this provider: %1$s', 'whitestudio-ai-site-assistant' ),
					$message,
					$this->model
				);
			}

			return array(
				'ok'      => false,
				'code'    => $code,
				'message' => $message,
			);
		}
	}

	/**
	 * Ask the provider which models the key can actually use.
	 *
	 * Every OpenAI-compatible endpoint answers `GET {base}/models`, so the
	 * Settings screen can refresh its dropdown instead of relying on a list that
	 * was accurate the day the plugin shipped.
	 *
	 * @return string[] Model identifiers, sorted.
	 * @throws ProviderException
	 */
	public function list_models(): array {
		$response = $this->get_json( self::join_endpoint( $this->base_url, '/models' ) );

		if ( is_wp_error( $response ) ) {
			$error_msg = $response->get_error_message();
			throw new ProviderException(
				'provider_unreachable',
				sprintf(
				/* translators: 1: error details */
					__( 'Could not reach the AI provider (%1$s). Check the base URL and your connection.', 'whitestudio-ai-site-assistant' ),
					$error_msg
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code || 403 === $code ) {
			throw new ProviderException( 'provider_unauthorized', __( 'The AI provider rejected your API key.', 'whitestudio-ai-site-assistant' ) );
		}
		if ( 404 === $code ) {
			throw new ProviderException( 'models_unsupported', __( 'This provider does not publish a model list. Type the model name instead.', 'whitestudio-ai-site-assistant' ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			throw new ProviderException( 'provider_error', sprintf( /* translators: %d: HTTP status code. */ __( 'The AI provider returned an error (HTTP %d).', 'whitestudio-ai-site-assistant' ), $code ) );
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$rows    = is_array( $decoded ) && isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : array();

		return self::model_ids( $rows );
	}

	/**
	 * Pull usable identifiers out of a /models payload.
	 *
	 * Providers disagree on the field name (`id` everywhere, `name` on Google's
	 * compatibility layer) and some prefix the value with `models/`.
	 *
	 * @param array<int, mixed> $rows
	 * @return string[]
	 */
	public static function model_ids( array $rows ): array {
		$ids = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id = (string) ( $row['id'] ?? $row['name'] ?? '' );
			$id = trim( preg_replace( '#^models/#', '', $id ) ?? '' );
			if ( '' === $id || strlen( $id ) > 128 ) {
				continue;
			}
			$ids[ $id ] = true;
		}

		$ids = array_keys( $ids );
		sort( $ids, SORT_NATURAL | SORT_FLAG_CASE );

		return $ids;
	}

	/**
	 * The key header for this provider. Azure OpenAI expects `api-key`; a Bearer
	 * header there means an Entra ID token, not an API key. Without a key there is
	 * no header: a local server needs none, and others answer 401.
	 *
	 * @return array<string, string>
	 */
	private static function key_headers( string $auth, string $key ): array {
		$headers = array( 'Content-Type' => 'application/json' );

		if ( '' === $key ) {
			return $headers;
		}
		if ( 'api-key' === $auth ) {
			$headers['api-key'] = $key;
		} elseif ( 'x-api-key' === $auth ) {
			$headers['x-api-key'] = $key;
		} else {
			$headers['Authorization'] = 'Bearer ' . $key;
		}

		return $headers;
	}

	/**
	 * The key header for the embedding endpoint, which may belong to another
	 * company than the chat endpoint: only Azure hosts read `api-key`, and only
	 * the chat provider's own host is known to share its header.
	 */
	private function embedding_auth(): string {
		$host = self::host( $this->embedding_base_url );
		if ( 1 === preg_match( '/\.azure\.(?:com|us|cn)$/', $host ) ) {
			return 'api-key';
		}

		return self::host( $this->base_url ) === $host ? $this->auth : 'bearer';
	}

	private static function host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/** OpenAI's own API, including its regional hosts such as eu.api.openai.com. */
	private function is_openai(): bool {
		return 1 === preg_match( '/(?:^|\.)api\.openai\.com$/', self::host( $this->base_url ) );
	}

	/** OpenAI replaced `max_tokens`, and its reasoning models reject the old name. Other providers still expect it. */
	private function max_tokens_field(): string {
		return $this->is_openai() ? 'max_completion_tokens' : 'max_tokens';
	}

	/**
	 * Model and sampling parameters of a chat request.
	 *
	 * OpenAI's reasoning models answer 400 to `temperature`. Leaving it out is
	 * always valid, so at OpenAI it is sent only to the older families known to
	 * take it.
	 *
	 * @return array<string, mixed>
	 */
	private function chat_options(): array {
		$options = array( 'model' => $this->model );
		if ( ! $this->is_openai() || 1 === preg_match( '/^(?:ft:)?(?:chatgpt-4|gpt-[34])/', $this->model ) ) {
			$options['temperature'] = $this->temperature;
		}

		return $options;
	}

	/**
	 * Whether an error text says that a request parameter is not supported.
	 *
	 * Sampling parameters may always be left out, so any complaint about one is
	 * enough: providers word it in many ways ("only 1 is allowed for this model").
	 *
	 * @param string $param The parameter the provider named in a separate field, if any.
	 */
	public static function rejects_parameter( string $name, string $message, string $param = '' ): bool {
		$named = '' !== $param ? $param === $name : 1 === preg_match( '/(?<!\w)' . preg_quote( $name, '/' ) . '(?!\w)/i', $message );

		if ( $named && in_array( $name, array( 'temperature', 'top_p' ), true ) ) {
			return true;
		}

		return $named && 1 === preg_match( '/unsupported|not support|unrecogni[sz]ed|unknown|unexpected|not (?:permitted|allowed)|forbidden|deprecated/i', $message );
	}

	/**
	 * The same request without the parameter a 400 answer refused, or null when
	 * the answer is about something else.
	 *
	 * @param array<string, mixed> $body
	 * @param array<mixed>         $decoded Decoded error answer.
	 * @return array<string, mixed>|null
	 */
	public static function without_rejected_parameter( array $body, array $decoded ): ?array {
		$error   = is_array( $decoded['error'] ?? null ) ? $decoded['error'] : array();
		$param   = is_string( $error['param'] ?? null ) ? $error['param'] : '';
		$message = (string) wp_json_encode( $decoded );
		$renamed = array(
			'max_tokens'            => 'max_completion_tokens',
			'max_completion_tokens' => 'max_tokens',
		);

		foreach ( array( 'max_tokens', 'max_completion_tokens', 'temperature', 'top_p' ) as $name ) {
			if ( ! isset( $body[ $name ] ) || ! self::rejects_parameter( $name, $message, $param ) ) {
				continue;
			}
			if ( isset( $renamed[ $name ] ) ) {
				$body[ $renamed[ $name ] ] = $body[ $name ];
			}
			unset( $body[ $name ] );

			return $body;
		}

		return null;
	}

	/**
	 * The provider's own error text without any key it may repeat.
	 *
	 * @param array<mixed> $decoded
	 */
	private function error_text( array $decoded ): string {
		$message = is_array( $decoded['error'] ?? null ) ? ( $decoded['error']['message'] ?? '' ) : '';
		if ( ! is_string( $message ) ) {
			return '';
		}

		// Not every vendor's key has a shape the redactor knows.
		return Redactor::text( str_replace( $this->api_key, '[REDACTED]', $message ) );
	}

	/**
	 * Token usage the provider reported; all zero when it reported none.
	 *
	 * @param array<mixed> $decoded
	 * @return array{prompt_tokens:int, completion_tokens:int, total_tokens:int}
	 */
	private static function reported_usage( array $decoded ): array {
		$usage = is_array( $decoded['usage'] ?? null ) ? $decoded['usage'] : array();

		return array(
			'prompt_tokens'     => (int) ( $usage['prompt_tokens'] ?? 0 ),
			'completion_tokens' => (int) ( $usage['completion_tokens'] ?? 0 ),
			'total_tokens'      => (int) ( $usage['total_tokens'] ?? 0 ),
		);
	}

	/**
	 * Perform the HTTP call and return content + usage.
	 *
	 * @param array<string, mixed> $body
	 * @param string               $context Usage context; empty for calls that are not counted.
	 * @return array{content:string, usage:array{prompt_tokens:int, completion_tokens:int, total_tokens:int}}
	 * @throws ProviderException
	 */
	private function request_chat( array $body, string $context = '' ): array {
		$endpoint = self::join_endpoint( $this->base_url, '/chat/completions' );

		$headers  = self::key_headers( $this->auth, $this->api_key );
		$response = $this->post_json( $endpoint, $headers, $body );

		// Which parameters a model takes differs per model and cannot be asked beforehand.
		if ( in_array( (int) wp_remote_retrieve_response_code( $response ), self::REJECTED_STATUSES, true ) ) {
			$refused = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$refused = is_array( $refused ) ? $refused : array();
			$retry   = self::without_rejected_parameter( $body, $refused );
			if ( null !== $retry ) {
				$this->track_usage( self::reported_usage( $refused ), $context );
				$body     = $retry;
				$response = $this->post_json( $endpoint, $headers, $body );
			}
		}

		if ( is_wp_error( $response ) ) {
			$error_msg = $response->get_error_message();
			throw new ProviderException(
				'provider_unreachable',
				sprintf(
				/* translators: 1: error details */
					__( 'Could not reach the AI provider (%1$s). Check the base URL and your connection.', 'whitestudio-ai-site-assistant' ),
					$error_msg
				)
			);
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		// Counted before anything can throw: a reply without text was billed as well.
		$usage = self::reported_usage( $decoded );
		$this->track_usage( $usage, $context );

		if ( 401 === $code || 403 === $code ) {
			throw new ProviderException( 'provider_unauthorized', __( 'The AI provider rejected your API key.', 'whitestudio-ai-site-assistant' ) );
		}
		if ( 404 === $code ) {
			$provider_msg = $this->error_text( $decoded );
			$message      = '' !== $provider_msg
				? sprintf(
					/* translators: 1: provider error message */
					__( 'Model not found: %1$s', 'whitestudio-ai-site-assistant' ),
					$provider_msg
				)
				: __( 'The selected model was not found. Check the model name or pick a different one.', 'whitestudio-ai-site-assistant' );
			throw new ProviderException( 'model_not_found', $message );
		}
		if ( 402 === $code ) {
			throw new ProviderException( 'provider_payment_required', __( 'The AI provider requires an active billing account or available credit.', 'whitestudio-ai-site-assistant' ) );
		}
		if ( 429 === $code ) {
			throw new ProviderException( 'provider_rate_limited', __( 'The AI provider is rate-limiting requests. Please try again shortly.', 'whitestudio-ai-site-assistant' ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			$provider_msg = $this->error_text( $decoded );
			$message      = '' !== $provider_msg
				? sprintf(
					/* translators: 1: HTTP status code, 2: provider error message */
					__( 'The AI provider returned an error (HTTP %1$d): %2$s', 'whitestudio-ai-site-assistant' ),
					$code,
					$provider_msg
				)
				: sprintf( /* translators: %d: HTTP status code. */ __( 'The AI provider returned an error (HTTP %d).', 'whitestudio-ai-site-assistant' ), $code );
			throw new ProviderException( 'provider_error', $message, $code );
		}

		$content = $decoded['choices'][0]['message']['content'] ?? null;

		if ( ! is_string( $content ) || '' === trim( $content ) ) {
			throw new ProviderException( 'provider_empty_response', __( 'The AI provider returned an empty response.', 'whitestudio-ai-site-assistant' ) );
		}

		// Fallback: estimate if the provider didn't return usage.
		if ( 0 === $usage['total_tokens'] ) {
			$usage['prompt_tokens']     = (int) ceil( mb_strlen( $body['messages'][1]['content'] ?? '' ) / 4 );
			$usage['completion_tokens'] = (int) ceil( mb_strlen( $content ) / 4 );
			$usage['total_tokens']      = $usage['prompt_tokens'] + $usage['completion_tokens'];
			$this->track_usage( $usage, $context );
		}

		return array(
			'content' => $content,
			'usage'   => $usage,
		);
	}

	/**
	 * Record token usage via the UsageTracker.
	 *
	 * @param array{prompt_tokens:int, completion_tokens:int, total_tokens:int} $usage
	 */
	private function track_usage( array $usage, string $context, string $model = '' ): void {
		if ( '' === $context || 0 === $usage['total_tokens'] ) {
			return;
		}
		try {
			$tracker = new UsageTracker();
			$tracker->record(
				'' !== $model ? $model : $this->model,
				$usage['prompt_tokens'],
				$usage['completion_tokens'],
				$context
			);
		} catch ( \Throwable $e ) {
			// Usage tracking must never break the main flow.
		}
	}

	/**
	 * @param array<string,string> $headers
	 * @param array<string,mixed> $body
	 * @return array|\WP_Error
	 */
	private function post_json( string $endpoint, array $headers, array $body ) {
		return $this->remote_json( 'POST', $endpoint, $headers, $body, $this->timeout );
	}

	/**
	 * Read-only /models call.
	 *
	 * @return array|\WP_Error
	 */
	private function get_json( string $endpoint ) {
		return $this->remote_json( 'GET', $endpoint, self::key_headers( $this->auth, $this->api_key ), null, min( 20, $this->timeout ) );
	}

	/**
	 * Extract a JSON object from raw model content, tolerating code fences and
	 * surrounding prose. Pure function — unit tested without WordPress.
	 *
	 * @return array<string, mixed>
	 * @throws ProviderException
	 */
	public static function extract_json( string $content ): array {
		$text = trim( $content );

		// Strip Markdown code fences if present.
		if ( str_starts_with( $text, '```' ) ) {
			$text = (string) preg_replace( '/^```[a-zA-Z]*\s*/', '', $text );
			$text = (string) preg_replace( '/\s*```$/', '', $text );
			$text = trim( $text );
		}

		$decoded = json_decode( $text, true );

		if ( ! is_array( $decoded ) ) {
			// Fallback: grab the outermost { ... } span.
			$start = strpos( $text, '{' );
			$end   = strrpos( $text, '}' );
			if ( false !== $start && false !== $end && $end > $start ) {
				$decoded = json_decode( substr( $text, $start, $end - $start + 1 ), true );
			}
		}

		if ( ! is_array( $decoded ) ) {
			throw new ProviderException( 'invalid_ai_output', __( 'The AI did not return a valid structured result. Please simplify your request and try again.', 'whitestudio-ai-site-assistant' ) );
		}

		return $decoded;
	}
}
