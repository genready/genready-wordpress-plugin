<?php
/**
 * How the screen names bots.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Labels and groups of a list of bots. Not a part of Catalog, because that file loads on every visit.
 */
final class Labels {
	/**
	 * The labels of bots. Two bots can share a label ("Claude"). It shows once when all of its bots
	 * are in the list, else with the name of the bot: "Claude (Claude-User)".
	 *
	 * @param string[] $bots Bot ids of Catalog::BOTS.
	 * @return string[]
	 */
	public static function of( array $bots ): array {
		$labels = array();
		foreach ( $bots as $bot ) {
			$label = Catalog::BOTS[ $bot ]['label'];
			foreach ( Catalog::BOTS as $id => $other ) {
				if ( $label === $other['label'] && ! in_array( $id, $bots, true ) ) {
					$label = "$label ($bot)";
					break;
				}
			}
			$labels[] = $label;
		}
		return array_values( array_unique( $labels ) );
	}

	/**
	 * Whether all these bots collect training data. They get no warning.
	 *
	 * @param string[] $bots Bot ids of Catalog::BOTS.
	 */
	public static function only_training( array $bots ): bool {
		foreach ( $bots as $bot ) {
			if ( 'training' !== Catalog::BOTS[ $bot ]['group'] ) {
				return false;
			}
		}
		return true;
	}
}
