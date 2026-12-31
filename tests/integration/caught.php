<?php
/**
 * For the tests only: wp-config.php loads it, as wp-config-caught.php. The recorder hides each of its own warnings from the site (start.php and
 * Culprit.php), so no log has them. Both call set_error_handler() inside our namespace, where PHP looks first. This
 * function notes the warning, then the handler of the plugin does its work. No line of the plugin changes.
 */
namespace GenReady\Bots;

function set_error_handler( callable $handler ) {
	$from = basename( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 1 )[0]['file'] );
	if ( ! file_exists( "/var/test/quiet-$from" ) ) {
		touch( "/var/test/quiet-$from" ); // Proves that this file of the plugin comes here.
	}
	return \set_error_handler(
		static function ( $level, $text, $file, $line ) use ( $handler, $from ) {
			if ( error_reporting() & $level ) { // Not after "@".
				file_put_contents( '/var/test/caught.txt', "$from: $text in " . basename( $file ) . ":$line\n", FILE_APPEND );
			}
			return $handler( $level, $text, $file, $line );
		}
	);
}
