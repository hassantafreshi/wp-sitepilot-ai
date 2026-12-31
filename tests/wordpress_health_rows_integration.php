<?php
/** Health must not report a problem on sites that need no plugin key or run WP-Cron from a server cron job, and must notice a stuck job. */
declare(strict_types=1);

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Admin\HealthDiagnostics;
use WSAISA\Content\ContentHooks;
use WSAISA\Core\Settings;
use WSAISA\Security\RateLimiter;

$row = static fn( string $id ): array => array_column( ( new HealthDiagnostics() )->report()['checks'], null, 'id' )[ $id ];

Settings::update( array( 'provider' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-5.4-mini', 'kb_auto_index' => true ) ); // phpcs:ignore
Settings::set_api_key( '' );
$t->check( 'Failing' === $row( 'api_key' )['state'] && 'Failing' === $row( 'key_storage' )['state'], 'A provider that needs a key is reported without one' );
Settings::update( array( 'provider' => 'wordpress_ai' ) );
$t->check( 'Good' === $row( 'api_key' )['state'] && 'Good' === $row( 'key_storage' )['state'], 'WordPress AI needs no plugin key' );

$cron = get_option( 'cron' );
$off  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
wp_unschedule_hook( ContentHooks::CRON_ACTION );
$t->check( ( $off ? 'Limited' : 'Good' ) === $row( 'cron' )['state'], 'Without waiting jobs, DISABLE_WP_CRON is at most a note' );
wp_schedule_single_event( time() + 60, ContentHooks::CRON_ACTION, array( 987654 ) );
$t->check( $off || str_contains( $row( 'cron' )['detail'], wp_date( get_option( 'time_format' ), time() + 60 ) ), 'A queued job is found although it was queued with a post ID' );
wp_unschedule_hook( ContentHooks::CRON_ACTION );
wp_schedule_single_event( time() - 2 * HOUR_IN_SECONDS, ContentHooks::CRON_ACTION, array( 987654 ) );
$t->check( 'Failing' === $row( 'cron' )['state'], 'A job that has waited for more than an hour is a failure' );
update_option( 'cron', $cron );

// A proxy that does not pass on the visitors' addresses.
$rows   = static function ( ?string $address, ?string $forwarded = '198.51.100.7' ) use ( $row ): bool {
	unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
	$_SERVER += array_filter( array( 'REMOTE_ADDR' => $address, 'HTTP_X_FORWARDED_FOR' => $forwarded ), 'is_string' ); // phpcs:ignore
	return 'Limited' === ( array_column( ( new HealthDiagnostics() )->report()['checks'], null, 'id' )['visitor_address']['state'] ?? '' );
};
$server = $_SERVER;
$t->check( $rows( '10.0.0.5' ) && $rows( '127.0.0.1' ) && $rows( '::1' ) && $rows( 'fd12::1' ) && $rows( '' ), 'A private or missing address next to X-Forwarded-For is reported' );
$t->check( ! $rows( '10.0.0.5', null ) && ! $rows( '203.0.113.9' ) && ! $rows( '2606:4700::1111' ), 'Without that header, or with a public address, it is not' );
$own = static fn(): string => '198.51.100.7';
add_filter( 'wsaisa_client_ip', $own );
$t->check( ! $rows( '10.0.0.5' ), 'Nor once the site names the address itself' );
remove_filter( 'wsaisa_client_ip', $own );

// The address the limits count by.
$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
$counted                = array( RateLimiter::client_ip() );
foreach ( array( '198.51.100.7', ' 2001:db8::7 ', '198.51.100.7, 10.0.0.5', 'x', '', null, array( '198.51.100.7' ) ) as $given ) {
	$own = static fn() => $given;
	add_filter( 'wsaisa_client_ip', $own );
	$counted[] = RateLimiter::client_ip();
	remove_filter( 'wsaisa_client_ip', $own );
}
$t->check( array( '10.0.0.5', '198.51.100.7', '2001:db8::7', '10.0.0.5', '10.0.0.5', '10.0.0.5', '10.0.0.5', '10.0.0.5' ) === $counted, 'Visitors are counted by REMOTE_ADDR, or by the one valid address the filter gives' );
$own = static fn(): string => (string) ( $_SERVER['HTTP_X_REAL_IP'] ?? '' ); // phpcs:ignore
$ask = static function ( string $address ): bool {
	$_SERVER['HTTP_X_REAL_IP'] = $address;
	return RateLimiter::allow( 'qa_proxy', 1, 60 );
};
$t->check( $ask( '198.51.100.1' ) && ! $ask( '198.51.100.2' ), 'Without the filter all visitors behind the proxy share one limit' );
add_filter( 'wsaisa_client_ip', $own );
$t->check( $ask( '198.51.100.1' ) && $ask( '198.51.100.2' ) && ! $ask( '198.51.100.2' ), 'With it each visitor has a limit of their own' );
remove_filter( 'wsaisa_client_ip', $own );
$_SERVER = $server;
