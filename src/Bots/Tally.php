<?php
/**
 * Joins the counts of the recorder with the logs of two security plugins.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * The counts of one window, for each bot. It makes no query.
 *
 * A refusal can be in the counts and in a log. The rules, in this order: never lose a refusal that
 * the recorder has, never count one twice.
 *
 * - Wordfence logs early refusals, which the recorder cannot see, and later ones, which it can see
 *   too. For each bot, and apart for 503 and the other statuses, the higher number of the two counts. The sum could
 *   count one refusal twice. A refusal that the recorder could not name can be the same one as in the
 *   log, so the log explains those too before it adds anything.
 * - All In One Security, when it runs early: the recorder cannot see the refusals of its firewall, so they
 *   are added. Refusals of its firewall from before the early mode are in the counts and in the log, so they
 *   are taken off first. They have the status 403 and are not older than the log. Its maintenance mode (503)
 *   and its login (401) write no log entry, so they are left alone. Its author check sends 403 and writes
 *   none either. We cannot tell it from the firewall, so the number can be too low.
 *   In its other modes the log gives only the name of the rule.
 * - An address can be on the lists of more bots, also of two companies. Such an entry belongs to all of them, so it
 *   gets a line of its own that names them all.
 * - A bot that an entry of this log can mean is never clear, whatever the numbers say: unsure() names it.
 *
 * A log entry is one refused request (All In One Security 5.5.1 ends the request at its first
 * rule, and Wordfence writes one row for each hit). It can be a request that the recorder does not
 * count as a visit, such as the login page. So from_log tells how many refusals only a log knows.
 */
final class Tally {
	/** Added to the key of a line for the answer 503. */
	const LATER = ':later';
	/** Start of the key of a company line, see Report::data(). */
	const LIST_KEY = 'list:';

	/** Between two list ids, for an address that is on both lists. */
	const AND_LIST = '+';

	/** The answer of the firewall of All In One Security. */
	const FIREWALL_STATUS = 403;

	/**
	 * Bot id => visits, read, logged (refusals that only a log knows), unnamed_503 and errors (the other
	 * server errors).
	 *
	 * @var array[]
	 */
	private $seen = array();

	/**
	 * Key => bots, list, later, from_log and causes (plugin folder => Cause).
	 *
	 * @var array[]
	 */
	private $lines = array();

	/**
	 * Bots that an entry in the log of All In One Security can mean, as keys.
	 *
	 * @var bool[]
	 */
	private $in_log = array();

	/**
	 * Visits that used a bot name and are not confirmed.
	 *
	 * @var int
	 */
	private $unconfirmed = 0;

	/**
	 * Start with the counts of the recorder.
	 *
	 * @param array[] $totals Rows of VisitStore::totals().
	 */
	public function __construct( array $totals ) {
		foreach ( array_keys( Catalog::BOTS ) as $bot ) {
			$this->seen[ $bot ] = array(
				'visits'      => 0,
				'read'        => 0,
				'logged'      => 0,
				'unnamed_503' => 0,
				'errors'      => 0,
			);
		}
		foreach ( $totals as $row ) {
			$bot = $row['bot'];
			if ( ! isset( $this->seen[ $bot ] ) ) {
				continue; // A bot of an older version of the plugin.
			}
			if ( ! $row['confirmed'] ) {
				$this->unconfirmed += $row['visits'];
				continue;
			}
			$this->seen[ $bot ]['visits'] += $row['visits'];
			if ( 'read' === $row['outcome'] ) {
				$this->seen[ $bot ]['read'] += $row['visits'];
			}
			// A 503 is a refusal only when a plugin sent it. Else it is an error of the server.
			$later = 503 === $row['status'] && Culprit::UNNAMED !== $row['blocked_by'];
			if ( $later || 'refused' === $row['outcome'] ) {
				$this->cause( $this->bot_line( $bot, $later ), $row['blocked_by'] )->add( $row['visits'], $row['status'], $row['last_at'] );
			} elseif ( 503 === $row['status'] ) {
				$this->seen[ $bot ]['unnamed_503'] += $row['visits'];
			} elseif ( 'server_error' === $row['outcome'] ) {
				$this->seen[ $bot ]['errors'] += $row['visits'];
			}
		}
	}

	/**
	 * The bots that an address on these lists can be.
	 *
	 * @param string $lists One list id, or more with AND_LIST between them, in the order of the catalog.
	 * @return string[] Bot ids in the order of the catalog. Empty when it is written in another way or one id is unknown.
	 */
	public static function bots_of( string $lists ): array {
		$ids   = explode( self::AND_LIST, $lists );
		$bots  = array();
		$known = array();
		foreach ( Catalog::BOTS as $id => $bot ) {
			if ( null !== $bot['list'] && in_array( $bot['list'], $ids, true ) ) {
				$bots[]                = $id;
				$known[ $bot['list'] ] = true;
			}
		}
		return array_keys( $known ) === $ids ? $bots : array();
	}

