<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use Brain\Monkey\Functions;
use GenReady\Bots\VisitStore;
use GenReady\Tests\Fixtures\RecordingWpdb;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/RecordingWpdb.php';

class VisitStoreTest extends TestCase {
	/** 2026-12-27 12:00:00 UTC. */
	const NOW = 1798372800;

	/** @var RecordingWpdb */
	private $db;
	/** @var VisitStore */
	private $store;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->db = new RecordingWpdb();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test double for $wpdb.
		$GLOBALS['wpdb'] = $this->db;
		$this->store     = new VisitStore();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function visit( array $changes = array() ): array {
		return array_merge(
			array(
				'bot'        => 'GPTBot',
				'confirmed'  => true,
				'outcome'    => 'refused',
				'status'     => 403,
				'blocked_by' => 'wordfence',
				'path'       => '/blog/post',
			),
			$changes
		);
	}

	/** The one INSERT of a test. */
	private function insert(): string {
		$inserts = $this->db->starting( 'INSERT' );
		$this->assertCount( 1, $inserts );
		return $inserts[0];
	}

	public function test_a_visit_adds_one_with_one_statement(): void {
		$this->db->day_rows = 5;
		$this->store->add( $this->visit(), self::NOW );
		$this->assertSame(
			"INSERT INTO wp_genready_bot_visits (day, bot, confirmed, outcome, status, blocked_by, path_hash, path, visits, last_at) VALUES ('2026-12-27', 'GPTBot', 1, 'refused', 403, 'wordfence', '" . md5( '/blog/post' ) . "', '/blog/post', 1, " . self::NOW . ') ON DUPLICATE KEY UPDATE visits = visits + 1, last_at = VALUES(last_at)',
			$this->insert()
		);
		$this->assertCount( 2, $this->db->statements, 'One count, then one insert. No delete.' );
	}

	public function test_exists_only_looks(): void {
		$this->assertTrue( $this->store->exists() );
		$this->db->table_exists = false;
		$this->assertFalse( $this->store->exists() );
		$this->assertCount( 2, $this->db->statements );
		$this->assertCount( 2, $this->db->starting( 'SHOW TABLES' ) );
		unset( $GLOBALS['wpdb'] );
		$this->assertFalse( $this->store->exists() );
	}

	public function test_the_day_is_utc(): void {
		$now = strtotime( '2026-12-28T00:30:00+02:00' );
		$this->store->add( $this->visit(), $now );
		$this->assertStringContainsString( "VALUES ('2026-12-27', ", $this->insert() );
	}

	public function test_unconfirmed_visits_are_stored_as_zero(): void {
		$this->store->add( $this->visit( array( 'confirmed' => false ) ), self::NOW );
		$this->assertStringContainsString( "'GPTBot', 0, 'refused'", $this->insert() );
	}

	/** @dataProvider no_path_cases */
	public function test_google_bing_and_unconfirmed_store_no_path( string $bot, bool $confirmed ): void {
		$this->store->add( $this->visit( array( 'bot' => $bot, 'confirmed' => $confirmed ) ), self::NOW );
		$this->assertStringContainsString( "'', '', 1, " . self::NOW . ')', $this->insert() );
		$this->assertStringNotContainsString( '/blog/post', $this->insert() );
	}

	public function no_path_cases(): array {
		return array(
			'Googlebot'   => array( 'Googlebot', true ),
			'bingbot'     => array( 'bingbot', true ),
			'unconfirmed' => array( 'GPTBot', false ),
		);
	}

	public function test_the_query_string_is_removed(): void {
		$this->store->add( $this->visit( array( 'path' => '/a?token=x#y' ) ), self::NOW );
		$this->assertStringContainsString( "'" . md5( '/a' ) . "', '/a', 1,", $this->insert() );
		$this->assertStringNotContainsString( 'token', $this->insert() );
	}

	public function test_the_fragment_is_removed(): void {
		$this->store->add( $this->visit( array( 'path' => '/a#secret' ) ), self::NOW );
		$this->assertStringContainsString( "'/a', 1,", $this->insert() );
		$this->assertStringNotContainsString( 'secret', $this->insert() );
	}

