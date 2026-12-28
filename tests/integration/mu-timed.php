<?php
/**
 * For the speed test only: our must-use file between two clocks. A normal visitor pays for nothing else: the check
 * registers no shutdown function for it. One line for each visit: how the check started, and nanoseconds.
 */
$test_start = hrtime( true );
require __DIR__ . '/../mu-on/0-genready-bots.php';
$test_end = hrtime( true );
file_put_contents( '/var/test/timed.txt', ( defined( 'GENREADY_BOTS_STARTED' ) ? GENREADY_BOTS_STARTED : 'no' ) . ' ' . ( $test_end - $test_start ) . "\n", FILE_APPEND );
