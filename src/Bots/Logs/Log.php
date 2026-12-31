<?php
/**
 * The base of the readers of the logs of other security plugins.
 *
 * @package GenReady
 */

namespace GenReady\Bots\Logs;

use GenReady\Bots\Database;
use GenReady\Bots\IpRanges;
use GenReady\Bots\Lists;
use GenReady\Bots\Tally;
use GenReady\Bots\VisitorAddress;

defined( 'ABSPATH' ) || exit;

/**
 * A reader runs only when the owner opens the tab, never on a visit. It reads the newest
 * rows of the log of another plugin, drops the visits of people and of false bots, and sums
 * the rest. The other plugin can change its tables at any update, so every problem (no table,
 * no column, another type, a failed statement) gives null and nothing is printed or thrown.
 *
 * An IP address never leaves a reader. It is read, compared with the published lists and
 * dropped. It is in no result, no exception text, no option and no log line.
 * Never read a column that can hold a complete request (actionData, stacktrace):
 * a subclass names each column that it needs.
 */
abstract class Log {
	/** Most rows that one read takes from the log. */
	const MAX_ROWS = 5000;

	/** Stands for an address in a text of another plugin. */
	const ADDRESS = '(IP address)';

	/** Most characters of a reason or rule text. The view escapes the text. */
	const TEXT_LENGTH = 200;

	/**
	 * Seconds that the checks of the addresses may take. One check against the biggest lists
	 * takes 1 to 2 ms, so 5,000 addresses that are all different can take seconds. After the
	 * limit the rows that were not checked are left out, and oldest says so.
	 */
	const TIME_LIMIT = 2.0;

	/** Seconds that a row may be ahead of our clock. The clock of the other plugin or of the database server can differ. */
	const CLOCK_DIFFERENCE = 3600;

	/** Start of the word for a visit with the address of a proxy. It cannot be a bot id or a list id. The kind follows. */
	const PROXY = "\0proxy:";

	/** Kinds of a proxy: an address of Cloudflare, or a private or local one. */
	const CLOUDFLARE = 'cloudflare';
	const SERVER     = 'server';

	/**
	 * Published address lists.
	 *
	 * @var Lists
	 */
	protected $lists;

	/**
	 * Unix time of "now", or 0 for the clock.
	 *
	 * @var int
	 */
	private $now;

	/**
	 * Set the lists.
	 *
	 * @param Lists $lists Published address lists.
	 * @param int   $now   Unix time of now. 0 (the default) is the clock. A test sets it.
	 */
	public function __construct( Lists $lists, int $now = 0 ) {
		$this->lists = $lists;
		$this->now   = $now;
	}

	/**
	 * Names of the table, in the order to try.
	 *
	 * @param object $db The $wpdb.
	 * @return string[]
	 */
	abstract protected function table_names( $db ): array;

	/**
	 * The statement that gives the time of the oldest row of the whole log that has a usable time
	 * (a number above 0): one value, or NULL when no row has one. It must use an index, because
	 * it runs at each opening of the tab.
	 *
	 * @param string $table Name of the table.
	 */
	abstract protected function oldest_sql( string $table ): string;

	/**
	 * The statement that reads the newest rows: at most MAX_ROWS, newest first, from $since
	 * to $until. It uses an index for the order.
	 *
	 * @param object $db    The $wpdb.
	 * @param string $table Name of the table.
	 * @param int    $since Unix time.
	 * @param int    $until Unix time. Later rows are no real visits.
	 * @return string Prepared SQL.
	 */
	abstract protected function query( $db, string $table, int $since, int $until ): string;

	/**
	 * What one row says, or null when the row is no refusal that we count.
	 *
	 * @param array $row A row of the log.
	 * @return array|null time (int), ip (string, '' when it is unreadable), bot (id, or ''
	 *                    when the log has no user agent), key (the part of the group after
	 *                    the bot or list) and text (reason or name of the rule, or '').
	 */
	abstract protected function visit( array $row ): ?array;

	/**
	 * The row of the result for one group.
	 *
	 * @param array $group who, key, count, last_at and text (the most frequent one).
	 */
	abstract protected function shape( array $group ): array;

	/**
	 * The refusals of the last days.
	 *
	 * @param int $since Unix time. Rows before it are not read.
	 * @return array|null rows (array[]), proxy (array[], the visits that came with the address of a proxy, for
	 *                    each kind: kind, count, last_at and rules, as text => count, most first) and oldest
	 *                    (int, Unix time: the log answers from this time on).
	 *                    Null only when the log cannot be read: no table, a missing column, a
	 *                    failed statement, or no time left for the first row.
	 *                    A table without rows is a log that can be read: rows and proxy are empty
	 *                    and oldest is 0. Oldest 0 means "the log is empty, so it cannot say from
	 *                    when it answers".
	 */
	public function read( int $since ): ?array {
		$result = Database::guarded(
			function ( $db ) use ( $since ) {
				return $this->read_log( $db, $since );
			},
			null
		);
		return is_array( $result ) ? $result : null;
	}

