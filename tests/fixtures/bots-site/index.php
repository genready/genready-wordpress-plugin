<?php
/** Entry of the small WordPress. See wp-settings.php. */
$scenario = json_decode( $argv[1], true );
$result   = array(
	'options' => array(),
	'globals' => array(),
);
define( 'ABSPATH', __DIR__ . '/' );

// A shutdown function that is registered during the shutdown runs last. It writes what the recorder did.
register_shutdown_function(
	static function () {
		register_shutdown_function(
			static function () {
				global $wpdb, $result, $argv;
				$result['statements'] = $wpdb->statements ?? array();
				$result['mode']       = defined( 'GENREADY_BOTS_STARTED' ) ? GENREADY_BOTS_STARTED : null;
				$result['files']      = array_map( 'basename', get_included_files() );
				$result['headers']    = headers_list();
				$result['buffers']    = ob_get_level();
				file_put_contents( $argv[2], json_encode( $result ) );
			}
		);
	}
);

$_SERVER = array_merge( $_SERVER, $scenario['server'] );
if ( $scenario['early_jetpack'] ) {
	require __DIR__ . '/wp-content/jetpack-waf/bootstrap.php';
}
require __DIR__ . '/wp-load.php';
do_action( 'parse_request' );

if ( null !== $scenario['status'] ) {
	http_response_code( $scenario['status'] );
}
if ( $scenario['buffer'] ) {
	ob_start();
}
echo 'PAGE';
if ( $scenario['free_memory'] ) {
	// The page keeps memory until only this much is free: pieces of almost 2 MB (the unit of PHP), then small ones.
	$page_data = array();
	$limit     = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
	while ( $limit - memory_get_usage() > $scenario['free_memory'] ) {
		$page_data[] = str_repeat( 'x', $limit - memory_get_usage() - $scenario['free_memory'] > 4194304 ? 2090000 : 4000 );
	}
}
