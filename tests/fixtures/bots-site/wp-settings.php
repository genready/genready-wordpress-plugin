<?php
/**
 * A very small WordPress for StartTest: it does the steps of the real wp-settings.php that the
 * recorder depends on, in the same order. A test copies it out of the plugin folder and runs
 * it in its own PHP process: php index.php <scenario as JSON> <file for the result>.
 */
error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
ini_set( 'log_errors', '1' ); // On the command line the log goes to the output too.
ini_set( 'html_errors', '0' );

// Early Jetpack loads WordPress inside a function, so the globals need this line, as in WordPress.
global $wp_filter, $wp_current_filter, $wp_actions, $wpdb, $scenario, $result;

$wp_filter         = array();
$wp_current_filter = array();
$wp_actions        = array();

/** The parts of WP_Hook that a running hook and Culprit need. */
class WP_Hook {
	public $callbacks = array();
	private $priority = false;

	public function current_priority() {
		return $this->priority;
	}

	public function run() {
		ksort( $this->callbacks );
		foreach ( $this->callbacks as $priority => $callbacks ) {
			$this->priority = $priority;
			foreach ( $callbacks as $callback ) {
				call_user_func( $callback['function'] );
			}
		}
		$this->priority = false;
	}
}

function add_action( $hook, $callback, $priority = 10 ) {
	global $wp_filter;
	$wp_filter[ $hook ] = $wp_filter[ $hook ] ?? new WP_Hook();
	$wp_filter[ $hook ]->callbacks[ $priority ][] = array( 'function' => $callback, 'accepted_args' => 1 );
}

function do_action( $hook ) {
	global $wp_filter, $wp_current_filter, $wp_actions;
	$wp_actions[ $hook ] = 1 + ( $wp_actions[ $hook ] ?? 0 );
	if ( isset( $wp_filter[ $hook ] ) ) {
		$wp_current_filter[] = $hook;
		$wp_filter[ $hook ]->run();
		array_pop( $wp_current_filter );
	}
}

function did_action( $hook ) {
	return $GLOBALS['wp_actions'][ $hook ] ?? 0;
}

function get_option( $name, $default = false ) {
	$GLOBALS['result']['options'][] = $name;
	if ( 'genready_bot_lists' === $name && $GLOBALS['scenario']['stored_lists'] ) {
		// The database driver, $wpdb and the object cache each hold the text.
		$GLOBALS['copies'] = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$GLOBALS['copies'][] = file_get_contents( $GLOBALS['scenario']['stored_lists'] );
		}
		return unserialize( $GLOBALS['copies'][0] );
	}
	return $GLOBALS['scenario']['options'][ $name ] ?? $default;
}

function wp_normalize_path( $path ) {
	return str_replace( '\\', '/', $path );
}

/** Copied from WordPress, for the units that a test uses. */
function wp_convert_hr_to_bytes( $value ) {
	return (int) $value * ( false === stripos( $value, 'm' ) ? 1 : 1048576 );
}

function shutdown_action_hook() {
	do_action( 'shutdown' );
}

if ( 'lost' === $scenario['db'] ) {
	// As the real $wpdb after the server went away: a query prints an error page and ends PHP.
	$wpdb = new class() {
		public $prefix = 'wp_';

		public function check_connection( $allow_bail = true ) {
			return $allow_bail ? $this->query() : false;
		}

		public function suppress_errors() {
			return false;
		}

		public function prepare( $sql ) {
			return $sql;
		}

		public function get_var() {
			return $this->query();
		}

		public function query() {
			echo 'Error reconnecting to the database';
			exit;
		}
	};
} elseif ( 'missing' !== $scenario['db'] ) {
	require_once $scenario['fixtures'] . '/RecordingWpdb.php';
	$wpdb = 'broken' === $scenario['db']
		? new class() {
			public function __call( $name, $arguments ) {
				trigger_error( 'the database is gone', E_USER_WARNING );
				throw new Error( 'no database' );
			}
		}
		: new GenReady\Tests\Fixtures\RecordingWpdb();
}

register_shutdown_function( 'shutdown_action_hook' );
require ABSPATH . 'wp-includes/revision.php';
add_action( 'init', '_show_post_preview' );

define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
define( 'WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/mu-plugins' );

// The must-use file starts the recorder early, genready.php starts it late.
$known = array();
$known = array_keys( get_defined_vars() );
if ( 'late' !== $scenario['mode'] ) {
	$genready_bots_mode = 'early';
	include $scenario['src'] . '/start.php';
}
$result['globals'] = array_values( array_diff( array_keys( get_defined_vars() ), $known ) );

foreach ( $scenario['plugins'] as $_wp_plugin_file ) {
	$_wp_plugin_file = WP_PLUGIN_DIR . '/' . $_wp_plugin_file;
	$plugin          = $_wp_plugin_file;
	include_once $plugin;
}
unset( $plugin, $_wp_plugin_file );
if ( 'early' !== $scenario['mode'] ) {
	$genready_bots_mode = 'late';
	include $scenario['src'] . '/start.php';
}
$result['globals'] = array_merge( $result['globals'], array_values( array_diff( array_keys( get_defined_vars() ), $known ) ) );

foreach ( $scenario['define'] as $name ) {
	define( $name, true );
}
do_action( 'plugins_loaded' );

// From here on $_SERVER is not what the visitor sent: WordPress adds slashes, plugins write in it.
$_SERVER = array_merge( $_SERVER, $scenario['server_after'] );
do_action( 'init' );
do_action( 'wp_loaded' );
