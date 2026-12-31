<?php
/**
 * Token usage must add up when several requests wait for the AI provider at the
 * same time. Each child process below reads the totals first, as the budget check
 * does, waits like a slow provider call, and then records its own tokens.
 */
declare(strict_types=1);

if ( 'child' === ( $argv[1] ?? '' ) ) {
	require ( getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\\xampp\\htdocs\\wp' ) . '/wp-load.php';
	$tracker = new WSAISA\Usage\UsageTracker();
	$tracker->get_report();
	usleep( 700000 );
	$tracker->record( 'parallel', 10, 10, 'chat' );
	exit( 0 );
}

$t = require __DIR__ . '/fixtures/integration-harness.php';

use WSAISA\Usage\UsageTracker;

$tracker = new UsageTracker();
$tracker->reset();
$children = array();
for ( $i = 0; $i < 4; $i++ ) {
	$children[] = proc_open( array( PHP_BINARY, __FILE__, 'child' ), array(), $pipes );
}
foreach ( $children as $child ) {
	proc_close( $child );
}
wp_cache_flush();
$report = ( new UsageTracker() )->get_report();
$today  = end( $report['last_7_days'] );
$t->check(
	array( 80, 4, 80, 80, 4 ) === array( $report['totals']['total_tokens'], $report['totals']['request_count'], $report['period_by_context']['chat']['tokens'], (int) $today['tokens'], count( $report['recent'] ) ),
	'Four overlapping requests are all counted in the total, the operation split, the day and the log'
);

// A month that another request already closed must not be archived or reset again.
update_option( 'wsaisa_usage_period', '2020-01', false );
get_option( 'wsaisa_usage_totals' );
global $wpdb;
$wpdb->update( $wpdb->options, array( 'option_value' => ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m' ) ), array( 'option_name' => 'wsaisa_usage_period' ) );
$t->check( 80 === ( new UsageTracker() )->get_totals()['total_tokens'], 'A roll-over done by another request is not repeated' );
