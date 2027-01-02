<?php
/**
 * REST routes of the panel in the editor.
 *
 * @package GenReady
 */

namespace GenReady\Editor;

use GenReady\Admin\Page;
use GenReady\Admin\RecentReports;
use GenReady\Admin\Reports;
use GenReady\Admin\Rest;
use GenReady\Admin\RestError;
use GenReady\Admin\ScoreCard;
use GenReady\Api\ApiError;
use GenReady\Connection\TokenStore;
use GenReady\Onboarding\AnonymousScans;
use GenReady\Onboarding\PageUrl;
use GenReady\Onboarding\RestArgs;

defined( 'ABSPATH' ) || exit;

/**
 * Starts a scan of the open post and reads its result. The address of the
 * page comes from WordPress, never from the request.
 */
final class EditorRest {
	/** Transient with the IDs of the scans that failed, the newest first. */
	const FAILED = 'genready_failed_scans';

	/**
	 * Token storage.
	 *
	 * @var TokenStore
	 */
	private $store;
	/**
	 * Starts a scan, as the Overview does.
	 *
	 * @var Rest
	 */
	private $rest;
	/**
	 * Report data.
	 *
	 * @var Reports
	 */
	private $reports;
	/**
	 * Scans made without an account.
	 *
	 * @var AnonymousScans
	 */
	private $scans;
	/**
	 * The scores that stay with their pages.
	 *
	 * @var PageScans
	 */
	private $pages;

	/**
	 * Build the routes.
	 *
	 * @param TokenStore     $store   Token storage.
	 * @param Rest           $rest    Starts a scan, as the Overview does.
	 * @param Reports        $reports Report data.
	 * @param AnonymousScans $scans   Scans made without an account.
	 * @param PageScans      $pages   The scores that stay with their pages.
	 */
	public function __construct( TokenStore $store, Rest $rest, Reports $reports, AnonymousScans $scans, PageScans $pages ) {
		$this->store   = $store;
		$this->rest    = $rest;
		$this->reports = $reports;
		$this->scans   = $scans;
		$this->pages   = $pages;
	}

