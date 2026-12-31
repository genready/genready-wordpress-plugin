<?php
/**
 * The log of Wordfence: which AI bots it refused.
 *
 * @package GenReady
 */

namespace GenReady\Bots\Logs;

use GenReady\Bots\Catalog;
use GenReady\Bots\Database;
use GenReady\Bots\IpRanges;

defined( 'ABSPATH' ) || exit;

/**
 * Table wfHits (wfhits on newer sites) holds one row for each visit that Wordfence logs.
 * The action says what it did: 'blocked:...' and 'lockedOut' are refusals. 'learned:waf',
 * 'logged:waf' and 'cbl:redirect' are not (the visit got 200 or 302).
 *
 * The statement names its columns. The two long texts are cut in the database (a user agent
 * after 1,000 characters, a reason after 400), so 5,000 rows need little memory. A bot name
 * after character 1,000 of a user agent is missed, but no real bot writes one that long.
 * actionData holds the complete request of a block of the firewall (also its body and headers),
 * so it is never read.
 * Only the rows with the name of a bot in the user agent are read, so 5,000 rows cover more days.
 */
class Wordfence extends Log {
	/** The word of Wordfence in its table of settings for the firewall in learning mode. */
	const LEARNING = 'learning-mode';

	/**
	 * Whether Wordfence is in learning mode. Then its firewall that runs before WordPress
	 * refuses a bot (a user agent or address block) but writes no row. The log cannot show it.
	 *
	 * 1. The firewall object knows. It also knows when the 7 days have ended.
	 * 2. The table wfConfig, value waf_status. It is not a WordPress option. Only a visit of
	 *    an admin changes it after the 7 days, so it can say 'learning-mode' for some time
	 *    after the mode has ended. A site without the early firewall object (the plugin is off,
	 *    or it did not start) is judged by this value.
	 *
	 * @return bool False also when we cannot find out.
	 */
	public function learning(): bool {
		$object = self::learning_of_object();
		if ( null !== $object ) {
			return $object;
		}
		return true === Database::guarded(
			function ( $db ) {
				$table = Database::find_table( $db, array( $db->base_prefix . 'wfConfig', $db->base_prefix . 'wfconfig' ) );
				if ( '' === $table ) {
					return false;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table name that exists.
				$value = $db->get_var( $db->prepare( "SELECT val FROM `{$table}` WHERE name = %s", 'waf_status' ) );
				return ! Database::failed( $db ) && is_string( $value ) && self::LEARNING === trim( $value );
			},
			false
		);
	}

	/**
	 * What the firewall object says. Nothing is loaded: the class is there or it is not.
	 *
	 * @return bool|null Null when there is no answer.
	 */
	private static function learning_of_object(): ?bool {
		try {
			if ( ! class_exists( 'wfWAF', false ) || ! is_callable( array( 'wfWAF', 'getInstance' ) ) ) {
				return null;
			}
			$waf = \wfWAF::getInstance();
			if ( ! is_object( $waf ) || ! method_exists( $waf, 'isInLearningMode' ) ) {
				return null;
			}
			$mode = $waf->isInLearningMode();
			return is_bool( $mode ) ? $mode : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Names of the table.
	 *
	 * @param object $db The $wpdb.
	 * @return string[]
	 */
	protected function table_names( $db ): array {
		return array( $db->base_prefix . 'wfHits', $db->base_prefix . 'wfhits' );
	}

	/**
	 * The oldest row with a time: MIN of ctime, which has an index (k1). A row with ctime 0
	 * must not make the whole log look empty.
	 *
	 * @param string $table Name of the table.
	 */
	protected function oldest_sql( string $table ): string {
		return "SELECT MIN(ctime) FROM `{$table}` WHERE ctime > 0";
	}

	/**
	 * The statement: the blocks since $since with the name of one of our bots in the user
	 * agent, newest first. The patterns are arguments, because a % in the text of a
	 * statement is a placeholder for $wpdb.
	 *
	 * @param object $db    The $wpdb.
	 * @param string $table Name of the table.
	 * @param int    $since Unix time.
	 * @param int    $until Unix time.
	 */
	protected function query( $db, string $table, int $since, int $until ): string {
		$args  = array( $since, $until, $db->esc_like( 'blocked:' ) . '%', 'lockedOut' );
		$match = array();
		foreach ( array_keys( Catalog::BOTS ) as $bot ) {
			$match[] = 'UA LIKE %s';
			$args[]  = '%' . $db->esc_like( $bot ) . '%';
		}
		$args[] = self::MAX_ROWS;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a table name that exists. The number of arguments follows the number of placeholders.
		return $db->prepare( "SELECT ctime, IP, LEFT( UA, 1000 ) AS UA, statusCode, action, LEFT( actionDescription, 400 ) AS actionDescription FROM `{$table}` WHERE ctime >= %d AND ctime <= %d AND ( action LIKE %s OR action = %s ) AND ( " . implode( ' OR ', $match ) . ' ) ORDER BY ctime DESC LIMIT %d', $args );
	}

	/**
	 * The visit of a row, when it is a refusal and names a bot.
	 *
	 * @param array $row A row.
	 */
	protected function visit( array $row ): ?array {
		$action = $row['action'] ?? null;
		$time   = self::time_of( $row['ctime'] ?? null );
		if ( null === $time || ! is_string( $action ) || ( 0 !== strpos( $action, 'blocked:' ) && 'lockedOut' !== $action ) ) {
			return null;
		}
		$bot = Catalog::match_bot( is_string( $row['UA'] ?? null ) ? $row['UA'] : '' );
		if ( '' === $bot ) {
			return null;
		}
		return array(
			'time' => $time,
			'ip'   => self::address( $row['IP'] ?? null ),
			'bot'  => $bot,
			'key'  => (int) ( $row['statusCode'] ?? 0 ),
			'text' => self::plain( $row['actionDescription'] ?? null ),
		);
	}

	/**
	 * The row of the result.
	 *
	 * @param array $group Group.
	 */
	protected function shape( array $group ): array {
		return array(
			'bot'     => $group['who'],
			'status'  => (int) $group['key'],
			'count'   => $group['count'],
			'reason'  => $group['text'],
			'last_at' => $group['last_at'],
		);
	}

	/**
	 * The address of a row. The column is binary(16) with an IPv4 address in the IPv6 form.
	 * Older versions can hold 4 bytes or a text. Another shape gives ''.
	 *
	 * @param mixed $raw Value of the column.
	 * @return string Address, or ''.
	 */
	private static function address( $raw ): string {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return '';
		}
		$text = IpRanges::canonical( $raw );
		if ( '' === $text && ( 4 === strlen( $raw ) || 16 === strlen( $raw ) ) ) {
			$text = (string) inet_ntop( $raw );
		}
		return $text;
	}
}