	public function test_a_broken_path_is_cut_and_cleaned(): void {
		$this->store->add( $this->visit( array( 'path' => "/\0\xff" . str_repeat( 'a', 5000 ) ) ), self::NOW );
		$path = $this->stored_path();
		$this->assertSame( 1, preg_match( '//u', $path ), 'Valid UTF-8.' );
		$this->assertSame( 500, strlen( $path ) );
		$this->assertStringStartsWith( '/aaa', $path );
		$this->assertStringNotContainsString( "\0", $this->insert() );
		$this->assertStringContainsString( md5( $path ), $this->insert(), 'The hash is the md5 of the stored path.' );
	}

	public function test_a_long_path_is_cut_in_characters_and_never_inside_one(): void {
		$this->store->add( $this->visit( array( 'path' => '/' . str_repeat( "\u{00E9}\u{1F600}", 600 ) ) ), self::NOW );
		$path = $this->stored_path();
		$this->assertSame( 1, preg_match( '//u', $path ) );
		$this->assertSame( 500, preg_match_all( '/./su', $path ) );
		$this->assertStringStartsWith( "/\u{00E9}\u{1F600}", $path );
	}

	public function test_control_characters_leave_the_path(): void {
		$this->store->add( $this->visit( array( 'path' => "/a\r\nb\tc\x7f" ) ), self::NOW );
		$this->assertSame( '/abc', $this->stored_path() );
	}

	public function test_a_path_that_is_no_path_is_stored_as_none(): void {
		$this->store->add( $this->visit( array( 'path' => 'http://evil.example/x' ) ), self::NOW );
		$this->assertStringContainsString( "'', '', 1, ", $this->insert() );
	}

	public function test_values_go_through_prepare(): void {
		$this->store->add( $this->visit( array( 'path' => "/it's", 'blocked_by' => "x' OR '1" ) ), self::NOW );
		$this->assertStringContainsString( "'/it\\'s'", $this->insert() );
		$this->assertStringContainsString( "'x\\' OR \\'1'", $this->insert() );
	}

	/** The stored path of the one insert: the 8th value. */
	private function stored_path(): string {
		$this->assertSame( 1, preg_match( "/'[0-9a-f]{32}', '((?:[^'\\\\]|\\\\.)*)', 1, \\d+\\) ON DUPLICATE/s", $this->insert(), $m ) );
		return stripslashes( $m[1] );
	}

	public function test_after_2000_rows_a_new_page_goes_to_the_empty_path(): void {
		$this->db->day_rows = 2000;
		$this->store->add( $this->visit(), self::NOW );
		$this->assertStringContainsString( "'wordfence', '', '', 1, " . self::NOW . ')', $this->insert() );
		$this->assertStringContainsString( "'GPTBot', 1, 'refused', 403", $this->insert(), 'Bot, outcome and status stay.' );
	}

	public function test_before_2000_rows_the_page_is_kept(): void {
		$this->db->day_rows = 1999;
		$this->store->add( $this->visit(), self::NOW );
		$this->assertStringContainsString( "'/blog/post', 1,", $this->insert() );
	}

	public function test_the_first_visit_of_a_day_deletes_old_rows(): void {
		$this->db->day_rows = 0;
		$this->store->add( $this->visit(), self::NOW );
		$this->assertSame( array( "DELETE FROM wp_genready_bot_visits WHERE day < '2026-11-27'" ), $this->db->starting( 'DELETE' ) );
	}

	public function test_a_later_visit_of_the_day_deletes_nothing(): void {
		$this->db->day_rows = 1;
		$this->store->add( $this->visit(), self::NOW );
		$this->assertSame( array(), $this->db->starting( 'DELETE' ) );
	}

	public function test_delete_old_keeps_30_days(): void {
		$this->store->delete_old( self::NOW );
		$this->assertSame( array( "DELETE FROM wp_genready_bot_visits WHERE day < '2026-11-27'" ), $this->db->statements );
	}

	public function test_a_database_error_prints_nothing(): void {
		$this->db->day_rows    = 5;
		$this->db->suppressing = true; // The old value comes back, not a plain false.
		$this->db->throw_on    = 'INSERT';
		$this->store->add( $this->visit(), self::NOW );
		$this->assertTrue( $this->db->suppressing, 'The old value is back after a throw.' );
		$this->assertSame( array( true, true ), $this->db->suppress_calls );
		$this->assertSame( array( true, true ), $this->db->suppressed_during );
	}

