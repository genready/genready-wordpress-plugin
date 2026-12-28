<?php
/** For the speed test only: our must-use file plus 1.5 ms of work. The measurement must see it, or it cannot judge 1 ms. */
require __DIR__ . '/../mu-on/0-genready-bots.php';
$test_until = hrtime( true ) + 1500000;
while ( hrtime( true ) < $test_until ) {
	continue;
}
