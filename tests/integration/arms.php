<?php
/**
 * For the speed test only. wp-config.php loads it. The visit chooses with a header which must-use files it gets, so no
 * file changes during the measurement. run.sh fills the folders:
 *
 * mu-off (also for off2): empty, and the late start is off too. mu-on: the file that the plugin wrote.
 * mu-slow: that file plus 1.5 ms. mu-timed: that file between two clocks.
 */
$test_arm = $_SERVER['HTTP_X_ARM'] ?? '';
if ( in_array( $test_arm, array( 'off', 'off2', 'on', 'slow', 'timed' ), true ) ) {
	define( 'WPMU_PLUGIN_DIR', __DIR__ . '/mu-' . rtrim( $test_arm, '2' ) );
	if ( 'off' === rtrim( $test_arm, '2' ) ) {
		define( 'GENREADY_BOTS_STARTED', 'off' );
	}
}
