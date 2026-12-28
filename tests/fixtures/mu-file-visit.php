<?php
/**
 * One visit of a very small WordPress that has only the must-use file.
 * php mu-file-visit.php <must-use file> <plugins folder> <active_plugins as PHP serialize> <file for the result>
 * It prints nothing itself: each output comes from the must-use file.
 */
error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
ini_set( 'log_errors', '1' ); // On the command line the log goes to the output too.
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_PLUGIN_DIR', $argv[2] );

function get_option( $name, $default = false ) {
	return 'active_plugins' === $name ? unserialize( $GLOBALS['argv'][3] ) : $default;
}

include $argv[1];

file_put_contents(
	$argv[4],
	json_encode(
		array(
			'started' => defined( 'GENREADY_BOTS_STARTED' ) ? GENREADY_BOTS_STARTED : null,
			'global'  => isset( $genready_bots_mode ),
		)
	)
);
