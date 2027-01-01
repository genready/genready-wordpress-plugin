<?php
/**
 * The problems of the whole site, from the last site scan.
 *
 * @package GenReady
 */

namespace GenReady\Admin;

use GenReady\Api\ApiError;
use GenReady\Api\Client;
use GenReady\Connection\TokenStore;
use GenReady\Support\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Reads GET /api/v1/domains/:id/fix-plan for the tab "Site issues" and keeps the trimmed list for 5 minutes.
 * It never starts a site scan: that happens on genready.ai.
 */
final class Issues {
	/** Transient with the list and the GenReady site it belongs to. */
	const CACHE = 'genready_issues_cache';
	/** Most page addresses of one problem. The server sends fewer today. */
	const MAX_URLS = 50;
	/** The severities of the server. */
	const SEVERITIES = array( 'critical', 'high', 'medium', 'low' );
	/** How the message of the server starts when a site has no result, and the state for it. */
	const REASONS = array(
		'No completed site analysis'                 => 'none',
		// A scan that a person starts on genready.ai waits until they choose the pages.
		'The site analysis is not finished (awaiting_curation)' => 'waiting',
		'The site analysis is not finished (paused)' => 'paused',
		'The site analysis is not finished'          => 'running',
		'The newest site analysis failed'            => 'failed',
	);

	/**
	 * Token storage.
	 *
	 * @var TokenStore
	 */
	private $store;
	/**
	 * API client.
	 *
	 * @var Client
	 */
	private $client;
	/**
	 * Reads the plan of the account.
	 *
	 * @var Reports
	 */
	private $reports;

	/**
	 * Set the parts.
	 *
	 * @param TokenStore $store   Token storage.
	 * @param Client     $client  API client.
	 * @param Reports    $reports Reads the plan of the account.
	 */
	public function __construct( TokenStore $store, Client $client, Reports $reports ) {
		$this->store   = $store;
		$this->client  = $client;
		$this->reports = $reports;
	}

	/**
	 * What the tab shows.
	 *
	 * @return array 'state' is disconnected, upgrade (no site scan on the free plan), none, waiting,
	 *               paused, running, failed, refused or error (both with 'message'), or list (with 'list', see summarize()). Each state
	 *               but disconnected has 'domain_id'.
	 */
	public function data(): array {
		$connection = $this->store->load();
		if ( null === $connection ) {
			return array( 'state' => 'disconnected' );
		}
		$domain_id = (string) ( $connection['domain_id'] ?? '' );
		$cache     = get_transient( self::CACHE );
		if ( is_array( $cache ) && ( $cache['domain_id'] ?? null ) === $domain_id && is_array( $cache['list'] ?? null ) ) {
			$list = $cache['list'];
		} else {
			$result = $this->client->request( 'GET', '/api/v1/domains/' . rawurlencode( $domain_id ) . '/fix-plan' );
			if ( ! $result instanceof ApiError && ! is_array( $result['actions'] ?? null ) ) {
				$result = new ApiError( 200, 'BAD_RESPONSE', '' ); // Without a list we do not know that there are no problems.
			}
			if ( $result instanceof ApiError ) {
				return $this->without_list( $result ) + array( 'domain_id' => $domain_id );
			}
			$list = self::summarize( $result );
			set_transient(
				self::CACHE,
				array(
					'domain_id' => $domain_id,
					'list'      => $list,
				),
				Reports::TTL
			);
		}
		return array(
			'state'     => 'list',
			'list'      => $list,
			'domain_id' => $domain_id,
		);
	}

	/**
	 * Whether the plan of the account has site scans. The free plan has none. True when the plan is not known.
	 */
	public function can_start(): bool {
		return 'free' !== ( $this->reports->account()['plan'] ?? null );
	}