	public function test_errors_are_suppressed_during_every_statement_and_restored(): void {
		$this->store->add( $this->visit(), self::NOW );
		$this->assertCount( 3, $this->db->statements );
		$this->assertSame( array( true, true, true ), $this->db->suppressed_during );
		$this->assertFalse( $this->db->suppressing );
		$this->assertSame( array( true, false ), $this->db->suppress_calls );
	}

	public function test_add_without_a_database_does_nothing(): void {
		unset( $GLOBALS['wpdb'] );
		$this->store->add( $this->visit(), self::NOW );
		$this->assertSame( array(), $this->db->statements );
	}

	/** @dataProvider bad_visits */
	public function test_a_wrong_visit_stores_nothing( array $visit, int $now ): void {
		$this->store->add( $visit, $now );
		$this->assertSame( array(), $this->db->statements );
	}

	public function bad_visits(): array {
		$ok = array(
			'bot'       => 'GPTBot',
			'outcome'   => 'refused',
			'status'    => 403,
			'confirmed' => true,
		);
		$bad = function ( array $changes ) use ( $ok ) {
			return array( array_merge( $ok, $changes ), self::NOW );
		};
		$without = function ( string $key ) use ( $ok ) {
			unset( $ok[ $key ] );
			return array( $ok, self::NOW );
		};
		return array(
			'no bot'             => $without( 'bot' ),
			'no outcome'         => $without( 'outcome' ),
			'no status'          => $without( 'status' ),
			'unknown bot'        => $bad( array( 'bot' => 'EvilBot' ) ),
			'bot is an array'    => $bad( array( 'bot' => array( 'GPTBot' ) ) ),
			'bot in lower case'  => $bad( array( 'bot' => 'gptbot' ) ),
			'unknown outcome'    => $bad( array( 'outcome' => 'banana' ) ),
			'empty outcome'      => $bad( array( 'outcome' => '' ) ),
			'status 99'          => $bad( array( 'status' => 99 ) ),
			'status 600'         => $bad( array( 'status' => 600 ) ),
			'status is text'     => $bad( array( 'status' => 'abc' ) ),
			'status is null'     => $bad( array( 'status' => null ) ),
			'no time'            => array( $ok, 0 ),
			'negative time'      => array( $ok, -5 ),
		);
	}

	public function test_a_wrong_optional_value_becomes_empty_and_the_count_stays(): void {
		$this->store->add( $this->visit( array( 'blocked_by' => str_repeat( 'p', 101 ), 'path' => array( 'x' ) ) ), self::NOW );
		$this->assertStringContainsString( "403, '', '', '', 1, ", $this->insert() );
	}

	public function test_a_very_long_folder_name_becomes_empty_without_a_regex(): void {
		$this->store->add( $this->visit( array( 'blocked_by' => str_repeat( 'p', 1000000 ) ) ), self::NOW );
		$this->assertStringContainsString( "403, '', ", $this->insert() );
	}

