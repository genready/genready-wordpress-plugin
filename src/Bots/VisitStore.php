<?php
/**
 * The daily counts of bot visits, in a table of the site database.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * One row for each day, bot, outcome, status, plugin and page. A visit adds 1 to its
 * row with one statement. The table never holds an address of a visitor, and add()
 * reads only the keys that it knows.
 *
 * The method add() runs inside the request of a visitor, at shutdown. It never prints, never
 * throws and runs two or three short statements.
 */
final class VisitStore {
	const TABLE         = 'genready_bot_visits';
	const KEEP_DAYS     = 30;
	const ROWS_PER_DAY  = 2000;
	const PATH_LENGTH   = 500;
	const NAME_LENGTH   = 100;
	const MAX_PAGE_LIST = 1000;

	/** The outcomes of Catalog::outcome(), except the empty one (that is no visit). */
	const OUTCOMES = array( 'read', 'refused', 'not_found', 'server_error' );

	/** One character that may be stored: printable ASCII or a valid UTF-8 sequence of a printable character. */
	const CHARACTER = '/[\x20-\x7E]|\xC2[\xA0-\xBF]|[\xC3-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}/';

	/**
	 * Make the table and check that it exists.
	 *
	 * @return bool False when the table is not there after dbDelta.
	 */
	public function install(): bool {
		return true === $this->guarded(
			function ( $db ) {
				if ( ! function_exists( 'dbDelta' ) ) {
					$file = ABSPATH . 'wp-admin/includes/upgrade.php';
					if ( is_readable( $file ) ) {
						require_once $file;
					}
				}
				if ( ! function_exists( 'dbDelta' ) ) {
					return false;
				}
				$table = $this->table( $db );
				// Key length in bytes with utf8mb4: 3 + 24*4 + 1 + 12*4 + 2 + 100*4 + 32*4 = 678.
				// That is under 767 (the limit of old InnoDB), 1,000 (MyISAM) and 3,072 (InnoDB DYNAMIC),
				// so no column needs a smaller character set. The key is the primary key: a table
				// without one fails on hosts that set sql_require_primary_key.
				// The types are the text that DESCRIBE gives on MariaDB and MySQL before 8.0.19,
				// with the display width of smallint and int, as WordPress core writes bigint(20).
				// dbDelta compares this text, and runs ALTER TABLE for each column that differs.
				$sql = "CREATE TABLE {$table} (
	day date NOT NULL,
	bot varchar(24) NOT NULL,
	confirmed tinyint(1) NOT NULL,
	outcome varchar(12) NOT NULL,
	status smallint(5) unsigned NOT NULL,
	blocked_by varchar(100) NOT NULL,
	path_hash char(32) NOT NULL,
	path varchar(500) NOT NULL,
	visits int(10) unsigned NOT NULL,
	last_at int(10) unsigned NOT NULL,
	PRIMARY KEY  (day,bot,confirmed,outcome,status,blocked_by,path_hash)
) {$db->get_charset_collate()};";
				dbDelta( $sql );
				return $this->has_table( $db );
			},
			false
		);
	}

	/** Whether the table is there. One query, and nothing changes. */
	public function exists(): bool {
		return true === $this->guarded(
			function ( $db ) {
				return $this->has_table( $db );
			},
			false
		);
	}

	/** Delete the table. */
	public function drop(): void {
		$this->guarded(
			function ( $db ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the name is the prefix of the site and a constant.
				$db->query( 'DROP TABLE IF EXISTS ' . $this->table( $db ) );
				return null;
			},
			null
		);
	}

	/**
	 * Count one visit of a bot.
	 *
	 * Keys of $visit: bot (id of the catalog), confirmed (bool), outcome, status (int),
	 * blocked_by (plugin folder) and path. The first three of bot, outcome and status are
	 * required: a visit without a valid one is not stored. A wrong blocked_by or path is stored
	 * as empty, because the count is still right. Every other key is ignored.
	 *
	 * Limit: from ROWS_PER_DAY rows a day on, a page goes to the row with the empty path, also
	 * a page that already has a row today. We do not run a query to find out. Counts stay right,
	 * only the page is lost.
	 *
	 * @param array $visit The visit.
	 * @param int   $now   Unix time of the visit.
	 */
	public function add( array $visit, int $now ): void {
		$this->guarded(
			function ( $db ) use ( $visit, $now ) {
				$row = $this->clean( $visit, $now );
				if ( null === $row ) {
					return null;
				}
				$table = $this->table( $db );
				// One count serves the daily limit and the daily delete.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a count that must be fresh. The table name is the prefix and a constant.
				$rows = (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM {$table} WHERE day = %s", $row['day'] ) );
				if ( 0 === $rows ) {
					$this->delete_before( $db, $now );
				}
				if ( $rows >= self::ROWS_PER_DAY ) {
					$row['path'] = '';
				}
				$hash = '' === $row['path'] ? '' : md5( $row['path'] );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one atomic statement. The table name is the prefix and a constant.
				$db->query(
					$db->prepare(
						"INSERT INTO {$table} (day, bot, confirmed, outcome, status, blocked_by, path_hash, path, visits, last_at) VALUES (%s, %s, %d, %s, %d, %s, %s, %s, 1, %d) ON DUPLICATE KEY UPDATE visits = visits + 1, last_at = VALUES(last_at)",
						$row['day'],
						$row['bot'],
						$row['confirmed'],
						$row['outcome'],
						$row['status'],
						$row['blocked_by'],
						$hash,
						$row['path'],
						$now
					)
				);
				return null;
			},
			null
		);
	}

	/**
	 * Delete the rows that are older than KEEP_DAYS days.
	 *
	 * @param int $now Unix time.
	 */
	public function delete_old( int $now ): void {
		$this->guarded(
			function ( $db ) use ( $now ) {
				$this->delete_before( $db, $now );
				return null;
			},
			null
		);
	}

	/**
	 * The counts since a day.
	 *
	 * @param string $since_day First day, as Y-m-d (UTC).
	 * @return array[]|null Rows: bot, confirmed (bool), outcome, status (int), blocked_by, visits (int), last_at (int, Unix time).
	 *                      Null when the counts cannot be read. An empty list means that nothing was counted.
	 */
	public function totals( string $since_day ): ?array {
		if ( ! $this->is_day( $since_day ) ) {
			return null;
		}
		$rows = $this->guarded(
			function ( $db ) use ( $since_day ) {
				$table = $this->table( $db );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix and a constant.
				$rows = $db->get_results( $db->prepare( "SELECT bot, confirmed, outcome, status, blocked_by, SUM(visits) AS visits, MAX(last_at) AS last_at FROM {$table} WHERE day >= %s GROUP BY bot, confirmed, outcome, status, blocked_by ORDER BY bot, outcome, status, blocked_by", $since_day ), ARRAY_A );
				return empty( $db->last_error ) ? $rows : null; // The $wpdb gives an empty list for a failed statement.
			},
			null
		);
		if ( ! is_array( $rows ) ) {
			return null;
		}
		$list = array();
		foreach ( $rows as $row ) {
			$list[] = array(
				'bot'        => (string) $row['bot'],
				'confirmed'  => 1 === (int) $row['confirmed'],
				'outcome'    => (string) $row['outcome'],
				'status'     => (int) $row['status'],
				'blocked_by' => (string) $row['blocked_by'],
				'visits'     => (int) $row['visits'],
				'last_at'    => (int) $row['last_at'],
			);
		}
		return $list;
	}

	/**
	 * The visits of each bot on each day. The order of the primary key gives the groups, so MySQL needs no sorting.
	 *
	 * @param string $since_day First day, as Y-m-d (UTC).
	 * @return array[]|null Rows: day (Y-m-d), bot, confirmed (bool), visits (int), last_at (int, Unix time). Null when the
	 *                      counts cannot be read. An empty list means that nothing was counted.
	 */
	public function days( string $since_day ): ?array {
		if ( ! $this->is_day( $since_day ) ) {
			return null;
		}
		$rows = $this->guarded(
			function ( $db ) use ( $since_day ) {
				$table = $this->table( $db );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix and a constant.
				$rows = $db->get_results( $db->prepare( "SELECT day, bot, confirmed, SUM(visits) AS visits, MAX(last_at) AS last_at FROM {$table} WHERE day >= %s GROUP BY day, bot, confirmed ORDER BY day, bot, confirmed", $since_day ), ARRAY_A );
				return empty( $db->last_error ) ? $rows : null;
			},
			null
		);
		if ( ! is_array( $rows ) ) {
			return null;
		}
		$list = array();
		foreach ( $rows as $row ) {
			$list[] = array(
				'day'       => (string) $row['day'],
				'bot'       => (string) $row['bot'],
				'confirmed' => 1 === (int) $row['confirmed'],
				'visits'    => (int) $row['visits'],
				'last_at'   => (int) $row['last_at'],
			);
		}
		return $list;
	}

	/**
	 * The pages that a bot opened, the newest visit first. A page has one row for each answer that the bot got.
	 *
	 * @param string $bot       Bot id. The table has no pages of Google and Bing.
	 * @param string $since_day First day, as Y-m-d (UTC).
	 * @param int    $limit     Most rows to return (at most MAX_PAGE_LIST).
	 * @return array|null pages (rows: path, outcome, status (int), visits (int), last_at (int, Unix time)) and without_page
	 *                    (int, visits that were counted without their page). Null when they cannot be read.
	 */
	public function pages( string $bot, string $since_day, int $limit ): ?array {
		if ( $limit < 1 || ! $this->is_day( $since_day ) || 'engines' === ( Catalog::BOTS[ $bot ]['group'] ?? 'engines' ) ) {
			return null;
		}
		$limit = min( $limit, self::MAX_PAGE_LIST );
		$found = $this->guarded(
			function ( $db ) use ( $bot, $since_day, $limit ) {
				$table = $this->table( $db );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix and a constant.
				$rows = $db->get_results( $db->prepare( "SELECT path, outcome, status, SUM(visits) AS visits, MAX(last_at) AS last_at FROM {$table} WHERE bot = %s AND day >= %s AND confirmed = %d AND path_hash <> %s GROUP BY path_hash, path, outcome, status ORDER BY last_at DESC, path ASC LIMIT %d", $bot, $since_day, 1, '', $limit ), ARRAY_A );
				if ( ! is_array( $rows ) || ! empty( $db->last_error ) ) {
					return null;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix and a constant.
				$without = $db->get_var( $db->prepare( "SELECT SUM(visits) FROM {$table} WHERE bot = %s AND day >= %s AND confirmed = %d AND path_hash = %s", $bot, $since_day, 1, '' ) );
				return empty( $db->last_error ) ? array( $rows, (int) $without ) : null;
			},
			null
		);
		if ( null === $found ) {
			return null;
		}
		$pages = array();
		foreach ( $found[0] as $row ) {
			$pages[] = array(
				'path'    => (string) $row['path'],
				'outcome' => (string) $row['outcome'],
				'status'  => (int) $row['status'],
				'visits'  => (int) $row['visits'],
				'last_at' => (int) $row['last_at'],
			);
		}
		return array(
			'pages'        => $pages,
			'without_page' => $found[1],
		);
	}

	/**
	 * The first day that has a count. Only for the screen: the counts say nothing about the days before it.
	 *
	 * @return string Y-m-d (UTC), or '' when there is no count.
	 */
	public function first_day(): string {
		$day = $this->guarded(
			function ( $db ) {
				$table = $this->table( $db );
				// The day is the first column of the primary key, so this reads one entry of the index.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix and a constant.
				return $db->get_var( "SELECT MIN(day) FROM {$table}" );
			},
			''
		);
		return is_string( $day ) && $this->is_day( $day ) ? $day : '';
	}

	/**
	 * The pages that refused one bot, most refusals first.
	 *
	 * @param string $bot       Bot id.
	 * @param string $since_day First day, as Y-m-d (UTC).
	 * @param int    $limit     Most paths to return (at most MAX_PAGE_LIST).
	 * @return string[] Paths.
	 */
	public function refused_pages( string $bot, string $since_day, int $limit ): array {
		if ( $limit < 1 || ! isset( Catalog::BOTS[ $bot ] ) || ! $this->is_day( $since_day ) ) {
			return array();
		}
		$limit = min( $limit, self::MAX_PAGE_LIST );
		$rows  = $this->guarded(
			function ( $db ) use ( $bot, $since_day, $limit ) {
				$table = $this->table( $db );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix and a constant.
				return $db->get_results( $db->prepare( "SELECT path, SUM(visits) AS visits FROM {$table} WHERE bot = %s AND day >= %s AND outcome = %s AND confirmed = %d AND path_hash <> %s GROUP BY path_hash, path ORDER BY visits DESC, path ASC LIMIT %d", $bot, $since_day, 'refused', 1, '', $limit ), ARRAY_A );
			},
			array()
		);
		$paths = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$paths[] = (string) $row['path'];
		}
		return $paths;
	}

	/**
	 * Run database work so that it never prints and never throws.
	 *
	 * @param callable $work    Gets $wpdb. Returns the result.
	 * @param mixed    $fallback Result when the work throws or there is no database.
	 * @return mixed
	 */
	private function guarded( callable $work, $fallback ) {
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
	 * Delete the rows of the days before the oldest day that we keep.
	 *
	 * @param object $db  The $wpdb.
	 * @param int    $now Unix time.
	 */
	private function delete_before( $db, int $now ): void {
		$table = $this->table( $db );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix and a constant.
		$db->query( $db->prepare( "DELETE FROM {$table} WHERE day < %s", gmdate( 'Y-m-d', $now - self::KEEP_DAYS * 86400 ) ) );
	}

	/**
	 * Look for the table.
	 *
	 * @param object $db The $wpdb.
	 */
	private function has_table( $db ): bool {
		$table = $this->table( $db );
		// MySQL on a case-insensitive file system can return another case than the prefix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the answer must be fresh.
		return 0 === strcasecmp( (string) $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ), $table );
	}

	/**
	 * The name of the table.
	 *
	 * @param object $db The $wpdb.
	 * @return string
	 */
	private function table( $db ): string {
		return $db->prefix . self::TABLE;
	}

	/**
	 * Is the text a day as Y-m-d.
	 *
	 * @param string $day Text.
	 * @return bool
	 */
	private function is_day( string $day ): bool {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $day );
	}

	/**
	 * The row for a visit, or null when the visit is wrong.
	 *
	 * @param array $visit The visit.
	 * @param int   $now   Unix time.
	 * @return array|null Keys: day, bot, confirmed (int), outcome, status, blocked_by, path.
	 */
	private function clean( array $visit, int $now ): ?array {
		$bot     = $visit['bot'] ?? null;
		$outcome = $visit['outcome'] ?? null;
		$status  = $visit['status'] ?? null;
		if ( $now <= 0 || ! is_string( $bot ) || ! isset( Catalog::BOTS[ $bot ] ) ) {
			return null;
		}
		if ( ! is_string( $outcome ) || ! in_array( $outcome, self::OUTCOMES, true ) ) {
			return null;
		}
		if ( ! is_int( $status ) || $status < 100 || $status > 599 ) {
			return null;
		}
		$confirmed = true === ( $visit['confirmed'] ?? false );
		$no_path   = ! $confirmed || 'engines' === Catalog::BOTS[ $bot ]['group'];
		return array(
			'day'        => gmdate( 'Y-m-d', $now ),
			'bot'        => $bot,
			'confirmed'  => $confirmed ? 1 : 0,
			'outcome'    => $outcome,
			'status'     => $status,
			'blocked_by' => $this->folder( $visit['blocked_by'] ?? '' ),
			'path'       => $no_path ? '' : $this->path( $visit['path'] ?? '' ),
		);
	}

	/**
	 * The page of a request, safe to store: no query string, no fragment, only printable
	 * valid UTF-8, at most PATH_LENGTH characters. It uses PCRE only: add() can run before
	 * WordPress has loaded its fallbacks for the mbstring functions.
	 *
	 * @param mixed $path Request path, with or without a query.
	 * @return string The path, or '' when it is no path.
	 */
	private function path( $path ): string {
		if ( ! is_string( $path ) ) {
			return '';
		}
		$path  = substr( $path, 0, strcspn( $path, '?#' ) );
		$chars = $this->characters( substr( $path, 0, 8000 ) );
		$path  = implode( '', array_slice( $chars, 0, self::PATH_LENGTH ) );
		return '/' === substr( $path, 0, 1 ) ? $path : '';
	}

	/**
	 * The name of a plugin folder, or '' when it is wrong (not text, not clean, too long).
	 *
	 * @param mixed $name Folder name.
	 * @return string
	 */
	private function folder( $name ): string {
		if ( ! is_string( $name ) ) {
			return '';
		}
		if ( strlen( $name ) > self::NAME_LENGTH * 4 ) {
			return '';
		}
		$chars = $this->characters( $name );
		return implode( '', $chars ) === $name && count( $chars ) <= self::NAME_LENGTH ? $name : '';
	}

	/**
	 * The characters of a text that may be stored. Bytes that are no part of a valid
	 * sequence, control characters and NUL bytes are dropped.
	 *
	 * @param string $text Text.
	 * @return string[] One entry for each character.
	 * @throws \RuntimeException When PCRE fails.
	 */
	private function characters( string $text ): array {
		if ( false === preg_match_all( self::CHARACTER, $text, $found ) ) {
			// A failed match must not give a row with a lost path. guarded() catches this.
			throw new \RuntimeException( 'preg_match_all failed' );
		}
		return $found[0];
	}
}