	/**
	 * Forget the list, so the next load asks GenReady again.
	 */
	public function forget(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * The name of a severity. Plain text.
	 *
	 * @param string $severity One of SEVERITIES.
	 */
	public static function severity_label( string $severity ): string {
		$labels = array(
			'critical' => __( 'Critical', 'genready' ),
			'high'     => __( 'High', 'genready' ),
			'medium'   => __( 'Medium', 'genready' ),
			'low'      => __( 'Low', 'genready' ),
		);
		return $labels[ $severity ] ?? $labels['medium'];
	}

	/**
	 * How many pages have a problem. Plain text. The server estimates the number when it did not scan all pages.
	 *
	 * @param array $issue Problem with count and exact.
	 */
	public static function count_text( array $issue ): string {
		$count = $issue['count'];
		if ( 0 === $count ) {
			return __( 'Whole site', 'genready' );
		}
		/* translators: %s: number of pages. */
		$text = $issue['exact'] ? _n( '%s page', '%s pages', $count, 'genready' ) : _n( 'About %s page', 'About %s pages', $count, 'genready' );
		return sprintf( $text, number_format_i18n( $count ) );
	}

	/**
	 * Trim the answer of the server to the fields that the tab shows. The order of the server stays: the worst problem first.
	 *
	 * @param array $data The `data` of GET /domains/:id/fix-plan.
	 * @return array scanned_at (Unix time, or 0), pages and failed (numbers of pages), blocked (why a newer scan has no
	 *               result, or ''), unchecked (robots.txt could not be checked), and issues: id, name, severity, count,
	 *               exact, problem, how, urls, and fix (the key of a fix card, or null). All texts are plain text.
	 */
	public static function summarize( array $data ): array {
		$issues = array();
		foreach ( is_array( $data['actions'] ?? null ) ? $data['actions'] : array() as $action ) {
			if ( is_array( $action ) && is_string( $action['id'] ?? null ) && is_string( $action['metric'] ?? null ) ) {
				$issues[] = self::issue( $action );
			}
		}
		$issues  = self::join_access( $issues );
		$blocked = is_array( $data['blockedRun'] ?? null ) ? ( $data['blockedRun']['error'] ?? '' ) : '';
		$scanned = is_string( $data['analyzedAt'] ?? null ) ? strtotime( $data['analyzedAt'] ) : false;
		return array(
			'scanned_at' => false === $scanned ? 0 : $scanned,
			'pages'      => self::number( $data['completedPages'] ?? null ),
			'failed'     => self::number( $data['failedPages'] ?? null ),
			'blocked'    => self::line( $blocked ),
			'unchecked'  => true === ( $data['accessUnverified'] ?? false ),
			'issues'     => $issues,
		);
	}

	/**
	 * The server can report blocked search bots twice: for the site, without pages, and for the pages.
	 * They need the same fix, so the first one takes the pages of the second.
	 *
	 * @param array[] $issues Problems from issue().
	 * @return array[]
	 */
	private static function join_access( array $issues ): array {
		$at = array_flip( array_column( $issues, 'id' ) );
		if ( ! isset( $at['check-ai-access'], $at['issue-ai-access-rules'] ) ) {
			return $issues;
		}
		$site = $at['check-ai-access'];
		$page = $at['issue-ai-access-rules'];
		if ( array() === $issues[ $site ]['urls'] ) {
			$issues[ $site ]['urls'] = $issues[ $page ]['urls'];
		}
		unset( $issues[ $page ] );
		return array_values( $issues );
	}

	/**
	 * One problem.
	 *
	 * @param array $action Action of the server with an id and a metric.
	 */
	private static function issue( array $action ): array {
		$fix = null;
		if ( 'LLMs.txt' === $action['metric'] ) {
			$fix = 'llms';
		} elseif ( in_array( $action['id'], array( 'check-ai-access', 'issue-ai-access-rules' ), true ) ) {
			// Blocked search bots only. Blocked training bots are a choice of the owner.
			$fix = 'robots';
		}
		$problem = self::line( $action['problem'] ?? '' );
		$how     = Reports::how( $action['fix'] ?? '' );
		if ( '' === $problem ) {
			$problem = $how; // A tip has no problem text, so show the tip and not only its name.
			$how     = '';
		}
		$severity = $action['severity'] ?? '';
		return array(
			'id'       => $action['id'],
			'name'     => Text::cap( $action['metric'], 120 ),
			'severity' => in_array( $severity, self::SEVERITIES, true ) ? $severity : 'medium',
			'count'    => self::number( $action['affectedPageCount'] ?? null ),
			'exact'    => 'exact' === ( $action['confidence'] ?? '' ),
			'problem'  => $problem,
			'how'      => $how,
			'urls'     => array_slice( Text::strings( $action['verifyUrls'] ?? null ), 0, self::MAX_URLS ),
			'fix'      => $fix,
		);
	}

	/**
	 * The state when GenReady sent no list. A 404 has a reason in its message, and only "Domain not found"
	 * means that the site is gone from the account.
	 *
	 * @param ApiError $error The failure.
	 */
	private function without_list( ApiError $error ): array {
		$message = self::line( $error->message );
		if ( 404 !== $error->status || 'NOT_FOUND' !== $error->code || '' === $message || 'Domain not found' === $message ) {
			return array(
				'state'   => 'error',
				'message' => $error->user_message(),
			);
		}
		foreach ( self::REASONS as $start => $state ) {
			if ( 0 === strpos( $message, $start ) ) {
				return array( 'state' => 'none' === $state && ! $this->can_start() ? 'upgrade' : $state );
			}
		}
		return array(
			'state'   => 'refused',
			'message' => $message,
		);
	}

	/**
	 * A text of the server on one line.
	 *
	 * @param mixed $text Value.
	 */
	private static function line( $text ): string {
		return is_string( $text ) ? Text::cap( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ), Reports::MAX_REASON ) : '';
	}

	/**
	 * A number of pages, never below 0.
	 *
	 * @param mixed $value Value.
	 */
	private static function number( $value ): int {
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}
}
