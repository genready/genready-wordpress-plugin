<?php
/**
 * The refusals of one line that one plugin sent.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * A small sum for Tally: how many refusals, with which status, by which rules, and the last time.
 */
final class Cause {
	/**
	 * Refusals.
	 *
	 * @var int
	 */
	public $count = 0;

	/**
	 * Unix time of the last refusal.
	 *
	 * @var int
	 */
	public $last_at = 0;

	/**
	 * HTTP status => count. Status 0 when we do not know it.
	 *
	 * @var int[]
	 */
	public $statuses = array();

	/**
	 * Name of a rule => count.
	 *
	 * @var int[]
	 */
	public $rules = array();

	/**
	 * Count refusals.
	 *
	 * @param int $count   How many.
	 * @param int $status  HTTP status. 0 when we do not know it.
	 * @param int $last_at Unix time of the last one.
	 */
	public function add( int $count, int $status, int $last_at ): void {
		$this->count              += $count;
		$this->statuses[ $status ] = ( $this->statuses[ $status ] ?? 0 ) + $count;
		$this->last_at             = max( $this->last_at, $last_at );
	}

	/**
	 * How many refusals this cause has more than another one, for each status.
	 *
	 * @param Cause $other The other cause.
	 * @return int[] Status => count, only counts above 0.
	 */
	public function more_than( Cause $other ): array {
		$more = array();
		foreach ( $this->statuses as $status => $count ) {
			$more[ $status ] = max( 0, $count - ( $other->statuses[ $status ] ?? 0 ) );
		}
		return array_filter( $more );
	}

	/**
	 * Take refusals away that another cause has too.
	 *
	 * @param int   $max    Most to take.
	 * @param int[] $wanted Status => most to take of this status.
	 * @return int How many were taken.
	 */
	public function take( int $max, array $wanted ): int {
		$taken = 0;
		foreach ( $wanted as $status => $count ) {
			$same   = min( $max - $taken, $count, $this->statuses[ $status ] ?? 0 );
			$taken += $same;
			if ( $same > 0 ) {
				$this->statuses[ $status ] -= $same;
			}
		}
		$this->count -= $taken;
		return $taken;
	}

	/**
	 * Note a rule.
	 *
	 * @param string $rule  Name of the rule, or ''.
	 * @param int    $count How often.
	 */
	public function add_rule( string $rule, int $count ): void {
		if ( '' !== $rule ) {
			$this->rules[ $rule ] = ( $this->rules[ $rule ] ?? 0 ) + $count;
		}
	}

	/**
	 * The most frequent status. A known one wins a tie with "we do not know it".
	 *
	 * @param Cause[] $causes Causes of a line.
	 * @return int|null Null when "we do not know it" is the most frequent one.
	 */
	public static function status( array $causes ): ?int {
		$counts = array();
		foreach ( $causes as $cause ) {
			foreach ( $cause->statuses as $status => $count ) {
				$counts[ $status ] = ( $counts[ $status ] ?? 0 ) + $count;
			}
		}
		ksort( $counts );
		$most  = max( $counts );
		$known = array_filter(
			array_keys( $counts, $most, true ),
			function ( int $status ): bool {
				return $status >= 400;
			}
		);
		return $known ? reset( $known ) : null;
	}

	/**
	 * Who refused, most refusals first. One entry for each rule, or one without a rule.
	 *
	 * @param Cause[] $causes Plugin folder => cause.
	 * @return array[] slug ('' when we could not name it) and rule.
	 */
	public static function by( array $causes ): array {
		uasort(
			$causes,
			function ( Cause $a, Cause $b ) {
				return array( $b->count, $b->last_at ) <=> array( $a->count, $a->last_at );
			}
		);
		$by = array();
		foreach ( $causes as $slug => $cause ) {
			$rules = $cause->rules;
			arsort( $rules );
			foreach ( $rules ? array_keys( $rules ) : array( '' ) as $rule ) {
				$by[] = array(
					'slug' => (string) $slug,
					'rule' => (string) $rule,
				);
			}
		}
		return $by;
	}
}
