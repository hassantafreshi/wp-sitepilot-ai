<?php
/** Temporarily switches only the local XAMPP AI Site Assistant plugin entry. */
declare(strict_types=1);

$mode = $argv[1] ?? '';
$modes = array(
	'enable'    => 'whitestudio-ai-site-assistant-phase1-candidate/whitestudio-ai-site-assistant.php',
	'restore'   => 'wp-whitestudio-ai-site-assistant/whitestudio-ai-site-assistant.php',
	'candidate' => 'whitestudio-ai-site-assistant-phase1-candidate/whitestudio-ai-site-assistant.php',
	'release'   => 'whitestudio-ai-site-assistant/whitestudio-ai-site-assistant.php',
	'original'  => 'wp-whitestudio-ai-site-assistant/whitestudio-ai-site-assistant.php',
);
if ( ! isset( $modes[ $mode ] ) ) {
	fwrite( STDERR, "Usage: php switch_candidate_plugin.php candidate|release|original\n" );
	exit( 64 );
}

require 'C:\\xampp\\htdocs\\wp\\wp-load.php';

$variants  = array_values( array_unique( $modes ) );
$target    = $modes[ $mode ];
$plugins   = (array) get_option( 'active_plugins', array() );
$next      = array_values( array_diff( $plugins, $variants ) );
$next[]     = $target;

update_option( 'active_plugins', array_values( array_unique( $next ) ), false );
echo 'AI Site Assistant local plugin switch: ' . $mode . PHP_EOL;
