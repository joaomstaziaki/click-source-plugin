<?php
/**
 * Isolated include: WordPress has not loaded pluggable.php.
 * Fails if /go/ handling runs at file include time without wp_safe_redirect().
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/click-source-include-test/' );
}

$GLOBALS['click_source_test_actions'] = [];
$GLOBALS['click_source_test_filters'] = [];

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['click_source_test_actions'][] = [ $hook, $callback, $priority ];
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['click_source_test_filters'][] = [ $hook, $callback, $priority ];
}

function register_activation_hook( $file, $callback ) {}
function register_deactivation_hook( $file, $callback ) {}

$_SERVER['REQUEST_URI'] = '/go/include-time-test/';

$plugin = dirname( __DIR__, 2 ) . '/click-source.php';
if ( ! is_readable( $plugin ) ) {
	fwrite( STDERR, "Plugin file not found: {$plugin}\n" );
	exit( 2 );
}

if ( function_exists( 'wp_safe_redirect' ) ) {
	fwrite( STDERR, "wp_safe_redirect already exists; this script must run before pluggable.php.\n" );
	exit( 3 );
}

require $plugin;

if ( function_exists( 'wp_safe_redirect' ) ) {
	fwrite( STDERR, "Including the plugin defined wp_safe_redirect; pluggable leak.\n" );
	exit( 4 );
}

$early = array_values(
	array_filter(
		$GLOBALS['click_source_test_actions'],
		static function ( $row ) {
			return 'plugins_loaded' === $row[0] && 'click_source_maybe_handle_go_early' === $row[1];
		}
	)
);

if ( ! $early ) {
	fwrite( STDERR, "plugins_loaded is not hooked to click_source_maybe_handle_go_early.\n" );
	exit( 5 );
}

$min = defined( 'PHP_INT_MIN' ) ? PHP_INT_MIN : -99999;
if ( (int) $early[0][2] !== (int) $min ) {
	fwrite( STDERR, "plugins_loaded priority is {$early[0][2]}, expected {$min}.\n" );
	exit( 6 );
}

echo "include-ok\n";
exit( 0 );
