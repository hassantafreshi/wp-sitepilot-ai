<?php
/**
 * Local WordPress contract for the "Your forms" screen and the native form
 * connector: the list paginates instead of silently stopping at a fixed
 * count, submissions have no post type (they are emailed, never stored), and
 * the per-plan field bound is a filterable input check.
 *
 * Run: WSAISA_WP_ROOT=/path/to/wp php tests/wordpress_native_forms_page_integration.php
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Admin\AdminMenu;
use WSAISA\Admin\NativeFormsPage;
use WSAISA\Connectors\NativeFormConnector;
use WSAISA\Skills\FormPlanSchema;

$original_user_id = get_current_user_id();
$original_get     = $_GET;
$checks           = array();
$created          = array();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};
$render = static function ( array $query ): string {
	$_GET = $query; // phpcs:ignore WordPress.Variables.GlobalVariables.OverrideProhibited -- isolated local renderer assertion.
	ob_start();
	( new NativeFormsPage() )->render();
	return (string) ob_get_clean();
};

try {
	wp_set_current_user( 1 );

	$check(
		! post_type_exists( NativeFormConnector::SUBMISSION_TYPE ) && post_type_exists( NativeFormConnector::POST_TYPE ),
		'Only the form post type is registered; there is no Form Submissions screen because submissions are never stored'
	);

	$existing = (int) ( new WP_Query(
		array(
			'post_type'      => NativeFormConnector::POST_TYPE,
			'post_status'    => array( 'publish', 'draft', 'private' ),
			'posts_per_page' => 1,
			'fields'         => 'ids',
		)
	) )->found_posts;
	$needed = max( 0, NativeFormsPage::PER_PAGE + 1 - $existing );
	for ( $i = 0; $i < $needed; $i++ ) {
		$created[] = (int) wp_insert_post(
			array(
				'post_type'   => NativeFormConnector::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Native forms pagination fixture ' . $i,
			)
		);
	}

	$first  = $render( array( 'page' => AdminMenu::SLUG_FORMS ) );
	$second = $render(
		array(
			'page'  => AdminMenu::SLUG_FORMS,
			'paged' => '2',
		)
	);
	$check(
		NativeFormsPage::PER_PAGE === substr_count( $first, 'data-sp-native-form="' )
		&& 1 === substr_count( $first, 'data-sp-native-forms-pages' )
		&& false !== strpos( $first, 'paged=2' ),
		'Your forms shows one full page and links to the next page instead of silently capping the list'
	);
	$check(
		substr_count( $second, 'data-sp-native-form="' ) >= 1
		&& 1 === substr_count( $second, 'data-sp-native-forms-pages' ),
		'The second page lists the remaining forms'
	);
	$stale = $render(
		array(
			'page'  => AdminMenu::SLUG_FORMS,
			'paged' => '999',
		)
	);
	$check(
		substr_count( $stale, 'data-sp-native-form="' ) >= 1
		&& 1 === substr_count( $stale, 'data-sp-native-forms-pages' )
		&& false === strpos( $stale, 'data-sp-native-forms-empty' ),
		'A stale page number past the end shows the last real page instead of the empty state'
	);

	$titled = 'It\'s "50% off" & more \\o/';
	$saved  = ( new NativeFormConnector() )->execute_action(
		array(
			'title'       => $titled,
			'description' => 'C:\\new',
			'fields'      => array(),
		),
		array( 'status' => 'publish' )
	);
	$created[] = (int) $saved['form_id'];
	$post      = get_post( (int) $saved['form_id'] );
	$check(
		$titled === $post->post_title && 'C:\\new' === $post->post_content,
		'A backslash in the title or description of a form is saved'
	);
	wp_update_post(
		array(
			'ID'          => $post->ID,
			'post_status' => 'pending',
		)
	);
	// The fixtures are saved in the same second, so look at both pages.
	$listed = $render( array( 'page' => AdminMenu::SLUG_FORMS ) ) . $render(
		array(
			'page'  => AdminMenu::SLUG_FORMS,
			'paged' => '2',
		)
	);
	$check(
		1 === substr_count( $listed, 'data-sp-native-form="' . $post->ID . '"' ) && false !== strpos( $listed, '>' . get_post_status_object( 'pending' )->label . '</span>' ),
		'A form that waits for review is listed with its own status'
	);
	$messages = apply_filters( 'post_updated_messages', array() );
	$check(
		false === strpos( $listed, 'to edit it' ) && false !== strpos( $listed, 'rename, publish or delete' )
		&& 'Edit Post' !== get_post_type_object( NativeFormConnector::POST_TYPE )->labels->edit_item
		&& 'Form published.' === ( $messages[ NativeFormConnector::POST_TYPE ][6] ?? '' ),
		'The list and the edit screen promise only what can be changed there'
	);
	$_GET = array( 'page' => AdminMenu::SLUG_FORMS ); // phpcs:ignore WordPress.Variables.GlobalVariables.OverrideProhibited -- isolated local renderer assertion.
	$check( AdminMenu::SLUG_FORM_STUDIO === ( new AdminMenu() )->submenu_file( '' ), 'Your forms highlights Form Studio in the menu' );

	$plan = array(
		'title'              => 'Long survey',
		'notification_email' => 'owner@example.com',
		'fields'             => array(),
	);
	for ( $i = 1; $i <= 51; $i++ ) {
		$plan['fields'][] = array(
			'key'   => 'q' . $i,
			'type'  => 'text',
			'label' => 'Question ' . $i,
		);
	}
	$connector  = new NativeFormConnector();
	$too_many   = $connector->validate_action( $plan );
	$fifty_plan = $plan;
	array_pop( $fifty_plan['fields'] );
	$fifty = $connector->validate_action( $fifty_plan );
	$raise = static function (): int {
		return 60;
	};
	add_filter( 'wsaisa_native_form_max_fields', $raise );
	$raised     = $connector->validate_action( $plan );
	$raised_max = FormPlanSchema::max_fields();
	remove_filter( 'wsaisa_native_form_max_fields', $raise );
	$check(
		50 === FormPlanSchema::max_fields()
		&& array() === $fifty
		&& 1 === count( $too_many )
		&& false !== strpos( (string) $too_many[0], 'The plan has 51 fields; one form accepts up to 50.' )
		&& array() === $raised
		&& 60 === $raised_max,
		'A native form accepts 50 fields by default, explains a larger plan as input validation, and the bound is filterable'
	);
} catch ( Throwable $error ) {
	$check( false, 'Native forms contracts complete without a fatal error: ' . $error->getMessage() );
} finally {
	foreach ( $created as $post_id ) {
		if ( $post_id > 0 ) {
			wp_delete_post( $post_id, true );
		}
	}
	$_GET = $original_get; // phpcs:ignore WordPress.Variables.GlobalVariables.OverrideProhibited -- restore.
	wp_set_current_user( $original_user_id );
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