	/**
	 * A separate process, because PHP keeps a compiled pattern with its JIT setting.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_failure_in_the_cleaning_of_the_visit_does_not_escape_add(): void {
		// Without the JIT, a backtrack limit of 1 makes preg_match_all() fail on any text. The double has no PCRE call in prepare().
		$jit       = ini_set( 'pcre.jit', '0' );
		$backtrack = ini_set( 'pcre.backtrack_limit', '1' );
		try {
			$this->store->add( $this->visit(), self::NOW );
		} finally {
			ini_set( 'pcre.jit', (string) $jit );
			ini_set( 'pcre.backtrack_limit', (string) $backtrack );
		}
		$this->assertSame( array(), $this->db->statements, 'Nothing is stored, not even a row with a lost path.' );
		$this->assertFalse( $this->db->suppressing );
	}

	public function test_a_folder_name_with_a_control_character_becomes_empty(): void {
		$this->store->add( $this->visit( array( 'blocked_by' => "bad\nname" ) ), self::NOW );
		$this->assertStringContainsString( "403, '', ", $this->insert() );
	}

	public function test_add_ignores_keys_it_does_not_know(): void {
		$this->store->add( $this->visit( array( 'ip' => '203.0.113.9', 'remote_addr' => '198.51.100.7', 'user_agent' => 'GPTBot/1.0' ) ), self::NOW );
		$all = implode( "\n", $this->db->statements );
		foreach ( array( '203.0.113.9', '198.51.100.7', 'GPTBot/1.0', 'ip' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, str_replace( 'blocked_by', '', $all ) );
		}
	}

	public function test_install_runs_dbdelta_and_checks_the_table(): void {
		$sql = '';
		Functions\when( 'dbDelta' )->alias(
			function ( $query ) use ( &$sql ) {
				$sql = $query;
				return array();
			}
		);
		$this->assertTrue( $this->store->install() );
		$this->assertStringStartsWith( 'CREATE TABLE wp_genready_bot_visits (', $sql );
		$this->assertSame( array( "SHOW TABLES LIKE 'wp\\\\_genready\\\\_bot\\\\_visits'" ), $this->db->statements );
	}

	public function test_install_is_false_when_the_table_does_not_exist_after_dbDelta(): void {
		Functions\when( 'dbDelta' )->justReturn( array() );
		$this->db->table_exists = false;
		$this->assertFalse( $this->store->install() );
	}

	public function test_install_is_false_when_dbdelta_throws(): void {
		Functions\when( 'dbDelta' )->alias(
			function () {
				throw new \RuntimeException( 'x' );
			}
		);
		$this->assertFalse( $this->store->install() );
	}

	public function test_the_table_is_made_in_the_format_of_dbdelta(): void {
		$sql = $this->schema();
		$this->assertStringContainsString( "\n\tday date NOT NULL,\n", $sql );
		$this->assertStringContainsString( "\n\tpath varchar(500) NOT NULL,\n", $sql );
		$this->assertMatchesRegularExpression( '/\n\tPRIMARY KEY  \(day,bot,confirmed,outcome,status,blocked_by,path_hash\)\n\)/', $sql );
		$this->assertStringEndsWith( ') DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;', $sql, 'Charset and collate follow the site.' );
	}

	/**
	 * The key is 3 + 24*4 + 1 + 12*4 + 2 + 100*4 + 32*4 = 678 bytes in utf8mb4:
	 * under 767 (old InnoDB), under 1,000 (MyISAM) and under 3,072 (InnoDB).
	 * The widest column, blocked_by, is 400 bytes, under the 767 limit of one column.
	 */
	public function test_the_key_is_under_767_bytes_in_utf8mb4(): void {
		$sql   = $this->schema();
		$bytes = array(
			'date'     => 3,
			'tinyint'  => 1,
			'smallint' => 2,
		);
		preg_match( '/PRIMARY KEY  \(([^)]+)\)/', $sql, $key );
		$total = 0;
		foreach ( explode( ',', $key[1] ) as $column ) {
			$this->assertSame( 1, preg_match( '/\n\t' . $column . ' (\w+)(?:\((\d+)\))? /', $sql, $m ), $column );
			if ( isset( $bytes[ $m[1] ] ) ) {
				$width = $bytes[ $m[1] ];
			} else {
				$this->assertContains( $m[1], array( 'varchar', 'char' ) );
				$width = 4 * (int) $m[2];
			}
			$this->assertLessThanOrEqual( 400, $width );
			$total += $width;
		}
		$this->assertSame( 678, $total );
		$this->assertLessThan( 767, $total );
	}

	/**
	 * What DESCRIBE gives on MariaDB and on MySQL before 8.0.19 for each column. dbDelta
	 * compares this text with ours and runs ALTER TABLE on every difference.
	 */
	public function test_every_column_type_is_the_text_that_describe_gives(): void {
		$describe = array(
			'day'        => 'date',
			'bot'        => 'varchar(24)',
			'confirmed'  => 'tinyint(1)',
			'outcome'    => 'varchar(12)',
			'status'     => 'smallint(5) unsigned',
			'blocked_by' => 'varchar(100)',
			'path_hash'  => 'char(32)',
			'path'       => 'varchar(500)',
			'visits'     => 'int(10) unsigned',
			'last_at'    => 'int(10) unsigned',
		);
		$sql      = $this->schema();
		preg_match_all( '/^\t(\w+) (.+?) NOT NULL,$/m', $sql, $found, PREG_SET_ORDER );
		$ours = array();
		foreach ( $found as $column ) {
			$ours[ $column[1] ] = $column[2];
		}
		$this->assertSame( $describe, $ours );
		$this->assertStringNotContainsString( 'DEFAULT', str_replace( 'DEFAULT CHARACTER SET', '', $sql ), 'A default would be compared by dbDelta too.' );
		foreach ( $describe as $type ) {
			$this->assertSame( strtolower( $type ), $type, 'Types are in lower case.' );
		}
	}

