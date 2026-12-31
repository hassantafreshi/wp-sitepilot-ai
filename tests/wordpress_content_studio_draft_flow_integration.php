<?php
/**
 * Local WordPress integration check for the way from an AI reply to a saved
 * Content Studio draft, the review in between, and the lists that show it.
 *
 * No provider is contacted: every outbound request is pre-empted. Every post
 * that it creates and every option that it changes is restored in finally.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\xampp\htdocs\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Admin\ContentStudioHistoryExport;
use WSAISA\Api\RestRoutes;
use WSAISA\Content\ContentStudioReadModel;
use WSAISA\Core\Settings;

$missing   = new stdClass();
$options   = array( Settings::OPTION, Settings::KEY_OPTION, 'wsaisa_monthly_budget', 'wsaisa_usage_totals', 'wsaisa_usage_period', 'wsaisa_usage_log', 'wsaisa_usage_period_contexts', 'wsaisa_usage_daily', 'wsaisa_usage_historical_totals', 'wsaisa_usage_historical_log', 'wsaisa_usage_period_archive', 'wsaisa_logs', 'timezone_string' );
$originals = array();
foreach ( $options as $option ) {
	$originals[ $option ] = get_option( $option, $missing );
}
$original_user_id = get_current_user_id();
$original_get     = $_GET;
$post_ids         = array();
$reply            = '';
$checks           = array();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

try {
	wp_set_current_user( 1 );
	Settings::update(
		array(
			'content_studio_enabled' => true,
			'form_assistant_enabled' => true,
			'provider'               => 'deepseek',
			'base_url'               => 'https://draft-flow-test.invalid/v1',
			'model'                  => 'draft-flow-test',
			'key_management'         => 'keyvault',
		)
	);
	// Placeholder, not a credential: the host is reserved and transport is pre-empted.
	Settings::set_api_key( 'draft-flow-placeholder' );
	update_option( 'wsaisa_monthly_budget', 0 );
	update_option( 'timezone_string', 'Asia/Tehran' );
	add_filter(
		'pre_http_request',
		static function () use ( &$reply ) {
			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => $reply ) ) ) ) ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
	);

	$post    = static function ( string $route, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . RestRoutes::NAMESPACE . '/' . $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	};
	$propose = static function ( array $content ) use ( &$reply, $post ): array {
		$reply = (string) wp_json_encode(
			array(
				'content'    => $content + array(
					'post_type'        => 'page',
					'title'            => 'Tom\'s "50% off" & more \\o/',
					'excerpt'          => 'The short summary.',
					'body'             => '<p>Body text.</p>',
					'meta_description' => 'The text for search results.',
					'slug'             => 'درباره-ما',
				),
				'risk_level' => 'high',
				'notes'      => 'Check the claims.',
			)
		);
		return (array) $post( 'content/plan', array( 'prompt' => 'A page.' ) )->get_data();
	};

	$plan    = $propose( array() );
	$preview = (array) ( $plan['preview'] ?? array() );
	$check(
		array( 'page', 'The short summary.', 'high', 'Check the claims.' ) === array( $preview['post_type'] ?? '', $preview['excerpt'] ?? '', $preview['risk_level'] ?? '', $preview['notes'] ?? '' ),
		'The review gets the content type, excerpt, risk level and note'
	);
	$check( 'درباره-ما' === ( $preview['slug'] ?? '' ), 'The review gets a readable address' );

	$_GET = array( 'tab' => 'write' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- isolated renderer fixture.
	ob_start();
	( new \WSAISA\Admin\CopilotPage() )->render();
	$html   = (string) ob_get_clean();
	$review = strstr( (string) strstr( $html, 'data-content-preview' ), 'data-content-result', true );
	$check(
		is_string( $review )
		&& 1 === preg_match( '/data-content-review-status role="status"/', $review )
		&& array() === array_filter( array( 'type', 'excerpt', 'risk', 'notes', 'meta-note' ), static fn( string $row ): bool => ! str_contains( $review, 'data-content-' . $row ) )
		&& str_contains( $review, '_wsaisa_meta_description' ),
		'The review card has its own status line, a row for everything that is saved, and says where the meta description goes'
	);

	$before   = time();
	$executed = $post( 'content/execute', array( 'action_id' => (string) ( $plan['action_id'] ?? '' ) ) );
	$result   = (array) ( $executed->get_data()['result'] ?? array() );
	$draft    = get_post( (int) ( $result['post_id'] ?? 0 ) );
	if ( $draft instanceof WP_Post ) {
		$post_ids[] = $draft->ID;
	}
	$check(
		$draft instanceof WP_Post
		&& 'draft' === $draft->post_status
		&& 'درباره-ما' === urldecode( $draft->post_name )
		&& 'The short summary.' === $draft->post_excerpt
		&& 'The text for search results.' === get_post_meta( $draft->ID, '_wsaisa_meta_description', true ),
		'The approved draft is saved as it was reviewed'
	);
	$again = $post( 'content/execute', array( 'action_id' => (string) ( $plan['action_id'] ?? '' ) ) );
	$gone  = $post( 'content/execute', array( 'action_id' => wp_generate_uuid4() ) );
	$check(
		422 === $again->get_status() && 422 === $gone->get_status() && '' !== (string) ( $gone->get_data()['message'] ?? '' ),
		'An approval that is used up or expired answers 422 with a message'
	);

	$model  = new ContentStudioReadModel();
	$recent = $model->recent_drafts( 1 )[0] ?? array();
	$check(
		$draft instanceof WP_Post && '0000-00-00 00:00:00' === $draft->post_modified_gmt
		&& $draft->ID === ( $recent['id'] ?? 0 )
		&& abs( (int) $recent['modified_at'] - $before ) < 60
		&& '—' !== $recent['when'],
		'A fresh draft shows its time in the recent list'
	);
	$history = $model->history( 1 )[0] ?? array();
	$check(
		abs( (int) ( $history['created_at'] ?? 0 ) - $before ) < 60
		&& str_ends_with( (string) ( $history['when'] ?? '' ), (string) wp_date( (string) get_option( 'time_format' ), (int) strtotime( $draft->post_date . ' Asia/Tehran' ) ) ),
		'The history shows the site time of a fresh draft without adding the offset twice'
	);
	$records = ( new ContentStudioHistoryExport() )->records();
	$check( 'Tom\'s "50% off" & more \\o/' === ( $records[0]['title'] ?? '' ), 'The export has the title as it was typed, without HTML entities' );

	$less   = $propose( array( 'slug' => '', 'title' => '10 best laptops <$500 in <i>2026</i>', 'excerpt' => 'I <3 it', 'body' => '<p>Width <5 cm and height >3 cm</p>' ) );
	$result = (array) ( $post( 'content/execute', array( 'action_id' => (string) ( $less['action_id'] ?? '' ) ) )->get_data()['result'] ?? array() );
	$draft  = get_post( (int) ( $result['post_id'] ?? 0 ) );
	if ( $draft instanceof WP_Post ) {
		$post_ids[] = $draft->ID;
	}
	$check(
		$draft instanceof WP_Post && '10 best laptops <$500 in 2026' === $draft->post_title && 'I <3 it' === $draft->post_excerpt
		&& str_contains( $draft->post_content, 'Width &lt;5 cm and height' ) && $draft->post_title === ( $less['preview']['title'] ?? '' ) && '10-best-laptops-500-in-2026' === ( $less['preview']['slug'] ?? '' ),
		'A lone "<" cuts neither the title, the excerpt nor the text of a draft'
	);
	$check( '10 best laptops <$500' === ContentStudioHistoryExport::csv_cell( '<b>10</b> best laptops <$500' ), 'It does not cut a title in the export either' );

	$long = $propose( array( 'body' => '<p>' . str_repeat( 'word ', 7000 ) . '</p>' ) );
	$check(
		empty( $long['ok'] ) && 'validation_failed' === $long['code'] && ! isset( $long['action_id'] ) && str_contains( implode( ' ', $long['errors'] ), number_format_i18n( 30000 ) ),
		'A text over the limit is refused with the limit instead of cut'
	);

	$reply = 'Sorry, I cannot help with that.';
	foreach ( array( 'content/plan', 'forms/plan' ) as $route ) {
		$prose = (array) $post( $route, array( 'prompt' => 'Something.' ) )->get_data();
		$check(
			'invalid_ai_output' === ( $prose['code'] ?? '' ) && ! str_contains( (string) $prose['message'], 'base URL' ) && str_contains( (string) $prose['message'], 'declined' ),
			'A reply in prose is reported as an answer that cannot be used, not as a broken connection (' . $route . ')'
		);
	}
} finally {
	foreach ( $post_ids as $post_id ) {
		wp_delete_post( $post_id, true );
	}
	$_GET = $original_get;
	foreach ( $originals as $option => $value ) {
		if ( $value === $missing ) {
			delete_option( $option );
		} else {
			update_option( $option, $value );
		}
	}
	wp_set_current_user( $original_user_id );
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
