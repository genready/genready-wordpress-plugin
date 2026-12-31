<?php
/**
 * One visit of a very small WordPress that has only the must-use file.
 * php mu-file-visit.php <must-use file> <plugins folder> <scenario as PHP serialize> <file for the result>
 * Scenario: active (option active_plugins), options (other autoloaded options), multisite (bool).
 * It prints nothing itself: each output comes from the must-use file.
 */
error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
ini_set( 'log_errors', '1' ); // On the command line the log goes to the output too.
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_PLUGIN_DIR', $argv[2] );
$scenario = unserialize( $argv[3] );
$queries  = 0;

function is_multisite() {
	return $GLOBALS['scenario']['multisite'];
}

function wp_load_alloptions() {
	return array( 'active_plugins' => $GLOBALS['scenario']['active'] ) + $GLOBALS['scenario']['options'];
}

/** As in WordPress: an option that does not exist costs a query. */
function get_option( $name, $default = false ) {
	$options             = wp_load_alloptions();
	$GLOBALS['queries'] += array_key_exists( $name, $options ) ? 0 : 1;
	return array_key_exists( $name, $options ) ? $options[ $name ] : $default;
}

$known = array();
$known = array_keys( get_defined_vars() );
include $argv[1];
$left = array_values( array_diff( array_keys( get_defined_vars() ), $known ) );

file_put_contents(
	$argv[4],
	json_encode(
		array(
			'started' => defined( 'GENREADY_BOTS_STARTED' ) ? GENREADY_BOTS_STARTED : null,
			'left'    => $left,
			'queries' => $queries,
		)
	)
);