	private function schema(): string {
		$sql = '';
		Functions\when( 'dbDelta' )->alias(
			function ( $query ) use ( &$sql ) {
				$sql = $query;
				return array();
			}
		);
		$this->store->install();
		return $sql;
	}

	public function test_drop_removes_the_table(): void {
		$this->store->drop();
		$this->assertSame( array( 'DROP TABLE IF EXISTS wp_genready_bot_visits' ), $this->db->statements );
		$this->assertSame( array( true ), $this->db->suppressed_during );
	}

	public function test_the_table_name_follows_the_prefix(): void {
		$this->db->prefix = 'site2_';
		$this->store->delete_old( self::NOW );
		$this->assertStringStartsWith( 'DELETE FROM site2_genready_bot_visits ', $this->db->statements[0] );
	}

	public function test_totals_group_the_rows_and_give_numbers(): void {
		$this->db->results = array(
			array(
				'bot'        => 'GPTBot',
				'confirmed'  => '1',
				'outcome'    => 'refused',
				'status'     => '403',
				'blocked_by' => 'wordfence',
				'visits'     => '12',
				'last_at'    => '1798372800',
			),
		);
		$rows = $this->store->totals( '2026-12-01' );
		$this->assertSame(
			array(
				array(
					'bot'        => 'GPTBot',
					'confirmed'  => true,
					'outcome'    => 'refused',
					'status'     => 403,
					'blocked_by' => 'wordfence',
					'visits'     => 12,
					'last_at'    => 1798372800,
				),
			),
			$rows
		);
		$this->assertSame(
			"SELECT bot, confirmed, outcome, status, blocked_by, SUM(visits) AS visits, MAX(last_at) AS last_at FROM wp_genready_bot_visits WHERE day >= '2026-12-01' GROUP BY bot, confirmed, outcome, status, blocked_by ORDER BY bot, outcome, status, blocked_by",
			$this->db->statements[0]
		);
	}

	public function test_totals_tell_a_failure_from_an_empty_table(): void {
		$this->assertSame( array(), $this->store->totals( '2026-12-01' ) );
		$this->db->statements = array();
		$this->assertNull( $this->store->totals( "2026-12-01' OR 1=1" ) );
		$this->assertSame( array(), $this->db->statements );
		$this->db->throw_on = 'SELECT';
		$this->assertNull( $this->store->totals( '2026-12-01' ) );
		$this->assertFalse( $this->db->suppressing );
	}

	public function test_refused_pages_give_paths_with_most_refusals_first(): void {
		$this->db->results = array(
			array( 'path' => '/a', 'visits' => '9' ),
			array( 'path' => '/b', 'visits' => '2' ),
		);
		$this->assertSame( array( '/a', '/b' ), $this->store->refused_pages( 'GPTBot', '2026-12-01', 10 ) );
		$this->assertSame(
			"SELECT path, SUM(visits) AS visits FROM wp_genready_bot_visits WHERE bot = 'GPTBot' AND day >= '2026-12-01' AND outcome = 'refused' AND confirmed = 1 AND path_hash <> '' GROUP BY path_hash, path ORDER BY visits DESC, path ASC LIMIT 10",
			$this->db->statements[0]
		);
	}

	public function test_refused_pages_cap_the_limit_and_refuse_wrong_input(): void {
		$this->store->refused_pages( 'GPTBot', '2026-12-01', 100000 );
		$this->assertStringEndsWith( 'LIMIT 1000', $this->db->statements[0] );
		$this->assertSame( array(), $this->store->refused_pages( 'GPTBot', '2026-12-01', 0 ) );
		$this->assertSame( array(), $this->store->refused_pages( 'GPTBot', 'yesterday', 5 ) );
		$this->assertSame( array(), $this->store->refused_pages( 'EvilBot', '2026-12-01', 5 ) );
		$this->assertCount( 1, $this->db->statements );
	}

