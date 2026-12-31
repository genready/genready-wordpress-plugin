<?php
/**
 * Runs ServerRules::find() on one hostile or long file and prints the memory that it needs on top of
 * the text (JSON). ServerRulesTest runs it in its own process with a low memory_limit.
 *
 * Usage: php htaccess-memory.php "<name of the file in htaccess-hostile.php>"
 */

require dirname( __DIR__ ) . '/bootstrap.php';

use GenReady\Bots\ServerRules;

$files = require __DIR__ . '/htaccess-hostile.php';
$name  = $argv[1] ?? '';
if ( ! isset( $files[ $name ] ) ) {
	fwrite( STDERR, "Unknown file\n" );
	exit( 2 );
}
list( $unit, $tail ) = $files[ $name ];
$content             = str_repeat( $unit, intdiv( ServerRules::MAX_BYTES - strlen( $tail ), strlen( $unit ) ) ) . $tail;
unset( $unit, $tail, $files );
gc_collect_cycles();
$rules  = new ServerRules( '/unused/' );
$before = memory_get_usage();
$start  = microtime( true );
$found  = $rules->find( $content );
echo json_encode( array(
	'bytes'      => strlen( $content ),
	'extra'      => memory_get_peak_usage() - $before,
	'seconds'    => round( microtime( true ) - $start, 3 ),
	'findings'   => count( $found ),
	'incomplete' => $rules->incomplete(),
) );
