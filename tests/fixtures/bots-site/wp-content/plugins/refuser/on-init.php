<?php
// A security plugin that refuses on a hook.
add_action(
	'init',
	static function () {
		http_response_code( $GLOBALS['scenario']['status'] );
		echo 'NO';
		if ( ! empty( $GLOBALS['scenario']['fatal'] ) ) {
			ini_set( 'display_errors', '0' ); // This error is not from the recorder.
			ini_set( 'log_errors', '0' );
			genready_function_that_does_not_exist();
		}
		exit;
	}
);
add_action( 'shutdown', static function () {} ); // The hook "shutdown" runs too, before the recorder.
