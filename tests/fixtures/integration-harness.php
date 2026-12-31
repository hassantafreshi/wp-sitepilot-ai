<?php
/**
 * Shared set-up for the AI core integration checks: loads WordPress, answers
 * every outbound request locally, and puts all options back at the end.
 */
declare(strict_types=1);

require ( getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp' ) . '/wp-load.php';

final class WSAISA_Integration_Harness { // phpcs:ignore

	/** @var array<int,array{url:string,headers:array<string,string>,body:array<string,mixed>}> */
	public array $requests = array();

	/** @var callable|null fn( string $url, array $body ): array{0:int,1:array|string}|WP_Error */
	public $responder = null;

	/** @var callable|null The same for the check in which the site opens its own page; without it that page cannot be reached. */
	public $page_responder = null;

	/** @var array<int,int> Posts to delete at the end. */
	public array $posts = array();

	private int $failed = 0;
	private int $total  = 0;

	/** @var array<string,mixed> */
	private array $options = array();

	/** @var array<int,string> What the index remembers of the posts of this site. */
	private array $hidden = array();

	public function __construct() {
		global $wpdb;
		wp_set_current_user( 1 );
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		foreach ( $wpdb->get_results( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE '%wsaisa\\_%'" ) as $row ) {
			$this->options[ $row->option_name ] = $row;
		}
		$this->hidden = array_column( (array) $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wsaisa_hidden'", ARRAY_A ), 'meta_value', 'post_id' );
		delete_post_meta_by_key( '_wsaisa_hidden' );
		delete_option( 'wsaisa_page_check_failing_since' ); // Here the site cannot open its own pages.
		delete_transient( 'wsaisa_page_check_unreachable' );
		add_filter( 'pre_http_request', array( $this, 'answer' ), PHP_INT_MAX, 3 );
		register_shutdown_function( array( $this, 'finish' ) );
	}

	public function answer( $pre, $args, $url ) {
		unset( $pre );
		if ( isset( $args['headers']['X-Wsaisa-Page-Check'] ) ) {
			return null !== $this->page_responder ? ( $this->page_responder )( (string) $url, (string) $args['headers']['X-Wsaisa-Page-Check'] ) : new WP_Error( 'blocked', 'No web server in tests.' );
		}
		$body             = json_decode( is_string( $args['body'] ?? null ) ? $args['body'] : '', true );
		$body             = is_array( $body ) ? $body : array();
		$this->requests[] = array(
			'url'     => (string) $url,
			'headers' => (array) ( $args['headers'] ?? array() ),
			'body'    => $body,
		);
		$reply            = null !== $this->responder ? ( $this->responder )( (string) $url, $body ) : new WP_Error( 'blocked', 'No outbound requests in tests.' );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}

		return array(
			'headers'  => array(),
			'body'     => is_string( $reply[1] ) ? $reply[1] : wp_json_encode( $reply[1] ),
			'response' => array(
				'code'    => $reply[0],
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** @return array{0:int,1:array<string,mixed>} */
	public static function chat( string $content, int $prompt = 10, int $completion = 10 ): array {
		return array(
			200,
			array(
				'choices' => array( array( 'message' => array( 'content' => $content ) ) ),
				'usage'   => array(
					'prompt_tokens'     => $prompt,
					'completion_tokens' => $completion,
					'total_tokens'      => $prompt + $completion,
				),
			),
		);
	}

	public function check( bool $ok, string $name ): void {
		++$this->total;
		$this->failed += $ok ? 0 : 1;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
	}

	/** @return array{0:int,1:mixed} */
	public function rest( string $method, string $path, array $params = array() ): array {
		$request = new WP_REST_Request( $method, '/wsaisa/v1/' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		$response = rest_do_request( $request );

		return array( $response->get_status(), $response->get_data() );
	}

	/** Runs even after a fatal error, so a broken check never leaves the site changed. */
	public function finish(): void {
		global $wpdb;
		foreach ( array_unique( $this->posts ) as $post_id ) {
			wp_delete_post( $post_id, true );
			$wpdb->delete( $wpdb->prefix . 'wsaisa_kb', array( 'post_id' => $post_id ) );
		}
		delete_post_meta_by_key( '_wsaisa_hidden' );
		foreach ( $this->hidden as $post_id => $hidden ) {
			add_post_meta( $post_id, '_wsaisa_hidden', $hidden );
		}
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%wsaisa\\_%'" );
		foreach ( $this->options as $row ) {
			$wpdb->insert( $wpdb->options, (array) $row );
		}
		wp_cache_flush();
		echo $this->total . ' checks, ' . $this->failed . ' failed' . PHP_EOL;
		$error = error_get_last();
		if ( null !== $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_COMPILE_ERROR ), true ) ) {
			echo 'FAIL Fatal: ' . $error['message'] . PHP_EOL;
			$this->failed = 1;
		}
		exit( 0 === $this->failed && $this->total > 0 ? 0 : 1 );
	}
}

return new WSAISA_Integration_Harness();
