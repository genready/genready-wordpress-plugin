<?php
/**
 * Plugin Name: GenReady E2E editor
 * Description: Test only. While the option e2e_editor is set, it answers for GenReady: a scan starts, its first read
 *              is not ready, the next one has the report. While e2e_classic is set, posts open in the classic editor.
 *              So editor.spec.ts needs no GenReady server and no other plugin.
 *
 * @package GenReady
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'use_block_editor_for_post',
	static function ( $use ) {
		return get_option( 'e2e_classic' ) ? false : $use;
	}
);

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! get_option( 'e2e_editor' ) ) {
			return $pre;
		}
		$answer = static function ( int $status, array $data ): array {
			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( array( 'data' => $data ) ),
				'response' => array(
					'code'    => $status,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		$path   = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		$scans  = (array) get_option( 'e2e_scans', array() );
		if ( '/api/v1/analyze' === $path ) {
			$body         = json_decode( (string) $args['body'], true );
			$id           = sprintf( '11111111-2222-4333-8444-%012d', count( $scans ) + 1 );
			$scans[ $id ] = array(
				'url'   => $body['url'],
				'reads' => 0,
			);
			update_option( 'e2e_scans', $scans, false );
			return $answer(
				202,
				array(
					'reportId'         => $id,
					'estimatedSeconds' => 5,
				)
			);
		}
		$id = basename( $path );
		if ( '/api/v1/reports/' . $id !== $path || ! isset( $scans[ $id ] ) ) {
			return $pre;
		}
		++$scans[ $id ]['reads'];
		update_option( 'e2e_scans', $scans, false );
		if ( 1 === $scans[ $id ]['reads'] ) {
			return $answer( 202, array( 'statusUrl' => '/api/v1/reports/' . $id ) );
		}
		$check = static function ( string $name, string $verdict, string $category ): array {
			return array(
				'name'        => $name,
				'verdict'     => $verdict,
				'category'    => $category,
				'description' => 'About ' . $name,
			);
		};
		return $answer(
			200,
			array(
				'reportId'     => $id,
				'url'          => $scans[ $id ]['url'],
				'completedAt'  => gmdate( 'c' ),
				'scores'       => array(
					'overall'      => 72,
					'content'      => 70,
					'crawlability' => 74,
					'details'      => array(
						'headingStructure' => $check( 'Heading Structure', 'fail', 'content' ),
						'sourceLinks'      => $check( 'Source Links', 'warn', 'content' ),
						'aiAccess'         => $check( 'AI Access', 'pass', 'crawlability' ),
					),
				),
				'fixChecklist' => array(
					array(
						'metric'  => 'Heading Structure',
						'problem' => 'The page has two h1 headings.',
						'fix'     => 'Use one <h1> for the title of the page.',
					),
				),
			)
		);
	},
	10,
	3
);