	/**
	 * Read and sum.
	 *
	 * @param object $db    The $wpdb.
	 * @param int    $since Unix time.
	 */
	private function read_log( $db, int $since ): ?array {
		$table = Database::find_table( $db, $this->table_names( $db ) );
		if ( '' === $table ) {
			return null;
		}
		$until = ( 0 < $this->now ? $this->now : time() ) + self::CLOCK_DIFFERENCE;
		$first = $this->first_time( $db, $table );
		if ( null === $first ) {
			return null;
		}
		if ( 0 === $first ) {
			return array(
				'rows'   => array(),
				'proxy'  => array(),
				'oldest' => 0,
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- the statement is prepared by query().
		$rows = $db->get_results( $this->query( $db, $table, $since, $until ), ARRAY_A );
		if ( Database::failed( $db ) || ! is_array( $rows ) ) {
			return null;
		}
		return $this->sum( $rows, min( $first, $until - self::CLOCK_DIFFERENCE ), $until );
	}

	/**
	 * The time of the oldest row in the whole log, of every kind of row. It says from which
	 * day the log can answer.
	 *
	 * Only a table without any row is empty (0). A table with rows, but with no row that has a
	 * usable time (all NULL or 0), and a value that is no positive number (a datetime text, 0),
	 * cannot be read (null): the screen must not say that nothing was refused.
	 *
	 * @param object $db    The $wpdb.
	 * @param string $table Name of the table.
	 * @return int|null The time. 0 for a table without a row. Null when we cannot tell.
	 */
	private function first_time( $db, string $table ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- the statement has a table name that exists and no value.
		$value = $db->get_var( $this->oldest_sql( $table ) );
		if ( Database::failed( $db ) ) {
			return null;
		}
		if ( null !== $value && '' !== $value ) {
			return self::time_of( $value );
		}
		// No row with a usable time. Is the table empty, or are its rows all without a time?
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table name that exists. Both tables have the column id.
		$any = $db->get_var( "SELECT id FROM `{$table}` LIMIT 1" );
		if ( Database::failed( $db ) ) {
			return null;
		}
		return null === $any || false === $any ? 0 : null;
	}

	/**
	 * Sum the rows into groups. Rows are newest first.
	 *
	 * The result is complete from `oldest` on. When the whole log was read, this is the time
	 * of its oldest row. When the read stops early (5,000 rows, or the time limit), rows
	 * older than the last row that was checked are missing, so `oldest` is the time of that
	 * row. A later reader must not claim more days than this.
	 *
	 * @param array[] $rows  Rows of the log.
	 * @param int     $first Time of the oldest row in the log, not later than now.
	 * @param int     $until Latest time that counts. A row after it is dropped.
	 */
	private function sum( array $rows, int $first, int $until ): ?array {
		$cloudflare = $this->lists->cloudflare();
		$start      = microtime( true );
		$groups     = array();
		$memo       = array();
		$proxies    = array();
		$last       = null;
		$cut        = count( $rows ) >= self::MAX_ROWS;
		foreach ( $rows as $row ) {
			if ( microtime( true ) - $start >= static::TIME_LIMIT ) {
				$cut = true;
				break;
			}
			$visit = is_array( $row ) ? $this->visit( $row ) : null;
			if ( null === $visit ) {
				continue;
			}
			if ( $visit['time'] > $until ) {
				continue;
			}
			$last = null === $last ? $visit['time'] : min( $last, $visit['time'] );
			$who  = '' === $visit['ip'] ? '' : $this->who( $visit['ip'], $visit['bot'], $cloudflare, $memo );
			if ( 0 === strpos( $who, self::PROXY ) ) {
				$this->add( $proxies, substr( $who, strlen( self::PROXY ) ), array_merge( $visit, array( 'key' => '' ) ) );
			} elseif ( '' !== $who ) {
				$this->add( $groups, $who, $visit );
			}
		}
		if ( $cut && null === $last ) {
			return null;
		}
		return array(
			'rows'   => $this->rows( $groups ),
			'proxy'  => array_map( array( self::class, 'proxy' ), self::sorted( $proxies ) ),
			'oldest' => $cut ? (int) $last : $first,
		);
	}

	/**
	 * Who a visit belongs to. The same address and bot are checked once.
	 *
	 * @param string   $ip         Address.
	 * @param string   $bot        Bot id, or '' when the log has no user agent.
	 * @param string[] $cloudflare Ranges of Cloudflare.
	 * @param array    $memo       Answers of this read.
	 * @return string PROXY and a kind, a bot id, list ids for Tally::bots_of(), or '' (no bot we can prove).
	 */
	private function who( string $ip, string $bot, array $cloudflare, array &$memo ): string {
		$id = $bot . "\0" . $ip;
		if ( ! isset( $memo[ $id ] ) ) {
			if ( VisitorAddress::WORKERS === $ip ) {
				$memo[ $id ] = ''; // A visitor, and on no list of a bot.
			} elseif ( VisitorAddress::is_proxy( $ip, $cloudflare ) ) {
				$memo[ $id ] = self::PROXY . ( IpRanges::contains( $cloudflare, $ip ) ? self::CLOUDFLARE : self::SERVER );
			} elseif ( '' !== $bot ) {
				$memo[ $id ] = $this->lists->confirms( $bot, $ip ) ? $bot : '';
			} else {
				$memo[ $id ] = implode( Tally::AND_LIST, $this->lists->lists_of( $ip ) );
			}
		}
		return $memo[ $id ];
	}

	/**
	 * Count a visit in its group.
	 *
	 * @param array  $groups Groups (by reference).
	 * @param string $who    Bot or list id.
	 * @param array  $visit  Result of visit().
	 */
	private function add( array &$groups, string $who, array $visit ): void {
		$id = $who . "\0" . $visit['key'];
		if ( ! isset( $groups[ $id ] ) ) {
			$groups[ $id ] = array(
				'who'     => $who,
				'key'     => $visit['key'],
				'count'   => 0,
				'last_at' => 0,
				'texts'   => array(),
			);
		}
		++$groups[ $id ]['count'];
		$groups[ $id ]['last_at'] = max( $groups[ $id ]['last_at'], $visit['time'] );
		if ( '' !== $visit['text'] ) {
			$text                            = $visit['text'];
			$groups[ $id ]['texts'][ $text ] = ( $groups[ $id ]['texts'][ $text ] ?? 0 ) + 1;
		}
	}

	/**
	 * What the visits with the address of one kind of proxy have in common.
	 *
	 * @param array $group Group.
	 */
	private static function proxy( array $group ): array {
		arsort( $group['texts'] );
		return array(
			'kind'    => $group['who'],
			'count'   => $group['count'],
			'last_at' => $group['last_at'],
			'rules'   => $group['texts'],
		);
	}

	/**
	 * Groups in the order of the result: most visits first, then the newest, then by name.
	 *
	 * @param array[] $groups Groups.
	 * @return array[]
	 */
	private static function sorted( array $groups ): array {
		usort(
			$groups,
			function ( $a, $b ) {
				return array( $b['count'], $b['last_at'], $a['who'], (string) $a['key'] ) <=> array( $a['count'], $a['last_at'], $b['who'], (string) $b['key'] );
			}
		);
		return $groups;
	}

	/**
	 * The rows of the result.
	 *
	 * @param array[] $groups Groups.
	 * @return array[]
	 */
	private function rows( array $groups ): array {
		$rows = array();
		foreach ( self::sorted( $groups ) as $group ) {
			$group['text'] = self::most_frequent( $group['texts'] );
			$rows[]        = $this->shape( $group );
		}
		return $rows;
	}

	/**
	 * The text that is most frequent. At a tie the one that came first (the newest).
	 *
	 * @param array $texts Text => count.
	 */
	private static function most_frequent( array $texts ): string {
		$best  = '';
		$count = 0;
		foreach ( $texts as $text => $times ) {
			if ( $times > $count ) {
				$best  = (string) $text;
				$count = $times;
			}
		}
		return $best;
	}

	/**
	 * A time of a row as whole seconds.
	 *
	 * @param mixed $value Value of the column: a number, or a text with decimals.
	 * @return int|null Null when it is no positive number.
	 */
	protected static function time_of( $value ): ?int {
		return is_numeric( $value ) && $value > 0 ? (int) floor( (float) $value ) : null;
	}

	/**
	 * Text of another plugin as plain text of a limited length: no control characters, one
	 * space between words, valid UTF-8 (otherwise printable ASCII only), and no IP address. The owner can
	 * write one into the reason of a block. Markup stays as it is: the view escapes it.
	 *
	 * @param mixed $text Text.
	 */
	protected static function plain( $text ): string {
		if ( ! is_string( $text ) ) {
			return '';
		}
		$text = 1 === preg_match( '//u', $text )
			? preg_replace( '/[\p{C}\s]+/u', ' ', $text )
			: preg_replace( '/[^\x20-\x7E]+/', ' ', $text );
		$text = self::without_addresses( trim( (string) $text ) );
		return 1 === preg_match( '/^.{0,' . self::TEXT_LENGTH . '}/us', $text, $found ) ? rtrim( $found[0] ) : '';
	}

	/**
	 * Replace each IPv4 and IPv6 address. A candidate is a row of the characters that an address can have, and only a
	 * real address is replaced, so a time (10:20:30) and a version (9.2.1) stay.
	 *
	 * @param string $text Text.
	 */
	private static function without_addresses( string $text ): string {
		return (string) preg_replace_callback(
			'/(?<![0-9a-z])[0-9a-f:.]*[:.][0-9a-f:.]*(?![0-9a-z])/i',
			function ( array $found ): string {
				$parts = array();
				preg_match( '/^(\d+(?:\.\d+){3})(:\d+)?([:.]*)$/D', $found[0], $parts );
				$tries = array( $found[0], rtrim( $found[0], '.' ), rtrim( $found[0], ':.' ), $parts[1] ?? '' );
				foreach ( $tries as $try ) {
					if ( '' !== IpRanges::canonical( $try ) ) {
						return self::ADDRESS . substr( $found[0], strlen( $try ) );
					}
				}
				return $found[0];
			},
			$text
		);
	}
}
