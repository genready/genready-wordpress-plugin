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
require __DIR__ . '/wp-settings.php';
do_action( 'parse_request' );

if ( null !== $scenario['status'] ) {
	http_response_code( $scenario['status'] );
}
if ( $scenario['buffer'] ) {
	ob_start();
}
echo 'PAGE';
