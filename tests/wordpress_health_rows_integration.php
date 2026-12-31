<?php
/** Health must not report a problem on sites that need no plugin key or run WP-Cron from a server cron job, and must notice a stuck job. */
declare(strict_types=1);

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Admin\HealthDiagnostics;
use WSAISA\Content\ContentHooks;
use WSAISA\Core\Settings;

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