	/**
	 * A copy with causes of its own, so a join that fails changes nothing in the original.
	 */
	public function __clone() {
		foreach ( $this->lines as $key => $line ) {
			foreach ( $line['causes'] as $slug => $cause ) {
				$this->lines[ $key ]['causes'][ $slug ] = clone $cause;
			}
		}
	}

	/**
	 * Confirmed visits that WordPress saw.
	 */
	public function visits(): int {
		return array_sum( array_column( $this->seen, 'visits' ) );
	}

	/**
	 * Visits that used a bot name and are not confirmed.
	 */
	public function unconfirmed(): int {
		return $this->unconfirmed;
	}

	/**
	 * Whether a refusal in the counts names this plugin.
	 *
	 * @param string $slug Plugin folder.
	 */
	public function names( string $slug ): bool {
		foreach ( $this->lines as $line ) {
			if ( isset( $line['causes'][ $slug ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Join the log of Wordfence. See the comment of the class.
	 *
	 * @param string  $slug Plugin folder.
	 * @param array[] $rows Rows of Logs\Wordfence::read().
	 */
	public function join_wordfence( string $slug, array $rows ): void {
		$logged = array();
		foreach ( $rows as $row ) {
			$key            = $this->bot_line( $row['bot'], 503 === $row['status'] );
			$logged[ $key ] = $logged[ $key ] ?? new Cause();
			$logged[ $key ]->add( $row['count'], $row['status'], $row['last_at'] );
			$logged[ $key ]->add_rule( $row['reason'], $row['count'] );
		}
		foreach ( $logged as $key => $log ) {
			$cause   = $this->cause( $key, $slug );
			$missing = $log->count - $cause->count;
			if ( $missing > 0 ) {
				$same            = $this->take_unnamed( $key, $missing, $log->more_than( $cause ) );
				$cause->count    = $log->count;
				$cause->statuses = $log->statuses;
				$this->add_from_log( $key, $missing - $same );
			}
			$cause->last_at = max( $cause->last_at, $log->last_at );
			$cause->rules   = $log->rules;
		}
	}

	/**
	 * Join the log of All In One Security. See the comment of the class. A list with one bot gives the
	 * bot. The log has no user agent, so a list with more bots gives a line for the company, and an address on
	 * more lists gives a line for all their bots. The lists with the fewest bots come first: a refusal in the
	 * counts of GPTBot explains an entry that can only be GPTBot, before one that can also be another bot.
	 *
	 * @param string  $slug   Plugin folder.
	 * @param array[] $rows   Rows of Logs\AllInOneSecurity::read().
	 * @param int     $oldest Unix time: the log answers from here on.
	 * @param bool    $early  Whether the plugin runs before WordPress.
	 */
	public function join_aios( string $slug, array $rows, int $oldest, bool $early ): void {
		$lists = array();
		foreach ( $rows as $row ) {
			$lists[ $row['list'] ][] = $row;
		}
		$bots_of = array();
		foreach ( array_keys( $lists ) as $list ) {
			$bots_of[ $list ] = self::bots_of( (string) $list );
		}
		uasort(
			$bots_of,
			function ( $a, $b ) {
				return array( count( $a ), $a ) <=> array( count( $b ), $b );
			}
		);
		$taken = array(); // Key of a line => its refusals that an entry of the log explains already.
		foreach ( array_filter( $bots_of ) as $list => $bots ) {
			$entries       = $lists[ $list ];
			$this->in_log += array_fill_keys( $bots, true );

			$keys = $this->firewall_lines( $slug, $bots, $oldest );
			if ( $early ) {
				$missing = $this->not_counted( $slug, $keys, array_sum( array_column( $entries, 'count' ) ), $taken );
				if ( $missing > 0 ) {
					$keys = array( $this->add_logged( $slug, (string) $list, $bots, $missing, max( array_column( $entries, 'last_at' ) ) ) );
				} elseif ( count( $bots ) > 1 ) {
					continue; // The counts can be of the author check, and the entries of another bot.
				}
			}
			if ( 1 !== count( $keys ) ) {
				continue; // The log does not say which of the lines a rule belongs to.
			}
			$cause = $this->cause( $keys[0], $slug );
			foreach ( $entries as $entry ) {
				$cause->add_rule( $entry['rule'], $entry['count'] );
			}
		}
	}

	/**
	 * The lines, most refusals first.
	 *
	 * @param bool $counted Whether the visits were counted. Without it no line has a total.
	 * @param bool $covers  Whether the counts go back to the start of the window. If not, a total with entries of
	 *                      a log would compare 7 days of refusals with fewer days of visits, so it is null.
	 * @return array[] key, label, names, could_be, shared, refused, from_log, total, read, status, later, by (slug, rule)
	 *                 and last_at.
	 */
	public function lines( bool $counted, bool $covers ): array {
		$lines = array();
		foreach ( $this->lines as $key => $line ) {
			$seen    = '' === $line['list'] ? $this->seen[ $line['bots'][0] ] : null;
			$known   = $counted && null !== $seen && ( $covers || 0 === $seen['logged'] );
			$causes  = $line['causes'];
			$lines[] = array(
				'key'      => $key,
				'label'    => '' === $line['list'] ? Labels::of( $line['bots'] )[0] : Labels::of_lists( explode( self::AND_LIST, $line['list'] ), $line['bots'] ),
				'names'    => $line['bots'],
				'could_be' => '' === $line['list'] ? array() : Labels::of( $line['bots'] ),
				'shared'   => false !== strpos( $line['list'], self::AND_LIST ),
				'refused'  => array_sum( array_column( $causes, 'count' ) ),
				'from_log' => $line['from_log'],
				'total'    => $known ? $seen['visits'] + $seen['logged'] : null,
				'read'     => $known ? $seen['read'] : null,
				'status'   => Cause::status( $causes ),
				'later'    => $line['later'],
				'by'       => Cause::by( $causes ),
				'last_at'  => max( array_column( $causes, 'last_at' ) ),
			);
		}
		usort(
			$lines,
			function ( $a, $b ) {
				return array( $b['refused'], $b['last_at'], $a['key'] ) <=> array( $a['refused'], $a['last_at'], $b['key'] );
			}
		);
		return $lines;
	}

	/**
	 * Whether a line of a bot holds refusals that only a log knows.
	 */
	public function has_logged(): bool {
		return array_sum( array_column( $this->seen, 'logged' ) ) > 0;
	}

	/**
	 * The bots without a line that no entry of a log can mean, as labels.
	 *
	 * @return array[] clear (got a page, no refusal), unread (came, but got only "not found" or server errors),
	 *                 none (no confirmed visit) and no_list (its operator publishes no addresses, so no
	 *                 visit can be confirmed).
	 */
	public function without_line(): array {
		$groups = array(
			'clear'   => array(),
			'unread'  => array(),
			'none'    => array(),
			'no_list' => array(),
		);
		foreach ( array_diff_key( $this->seen, $this->with_own_line(), $this->in_log ) as $bot => $seen ) {
			if ( null === Catalog::BOTS[ $bot ]['list'] ) {
				$groups['no_list'][] = $bot;
			} elseif ( 0 === $seen['visits'] ) {
				$groups['none'][] = $bot;
			} else {
				$groups[ $seen['read'] > 0 ? 'clear' : 'unread' ][] = $bot;
			}
		}
		return array_map( array( Labels::class, 'of' ), $groups );
	}

	/**
	 * The bots without a line of their own that an entry in the log of All In One Security can mean.
	 *
	 * @return string[] Labels.
	 */
	public function unsure(): array {
		return Labels::of( array_keys( array_diff_key( array_intersect_key( $this->seen, $this->in_log ), $this->with_own_line() ) ) );
	}

	/**
	 * The bots that got server errors (5xx) for which we found no plugin. A 503 of them can be a block.
	 *
	 * @return array[] array( 'label' => string, 'count' => int ) each, most errors first.
	 */
	public function server_errors(): array {
		$errors = array();
		foreach ( $this->seen as $bot => $seen ) {
			if ( $seen['unnamed_503'] + $seen['errors'] > 0 ) {
				$errors[] = array(
					'label' => Labels::of( array( $bot ) )[0],
					'count' => $seen['unnamed_503'] + $seen['errors'],
				);
			}
		}
		usort(
			$errors,
			function ( $a, $b ) {
				return array( $b['count'], $a['label'] ) <=> array( $a['count'], $b['label'] );
			}
		);
		return $errors;
	}

	/**
	 * The bots with a line of their own, as keys.
	 *
	 * @return bool[]
	 */
	private function with_own_line(): array {
		$bots = array();
		foreach ( $this->lines as $line ) {
			if ( '' === $line['list'] ) {
				$bots[ $line['bots'][0] ] = true;
			}
		}
		return $bots;
	}

	/**
	 * The line of a bot. It is made when it is not there.
	 *
	 * @param string $bot   Bot id.
	 * @param bool   $later Whether the answer was 503.
	 * @return string Key.
	 */
	private function bot_line( string $bot, bool $later ): string {
		return $this->line( $bot . ( $later ? self::LATER : '' ), array( $bot ), '', $later );
	}

	/**
	 * Make a line when it is not there.
	 *
	 * @param string   $key     Key.
	 * @param string[] $bots    The bots that the line can mean.
	 * @param string   $list_id List ids of a line that can mean more bots, see bots_of(), or ''.
	 * @param bool     $later   Whether the answer was 503.
	 * @return string The key.
	 */
	private function line( string $key, array $bots, string $list_id, bool $later ): string {
		if ( ! isset( $this->lines[ $key ] ) ) {
			$this->lines[ $key ] = array(
				'bots'     => $bots,
				'list'     => $list_id,
				'later'    => $later,
				'from_log' => 0,
				'causes'   => array(),
			);
		}
		return $key;
	}

	/**
	 * The cause of a line, to change it. It is made when it is not there.
	 *
	 * @param string $key  Key of a line.
	 * @param string $slug Plugin folder, or Culprit::UNNAMED.
	 */
	private function cause( string $key, string $slug ): Cause {
		if ( ! isset( $this->lines[ $key ]['causes'][ $slug ] ) ) {
			$this->lines[ $key ]['causes'][ $slug ] = new Cause();
		}
		return $this->lines[ $key ]['causes'][ $slug ];
	}

	/**
	 * The lines of these bots that can hold refusals of the firewall that are in its log too.
	 *
	 * @param string   $slug   Plugin folder.
	 * @param string[] $bots   Bot ids.
	 * @param int      $oldest Unix time: the log answers from here on.
	 * @return string[] Keys.
	 */
	private function firewall_lines( string $slug, array $bots, int $oldest ): array {
		$keys = array();
		foreach ( $this->lines as $key => $line ) {
			$cause = $line['causes'][ $slug ] ?? null;
			if ( null !== $cause && ! array_diff( $line['bots'], $bots ) && isset( $cause->statuses[ self::FIREWALL_STATUS ] ) && $cause->last_at >= $oldest ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * How many entries of the log are in none of these lines yet. A refusal in the counts explains one entry only.
	 *
	 * @param string   $slug    Plugin folder.
	 * @param string[] $keys    Keys of firewall_lines().
	 * @param int      $entries Entries of the log.
	 * @param int[]    $taken   Key => refusals that explain an entry already, changed.
	 */
	private function not_counted( string $slug, array $keys, int $entries, array &$taken ): int {
		foreach ( $keys as $key ) {
			$used = $taken[ $key ] ?? 0;
			$same = min( $entries, max( 0, $this->lines[ $key ]['causes'][ $slug ]->statuses[ self::FIREWALL_STATUS ] - $used ) );

			$taken[ $key ] = $used + $same;
			$entries      -= $same;
		}
		return $entries;
	}

	/**
	 * Add refusals that only the log of All In One Security knows. The log has no status.
	 *
	 * @param string   $slug    Plugin folder.
	 * @param string   $list_id List ids, see bots_of().
	 * @param string[] $bots    Their bots.
	 * @param int      $count   How many.
	 * @param int      $last_at Unix time of the last one.
	 * @return string Key of the line.
	 */
	private function add_logged( string $slug, string $list_id, array $bots, int $count, int $last_at ): string {
		$key = 1 === count( $bots ) ? $this->bot_line( $bots[0], false ) : $this->line( self::LIST_KEY . $list_id, $bots, $list_id, false );
		$this->cause( $key, $slug )->add( $count, 0, $last_at );
		$this->add_from_log( $key, $count );
		return $key;
	}

	/**
	 * How many refusals of a log the recorder can have seen without finding a name. They are then not
	 * counted again. The cause without a name stays in the line, because it can also be another one.
	 *
	 * @param string $key  Key of the line of a bot.
	 * @param int    $max  How many refusals the log has more.
	 * @param int[]  $more The same for each status. Only a refusal with the same status can be the same one.
	 */
	private function take_unnamed( string $key, int $max, array $more ): int {
		if ( $this->lines[ $key ]['later'] ) {
			// A 503 without a name is no refusal, so it is in no line. It is in the visits.
			$bot  = $this->lines[ $key ]['bots'][0];
			$same = min( $max, $this->seen[ $bot ]['unnamed_503'] );

			$this->seen[ $bot ]['unnamed_503'] -= $same;
			return $same;
		}
		$unnamed = $this->lines[ $key ]['causes'][ Culprit::UNNAMED ] ?? null;
		return null === $unnamed ? 0 : $unnamed->take( $max, $more );
	}

	/**
	 * Note refusals that only a log knows.
	 *
	 * @param string $key   Key of a line.
	 * @param int    $count How many.
	 */
	private function add_from_log( string $key, int $count ): void {
		$this->lines[ $key ]['from_log'] += $count;
		if ( '' === $this->lines[ $key ]['list'] ) {
			$this->seen[ $this->lines[ $key ]['bots'][0] ]['logged'] += $count;
		}
	}
}
