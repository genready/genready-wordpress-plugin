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
 * one hidden field with the score of its newest scan. The editor shows it
 * without a request.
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
	 * Keep the score of a scan with its page. An address without a post, or
	 * with another query than the post (for example ?lang=de), keeps nothing.
	 *
	 * @param string   $url      The scanned page.
	 * @param string   $id       Report ID.
	 * @param int      $score    The AI readiness score.
	 * @param int      $at       Unix time of the start of the scan.
	 * @param string   $domain   The connected GenReady site, or '' for a scan without an account.
	 * @param int|null $problems Number of problems, or null when it is not known.
	 * @param int      $post_id  The post when the caller knows it. WordPress finds none for the address of the blog
	 *                           page, or of the shop page of a shop plugin.
	 */
	public function remember( string $url, string $id, int $score, int $at, string $domain, ?int $problems, int $post_id = 0 ): void {
		$post_id = $post_id > 0 ? $post_id : PageUrl::post_id( $url );
		if ( 0 === $post_id || ! PageUrl::is_address_of( $url, $post_id ) ) {
			return;
		}
		$field = array(
			'post'     => $post_id,
			'id'       => strtolower( $id ),
			'score'    => $score,
			'problems' => $problems,
			'at'       => $at,
			'domain'   => $domain,
		);
		$old   = self::field( $post_id, $domain );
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
	 * @param int    $post_id Post ID.
	 * @param string $domain  The connected GenReady site, or ''.
	 */
	private static function field( int $post_id, string $domain ): ?array {
		$field = get_post_meta( $post_id, self::META, true );
		return is_array( $field ) && self::is_valid( $field ) && $field['post'] === $post_id && $field['domain'] === $domain ? $field : null;
	}

	/**
	 * Whether a field has each value in the right form.
	 *
	 * @param array $field Stored or new field.
	 */
	private static function is_valid( array $field ): bool {
		$score    = $field['score'] ?? null;
		$problems = $field['problems'] ?? null;
		return is_int( $field['post'] ?? null ) && is_int( $field['at'] ?? null ) && is_string( $field['domain'] ?? null )
			&& is_string( $field['id'] ?? null ) && 1 === preg_match( Reports::UUID, $field['id'] )
			&& is_int( $score ) && $score >= 0 && $score <= 100
			&& ( null === $problems || ( is_int( $problems ) && $problems >= 0 ) );
	}
}
