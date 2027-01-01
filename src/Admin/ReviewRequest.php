<?php
/**
 * The one request for a review on WordPress.org.
 *
 * @package GenReady
 */

namespace GenReady\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The Overview asks after a clear success, on at most 3 visits, and never
 * again after one click on either button. It asks for no opinion first and
 * sends nothing to GenReady (WordPress.org guidelines 9 and 11).
 */
final class ReviewRequest {
	/** Option: array( 'shown' => int, 'ended' => bool ). */
	const OPTION = 'genready_review';
	/** The form for a new review. */
	const URL = 'https://wordpress.org/support/plugin/genready/reviews/#new-post';
	/** Smaller moves of the score can come from the time of the server. */
	const MIN_POINTS = 5;
	/** Visits with the request. */
	const MAX_SHOWN = 3;

	/**
	 * Whether the Overview shows the request now. True counts as one visit.
	 *
	 * @param int        $score  The score of the open report.
	 * @param array|null $before The scan before, from PageScans::progress().
	 */
	public static function show( int $score, ?array $before ): bool {
		if ( null === $before || $score - $before['score'] < self::MIN_POINTS || array() === ( $before['solved'] ?? array() ) ) {
			return false;
		}
		$option = self::option();
		if ( $option['ended'] || $option['shown'] >= self::MAX_SHOWN ) {
			return false;
		}
		++$option['shown'];
		update_option( self::OPTION, $option, false );
		return true;
	}

	/**
	 * Never show the request on this site again.
	 */
	public static function end(): void {
		update_option( self::OPTION, array( 'ended' => true ) + self::option(), false );
	}

	/**
	 * The stored option. A broken value counts as 0.
	 */
	private static function option(): array {
		$option = get_option( self::OPTION );
		$shown  = is_array( $option ) ? ( $option['shown'] ?? 0 ) : 0;
		return array(
			'shown' => is_int( $shown ) ? $shown : 0,
			'ended' => is_array( $option ) && true === ( $option['ended'] ?? false ),
		);
	}
}
