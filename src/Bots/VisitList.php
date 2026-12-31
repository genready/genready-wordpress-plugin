<?php
/**
 * The bots that visited the site, day by day.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the daily counts into the list "AI bots that visited your site". It gives data and no sentences, and
 * it reads nothing. A visit is a visit with every answer: a refused bot did come.
 *
 * Each bot of the catalog has one place: a row in a group, or one of the lists without a confirmed visit.
 */
final class VisitList {
	/** The window: the last days with today, in UTC, because VisitStore writes UTC days. */
	const DAYS = VisitStore::KEEP_DAYS;

	const DAY_LENGTH = 86400;

	/** The groups of the catalog in the order of the screen. */
	const GROUPS = array( 'answers', 'search', 'training', 'engines' );

	/**
	 * Build the list.
	 *
	 * @param array[]  $rows      Rows of VisitStore::days().
	 * @param string   $first_day VisitStore::first_day().
	 * @param int      $now       Unix time.
	 * @param string[] $logged    Bot ids that the log of a firewall shows as refused.
	 * @param string[] $maybe     Bot ids that an entry in such a log can mean, or another bot of the same company.
	 * @return array since (Unix time: start of the first day that has a count when the window starts earlier, else 0),
	 *               groups (group id => rows, the newest visit first, only groups with a row), and the labels of the
	 *               bots without a confirmed visit: none, logged and maybe. not_confirmed: label and visits of the
	 *               bots whose operator publishes no addresses. A row has bot, label, visits, last_at, has_pages,
	 *               in_log (whether the log of a firewall can have refusals that are not in these numbers) and
	 *               days (one entry for each day, the oldest first: visits, or null for a day before the first count).
	 */
	public static function build( array $rows, string $first_day, int $now, array $logged, array $maybe ): array {
		$start = self::start( $now );
		$first = '' === $first_day ? $now : (int) strtotime( $first_day . ' 00:00:00 UTC' );
		$empty = array();
		for ( $i = 0; $i < self::DAYS; $i++ ) {
			$empty[] = $start + $i * self::DAY_LENGTH < $first ? null : 0;
		}
		$seen     = array();
		$unproven = array();
		foreach ( $rows as $row ) {
			$bot   = $row['bot'];
			$place = intdiv( (int) strtotime( $row['day'] . ' 00:00:00 UTC' ) - $start, self::DAY_LENGTH );
			// A day in the future comes from a wrong clock, and an unknown bot from an older version of the plugin.
			if ( ! isset( Catalog::BOTS[ $bot ] ) || strcmp( $row['day'], gmdate( 'Y-m-d', $start ) ) < 0 || $place >= self::DAYS ) {
				continue;
			}
			if ( ! $row['confirmed'] ) {
				$unproven[ $bot ] = ( $unproven[ $bot ] ?? 0 ) + $row['visits'];
				continue;
			}
			$seen[ $bot ]                   = $seen[ $bot ] ?? self::row( $bot, $empty, in_array( $bot, array_merge( $logged, $maybe ), true ) );
			$seen[ $bot ]['visits']        += $row['visits'];
			$seen[ $bot ]['last_at']        = max( $seen[ $bot ]['last_at'], $row['last_at'] );
			$seen[ $bot ]['days'][ $place ] = (int) $seen[ $bot ]['days'][ $place ] + $row['visits'];
		}
		return array_merge(
			array(
				'since'  => '' !== $first_day && $first > $start ? $first : 0,
				'groups' => self::groups( $seen ),
			),
			self::without_visit( $seen, $unproven, $logged, $maybe )
		);
	}

	/**
	 * The start of the window.
	 *
	 * @param int $now Unix time.
	 * @return int Unix time of midnight in UTC.
	 */
	public static function start( int $now ): int {
		return ( intdiv( $now, self::DAY_LENGTH ) - self::DAYS + 1 ) * self::DAY_LENGTH;
	}

	/**
	 * A bot without a visit.
	 *
	 * @param string $bot    Bot id.
	 * @param array  $days   The days of the window.
	 * @param bool   $in_log Whether a log can have refusals of this bot that we did not count.
	 */
	private static function row( string $bot, array $days, bool $in_log ): array {
		return array(
			'bot'       => $bot,
			'label'     => Catalog::BOTS[ $bot ]['label'],
			'visits'    => 0,
			'last_at'   => 0,
			'days'      => $days,
			'has_pages' => 'engines' !== Catalog::BOTS[ $bot ]['group'], // VisitStore keeps no page of Google and Bing.
			'in_log'    => $in_log,
		);
	}

	/**
	 * The rows in their groups.
	 *
	 * @param array[] $seen Bot id => row.
	 */
	private static function groups( array $seen ): array {
		$groups = array();
		foreach ( self::GROUPS as $group ) {
			$rows = array();
			foreach ( $seen as $bot => $row ) {
				if ( Catalog::BOTS[ $bot ]['group'] === $group ) {
					$rows[] = $row;
				}
			}
			usort(
				$rows,
				function ( $a, $b ) {
					return array( $b['last_at'], $a['bot'] ) <=> array( $a['last_at'], $b['bot'] );
				}
			);
			if ( $rows ) {
				$groups[ $group ] = $rows;
			}
		}
		return $groups;
	}

	/**
	 * The bots without a confirmed visit.
	 *
	 * @param array[]  $seen     Bot id => row.
	 * @param int[]    $unproven Bot id => visits that are not confirmed.
	 * @param string[] $logged   See build().
	 * @param string[] $maybe    See build().
	 */
	private static function without_visit( array $seen, array $unproven, array $logged, array $maybe ): array {
		$lists         = array(
			'none'   => array(),
			'logged' => array(),
			'maybe'  => array(),
		);
		$not_confirmed = array();
		foreach ( Catalog::BOTS as $id => $bot ) {
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			if ( in_array( $id, $logged, true ) ) {
				$lists['logged'][] = $id;
			} elseif ( in_array( $id, $maybe, true ) ) {
				$lists['maybe'][] = $id;
			} elseif ( null === $bot['list'] ) { // We can never confirm it, so it is not in "none".
				$not_confirmed[] = array(
					'label'  => $bot['label'],
					'visits' => $unproven[ $id ] ?? 0,
				);
			} else {
				$lists['none'][] = $id;
			}
		}
		return array_merge( array_map( array( Labels::class, 'of' ), $lists ), array( 'not_confirmed' => $not_confirmed ) );
	}
}
