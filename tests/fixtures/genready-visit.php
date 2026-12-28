<?php
/**
 * One request of a very small WordPress that loads the real genready.php.
 * php genready-visit.php <scenario as JSON> <file for the result>
 * Scenario: options (autoloaded), multisite (bool), started (bool: the must-use file came first),
 * plugin (path of genready.php), mu_dir (must-use folder: then the plugin is activated and deactivated).
 */
error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
ini_set( 'log_errors', '1' ); // On the command line the log goes to the output too.
$scenario = json_decode( $argv[1], true );
$hooks    = array();
$queries  = 0;
$events   = array();
$steps    = array();
define( 'ABSPATH', __DIR__ . '/' );

function add_action( $hook, $callback ) {
	$GLOBALS['hooks'][] = $hook;
}

function register_activation_hook( $file, $callback ) {
	$GLOBALS['hooks'][]           = 'activate ' . basename( $file );
	$GLOBALS['steps']['activate'] = $callback;
}

function register_deactivation_hook( $file, $callback ) {
	$GLOBALS['hooks'][]             = 'deactivate ' . basename( $file );
	$GLOBALS['steps']['deactivate'] = $callback;
}

function wp_load_alloptions() {
	return $GLOBALS['scenario']['options'];
}

function wp_set_option_autoload() {
	return false;
}

function wp_cache_delete() {
	return true;
}

/** As in WordPress: an option that does not exist costs a query. */
function get_option( $name, $default = false ) {
	$GLOBALS['queries'] += isset( $GLOBALS['scenario']['options'][ $name ] ) ? 0 : 1;
	return $GLOBALS['scenario']['options'][ $name ] ?? $default;
}

function is_multisite() {
	return $GLOBALS['scenario']['multisite'];
}

function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}

function wp_is_file_mod_allowed() {
	return true;
}

function wp_mkdir_p( $dir ) {
	return is_dir( $dir ) || mkdir( $dir );
}

function wp_is_writable( $path ) {
	return is_writable( $path );
}

function wp_delete_file( $file ) {
	unlink( $file );
}

function get_filesystem_method() {
	return 'direct';
}

function WP_Filesystem() {
	$GLOBALS['wp_filesystem'] = new class() {
		public function put_contents( $path, $text ) {
			return false !== file_put_contents( $path, $text );
		}
	};
	return true;
}

function wp_next_scheduled( $hook ) {
	return isset( $GLOBALS['events'][ $hook ] ) ? 1 : false;
}

function wp_schedule_event( $time, $recurrence, $hook ) {
	$GLOBALS['events'][ $hook ] = $recurrence;
	return true;
}

function wp_unschedule_hook( $hook ) {
	unset( $GLOBALS['events'][ $hook ] );
	return 1;
}

if ( $scenario['started'] ) {
	define( 'GENREADY_BOTS_STARTED', 'early' );
}
require $scenario['plugin'];

$after = array();
if ( $scenario['mu_dir'] ) {
	define( 'WPMU_PLUGIN_DIR', $scenario['mu_dir'] );
	foreach ( $steps as $step => $callback ) {
		$callback();
		$files          = is_dir( WPMU_PLUGIN_DIR ) ? array_values( array_diff( scandir( WPMU_PLUGIN_DIR ), array( '.', '..' ) ) ) : array();
		$after[ $step ] = array( $files, $events );
	}
}

file_put_contents(
	$argv[2],
	json_encode(
		array(
			'mode'    => defined( 'GENREADY_BOTS_STARTED' ) ? GENREADY_BOTS_STARTED : null,
			'hooks'   => $hooks,
			'queries' => $queries,
			'global'  => isset( $genready_bots_mode ) || isset( $genready_bots_error ),
			'after'   => $after,
		)
	)
);
