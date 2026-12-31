<?php
namespace GenReady\Tests\Fixtures;

use Brain\Monkey\Functions;

/** The WordPress functions that the texts and the view of the tab "AI bots" call, and data for them. */
trait BotsScreen {
	/** 2026-12-27 12:00:00 UTC. */
	private $now = 1798372800;
	/** @var string The site's time zone. */
	private $site_zone = 'Europe/Sofia';

	private function stub_texts(): void {
		$escape = function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); };
		foreach ( array( 'esc_html', 'esc_attr', 'esc_html__', 'esc_attr__' ) as $name ) {
			Functions\when( $name )->alias( $escape );
		}
		foreach ( array( 'esc_html_e', 'esc_attr_e' ) as $name ) {
			Functions\when( $name )->alias( function ( $s ) use ( $escape ) { echo $escape( $s ); } );
		}
		Functions\when( 'esc_url' )->alias( $escape );
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( '_n' )->alias( function ( $one, $many, $n ) { return 1 === $n ? $one : $many; } );
		Functions\when( 'number_format_i18n' )->alias( function ( $n ) { return number_format( $n ); } );
		Functions\when( 'human_time_diff' )->alias( function ( $from, $to ) { return round( ( $to - $from ) / 86400 ) . ' days'; } );
		Functions\when( 'get_option' )->alias( function ( $name, $fallback = false ) { return 'date_format' === $name ? 'j F' : $fallback; } );
		Functions\when( 'wp_date' )->alias(
			function ( $format, $time, $zone = null ) {
				$date = new \DateTime( '@' . $time );
				$date->setTimezone( $zone ?? new \DateTimeZone( $this->site_zone ) );
				return $date->format( $format );
			}
		);
		Functions\when( 'wp_timezone_string' )->alias( function () { return $this->site_zone; } );
		Functions\when( 'wp_sprintf' )->alias(
			function ( $pattern, $list ) {
				$last = array_pop( $list );
				return $list ? implode( ', ', $list ) . ( count( $list ) > 1 ? ',' : '' ) . ' and ' . $last : (string) $last;
			}
		);
		Functions\when( 'admin_url' )->alias( function ( $path ) { return 'https://example.com/wp-admin/' . $path; } );
	}

	/** Report::data() of a site with the check on and nothing to say. */
	private function screen_data( array $changes = array() ): array {
		return array_merge(
			array(
				'available'        => true,
				'on'               => true,
				'mode'             => 'early',
				'problem'          => '',
				'counted_since'    => 0,
				'visits'           => 0,
				'refused'          => array(),
				'training'         => array(),
				'on_purpose'       => array(),
				'clear'            => array(),
				'unread'           => array(),
				'none'             => array(),
				'no_list'          => array(),
				'unsure'           => array(),
				'server_errors'    => array(),
				'rules'            => array(),
				'rules_readable'   => true,
				'rules_incomplete' => false,
				'early'            => array(),
				'proxy'            => array(),
				'caches'           => array(),
				'unconfirmed'      => 0,
				'low_memory'       => false,
				'visitors'         => null,
				'failed'           => array(),
			),
			$changes
		);
	}

	/** The list of visitors: ChatGPT, 2 days ago, and Googlebot. */
	private function screen_visitors( array $changes = array() ): array {
		return array_merge(
			array(
				'since'         => 0,
				'groups'        => array(
					'answers' => array( $this->screen_visitor() ),
					'engines' => array( $this->screen_visitor( array( 'bot' => 'Googlebot', 'label' => 'Googlebot', 'visits' => 3079, 'has_pages' => false ) ) ),
				),
				'none'          => array( 'Mistral' ),
				'logged'        => array(),
				'maybe'         => array(),
				'not_confirmed' => array(),
			),
			$changes
		);
	}

	private function screen_visitor( array $changes = array() ): array {
		return array_merge(
			array(
				'bot'       => 'ChatGPT-User',
				'label'     => 'ChatGPT',
				'visits'    => 115,
				'last_at'   => $this->now - 2 * 86400,
				'days'      => array_merge( array_fill( 0, 27, 0 ), array( 100, 0, 15 ) ),
				'has_pages' => true,
				'in_log'    => false,
			),
			$changes
		);
	}

	private function screen_line( array $changes = array() ): array {

		return array_merge(
			array(
				'key'      => 'Googlebot',
				'label'    => 'Googlebot',
				'names'    => array( 'Googlebot' ),
				'could_be' => array(),
				'shared'   => false,
				'refused'  => 230,
				'from_log' => 0,
				'total'    => 2130,
				'read'     => 1900,
				'status'   => 403,
				'later'    => false,
				'by'       => array( $this->screen_cause( 'alpha', 'Alpha Shield' ) ),
				'last_at'  => $this->now - 3 * 86400,
				'undo'     => false,
				'chosen'   => array(),
				'pages'    => array(),
			),
			$changes
		);
	}

	private function screen_cause( string $slug, string $name, string $rule = '' ): array {
		return array( 'slug' => $slug, 'name' => $name, 'rule' => $rule );
	}

	private function screen_tool( array $changes = array() ): array {
		return array_merge(
			array(
				'slug'      => 'wordfence',
				'file'      => 'wordfence-waf.php',
				'name'      => 'Wordfence Security',
				'log_read'  => true,
				'log_since' => 0,
				'log_empty' => false,
				'learning'  => false,
			),
			$changes
		);
	}

	/** Refusals that a log saw with the address of a proxy. */
	private function screen_proxy( array $changes = array() ): array {
		return array_merge(
			array(
				'slug'       => 'all-in-one-wp-security-and-firewall',
				'name'       => 'All-In-One Security (AIOS)',
				'kind'       => 'cloudflare',
				'count'      => 13,
				'last_at'    => $this->now - 3600,
				'rules'      => array( 'Block request strings' ),
				'googlebots' => 0,
				'counted'    => false,
			),
			$changes
		);
	}

	private function screen_rule( array $changes = array() ): array {
		return array_merge(
			array(
				'line'   => 41,
				'text'   => 'RewriteCond %{HTTP_USER_AGENT} (gpt|perplexity) [NC]',
				'bots'   => array( 'ChatGPT-User', 'PerplexityBot' ),
				'by'     => '',
				'labels' => array( 'ChatGPT', 'Perplexity' ),
				'warn'   => true,
				'file'   => '.htaccess',
			),
			$changes
		);
	}
}
