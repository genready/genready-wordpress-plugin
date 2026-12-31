<?php
/**
 * How the screen names bots.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Labels and groups of bots. Not a part of Catalog, because that file loads on every visit.
 */
final class Labels {
	/** List id => name of the company, for a company with more than one list. */
	const COMPANIES = array(
		'chatgpt-user'    => 'OpenAI',
		'oai-searchbot'   => 'OpenAI',
		'gptbot'          => 'OpenAI',
		'perplexity-user' => 'Perplexity',
		'perplexitybot'   => 'Perplexity',
	);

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
	 * The label of a line that can mean more than one bot. For one list it is the name of the company. An
	 * address on more lists can be any of their bots, so the label names all of them. The names are the ones
	 * that block lists use, because "OpenAI or GPTBot" would sound like two companies.
	 *
	 * @param string[] $lists List ids.
	 * @param string[] $bots  Bot ids of these lists.
	 */
	public static function of_lists( array $lists, array $bots ): string {
		if ( count( $lists ) < 2 ) {
			return Catalog::BOTS[ $bots[0] ]['label'];
		}
		$last = array_pop( $bots );
		/* translators: 1: name of a bot, or names with commas, 2: name of a bot. */
		$names     = sprintf( __( '%1$s or %2$s', 'genready' ), implode( ', ', $bots ), $last );
		$companies = array();
		foreach ( $lists as $list ) {
			$companies[ self::COMPANIES[ $list ] ?? $list ] = true;
		}
		/* translators: 1: name of a company, 2: names of its bots, for example "OAI-SearchBot or GPTBot". */
		return 1 === count( $companies ) ? sprintf( __( '%1$s (%2$s)', 'genready' ), (string) key( $companies ), $names ) : $names;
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
