<?php
/**
 * The last scan of each page, kept with the page.
 *
 * @package GenReady
 */

namespace GenReady\Editor;

use GenReady\Admin\Reports;
use GenReady\Onboarding\PageUrl;

defined( 'ABSPATH' ) || exit;

/**
 * The lists of recent scans have 10 entries. So each scanned post also gets
 * one hidden field with the score of its newest scan, the verdict of each
 * check, and what changed since the scan before. The plugin shows it without
 * a request.
 */
final class PageScans {
	/** Post meta key. The value is an array, see field(). */
	const META = '_genready_scan';

	/**
	 * Register the field: hidden, and only for administrators. Hooked on init.
	 */
	public function register_meta(): void {
		register_post_meta(
			'',
			self::META,
			array(
				'single'        => true,
				'show_in_rest'  => false,
				'auth_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
			)
		);
	}

	/**
	 * Keep the result of a scan with its page. An address without a post, or
	 * with another query than the post (for example ?lang=de), keeps nothing.
	 *
	 * A scan that the page has already keeps what the new result does not know: its comparison, and after
	 * the start of an account its checks and its number of problems.
	 *
	 * @param string $url     The scanned page.
	 * @param string $id      Report ID.
	 * @param array  $result  From result(), or only 'score' and 'problems' (null when it is not known).
	 * @param int    $at      Unix time of the start of the scan.
	 * @param string $domain  The connected GenReady site, or '' for a scan without an account.
	 * @param int    $post_id The post when the caller knows it. WordPress finds none for the address of the blog
	 *                        page, or of the shop page of a shop plugin.
	 */
	public function remember( string $url, string $id, array $result, int $at, string $domain, int $post_id = 0 ): void {
		$post_id = $post_id > 0 ? $post_id : PageUrl::post_id( $url );
		if ( 0 === $post_id || ! PageUrl::is_address_of( $url, $post_id ) ) {
			return;
		}
		$id     = strtolower( $id );
		$stored = self::field( $post_id, null );
		$same   = null !== $stored && $stored['id'] === $id ? $stored : null;
		$old    = null !== $stored && $stored['domain'] === $domain ? $stored : null;
		// "Connect" clears the list of the scans without an account, so only the page still knows the scan before.
		$last   = null !== $stored && '' === $stored['domain'] && $stored['at'] <= $at ? $stored : $old;
		$checks = self::checks( $result['checks'] ?? null );
		if ( null !== $same ) {
			$before = $same['before'];
		} else {
			$before = null === $last ? null : self::compare( $last, $checks, $result['names'] ?? array() );
		}
		$field = array(
			'post'     => $post_id,
			'id'       => $id,
			'score'    => $result['score'],
			'problems' => $result['problems'] ?? ( $same['problems'] ?? null ),
			'at'       => $at,
			'domain'   => $domain,
			'checks'   => array() === $checks && null !== $same ? $same['checks'] : $checks,
			'before'   => $before,
		);
		if ( ! self::is_valid( $field ) || ( null !== $old && $old['at'] > $at ) ) {
			return;
		}
		update_post_meta( $post_id, self::META, $field );
	}

	/**
	 * The newest scan of a post, from its field and from the recent list. The
	 * list also has scans from before version 1.6, and scans whose result
	 * nobody read yet, for example because the person closed the editor.
	 *
	 * @param int     $post_id Post ID.
	 * @param string  $domain  The connected GenReady site, or ''.
	 * @param array[] $recent  RecentReports::all() or AnonymousScans::all().
	 * @return array 'last' is array( 'id', 'score', 'problems', 'at' ) or null, and 'waiting', a newer scan
	 *               without a result, is array( 'id', 'at' ) or null.
	 */
	public function latest( int $post_id, string $domain, array $recent ): array {
		$last    = self::field( $post_id, $domain );
		$waiting = null;
		foreach ( $recent as $entry ) {
			if ( ! PageUrl::is_address_of( $entry['url'], $post_id ) ) {
				continue;
			}
			if ( null === $entry['score'] ) {
				// A scan without a time is from before the list (Reports::recent()).
				$waiting = $entry['at'] > ( $waiting['at'] ?? 0 ) ? $entry : $waiting;
			} elseif ( null === $last || $entry['at'] > $last['at'] ) {
				$last = $entry;
			}
		}
		return array(
			'last'    => null === $last ? null : array(
				'id'       => $last['id'],
				'score'    => $last['score'],
				'problems' => $last['problems'] ?? null,
				'at'       => $last['at'],
			),
			'waiting' => null === $waiting || ( null !== $last && $waiting['at'] <= $last['at'] ) ? null : array(
				'id' => $waiting['id'],
				'at' => $waiting['at'],
			),
		);
	}

