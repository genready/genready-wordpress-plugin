<?php
/**
 * The texts that say what changed between two scans of a page.
 *
 * @package GenReady
 */

namespace GenReady\Editor;

defined( 'ABSPATH' ) || exit;

/**
 * The editor and the Overview show the same texts. They say what moved, and
 * never that a fix raised the score: the time of the server is part of it.
 */
final class Progress {
	/** From this number of points a move is not small. */
	const SMALL = 5;

	/**
	 * The texts of a comparison.
	 *
	 * @param int        $score  The score of the newest scan.
	 * @param int        $at     Unix time of the newest scan.
	 * @param array|null $before The scan before, from PageScans::progress().
	 * @return array|null 'text', 'tone' (up, down or same), 'note' (or '') and 'lists', each with 'label' and 'names'.
	 *                    All texts are plain text. Null without a scan before.
	 */
	public static function text( int $score, int $at, ?array $before ): ?array {
		if ( null === $before ) {
			return null;
		}
		$moved = $score - $before['score'];
		$tone  = 0 === $moved ? 'same' : 'down';
		return array(
			'text'  => wp_date( 'Y-m-d', $at ) === wp_date( 'Y-m-d', $before['at'] )
				? self::same_day( $moved, $before['score'] )
				: self::other_day( $moved, $before['score'], EditorRest::date( $before['at'] ) ),
			'tone'  => $moved > 0 ? 'up' : $tone,
			'note'  => $before['same'] && 0 !== $moved && abs( $moved ) < self::SMALL ? __( 'No check changed its result. Small changes are normal, for example when your server answers slower.', 'genready' ) : '',
			'lists' => self::lists( $before['solved'] ?? array(), $before['new'] ?? array() ),
		);
	}

	/**
	 * The move of the score since a scan on the same day.
	 *
	 * @param int $moved Points, below 0 for a lower score.
	 * @param int $was   The score before.
	 */
	private static function same_day( int $moved, int $was ): string {
		if ( 0 === $moved ) {
			return __( 'The same score as in the scan before', 'genready' );
		}
		$points = abs( $moved );
		$text   = $moved > 0
			/* translators: 1: number of points, 2: the score before. */
			? _n( '%1$d point higher than in the scan before (%2$d)', '%1$d points higher than in the scan before (%2$d)', $points, 'genready' )
			/* translators: 1: number of points, 2: the score before. */
			: _n( '%1$d point lower than in the scan before (%2$d)', '%1$d points lower than in the scan before (%2$d)', $points, 'genready' );
		return sprintf( $text, $points, $was );
	}

	/**
	 * The move of the score since a scan on another day.
	 *
	 * @param int    $moved Points, below 0 for a lower score.
	 * @param int    $was   The score before.
	 * @param string $date  Date of the scan before.
	 */
	private static function other_day( int $moved, int $was, string $date ): string {
		if ( 0 === $moved ) {
			/* translators: %s: date of the scan before. */
			return sprintf( __( 'The same score as on %s', 'genready' ), $date );
		}
		$points = abs( $moved );
		$text   = $moved > 0
			/* translators: 1: number of points, 2: date of the scan before, 3: the score before. */
			? _n( '%1$d point higher than on %2$s (%3$d)', '%1$d points higher than on %2$s (%3$d)', $points, 'genready' )
			/* translators: 1: number of points, 2: date of the scan before, 3: the score before. */
			: _n( '%1$d point lower than on %2$s (%3$d)', '%1$d points lower than on %2$s (%3$d)', $points, 'genready' );
		return sprintf( $text, $points, $date, $was );
	}

	/**
	 * The lists that have names.
	 *
	 * @param string[] $solved Names of the solved problems.
	 * @param string[] $added  Names of the new problems.
	 * @return array[]
	 */
	private static function lists( array $solved, array $added ): array {
		$lists = array();
		if ( array() !== $solved ) {
			$lists[] = array(
				/* translators: %d: number of problems. */
				'label' => sprintf( _n( '%d problem solved', '%d problems solved', count( $solved ), 'genready' ), count( $solved ) ),
				'names' => $solved,
			);
		}
		if ( array() !== $added ) {
			$lists[] = array(
				/* translators: %d: number of problems. */
				'label' => sprintf( _n( '%d new problem', '%d new problems', count( $added ), 'genready' ), count( $added ) ),
				'names' => $added,
			);
		}
		return $lists;
	}
}