	/**
	 * Register the routes. Hooked on rest_api_init.
	 */
	public function register(): void {
		$post = array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 1,
		);
		$scan = array(
			'type'              => 'string',
			'required'          => true,
			'validate_callback' => array( RestArgs::class, 'validate_scan_id' ),
		);
		$this->route( '/editor/scan', 'POST', 'scan', array( 'post' => $post ) );
		$this->route(
			'/editor/report',
			'GET',
			'report',
			array(
				'post' => $post,
				'scan' => $scan,
			)
		);
	}

	/**
	 * Only an administrator who may edit the post. A scan uses the credits of the account.
	 *
	 * @param \WP_REST_Request $request Request with the post ID.
	 */
	public static function permission( $request ): bool {
		return Rest::permission() && current_user_can( 'edit_post', (int) $request->get_param( 'post' ) );
	}

	/**
	 * Whether GenReady can load a post from the internet: it is public and has no password.
	 *
	 * @param \WP_Post $post The post.
	 */
	public static function is_open( \WP_Post $post ): bool {
		return '' === (string) $post->post_password && is_post_publicly_viewable( $post );
	}

	/**
	 * POST /editor/scan.
	 *
	 * @param \WP_REST_Request $request Request with the post ID.
	 * @return array|\WP_Error array( 'scan' => string ).
	 */
	public function scan( $request ) {
		$post = get_post( (int) $request->get_param( 'post' ) );
		if ( ! $post instanceof \WP_Post || ! self::is_open( $post ) ) {
			return RestError::make( __( 'Publish this page first. GenReady can scan only public pages.', 'genready' ), 'NOT_PUBLIC' );
		}
		$url = (string) get_permalink( $post );
		if ( ! PageUrl::is_on_site( $url ) ) {
			return RestError::make( __( 'GenReady can scan only the pages of this site.', 'genready' ), 'NOT_THIS_SITE' );
		}
		$result = $this->rest->start( $url );
		return is_array( $result ) ? array( 'scan' => strtolower( $result['report_id'] ?? $result['scan_id'] ) ) : $result;
	}

	/**
	 * GET /editor/report. Only a scan from the recent list or from the field of this post is read.
	 *
	 * @param \WP_REST_Request $request Request with the post ID and the scan ID.
	 * @return array|\WP_Error 'state' is pending, failed or gone (both with 'message'), or complete with 'last' (see
	 *                         summary()), 'problems' and 'link', the address of the full report.
	 */
	public function report( $request ) {
		$id      = strtolower( (string) $request->get_param( 'scan' ) );
		$post_id = (int) $request->get_param( 'post' );
		$time    = $this->times( $post_id )[ $id ] ?? null;
		if ( null === $time ) {
			return self::gone();
		}
		$state = $this->reports->page_report( $id );
		if ( $state instanceof ApiError ) {
			return RestError::from_api( $state );
		}
		if ( 'pending' === $state['state'] ) {
			return array( 'state' => 'pending' );
		}
		if ( 'failed' === $state['state'] ) {
			self::note_failed( $id );
			return array(
				'state'   => 'failed',
				'message' => $state['message'],
			);
		}
		if ( 'complete' !== $state['state'] ) {
			return self::gone();
		}
		$report   = $state['report'];
		$problems = array();
		foreach ( PageScans::problems( $report ) as $problem ) {
			$problems[] = $problem + array( 'label' => 'fail' === $problem['verdict'] ? __( 'Fail', 'genready' ) : __( 'Warning', 'genready' ) );
		}
		$this->keep( $post_id, $id, $report );
		return array(
			'state'    => 'complete',
			'last'     => self::summary(
				array(
					'id'       => $id,
					'score'    => $report['overall'],
					'problems' => count( $problems ),
					'at'       => $time > 0 ? $time : $report['scanned_at'],
				),
				$this->before( $post_id, $id )
			),
			'problems' => $problems,
			'link'     => null === $this->store->load() ? admin_url( 'options-general.php?page=' . Page::SLUG . '&scan=' . $id ) : $report['report_link'],
		);
	}

	/**
	 * Keep a result with the open post. Reports does the same for each report it reads, but it has only the address,
	 * and WordPress finds no post for the address of the blog page. A scan of another page is not kept.
	 *
	 * @param int    $post_id The open post.
	 * @param string $id      Report ID.
	 * @param array  $report  Report from Reports::summarize().
	 */
	private function keep( int $post_id, string $id, array $report ): void {
		$entry = array_column( $this->recent(), null, 'id' )[ $id ] ?? null;
		if ( null !== $entry && $entry['at'] > 0 ) {
			$this->pages->remember( $entry['url'], $id, PageScans::result( $report ), $entry['at'], $this->domain(), $post_id );
		}
	}

	/**
	 * The newest scan of a post, from the database. It makes no request. A scan that failed has no result, so the
	 * panel does not offer it.
	 *
	 * @param int $post_id Post ID.
	 * @return array See PageScans::latest().
	 */
	public function current( int $post_id ): array {
		$failed = self::failed();
		$recent = array_filter(
			$this->recent(),
			static function ( array $entry ) use ( $failed ): bool {
				return ! in_array( $entry['id'], $failed, true );
			}
		);
		return $this->pages->latest( $post_id, $this->domain(), $recent );
	}

	/**
	 * The scans that failed, by ID.
	 *
	 * @return string[]
	 */
	private static function failed(): array {
		$ids = get_transient( self::FAILED );
		return is_array( $ids ) ? $ids : array();
	}

	/**
	 * Remember that a scan failed, while it can be in the recent list.
	 *
	 * @param string $id Report ID.
	 */
	private static function note_failed( string $id ): void {
		$ids = array_diff( self::failed(), array( $id ) );
		set_transient( self::FAILED, array_slice( array_merge( array( $id ), $ids ), 0, RecentReports::MAX ), 30 * DAY_IN_SECONDS );
	}

	/**
	 * The connected GenReady site, or ''.
	 */
	private function domain(): string {
		$connection = $this->store->load();
		return is_array( $connection ) ? (string) ( $connection['domain_id'] ?? '' ) : '';
	}

	/**
	 * The scan before the newest scan of a post, from the database.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $id      The newest scan.
	 * @return array|null See PageScans::progress().
	 */
	public function before( int $post_id, string $id ): ?array {
		return $this->pages->progress( $id, $post_id, $this->domain(), $this->recent() );
	}

	/**
	 * What the panel shows of a scan.
	 *
	 * @param array|null $last   'last' of current(), or null.
	 * @param array|null $before before(), or null.
	 * @return array|null array( 'score', 'band', 'bandClass', 'problems', 'at', 'when', 'progress' ). The last one
	 *                    is from Progress::text().
	 */
	public static function summary( ?array $last, ?array $before = null ): ?array {
		if ( null === $last ) {
			return null;
		}
		$band = ScoreCard::band( $last['score'] );
		return array(
			'score'     => $last['score'],
			'band'      => $band['text'],
			'bandClass' => $band['class'],
			'problems'  => $last['problems'],
			'at'        => $last['at'],
			'when'      => self::date( $last['at'] ),
			'progress'  => Progress::text( $last['score'], $last['at'], $before ),
		);
	}

	/**
	 * A date in the format of the site, or ''.
	 *
	 * @param int $time Unix time, or 0.
	 */
	public static function date( int $time ): string {
		return $time > 0 ? (string) wp_date( (string) get_option( 'date_format' ), $time ) : '';
	}

	/**
	 * The recent scans of this account, or without an account.
	 *
	 * @return array[]
	 */
	private function recent(): array {
		return null === $this->store->load() ? $this->scans->all() : $this->reports->recent();
	}

	/**
	 * The start time of each scan that this post may read, by scan ID.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, int>
	 */
	private function times( int $post_id ): array {
		$last = $this->current( $post_id )['last'];
		return array_column( $this->recent(), 'at', 'id' ) + ( null === $last ? array() : array( $last['id'] => $last['at'] ) );
	}

	/**
	 * The answer for a scan that the plugin cannot read any more.
	 */
	private static function gone(): array {
		return array(
			'state'   => 'gone',
			'message' => __( 'The problems of this scan are no longer available. Scan the page again to see them.', 'genready' ),
		);
	}

	/**
	 * Register one route.
	 *
	 * @param string $path     Route path.
	 * @param string $method   HTTP method.
	 * @param string $callback Method of this class.
	 * @param array  $args     Arguments.
	 */
	private function route( string $path, string $method, string $callback, array $args ): void {
		register_rest_route(
			Rest::NS,
			$path,
			array(
				'methods'             => $method,
				'callback'            => array( $this, $callback ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => $args,
			)
		);
	}
}