	/**
	 * What changed between a scan and the scan of the same page before it. The page knows it, or else the recent
	 * list has the two scores: for a home page without a post, and for scans from before version 1.7.
	 *
	 * @param string  $id      Report ID.
	 * @param int     $post_id The post, or 0 to find it from the address in the list.
	 * @param string  $domain  The connected GenReady site, or ''.
	 * @param array[] $recent  RecentReports::all() or AnonymousScans::all(), newest first.
	 * @return array|null The scan before: 'score', 'at', 'solved' and 'new' (names of checks, or null when they are
	 *                    not known) and 'same' (both scans have the same checks with the same verdicts). Null without a scan before, and for a
	 *                    scan that is not the newest of its page.
	 */
	public function progress( string $id, int $post_id, string $domain, array $recent ): ?array {
		$id    = strtolower( $id );
		$entry = array_column( $recent, null, 'id' )[ $id ] ?? null;
		if ( 0 === $post_id && null !== $entry ) {
			$found   = PageUrl::post_id( $entry['url'] );
			$post_id = $found > 0 && PageUrl::is_address_of( $entry['url'], $found ) ? $found : 0;
		}
		$field = $post_id > 0 ? self::field( $post_id, $domain ) : null;
		if ( null !== $field && $field['id'] === $id && null !== $field['before'] ) {
			return $field['before'];
		}
		if ( null === $entry || ( null !== $field && $field['id'] !== $id && $field['at'] >= $entry['at'] ) ) {
			return null;
		}
		return self::from_list( $entry, $recent );
	}

	/**
	 * The scan before in the recent list, with its score only.
	 *
	 * @param array   $entry  The newer scan.
	 * @param array[] $recent The recent list.
	 */
	private static function from_list( array $entry, array $recent ): ?array {
		$before = null;
		foreach ( $recent as $other ) {
			if ( $other['id'] === $entry['id'] || null === $other['score'] || $other['at'] <= 0 || ! PageUrl::same_address( $other['url'], $entry['url'] ) ) {
				continue;
			}
			if ( $other['at'] > $entry['at'] ) {
				return null;
			}
			$before = null === $before || $other['at'] > $before['at'] ? $other : $before;
		}
		return null === $before ? null : self::before( $before, null, null, false );
	}

	/**
	 * Compare the checks of a new scan with those of the scan before. A check that one of them does not have
	 * says nothing about the page, so it does not count.
	 *
	 * @param array    $old    Field of the scan before.
	 * @param string[] $checks Verdicts of the new scan by key.
	 * @param string[] $names  Names of the checks by key.
	 */
	private static function compare( array $old, array $checks, array $names ): array {
		if ( array() === $checks || array() === $old['checks'] ) {
			return self::before( $old, null, null, false );
		}
		$solved = array();
		$added  = array();
		$shared = array_intersect_key( $checks, $old['checks'] );
		$same   = count( $shared ) === count( $checks ) && count( $shared ) === count( $old['checks'] );
		foreach ( $shared as $key => $verdict ) {
			$was  = $old['checks'][ $key ];
			$same = $same && $was === $verdict;
			if ( 'pass' === $verdict && 'pass' !== $was ) {
				$solved[] = (string) ( $names[ $key ] ?? $key );
			} elseif ( 'pass' !== $verdict && 'pass' === $was ) {
				$added[] = (string) ( $names[ $key ] ?? $key );
			}
		}
		return self::before( $old, $solved, $added, $same );
	}

	/**
	 * The comparison as progress() returns it.
	 *
	 * @param array         $scan   The scan before, with 'score' and 'at'.
	 * @param string[]|null $solved Names of the solved problems.
	 * @param string[]|null $added  Names of the new problems.
	 * @param bool          $same   Whether both scans have the same checks with the same verdicts.
	 */
	private static function before( array $scan, ?array $solved, ?array $added, bool $same ): array {
		return array(
			'score'  => $scan['score'],
			'at'     => $scan['at'],
			'solved' => $solved,
			'new'    => $added,
			'same'   => $same,
		);
	}

