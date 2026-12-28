<?php
/**
 * Database work that never prints and never throws.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * For the readers of the logs of other plugins. They run in the admin area, so the autoloader
 * is there. VisitStore keeps its own copy of guarded(): it runs inside a visit before WordPress
 * has loaded, and start.php loads its files by name, so it must not depend on a new class.
 */
final class Database {
	/**
	 * Run database work so that it never prints and never throws.
	 *
	 * @param callable $work     Gets $wpdb. Returns the result.
	 * @param mixed    $fallback Result when the work throws or there is no database.
	 * @return mixed
	 */
	public static function guarded( callable $work, $fallback ) {
		$db = isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		if ( null === $db ) {
			return $fallback;
		}
		$old = $db->suppress_errors( true );
		try {
			return $work( $db );
		} catch ( \Throwable $e ) {
			return $fallback;
		} finally {
			$db->suppress_errors( $old );
		}
	}

	/**
	 * The name of a table of another plugin, as the server stores it. Some plugins write the
	 * name in two spellings (Wordfence: wfHits and wfhits). A server with case sensitive table
	 * names knows one of them. A server without it answers with the stored spelling. SHOW TABLES
	 * gives no warning for a table that is missing.
	 *
	 * @param object   $db    The $wpdb.
	 * @param string[] $names Spellings to try, in this order.
	 * @return string The stored name, safe to put in a statement, or '' when no table is there.
	 */
	public static function find_table( $db, array $names ): string {
		foreach ( $names as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the answer must be fresh.
			$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $name ) ) );
			if ( is_string( $found ) && 0 === strcasecmp( $found, $name ) && 1 === preg_match( '/^[A-Za-z0-9_$]+$/D', $found ) ) {
				return $found;
			}
		}
		return '';
	}

	/**
	 * Whether the last statement failed. The $wpdb returns an empty result for a failed
	 * SELECT, so a missing column looks like a table without rows.
	 *
	 * @param object $db The $wpdb.
	 */
	public static function failed( $db ): bool {
		return ! empty( $db->last_error );
	}
}
