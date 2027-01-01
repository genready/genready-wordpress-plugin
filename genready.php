<?php
/**
 * Plugin Name:       GenReady – Get Cited by ChatGPT & AI Search: Scan and Optimize Your Site
 * Plugin URI:        https://genready.ai/wordpress
 * Description:       Scan your pages for AI readiness, see what keeps ChatGPT and Perplexity from citing them, and fix it in WordPress. Free scan, no account needed.
 * Version:           1.6.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            GenReady
 * Author URI:        https://genready.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       genready
 *
 * @package GenReady
 */

defined( 'ABSPATH' ) || exit;

define( 'GENREADY_VERSION', '1.6.0' );
define( 'GENREADY_FILE', __FILE__ );
define( 'GENREADY_DIR', __DIR__ );
if ( ! defined( 'GENREADY_API_BASE' ) ) {
	// Development only: set it in wp-config.php to use a local GenReady server.
	define( 'GENREADY_API_BASE', 'https://genready.ai' );
}

spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'GenReady\\' ) || 0 === strpos( $class_name, 'GenReady\\Tests\\' ) ) {
			return;
		}
		$path = GENREADY_DIR . '/src/' . str_replace( '\\', '/', substr( $class_name, 9 ) ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

if ( ! defined( 'GENREADY_TESTING' ) && ! defined( 'GENREADY_UNINSTALLING' ) ) {
	add_action( 'plugins_loaded', array( \GenReady\Plugin::instance(), 'boot' ) );
	register_activation_hook(
		__FILE__,
		static function () {
			\GenReady\Bots\Check::create()->activate();
		}
	);
	register_deactivation_hook(
		__FILE__,
		static function () {
			\GenReady\Bots\Check::create()->deactivate();
		}
	);

	/*
	 * The late start of the bot recorder, when the must-use file did not start it. This runs on every
	 * visit. The option (Bots\Check::OPTION) does not exist while the check is off, and get_option()
	 * makes a query for a missing option. The list of autoloaded options is in memory already.
	 */
	if ( ! defined( 'GENREADY_BOTS_STARTED' ) && '1' === ( wp_load_alloptions()['genready_bots_on'] ?? '' ) && ! is_multisite() && is_readable( __DIR__ . '/src/Bots/start.php' ) ) {
		$genready_bots_mode = 'late';
		try {
			include __DIR__ . '/src/Bots/start.php';
		} catch ( \Throwable $genready_bots_error ) {
			unset( $genready_bots_error ); // A broken file, for example after half an update, costs only the counts.
		}
		unset( $genready_bots_mode );
	}
}