	/**
	 * What remember() keeps of a report.
	 *
	 * @param array $report Report from Reports::summarize().
	 * @return array 'score', 'problems', and 'checks' and 'names', the verdict and the name of each check by key,
	 *               without the checks that GenReady could not do.
	 */
	public static function result( array $report ): array {
		$checks = array();
		$names  = array();
		foreach ( is_array( $report['sections'] ?? null ) ? $report['sections'] : array() as $section ) {
			foreach ( $section as $check ) {
				// A report that version 1.6 cached has no keys.
				if ( isset( $check['key'] ) && empty( $check['unknown'] ) ) {
					$checks[ $check['key'] ] = $check['verdict'];
					$names[ $check['key'] ]  = $check['name'];
				}
			}
		}
		return array(
			'score'    => (int) $report['overall'],
			'problems' => count( self::problems( $report ) ),
			'checks'   => $checks,
			'names'    => $names,
		);
	}

	/**
	 * The checks of a report that did not pass, failures first.
	 *
	 * @param array $report Report from Reports::summarize().
	 * @return array[] array( 'name', 'verdict', 'reason', 'how' ) each. All texts are plain text.
	 */
	public static function problems( array $report ): array {
		$list = array(
			'fail' => array(),
			'warn' => array(),
		);
		foreach ( is_array( $report['sections'] ?? null ) ? $report['sections'] : array() as $checks ) {
			foreach ( $checks as $check ) {
				if ( isset( $list[ $check['verdict'] ] ) ) {
					$list[ $check['verdict'] ][] = array(
						'name'    => (string) $check['name'],
						'verdict' => $check['verdict'],
						'reason'  => (string) ( $check['reason'] ?? '' ),
						'how'     => (string) ( $check['how'] ?? '' ),
					);
				}
			}
		}
		return array_merge( $list['fail'], $list['warn'] );
	}

	/**
	 * The field of a post, or null when it has none, when it is broken, when it is of another GenReady site, or
	 * when a "duplicate post" plugin copied it from another post.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $domain  The connected GenReady site, or ''. Null for each site.
	 * @return array|null The field. Its 'checks' are empty and its 'before' is null when they are missing or broken.
	 */
	private static function field( int $post_id, ?string $domain ): ?array {
		$field = get_post_meta( $post_id, self::META, true );
		if ( ! is_array( $field ) || ! self::is_valid( $field ) || $field['post'] !== $post_id || ( null !== $domain && $field['domain'] !== $domain ) ) {
			return null;
		}
		$field['checks'] = self::checks( $field['checks'] ?? null );
		$field['before'] = self::is_comparison( $field['before'] ?? null ) ? $field['before'] : null;
		foreach ( array( 'solved', 'new' ) as $list ) {
			if ( isset( $field['before'][ $list ] ) ) {
				$field['before'][ $list ] = array_values( $field['before'][ $list ] ); // The editor needs a list, not an object.
			}
		}
		return $field;
	}

	/**
	 * Verdicts by key, or an empty array when one of them is broken.
	 *
	 * @param mixed $checks Stored or new verdicts.
	 * @return string[]
	 */
	private static function checks( $checks ): array {
		if ( ! is_array( $checks ) ) {
			return array();
		}
		foreach ( $checks as $verdict ) {
			if ( ! in_array( $verdict, array( 'pass', 'warn', 'fail' ), true ) ) {
				return array();
			}
		}
		return $checks;
	}

	/**
	 * Whether a stored comparison has each value in the right form.
	 *
	 * @param mixed $before Stored comparison.
	 */
	private static function is_comparison( $before ): bool {
		if ( ! is_array( $before ) || ! is_int( $before['at'] ?? null ) || ! is_bool( $before['same'] ?? null ) || ! self::is_score( $before['score'] ?? null ) ) {
			return false;
		}
		foreach ( array( 'solved', 'new' ) as $list ) {
			$names = $before[ $list ] ?? null;
			if ( null !== $names && ( ! is_array( $names ) || array_filter( $names, 'is_string' ) !== $names ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a value is a score.
	 *
	 * @param mixed $score Stored or new value.
	 */
	private static function is_score( $score ): bool {
		return is_int( $score ) && $score >= 0 && $score <= 100;
	}

	/**
	 * Whether a field has each value in the right form.
	 *
	 * @param array $field Stored or new field.
	 */
	private static function is_valid( array $field ): bool {
		$problems = $field['problems'] ?? null;
		return is_int( $field['post'] ?? null ) && is_int( $field['at'] ?? null ) && is_string( $field['domain'] ?? null )
			&& is_string( $field['id'] ?? null ) && 1 === preg_match( Reports::UUID, $field['id'] )
			&& self::is_score( $field['score'] ?? null )
			&& ( null === $problems || ( is_int( $problems ) && $problems >= 0 ) );
	}
}
