<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use Brain\Monkey\Functions;
use GenReady\Bots\Check;
use GenReady\Bots\Lists;
use GenReady\Bots\Report;
use GenReady\Bots\ServerRules;
use GenReady\Bots\VisitStore;
use GenReady\Tests\Fixtures\FakeAllInOneSecurity;
use GenReady\Tests\Fixtures\FakeCaches;
use GenReady\Tests\Fixtures\FakeCheck;
use GenReady\Tests\Fixtures\FakeFirewall;
use GenReady\Tests\Fixtures\FakeWordfence;
use GenReady\Tests\Fixtures\ReportDb;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/report-doubles.php';

/** A site with real counts (VisitStore on a double of $wpdb) and doubles for the other parts. */
abstract class ReportTestCase extends TestCase {
	/** 2026-12-27 12:00:00 UTC. */
	const NOW = 1798372800;
	/** 2026-12-21 00:00:00 UTC: the first day of the window. */
	const SINCE = 1797811200;

	const AIOS = 'all-in-one-wp-security-and-firewall';

	/** @var ReportDb */
	protected $db;
	/** @var FakeCheck */
	protected $check;
	/** @var FakeWordfence */
	protected $wordfence;
	/** @var FakeAllInOneSecurity */
	protected $aios;
	/** @var FakeFirewall */
	protected $firewall;
	/** @var FakeCaches */
	protected $caches;
	/** @var ServerRules|null Null: the real class on the folder of the test. */
	protected $rules = null;
	/** @var array Site values that a test changes. */
	protected $site = array();
	/** @var array Options. */
	protected $options = array();
	/** @var array Answer of get_plugins(). */
	protected $plugins = array();
	/** @var bool */
	protected $multisite = false;
	/** @var string Folder of WordPress, new for each test. */
	protected $root;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->db = new ReportDb();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test double for $wpdb.
		$GLOBALS['wpdb'] = $this->db;
		$this->root      = sys_get_temp_dir() . '/genready-report-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->root );
		Functions\when( 'is_multisite' )->alias( function () { return $this->multisite; } );
		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) {
				return $this->options[ $name ] ?? $fallback;
			}
		);
		Functions\when( 'get_plugins' )->alias( function () { return $this->plugins; } );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( '__' )->returnArg( 1 );
		$this->plugins   = array(
			'wordfence/wordfence.php' => array( 'Name' => 'Wordfence Security' ),
			self::AIOS . '/wp-security.php' => array( 'Name' => 'All-In-One Security (AIOS)' ),
			'alpha/alpha.php' => array( 'Name' => 'Alpha Shield' ),
		);
		$this->check     = new FakeCheck();
		$this->firewall  = new FakeFirewall();
		$this->caches    = new FakeCaches();
		$lists           = new Lists();
		$this->wordfence = new FakeWordfence( $lists );
		$this->aios      = new FakeAllInOneSecurity( $lists );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		foreach ( array( '/core/.htaccess', '/.htaccess' ) as $file ) {
			if ( file_exists( $this->root . $file ) ) {
				unlink( $this->root . $file );
			}
		}
		if ( is_dir( $this->root . '/core' ) ) {
			rmdir( $this->root . '/core' );
		}
		rmdir( $this->root );
		Monkey\tearDown();
		parent::tearDown();
	}

	protected function data(): array {
		$site   = array_merge(
			array(
				'included'    => array( $this->root . '/index.php', $this->root . '/wp-settings.php' ),
				'abspath'     => $this->root . '/',
				'plugins_dir' => $this->root . '/wp-content/plugins',
				'software'    => 'Apache/2.4',
				'memory'      => 256 * 1048576,
			),
			$this->site
		);
		$rules  = $this->rules ?? new ServerRules( $this->root . '/' );
		$report = new Report( $this->check, new VisitStore(), $rules, $this->firewall, $this->wordfence, $this->aios, $this->caches, $site );
		return $report->data( self::NOW );
	}

	/** Store visits, by default confirmed pages that were read today. */
	protected function visits( string $bot, int $count, array $changes = array() ): void {
		$this->db->visits[] = array_merge(
			array( 'day' => '2026-12-27', 'bot' => $bot, 'confirmed' => 1, 'outcome' => 'read', 'status' => 200, 'blocked_by' => '', 'path' => '', 'visits' => $count, 'last_at' => self::NOW - 500 ),
			$changes
		);
	}

	protected function refusals( string $bot, int $count, string $by = '', array $changes = array() ): void {
		$this->visits( $bot, $count, array_merge( array( 'outcome' => 'refused', 'status' => 403, 'blocked_by' => $by ), $changes ) );
	}

	/** A 503. */
	protected function later( string $bot, int $count, string $by, array $changes = array() ): void {
		$this->visits( $bot, $count, array_merge( array( 'outcome' => 'server_error', 'status' => 503, 'blocked_by' => $by ), $changes ) );
	}

	/** The check was on before the window started: one old visit that no test counts. */
	protected function counted_long_ago(): void {
		$this->visits( 'CCBot', 1, array( 'day' => '2026-12-10' ) );
	}

	/** A firewall that runs before WordPress. */
	protected function early( string $slug, string $file = 'waf.php' ): void {
		$this->firewall->tools[] = array( 'slug' => $slug, 'file' => $file );
	}

	/** Wordfence runs early and its log has these rows. */
	protected function wordfence_log( array $rows, array $changes = array() ): void {
		$this->early( 'wordfence', 'wordfence-waf.php' );
		$this->wordfence->answer = array_merge( array( 'rows' => $rows, 'proxy' => array(), 'oldest' => self::SINCE - 86400 ), $changes );
	}

	protected function wordfence_row( string $bot, int $count, int $status = 503, string $reason = 'IP Range not allowed' ): array {
		return array( 'bot' => $bot, 'status' => $status, 'count' => $count, 'reason' => $reason, 'last_at' => self::NOW - 60 );
	}

	/** The answer of the log of All In One Security. */
	protected function aios_log( array $rows, array $changes = array() ): void {
		$this->aios->answer = array_merge( array( 'rows' => $rows, 'proxy' => array(), 'oldest' => self::SINCE - 86400 ), $changes );
	}

	protected function aios_row( string $list, int $count, string $rule = 'Block fake Googlebots' ): array {
		return array( 'list' => $list, 'count' => $count, 'rule' => $rule, 'last_at' => self::NOW - 60 );
	}

	/** Rows of a log with the address of a proxy. */
	protected function proxy_rows( int $count, string $kind = 'cloudflare', array $rules = array( 'Block request strings' => 4 ) ): array {
		return array( 'kind' => $kind, 'count' => $count, 'last_at' => self::NOW - 60, 'rules' => $rules );
	}

	/** The line with this key, from any of the three groups. */
	protected function line( array $data, string $key ): array {
		foreach ( array( 'refused', 'training', 'on_purpose' ) as $group ) {
			foreach ( $data[ $group ] as $line ) {
				if ( $key === $line['key'] ) {
					return $line;
				}
			}
		}
		$this->fail( "No line $key" );
	}

	protected function keys( array $lines ): array {
		return array_column( $lines, 'key' );
	}
}
