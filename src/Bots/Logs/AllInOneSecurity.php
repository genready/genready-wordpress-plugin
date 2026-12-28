<?php
/**
 * The log of All In One Security: which rules of its firewall fired.
 *
 * @package GenReady
 */

namespace GenReady\Bots\Logs;

use GenReady\Bots\IpRanges;

defined( 'ABSPATH' ) || exit;

/**
 * Table aiowps_audit_log, rows with the event 'rule_triggered'. The log has an address and the
 * name of the rule, but no user agent and no status. So the address alone gives the company:
 * the lists that hold it (see Lists::lists_of()). The columns stacktrace and the rest
 * are never read.
 */
class AllInOneSecurity extends Log {
	/**
	 * Rules that do not guard the pages of the site, but the login page and wp-admin, xmlrpc.php, comments, and
	 * forms that come without a user agent. No AI bot needs one of these, so a row of them does not count as a
	 * refusal. One case is lost with that: the cookie rule looks for the name of the login page anywhere in the
	 * address, so it can also fit a normal page. It then sends the visitor to another page.
	 * The names are those of All In One Security 5.5.1 (classes/firewall/rule/rules).
	 */
	const NO_PAGE_RULES = array( 'Cookie based prevent bruteforce', 'Completely block XMLRPC', 'Proxy comment posting', 'Ban POST requests with blank user-agent and referer' );

	/**
	 * Rules that cannot fit any bot of Catalog::USER_AGENTS. The 6G rule "Block user-agents" has a fixed list of words
	 * (python, nikto and the like), so a row of it is of another program, also when the address is one of OpenAI. A row
	 * counts for nobody, as with NO_PAGE_RULES. A test holds the list of words against the user agents of the bots.
	 */
	const NO_BOT_RULES = array( 'Block user-agents' );

	/** Longest details text in characters that is read. A rule row has about 150. */
	const DETAILS_CHARS = 1000;

	/** The same limit in bytes (4 bytes for a character), for a text that did not come through the statement. */
	const DETAILS_LENGTH = 4000;

	/**
	 * Names of the table.
	 *
	 * @param object $db The $wpdb.
	 * @return string[]
	 */
	protected function table_names( $db ): array {
		return array( $db->base_prefix . 'aiowps_audit_log' );
	}

	/**
	 * The oldest row by id: created has no index, so MIN(created) would read the whole table.
	 * The ids grow with the time. A row with created NULL (the column allows it) or 0 is
	 * skipped: it has no time, and no read counts it.
	 *
	 * @param string $table Name of the table.
	 */
	protected function oldest_sql( string $table ): string {
		return "SELECT created FROM `{$table}` WHERE created IS NOT NULL AND created > 0 ORDER BY id ASC LIMIT 1";
	}

	/**
	 * The statement: the rule rows from $since to $until, newest first. The order is by id: the
	 * index of event_type ends with the id, and created has no index. A details text of more than
	 * DETAILS_CHARS characters is not read (it comes as ''), because a cut JSON cannot be decoded
	 * and a rule row is small.
	 *
	 * @param object $db    The $wpdb.
	 * @param string $table Name of the table.
	 * @param int    $since Unix time.
	 * @param int    $until Unix time.
	 */
	protected function query( $db, string $table, int $since, int $until ): string {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table name that exists.
		return $db->prepare( "SELECT created, ip, IF( CHAR_LENGTH( details ) <= %d, details, '' ) AS details FROM `{$table}` WHERE event_type = %s AND created >= %d AND created <= %d ORDER BY id DESC LIMIT %d", self::DETAILS_CHARS, 'rule_triggered', $since, $until, self::MAX_ROWS );
	}

	/**
	 * The visit of a row. A row of NO_PAGE_RULES or NO_BOT_RULES has no address: then it counts for nobody, but its time
	 * still says how far the log was read.
	 *
	 * @param array $row A row.
	 */
	protected function visit( array $row ): ?array {
		$time = self::time_of( $row['created'] ?? null );
		if ( null === $time ) {
			return null;
		}
		$rule = self::rule( $row['details'] ?? null );
		return array(
			'time' => $time,
			'ip'   => in_array( $rule, array_merge( self::NO_PAGE_RULES, self::NO_BOT_RULES ), true ) ? '' : IpRanges::canonical( $row['ip'] ?? null ),
			'bot'  => '',
			'key'  => $rule,
			'text' => $rule,
		);
	}

	/**
	 * The row of the result.
	 *
	 * @param array $group Group.
	 */
	protected function shape( array $group ): array {
		return array(
			'list'    => $group['who'],
			'count'   => $group['count'],
			'rule'    => (string) $group['key'],
			'last_at' => $group['last_at'],
		);
	}

	/**
	 * The name of the rule in the details of a row.
	 *
	 * @param mixed $details JSON text with firewall_event.rule_name.
	 * @return string The name as plain text, or '' when it is not there.
	 */
	private static function rule( $details ): string {
		if ( ! is_string( $details ) || strlen( $details ) > self::DETAILS_LENGTH ) {
			return '';
		}
		$data = json_decode( $details, true );
		return is_array( $data ) && is_array( $data['firewall_event'] ?? null ) ? self::plain( $data['firewall_event']['rule_name'] ?? null ) : '';
	}
}
