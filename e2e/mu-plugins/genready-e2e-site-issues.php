<?php
/**
 * Plugin Name: GenReady E2E site issues
 * Description: Test only. While the option e2e_site_issues is set, it answers the request for the last site scan, so
 *              issues.spec.ts needs no GenReady server.
 *
 * @package GenReady
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! get_option( 'e2e_site_issues' ) || false === strpos( (string) $url, '/api/v1/domains/d1/fix-plan' ) ) {
			return $pre;
		}
		$action = static function ( string $id, string $metric, string $severity, int $count, array $paths ): array {
			return array(
				'id'                => $id,
				'metric'            => $metric,
				'severity'          => $severity,
				'affectedPageCount' => $count,
				'confidence'        => 'exact',
				'problem'           => 'Problem of ' . $metric,
				'fix'               => 'Fix of ' . $metric,
				'verifyUrls'        => array_map( 'home_url', $paths ),
			);
		};
		$plan   = array(
			'analyzedAt'     => '2026-12-28T10:00:00.000Z',
			'completedPages' => 3,
			'failedPages'    => 0,
			'blockedRun'     => null,
			'actions'        => array(
				$action( 'check-ai-access', 'AI Access Rules', 'critical', 3, array() ),
				$action( 'issue-heading-structure', 'Heading Structure', 'high', 3, array( '/', '/pricing/', '/category/uncategorized/' ) ),
				$action( 'check-llms-txt-missing', 'LLMs.txt', 'medium', 0, array() ),
			),
		);
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'data' => $plan ) ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);