	public function test_first_day_asks_for_the_oldest_day(): void {
		$this->assertSame( '', $this->store->first_day(), 'The answer of the double is no day.' );
		$this->assertSame( array( 'SELECT MIN(day) FROM wp_genready_bot_visits' ), $this->db->statements );
		unset( $GLOBALS['wpdb'] );
		$this->assertSame( '', $this->store->first_day() );
	}

	public function test_days_give_one_row_for_each_day_and_bot(): void {
		$this->db->results = array( array( 'day' => '2026-12-26', 'bot' => 'GPTBot', 'confirmed' => '1', 'visits' => '7', 'last_at' => '1798300000' ) );
		$this->assertSame(
			array( array( 'day' => '2026-12-26', 'bot' => 'GPTBot', 'confirmed' => true, 'visits' => 7, 'last_at' => 1798300000 ) ),
			$this->store->days( '2026-11-28' )
		);
		$this->assertSame(
			array( "SELECT day, bot, confirmed, SUM(visits) AS visits, MAX(last_at) AS last_at FROM wp_genready_bot_visits WHERE day >= '2026-11-28' GROUP BY day, bot, confirmed ORDER BY day, bot, confirmed" ),
			$this->db->statements
		);
	}

	public function test_days_tell_a_failure_from_an_empty_table(): void {
		$this->assertSame( array(), $this->store->days( '2026-11-28' ) );
		$this->db->last_error = 'Table is marked as crashed';
		$this->assertNull( $this->store->days( '2026-11-28' ) );
		$this->db->statements = array();
		$this->assertNull( $this->store->days( 'yesterday' ) );
		$this->assertSame( array(), $this->db->statements );
	}

	public function test_pages_are_the_newest_first_and_only_confirmed(): void {
		$this->db->day_rows = 4;
		$this->db->results  = array( array( 'path' => '/a/', 'outcome' => 'not_found', 'status' => '404', 'visits' => '3', 'last_at' => '1798300000' ) );
		$this->assertSame(
			array(
				'pages'        => array( array( 'path' => '/a/', 'outcome' => 'not_found', 'status' => 404, 'visits' => 3, 'last_at' => 1798300000 ) ),
				'without_page' => 4,
			),
			$this->store->pages( 'GPTBot', '2026-11-28', 20 )
		);
		$this->assertSame(
			array(
				"SELECT path, outcome, status, SUM(visits) AS visits, MAX(last_at) AS last_at FROM wp_genready_bot_visits WHERE bot = 'GPTBot' AND day >= '2026-11-28' AND confirmed = 1 AND path_hash <> '' GROUP BY path_hash, path, outcome, status ORDER BY last_at DESC, path ASC LIMIT 20",
				"SELECT SUM(visits) FROM wp_genready_bot_visits WHERE bot = 'GPTBot' AND day >= '2026-11-28' AND confirmed = 1 AND path_hash = ''",
			),
			$this->db->statements
		);
	}

	public function test_pages_tell_a_failure_from_no_pages(): void {
		$this->assertSame( array( 'pages' => array(), 'without_page' => 0 ), $this->store->pages( 'GPTBot', '2026-11-28', 20 ) );
		$this->db->last_error = 'Table is marked as crashed';
		$this->assertNull( $this->store->pages( 'GPTBot', '2026-11-28', 20 ) );
	}

	/** @dataProvider wrong_page_questions */
	public function test_pages_refuse_wrong_input( string $bot, string $day, int $limit ): void {
		$this->assertNull( $this->store->pages( $bot, $day, $limit ) );
		$this->assertSame( array(), $this->db->statements );
	}

	public function wrong_page_questions(): array {
		return array(
			'unknown bot' => array( 'Nobody', '2026-11-28', 20 ),
			'Google'      => array( 'Googlebot', '2026-11-28', 20 ),
			'Bing'        => array( 'bingbot', '2026-11-28', 20 ),
			'no day'      => array( 'GPTBot', "2026-11-28' OR 1=1", 20 ),
			'no limit'    => array( 'GPTBot', '2026-11-28', 0 ),
		);
	}

	public function test_pages_cap_the_limit(): void {
		$this->store->pages( 'GPTBot', '2026-11-28', 5000 );
		$this->assertStringEndsWith( 'LIMIT 1000', $this->db->statements[0] );
	}
}
