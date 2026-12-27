<?php
/**
 * Starts the recorder. The must-use file includes it before the other plugins (early),
 * genready.php includes it with the plugins (late).
 *
 * This file runs on every visit. A visitor who is no bot pays for one file (Catalog.php) and
 * one search in the user agent, and nothing stays registered. No option, no database.
 *
 * The user agent is checked here and not at shutdown, for two reasons:
 * - Cost: the work is the same, and a normal visitor needs no shutdown function.
 * - Safety: $_SERVER is still what the visitor sent. Later, WordPress adds slashes to it
 *   (wp_magic_quotes) and plugins write in it. So the values are copied now, for a bot only.
 *   The copy holds the address of the visitor. It lives in memory and ends with the request.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'GENREADY_BOTS_STARTED' ) ) {
	define( 'GENREADY_BOTS_STARTED', isset( $genready_bots_mode ) && 'early' === $genready_bots_mode ? 'early' : 'late' );

	// A function keeps our variables out of the global scope. Its result is not used.
	( static function (): void {
		// The autoloader of the plugin does not exist yet in early mode. A missing file (an update
		// replaces the folder now) would be a fatal error in require_once, so look first.
		$load = static function ( string $name ): bool {
			$file = __DIR__ . '/' . $name . '.php';
			if ( ! class_exists( __NAMESPACE__ . '\\' . $name, false ) && is_readable( $file ) ) {
				require_once $file;
			}
			return class_exists( __NAMESPACE__ . '\\' . $name, false );
		};

		try {
			$server = $_SERVER;
			$agent  = $server['HTTP_USER_AGENT'] ?? null;
			if ( 'GET' !== ( $server['REQUEST_METHOD'] ?? null ) || ! is_string( $agent ) || ! $load( 'Catalog' ) || '' === Catalog::match_bot( $agent ) ) {
				return;
			}
		} catch ( \Throwable $e ) {
			return;
		}

		/*
		 * PHP runs shutdown functions in the order of their registration. WordPress registers its own
		 * (shutdown_action_hook, which runs the hook "shutdown") in wp-settings.php before it loads the
		 * first must-use file. So it has always ended before ours starts, early and late, and it has
		 * taken "shutdown" off $wp_current_filter again. What is left there is the hook that was
		 * running when the request ended. The error page of WordPress after a fatal error is ready too.
		 *
		 * Limit: when a callback of "shutdown" calls exit, PHP runs no other shutdown function, and
		 * the visit is not counted.
		 *
		 * The function must not print, flush, or change a header: the page can still be in a buffer.
		 * It must not call fastcgi_finish_request(), because other plugins can still have work to do.
		 */
		register_shutdown_function(
			static function () use ( $server, $load ): void {
				$status = http_response_code();
				if ( ! is_int( $status ) || empty( $GLOBALS['wpdb'] ) ) {
					return;
				}
				// A PHP warning must not reach the page or a log.
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- only for our own code, restored below.
				set_error_handler(
					static function (): bool {
						return true;
					}
				);
				try {
					foreach ( array( 'IpRanges', 'VisitorAddress', 'Lists', 'VisitStore', 'Culprit', 'Recorder' ) as $name ) {
						if ( ! $load( $name ) ) {
							return;
						}
					}
					$early = array();
					foreach ( get_included_files() as $file ) {
						if ( 'wp-settings.php' === basename( $file ) ) {
							break;
						}
						$early[] = $file;
					}
					$recorder = new Recorder( new Lists(), new VisitStore(), new Culprit( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR ) );
					$recorder->record( $server, $status, headers_list(), $early, time() );
				} catch ( \Throwable $e ) {
					return; // A lost count is better than a broken page.
				} finally {
					restore_error_handler();
				}
			}
		);
	} )();
}

unset( $genready_bots_mode );
