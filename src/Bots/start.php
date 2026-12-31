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
		// Runs our code so that no PHP warning reaches the page or a log, and no exception leaves it.
		$quietly = static function ( callable $work ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- only for our own code, restored below.
			set_error_handler(
				static function (): bool {
					return true;
				}
			);
			try {
				return $work();
			} catch ( \Throwable $e ) {
				return null; // A lost count is better than a broken page.
			} finally {
				restore_error_handler();
			}
		};

		// The autoloader of the plugin does not exist yet in early mode. An update can remove a file at
		// any moment: include_once gives a warning then, and require_once would end the request.
		$load = static function ( string $name ): bool {
			if ( ! class_exists( __NAMESPACE__ . '\\' . $name, false ) ) {
				include_once __DIR__ . '/' . $name . '.php';
			}
			return class_exists( __NAMESPACE__ . '\\' . $name, false );
		};

		$server = $_SERVER;
		$agent  = $server['HTTP_USER_AGENT'] ?? null;
		if ( 'GET' !== ( $server['REQUEST_METHOD'] ?? null ) || ! is_string( $agent ) ) {
			return;
		}
		$is_bot = $quietly(
			static function () use ( $load, $agent ): bool {
				return $load( 'Catalog' ) && '' !== Catalog::match_bot( $agent );
			}
		);
		if ( ! $is_bot ) {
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
		$record = static function () use ( $server, $load ): void {
			$status = http_response_code();
			if ( ! is_int( $status ) || empty( $GLOBALS['wpdb'] ) || ! function_exists( 'wp_convert_hr_to_bytes' ) ) {
				return;
			}
			// Nobody can catch "Allowed memory size exhausted": it would break the page and stop the shutdown
			// functions of other plugins. Two list files of the biggest size (Lists::MAX_BYTES), the
			// shipped and the stored one, need 8 MB on PHP 8.5. PHP before 8.2 needs up to 3 MB more for
			// its bigger arrays (calculated), and 1 MB is a reserve. Measure again when MAX_BYTES changes.
			$needed = 12 * 1048576;
			$limit  = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ); // -1 is no limit.
			if ( $limit > 0 && $limit - memory_get_usage() < $needed ) {
				return;
			}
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
		};
		register_shutdown_function( $quietly, $record );
	} )();
}

unset( $genready_bots_mode );
