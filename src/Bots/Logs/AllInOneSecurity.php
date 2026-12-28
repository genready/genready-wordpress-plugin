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
 * the list of a bot that holds it (see Lists::list_of()). The columns stacktrace and the rest
 * are never read.
 */
class AllInOneSecurity extends Log {
	/** Longest details text that we decode. A rule row is small. */
	const DETAILS_LENGTH = 20000;

	/**
	 * Names of the table.
	 *
	 * @param object $db The $wpdb.
	 * @return string[]
	 */
	protected function table_names( $db ): array {
		return array( $db->base_prefix . 'aiowps_audit_log' );
	}

	/** The column with the time. */
	protected function time_column(): string {
		return 'created';
	}

	/**
	 * The statement: the rule rows since $since, newest first.
	 *
	 * @param object $db    The $wpdb.
	 * @param string $table Name of the table.
	 * @param int    $since Unix time.
	 */
	protected function query( $db, string $table, int $since ): string {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a table name that exists.
		return $db->prepare( "SELECT created, ip, details FROM `{$table}` WHERE event_type = %s AND created >= %d ORDER BY created DESC LIMIT %d", 'rule_triggered', $since, self::MAX_ROWS );
	}

	/**
	 * The visit of a row.
	 *
	 * @param array $row A row.
	 */
	protected function visit( array $row ): ?array {
		$time = self::time_of( $row['created'] ?? null );
		if ( null === $time ) {
			return null;
		}
		return array(
			'time' => $time,
			'ip'   => IpRanges::canonical( $row['ip'] ?? null ),
			'bot'  => '',
			'key'  => self::rule( $row['details'] ?? null ),
			'text' => '',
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
