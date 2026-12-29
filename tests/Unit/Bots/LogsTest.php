<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use Brain\Monkey\Functions;
use GenReady\Bots\Lists;
use GenReady\Bots\Logs\AllInOneSecurity;
use GenReady\Bots\Logs\Wordfence;
use GenReady\Bots\VisitorAddress;
use GenReady\Tests\Fixtures\LogDb;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/LogDb.php';

/** A Wordfence reader whose time limit is short, so that a test can run out of time. */
class QuickWordfence extends Wordfence {
	const TIME_LIMIT = 0.06;
}

/** A list check that is slow. */
class SlowLists extends Lists {
	public function confirms( string $bot, string $ip ): bool {
		usleep( 40000 );
		return parent::confirms( $bot, $ip );
	}
}

class LogsTest extends TestCase {
	/** 2026-12-27 12:00:00 UTC. */
	const NOW = 1798372800;

	/** Documentation address (TEST-NET-3): on no list. */
	const PLAIN = '203.0.113.9';

	/** @var LogDb */
	private $db;
	/** @var Lists */
	private $lists;
	/** @var array */
	private $data;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->justReturn( false );
		$this->db = new LogDb();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test double for $wpdb.
		$GLOBALS['wpdb'] = $this->db;
		$this->lists     = new Lists();
		$this->data      = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/data/bot-lists.json' ), true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		if ( class_exists( 'wfWAF', false ) ) {
			\wfWAF::$instance = null;
			\wfWAF::$mode     = false;
			\wfWAF::$throws   = false;
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/** An address that the published list proves (the start of its first range). */
	private function on_list( string $list ): string {
		return explode( '/', $this->data['lists'][ $list ][0] )[0];
	}

	private function cloudflare(): string {
		return explode( '/', $this->data['cloudflare'][0] )[0];
	}

	private function ua( string $bot ): string {
		return \GenReady\Bots\Catalog::USER_AGENTS[ $bot ];
	}

	/** A row of wfHits, with IP as binary(16): IPv4 in the IPv6 form. */
	private function wf_row( string $ip, string $bot, array $changes = array() ): array {
		return array_merge(
			array(
				'ctime'             => (string) ( self::NOW - 100 ) . '.9593',
				'IP'                => inet_pton( '::ffff:' . $ip ),
				'UA'                => $this->ua( $bot ),
				'statusCode'        => '503',
				'action'            => 'blocked:wordfence',
				'actionDescription' => 'UA/Referrer/IP Range not allowed',
			),
			$changes
		);
	}

	private function aios_row( string $ip, string $rule, int $created = self::NOW - 100 ): array {
		return array(
			'created' => (string) $created,
			'ip'      => $ip,
			'details' => json_encode( array( 'firewall_event' => array( 'event' => 'triggered', 'rule_name' => $rule, 'rule_family' => 'Bots' ) ) ),
		);
	}

	private function wordfence(): Wordfence {
		$this->db->tables = array( 'wp_wfHits', 'wp_wfConfig' );
		return new Wordfence( $this->lists, self::NOW );
	}

	private function aios(): AllInOneSecurity {
		$this->db->tables = array( 'wp_aiowps_audit_log' );
		return new AllInOneSecurity( $this->lists, self::NOW );
	}

	private function since(): int {
		return self::NOW - 7 * 86400;
	}

	/** The one SELECT of rows, as text. */
	private function select(): string {
		$found = array_values(
			array_filter(
				$this->db->statements,
				function ( $sql ) {
					return 0 === strpos( $sql, 'SELECT' ) && false === strpos( $sql, 'MIN(' ) && false === strpos( $sql, 'val FROM' ) && false === strpos( $sql, 'IS NOT NULL' ) && false === strpos( $sql, 'SELECT id FROM' );
				}
			)
		);
		$this->assertCount( 1, $found );
		return $found[0];
	}

	// Wordfence.

	public function test_blocks_of_confirmed_bots_are_summed_by_bot_and_status(): void {
		$gpt = $this->on_list( 'gptbot' );
		$cl  = $this->on_list( 'anthropic' );
		$this->db->oldest   = (string) ( self::NOW - 3 * 86400 );
		$this->db->log_rows = array(
			$this->wf_row( $gpt, 'GPTBot', array( 'ctime' => (string) ( self::NOW - 10 ) . '.5', 'actionDescription' => 'Rule B' ) ),
			$this->wf_row( $gpt, 'GPTBot', array( 'ctime' => (string) ( self::NOW - 20 ) . '.5', 'actionDescription' => 'Rule A' ) ),
			$this->wf_row( $gpt, 'GPTBot', array( 'ctime' => (string) ( self::NOW - 30 ) . '.5', 'actionDescription' => 'Rule A' ) ),
			$this->wf_row( $gpt, 'GPTBot', array( 'statusCode' => '403', 'action' => 'lockedOut', 'actionDescription' => 'Locked out' ) ),
			$this->wf_row( $cl, 'ClaudeBot' ),
		);
		$result = $this->wordfence()->read( $this->since() );
		$this->assertSame( array(), $result['proxy'] );
		$this->assertSame( self::NOW - 3 * 86400, $result['oldest'] );
		$this->assertSame(
			array(
				array( 'bot' => 'GPTBot', 'status' => 503, 'count' => 3, 'reason' => 'Rule A', 'last_at' => self::NOW - 10 ),
				array( 'bot' => 'ClaudeBot', 'status' => 503, 'count' => 1, 'reason' => 'UA/Referrer/IP Range not allowed', 'last_at' => self::NOW - 100 ),
				array( 'bot' => 'GPTBot', 'status' => 403, 'count' => 1, 'reason' => 'Locked out', 'last_at' => self::NOW - 100 ),
			),
			$result['rows']
		);
	}

	public function test_the_query_filters_blocks_and_the_17_bots_and_reads_the_newest_first(): void {
		$this->db->oldest = (string) ( self::NOW - 86400 );
		$this->wordfence()->read( $this->since() );
		$sql = $this->select();
		$this->assertStringContainsString( 'FROM `wp_wfHits`', $sql );
		$this->assertStringContainsString( 'ctime >= ' . $this->since() . ' AND ctime <= ' . ( self::NOW + 3600 ), $sql );
		$this->assertStringContainsString( "action LIKE 'blocked:%'", $sql );
		$this->assertStringContainsString( "action = 'lockedOut'", $sql );
		$this->assertStringContainsString( 'ORDER BY ctime DESC LIMIT 5000', $sql );
		foreach ( array_keys( \GenReady\Bots\Catalog::BOTS ) as $bot ) {
			$this->assertStringContainsString( "UA LIKE '%" . $bot . "%'", $sql );
		}
	}

	public function test_both_table_names(): void {
		$this->db->tables = array( 'wp_wfhits' );
		$this->db->oldest = (string) ( self::NOW - 86400 );
		$result           = ( new Wordfence( $this->lists, self::NOW ) )->read( $this->since() );
		$this->assertSame( array(), $result['rows'] );
		$this->assertStringContainsString( 'FROM `wp_wfhits`', $this->select() );
	}

	public function test_the_real_name_is_used_on_a_server_that_ignores_the_case(): void {
		$this->db->tables           = array( 'wp_wfhits' );
		$this->db->case_insensitive = true;
		$this->db->oldest           = (string) ( self::NOW - 86400 );
		( new Wordfence( $this->lists, self::NOW ) )->read( $this->since() );
		$this->assertStringContainsString( 'FROM `wp_wfhits`', $this->select() );
	}

	public function test_the_table_name_is_searched_with_an_escaped_like(): void {
		$this->db->oldest = (string) ( self::NOW - 86400 );
		$this->wordfence()->read( $this->since() );
		$show = $this->db->starting( 'SHOW TABLES LIKE' );
		$this->assertSame( 'SHOW TABLES LIKE \'wp\\\\_wfHits\'', $show[0] );
	}

	public function test_a_false_googlebot_is_dropped(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			$this->wf_row( self::PLAIN, 'Googlebot' ),
			$this->wf_row( $this->on_list( 'googlebot' ), 'Googlebot' ),
		);
		$result = $this->wordfence()->read( $this->since() );
		$this->assertCount( 1, $result['rows'] );
		$this->assertSame( 1, $result['rows'][0]['count'] );
		$this->assertSame( array(), $result['proxy'] );
	}

	public function test_learned_and_logged_rows_are_no_refusals(): void {
		$gpt                = $this->on_list( 'gptbot' );
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			$this->wf_row( $gpt, 'GPTBot', array( 'action' => 'learned:waf', 'statusCode' => '200' ) ),
			$this->wf_row( $gpt, 'GPTBot', array( 'action' => 'logged:waf', 'statusCode' => '200' ) ),
			$this->wf_row( $gpt, 'GPTBot', array( 'action' => 'cbl:redirect', 'statusCode' => '302' ) ),
			$this->wf_row( $gpt, 'GPTBot', array( 'action' => 'blocked:waf', 'statusCode' => '403' ) ),
		);
		$result = $this->wordfence()->read( $this->since() );
		$this->assertCount( 1, $result['rows'] );
		$this->assertSame( 403, $result['rows'][0]['status'] );
	}

	public function test_a_private_or_cloudflare_address_counts_as_proxy(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			$this->wf_row( '10.0.0.5', 'GPTBot' ),
			$this->wf_row( $this->cloudflare(), 'ClaudeBot' ),
			$this->wf_row( '127.0.0.1', 'Googlebot' ),
			$this->wf_row( '10.0.0.5', 'Googlebot', array( 'UA' => 'Mozilla/5.0 (a visitor, no bot)' ) ),
		);
		$result = $this->wordfence()->read( $this->since() );
		$this->assertSame( array(), $result['rows'] );
		$this->assertSame( 3, array_sum( array_column( $result['proxy'], 'count' ) ), 'Only the rows with a bot name count.' );
		$this->assertSame( array( 'UA/Referrer/IP Range not allowed' => $result['proxy'][0]['count'] ), $result['proxy'][0]['rules'] );
	}

	public function test_action_data_is_never_read(): void {
		$this->db->oldest = (string) ( self::NOW - 86400 );
		$this->wordfence()->read( $this->since() );
		$this->wordfence()->learning();
		foreach ( $this->db->statements as $sql ) {
			$this->assertStringNotContainsString( 'actionData', $sql );
			$this->assertStringNotContainsString( 'SELECT *', $sql );
		}
		$this->assertStringContainsString( 'SELECT ctime, IP, LEFT( UA, 1000 ) AS UA, statusCode, action, LEFT( actionDescription, 400 ) AS actionDescription FROM', $this->select() );
	}

	public function test_a_firewall_object_gives_the_learning_mode(): void {
		require_once dirname( __DIR__, 2 ) . '/fixtures/wf-waf-double.php';
		\wfWAF::$instance = new \wfWAF();
		\wfWAF::$mode     = true;
		\wfWAF::$throws   = false;
		$this->db->config = array( 'waf_status' => 'enabled' );
		$this->assertTrue( $this->wordfence()->learning(), 'The object wins over the table.' );
		\wfWAF::$mode = false;
		$this->db->config = array( 'waf_status' => 'learning-mode' );
		$this->assertFalse( $this->wordfence()->learning(), 'The object knows that the 7 days have ended.' );
		$this->assertSame( array(), $this->db->starting( 'SELECT val' ) );
	}

	public function test_without_an_answer_of_the_firewall_object_the_config_table_gives_the_learning_mode(): void {
		require_once dirname( __DIR__, 2 ) . '/fixtures/wf-waf-double.php';
		$cases = array(
			'no instance'      => null,
			'wrong object'     => new \stdClass(),
			'no bool'          => new \wfWAF(),
		);
		foreach ( $cases as $name => $instance ) {
			\wfWAF::$instance = $instance;
			\wfWAF::$mode     = 'maybe';
			\wfWAF::$throws   = false;
			$this->db->config = array( 'waf_status' => 'learning-mode' );
			$this->assertTrue( $this->wordfence()->learning(), $name );
			$this->db->config = array( 'waf_status' => 'enabled' );
			$this->assertFalse( $this->wordfence()->learning(), $name );
		}
		\wfWAF::$instance = new \wfWAF();
		\wfWAF::$throws   = true;
		$this->db->config = array( 'waf_status' => 'learning-mode' );
		$this->assertTrue( $this->wordfence()->learning(), 'An exception of the firewall object is no answer.' );
		\wfWAF::$throws = false;
		\wfWAF::$mode   = false;
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_learning_mode_without_the_firewall_class_and_without_autoload(): void {
		$loaded = false;
		spl_autoload_register(
			function ( $name ) use ( &$loaded ) {
				$loaded = $loaded || 'wfWAF' === $name;
			}
		);
		$this->db->config = array( 'waf_status' => 'learning-mode' );
		$this->assertTrue( $this->wordfence()->learning() );
		$this->db->config = array();
		$this->assertFalse( $this->wordfence()->learning(), 'No class and no value: not known, so not learning.' );
		$this->assertFalse( $loaded, 'class_exists() must not start an autoloader.' );
	}

	public function test_learning_mode_is_false_without_a_config_table(): void {
		$this->db->tables = array();
		$this->assertFalse( ( new Wordfence( $this->lists, self::NOW ) )->learning() );
		$this->db->tables = array( 'wp_wfconfig' );
		$this->db->config = array( 'waf_status' => 'learning-mode' );
		$this->assertTrue( ( new Wordfence( $this->lists, self::NOW ) )->learning(), 'The config table has the two spellings too.' );
	}

	public function test_an_ip_of_another_shape_is_dropped_without_a_warning(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			$this->wf_row( $this->on_list( 'gptbot' ), 'GPTBot', array( 'IP' => 'abc' ) ),
			$this->wf_row( $this->on_list( 'gptbot' ), 'GPTBot', array( 'IP' => null ) ),
			$this->wf_row( $this->on_list( 'gptbot' ), 'GPTBot', array( 'IP' => '' ) ),
			$this->wf_row( $this->on_list( 'gptbot' ), 'GPTBot', array( 'IP' => inet_pton( $this->on_list( 'gptbot' ) ) ) ),
			$this->wf_row( $this->on_list( 'gptbot' ), 'GPTBot', array( 'IP' => $this->on_list( 'gptbot' ) ) ),
		);
		ob_start();
		$result = $this->wordfence()->read( $this->since() );
		$this->assertSame( '', ob_get_clean() );
		$this->assertSame( 2, $result['rows'][0]['count'], 'A 4 byte address and a text address are read. The rest is dropped.' );
	}

	public function test_a_row_with_missing_values_is_dropped(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array( array( 'ctime' => '1' ), 'text', $this->wf_row( $this->on_list( 'gptbot' ), 'GPTBot' ) );
		$result             = $this->wordfence()->read( $this->since() );
		$this->assertSame( 1, $result['rows'][0]['count'] );
	}

	public function test_the_reason_is_plain_text_of_a_limited_length(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			$this->wf_row( $this->on_list( 'gptbot' ), 'GPTBot', array( 'actionDescription' => "<b>Rule</b>\x00\x07 text\n" . str_repeat( 'x', 500 ) ) ),
		);
		$reason = $this->wordfence()->read( $this->since() )['rows'][0]['reason'];
		$this->assertSame( \GenReady\Bots\Logs\Log::TEXT_LENGTH, strlen( $reason ) );
		$this->assertStringStartsWith( '<b>Rule</b> text xxx', $reason );
		$this->assertSame( 1, preg_match( '//u', $reason ) );
	}

	/** Text of the owner in Wordfence => text on the screen. */
	public function reasons_with_an_address(): array {
		return array(
			array( 'Too many hits from 66.249.66.1', 'Too many hits from (IP address)' ),
			array( 'Range 203.0.113.0/24, port 203.0.113.9:80.', 'Range (IP address)/24, port (IP address):80.' ),
			array( 'Blocked 2001:db8::1, 2001:DB8:0:0:0:0:0:2 and ::ffff:198.51.100.7.', 'Blocked (IP address), (IP address) and (IP address).' ),
			array( 'Address:2001:db8:: at 10:20:30', 'Address:(IP address) at 10:20:30' ),
			array( 'Exceeded 1.5 per minute, version 9.2.1: add a bad face', 'Exceeded 1.5 per minute, version 9.2.1: add a bad face' ),
			array( str_repeat( 'x', 190 ) . ' 203.0.113.25', str_repeat( 'x', 190 ) . ' (IP addre' ),
		);
	}

	/** @dataProvider reasons_with_an_address */
	public function test_a_reason_holds_no_address( string $reason, string $want ): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array( $this->wf_row( $this->on_list( 'gptbot' ), 'GPTBot', array( 'actionDescription' => $reason ) ) );
		$this->assertSame( $want, $this->wordfence()->read( $this->since() )['rows'][0]['reason'] );
	}

	// All In One Security.

	public function test_rows_are_summed_by_list_and_rule(): void {
		$cl                 = $this->on_list( 'anthropic' );
		$gpt                = $this->on_list( 'gptbot' );
		$this->db->oldest   = (string) ( self::NOW - 5 * 86400 );
		$this->db->log_rows = array(
			$this->aios_row( $cl, 'Block fake Googlebots', self::NOW - 10 ),
			$this->aios_row( $cl, 'Block fake Googlebots', self::NOW - 20 ),
			$this->aios_row( $cl, 'Another rule', self::NOW - 30 ),
			$this->aios_row( $gpt, 'Block fake Googlebots', self::NOW - 40 ),
		);
		$result = $this->aios()->read( $this->since() );
		$this->assertSame( array(), $result['proxy'] );
		$this->assertSame( self::NOW - 5 * 86400, $result['oldest'] );
		$this->assertSame(
			array(
				array( 'list' => 'anthropic', 'count' => 2, 'rule' => 'Block fake Googlebots', 'last_at' => self::NOW - 10 ),
				array( 'list' => 'anthropic', 'count' => 1, 'rule' => 'Another rule', 'last_at' => self::NOW - 30 ),
				array( 'list' => 'gptbot', 'count' => 1, 'rule' => 'Block fake Googlebots', 'last_at' => self::NOW - 40 ),
			),
			$result['rows']
		);
		$sql = $this->select();
		$this->assertStringContainsString( 'SELECT created, ip, IF( CHAR_LENGTH( details ) <= 1000, details, \'\' ) AS details FROM `wp_aiowps_audit_log`', $sql );
		$this->assertStringContainsString( "event_type = 'rule_triggered'", $sql );
		$this->assertStringContainsString( 'created >= ' . $this->since() . ' AND created <= ' . ( self::NOW + 3600 ), $sql );
		$this->assertStringContainsString( 'ORDER BY id DESC LIMIT 5000', $sql, 'event_type has an index that ends with the id. created has no index.' );
		$this->assertStringNotContainsString( 'stacktrace', implode( ' ', $this->db->statements ) );
	}

	public function test_an_address_of_two_bots_gives_both_lists(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$shared             = array_values( array_intersect( $this->data['lists']['gptbot'], $this->data['lists']['oai-searchbot'] ) );
		$this->db->log_rows = array( $this->aios_row( explode( '/', $shared[0] )[0], 'Blocked user agents' ) );
		$this->assertSame( array( 'oai-searchbot+gptbot' ), array_column( $this->aios()->read( $this->since() )['rows'], 'list' ) );
	}

	// They guard the login page, xmlrpc.php, comments and forms. No bot loses a page by them.
	public function test_a_rule_that_blocks_no_page_is_no_refusal(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array();
		foreach ( array( 'Cookie based prevent bruteforce', 'Completely block XMLRPC', 'Proxy comment posting', 'Ban POST requests with blank user-agent and referer' ) as $rule ) {
			$this->db->log_rows[] = $this->aios_row( $this->on_list( 'anthropic' ), $rule );
			$this->db->log_rows[] = $this->aios_row( '192.168.1.4', $rule );
		}
		$this->assertSame( array( 'rows' => array(), 'proxy' => array(), 'oldest' => self::NOW - 86400 ), $this->aios()->read( $this->since() ) );
		$this->db->log_rows[] = $this->aios_row( $this->on_list( 'anthropic' ), 'Blocked IPs' );
		$this->assertSame( array( 'Blocked IPs' ), array_column( $this->aios()->read( $this->since() )['rows'], 'rule' ) );
	}

	// The 6G rule "Block user-agents" has a fixed list of words. The pattern is a copy from All In One Security 5.5.1
	// (rule-block-user-agents-6g.php). When a bot or a new version of that plugin changes this, its rows must count again.
	public function test_the_6g_rule_for_user_agents_fits_none_of_the_bots(): void {
		$patterns = array(
			'/[a-z0-9]{2000,}/i',
			'/(archive.org|binlar|casper|checkpriv|choppy|clshttp|cmsworld|diavol|dotbot|extract|feedfinder|flicky|g00g1e|harvest|heritrix|httrack|kmccrew|loader|miner|nikto|nutch|planetwork|postrank|purebot|pycurl|python|seekerspider|siclab|skygrid|sqlmap|sucker|turnit|vikspider|winhttp|xxxyy|youda|zmeu|zune)/i',
		);
		$this->assertCount( 17, \GenReady\Bots\Catalog::USER_AGENTS );
		foreach ( \GenReady\Bots\Catalog::USER_AGENTS as $bot => $user_agent ) {
			foreach ( $patterns as $pattern ) {
				$this->assertDoesNotMatchRegularExpression( $pattern, $user_agent, $bot );
			}
		}
	}

	public function test_a_rule_that_fits_no_bot_counts_for_none(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			$this->aios_row( $this->on_list( 'chatgpt-user' ), 'Block user-agents' ),
			$this->aios_row( $this->cloudflare(), 'Block user-agents' ),
		);
		$result             = $this->aios()->read( $this->since() );
		$this->assertSame( array(), $result['rows'], 'Another program at an address of OpenAI.' );
		$this->assertEmpty( $result['proxy'] );
	}

	public function test_a_log_full_of_login_rows_is_still_read(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array_fill( 0, 5000, $this->aios_row( $this->on_list( 'anthropic' ), 'Cookie based prevent bruteforce', self::NOW - 60 ) );
		$this->assertSame( array( 'rows' => array(), 'proxy' => array(), 'oldest' => self::NOW - 60 ), $this->aios()->read( $this->since() ) );
	}

	public function test_an_address_on_no_list_is_dropped(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array( $this->aios_row( self::PLAIN, 'Block fake Googlebots' ), $this->aios_row( '', 'x' ), $this->aios_row( 'not an address', 'x' ) );
		$result             = $this->aios()->read( $this->since() );
		$this->assertSame( array(), $result['rows'] );
		$this->assertSame( array(), $result['proxy'] );
	}

	public function test_aios_a_private_or_cloudflare_address_counts_as_proxy(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			$this->aios_row( '192.168.1.4', 'Rule' ),
			$this->aios_row( $this->cloudflare(), 'Rule' ),
			$this->aios_row( '::1', 'Rule' ),
			$this->aios_row( $this->on_list( 'gptbot' ), 'Rule' ),
		);
		$result = $this->aios()->read( $this->since() );
		$this->assertSame( array( 'server' => 2, 'cloudflare' => 1 ), array_column( $result['proxy'], 'count', 'kind' ), 'There is no user agent: every such row counts.' );
		$this->assertCount( 1, $result['rows'] );
	}

	public function test_a_program_on_cloudflare_workers_is_a_visitor_and_no_proxy(): void {
		$worker = '2A06:98C0:3600:0::103';
		$this->assertTrue( VisitorAddress::is_proxy( $worker, $this->lists->cloudflare() ), 'The address is in the ranges of Cloudflare.' );
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array( $this->aios_row( $worker, 'Block request strings' ) );
		$this->assertSame( array( 'rows' => array(), 'proxy' => array(), 'oldest' => self::NOW - 86400 ), $this->aios()->read( $this->since() ) );
		$this->db->log_rows = array( $this->wf_row( $worker, 'ClaudeBot' ) );
		$result             = $this->wordfence()->read( $this->since() );
		$this->assertSame( array(), $result['proxy'] );
		$this->assertSame( array(), $result['rows'] );
		$this->db->log_rows = array( $this->aios_row( '2a06:98c0:3600::104', 'Block request strings' ) );
		$this->assertSame( array( 'cloudflare' ), array_column( $this->aios()->read( $this->since() )['proxy'], 'kind' ), 'Any other address of Cloudflare still counts as proxy.' );
	}

	public function test_the_rows_of_a_proxy_keep_their_rules_and_the_last_time(): void {
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			$this->aios_row( $this->cloudflare(), 'Block request strings', self::NOW - 10 ),
			$this->aios_row( $this->cloudflare(), 'Block fake Googlebots', self::NOW - 20 ),
			$this->aios_row( '10.0.0.1', '', self::NOW - 25 ),
			$this->aios_row( $this->cloudflare(), 'Block fake Googlebots', self::NOW - 30 ),
			$this->aios_row( $this->cloudflare(), 'Proxy comment posting', self::NOW - 1 ),
		);
		$this->assertSame(
			array(
				array( 'kind' => 'cloudflare', 'count' => 3, 'last_at' => self::NOW - 10, 'rules' => array( 'Block fake Googlebots' => 2, 'Block request strings' => 1 ) ),
				array( 'kind' => 'server', 'count' => 1, 'last_at' => self::NOW - 25, 'rules' => array() ),
			),
			$this->aios()->read( $this->since() )['proxy']
		);
	}

	public function test_broken_details_json_gives_an_empty_rule(): void {
		$cl                 = $this->on_list( 'anthropic' );
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			array( 'created' => (string) ( self::NOW - 1 ), 'ip' => $cl, 'details' => '{broken' ),
			array( 'created' => (string) ( self::NOW - 2 ), 'ip' => $cl, 'details' => '[]' ),
			array( 'created' => (string) ( self::NOW - 3 ), 'ip' => $cl, 'details' => '{"firewall_event":{"rule_name":{"a":1}}}' ),
			array( 'created' => (string) ( self::NOW - 4 ), 'ip' => $cl, 'details' => null ),
		);
		$result = $this->aios()->read( $this->since() );
		$this->assertSame( array( array( 'list' => 'anthropic', 'count' => 4, 'rule' => '', 'last_at' => self::NOW - 1 ) ), $result['rows'] );
	}

	// Both.

	public function test_no_table_or_a_missing_column_gives_null_and_prints_nothing(): void {
		ob_start();
		$this->db->tables = array();
		$this->assertNull( ( new Wordfence( $this->lists, self::NOW ) )->read( $this->since() ) );
		$this->assertNull( ( new AllInOneSecurity( $this->lists, self::NOW ) )->read( $this->since() ) );
		$this->db->tables = array( 'wp_wfHits', 'wp_aiowps_audit_log' );
		$this->db->oldest = '1';
		foreach ( array( 'actionDescription', 'UA', 'IP', 'ctime' ) as $column ) {
			$this->db->missing_column = $column;
			$this->assertNull( ( new Wordfence( $this->lists, self::NOW ) )->read( $this->since() ), $column );
		}
		foreach ( array( 'details', 'created', 'ip', 'event_type' ) as $column ) {
			$this->db->missing_column = $column;
			$this->assertNull( ( new AllInOneSecurity( $this->lists, self::NOW ) )->read( $this->since() ), $column );
		}
		$this->db->missing_column = '';
		$this->db->throw_on       = 'FROM';
		$this->assertNull( ( new Wordfence( $this->lists, self::NOW ) )->read( $this->since() ), 'A database failure is no exception.' );
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_without_a_database_the_result_is_null(): void {
		unset( $GLOBALS['wpdb'] );
		$this->assertNull( ( new Wordfence( $this->lists, self::NOW ) )->read( $this->since() ) );
		$this->assertFalse( ( new Wordfence( $this->lists, self::NOW ) )->learning() );
	}

	public function test_errors_are_suppressed_while_a_log_is_read_and_restored_after(): void {
		$this->db->suppressing = false;
		$this->db->oldest      = '1';
		$this->wordfence()->read( $this->since() );
		$this->assertNotEmpty( $this->db->statements );
		$this->assertSame( array_fill( 0, count( $this->db->statements ), true ), $this->db->suppressed_during );
		$this->assertFalse( $this->db->suppressing );
	}

	public function test_a_log_without_any_row_is_empty_and_not_unreadable(): void {
		$this->db->oldest = null;
		$empty            = array(
			'rows'   => array(),
			'proxy'  => array(),
			'oldest' => 0,
		);
		$this->assertSame( $empty, $this->wordfence()->read( $this->since() ) );
		$this->assertSame( $empty, $this->aios()->read( $this->since() ) );
		$this->assertCount( 0, $this->db->starting( 'SELECT ctime' ), 'An empty log needs no second statement.' );
	}

	public function test_at_most_5000_rows_newest_first(): void {
		$this->assertSame( 5000, \GenReady\Bots\Logs\Log::MAX_ROWS );
		$gpt = $this->on_list( 'gptbot' );
		$this->db->oldest = (string) ( self::NOW - 6 * 86400 );
		$rows = array();
		for ( $i = 0; $i < 5000; $i++ ) {
			$rows[] = $this->wf_row( $gpt, 'GPTBot', array( 'ctime' => (string) ( self::NOW - $i * 10 ) . '.1' ) );
		}
		$this->db->log_rows = $rows;
		$result             = $this->wordfence()->read( $this->since() );
		$this->assertSame( 5000, $result['rows'][0]['count'] );
		$this->assertSame( self::NOW - 4999 * 10, $result['oldest'], 'Cut at 5,000: the log answers only from the oldest row that was read.' );
		$this->assertStringContainsString( 'ORDER BY ctime DESC LIMIT 5000', $this->select() );
	}

	public function test_oldest_is_the_time_of_the_oldest_row_in_the_log(): void {
		$cl                 = $this->on_list( 'anthropic' );
		$this->db->oldest   = (string) ( self::NOW - 2 * 86400 ) . '.25';
		$this->db->log_rows = array( $this->wf_row( $cl, 'ClaudeBot' ) );
		$this->assertSame( self::NOW - 2 * 86400, $this->wordfence()->read( $this->since() )['oldest'] );
		$this->db->log_rows = array( $this->aios_row( $cl, 'Rule' ) );
		$this->assertSame( self::NOW - 2 * 86400, $this->aios()->read( $this->since() )['oldest'] );
		$this->assertSame( 'SELECT MIN(ctime) FROM `wp_wfHits`', substr( $this->db->starting( 'SELECT MIN' )[0], 0, 34 ) );
	}

	public function test_the_oldest_time_of_aios_is_read_by_id_because_created_has_no_index(): void {
		$this->db->oldest = (string) ( self::NOW - 86400 );
		$this->aios()->read( $this->since() );
		$this->assertSame( array(), $this->db->starting( 'SELECT MIN' ) );
		$this->assertSame(
			array( 'SELECT created FROM `wp_aiowps_audit_log` WHERE created IS NOT NULL AND created > 0 ORDER BY id ASC LIMIT 1' ),
			$this->db->starting( 'SELECT created FROM' ),
			'A row with created NULL is skipped: it gives no time and is never counted.'
		);
	}

	public function test_a_row_with_a_time_in_the_future_is_not_counted_and_one_hour_of_clock_difference_is_allowed(): void {
		$gpt                = $this->on_list( 'gptbot' );
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			$this->wf_row( $gpt, 'GPTBot', array( 'ctime' => (string) ( self::NOW + 7200 ) . '.5' ) ),
			$this->wf_row( $gpt, 'GPTBot', array( 'ctime' => (string) ( self::NOW + 3601 ) . '.5' ) ),
			$this->wf_row( $gpt, 'GPTBot', array( 'ctime' => (string) ( self::NOW + 3600 ) . '.5' ) ),
			$this->wf_row( $gpt, 'GPTBot', array( 'ctime' => (string) ( self::NOW - 5 ) . '.5' ) ),
		);
		$row = $this->wordfence()->read( $this->since() )['rows'][0];
		$this->assertSame( 2, $row['count'] );
		$this->assertSame( self::NOW + 3600, $row['last_at'] );
		$this->db->log_rows = array(
			$this->aios_row( $this->on_list( 'anthropic' ), 'Rule', self::NOW + 7200 ),
			$this->aios_row( $this->on_list( 'anthropic' ), 'Rule', self::NOW + 10 ),
		);
		$row = $this->aios()->read( $this->since() )['rows'][0];
		$this->assertSame( 1, $row['count'] );
		$this->assertSame( self::NOW + 10, $row['last_at'] );
	}

	public function test_oldest_is_never_in_the_future(): void {
		$this->db->oldest = (string) ( self::NOW + 99999 );
		$this->assertSame( self::NOW, $this->wordfence()->read( $this->since() )['oldest'] );
		$this->assertSame( self::NOW, $this->aios()->read( $this->since() )['oldest'] );
	}

	public function test_the_real_clock_is_used_without_a_given_time(): void {
		$this->db->oldest = (string) ( time() + 99999 );
		$this->db->tables = array( 'wp_wfHits' );
		$result           = ( new Wordfence( $this->lists ) )->read( 1 );
		$this->assertEqualsWithDelta( time(), $result['oldest'], 5 );
		$this->assertSame( 1, preg_match( '/ctime <= (\d+)/', $this->select(), $found ) );
		$this->assertEqualsWithDelta( time() + 3600, (int) $found[1], 5 );
	}

	public function test_a_log_older_than_the_window_gives_its_own_oldest_time(): void {
		$this->db->oldest = (string) ( self::NOW - 20 * 86400 );
		$result           = $this->wordfence()->read( $this->since() );
		$this->assertSame( self::NOW - 20 * 86400, $result['oldest'] );
		$this->assertSame( array(), $result['rows'] );
	}

	public function test_no_result_holds_an_address(): void {
		$gpt  = $this->on_list( 'gptbot' );
		$cl   = $this->on_list( 'anthropic' );
		$this->db->oldest   = (string) ( self::NOW - 86400 );
		$this->db->log_rows = array(
			$this->wf_row( $gpt, 'GPTBot' ),
			$this->wf_row( '10.20.30.40', 'GPTBot' ),
			$this->wf_row( self::PLAIN, 'Googlebot' ),
		);
		$wordfence = json_encode( $this->wordfence()->read( $this->since() ) );
		$this->db->log_rows = array(
			$this->aios_row( $cl, 'Rule' ),
			$this->aios_row( '10.20.30.40', 'Rule' ),
			$this->aios_row( self::PLAIN, 'Rule' ),
		);
		$aios = json_encode( $this->aios()->read( $this->since() ) );
		foreach ( array( $gpt, $cl, '10.20.30.40', self::PLAIN, $this->cloudflare() ) as $address ) {
			$this->assertStringNotContainsString( $address, $wordfence );
			$this->assertStringNotContainsString( $address, $aios );
			foreach ( $this->db->statements as $sql ) {
				$this->assertStringNotContainsString( $address, $sql );
			}
		}
	}

	public function test_a_slow_check_stops_at_the_time_limit_and_oldest_is_the_oldest_row_that_was_checked(): void {
		$this->db->tables = array( 'wp_wfHits' );
		$this->db->oldest = (string) ( self::NOW - 6 * 86400 );
		$rows             = array();
		foreach ( array( 0, 1, 2, 3 ) as $i ) {
			$address = explode( '/', $this->data['lists']['gptbot'][ $i ] )[0];
			$rows[]  = $this->wf_row( $address, 'GPTBot', array( 'ctime' => (string) ( self::NOW - 1000 * ( $i + 1 ) ) . '.5' ) );
		}
		$this->db->log_rows = $rows;
		$result             = ( new QuickWordfence( new SlowLists(), self::NOW ) )->read( $this->since() );
		$this->assertNotNull( $result );
		$this->assertGreaterThan( self::NOW - 6 * 86400, $result['oldest'], 'Rows after the stop are not checked, so the log does not answer for them.' );
		$this->assertGreaterThan( self::NOW - 4000, $result['oldest'], 'The fourth row was not checked.' );
		$this->assertLessThan( 4, array_sum( array_column( $result['rows'], 'count' ) ) );
	}

	public function test_a_time_limit_that_ends_before_the_first_row_gives_null(): void {
		$zero = new class( $this->lists, self::NOW ) extends Wordfence {
			const TIME_LIMIT = 0.0;
		};
		$this->db->tables   = array( 'wp_wfHits' );
		$this->db->oldest   = '1';
		$this->db->log_rows = array( $this->wf_row( $this->on_list( 'gptbot' ), 'GPTBot' ) );
		$this->assertNull( $zero->read( $this->since() ) );
	}

	public function test_the_same_address_and_bot_are_checked_once(): void {
		$counting = new class() extends Lists {
			public $calls = 0;
			public function confirms( string $bot, string $ip ): bool {
				++$this->calls;
				return parent::confirms( $bot, $ip );
			}
		};
		$this->db->tables = array( 'wp_wfHits' );
		$this->db->oldest = '1';
		$gpt              = $this->on_list( 'gptbot' );
		$this->db->log_rows = array_fill( 0, 50, $this->wf_row( $gpt, 'GPTBot' ) );
		$result             = ( new Wordfence( $counting, self::NOW ) )->read( $this->since() );
		$this->assertSame( 50, $result['rows'][0]['count'] );
		$this->assertSame( 1, $counting->calls );
	}

	// A value that cannot be read is no empty log.

	/** The two readers, with the table that they need. */
	public function readers(): array {
		return array(
			'wordfence' => array( 'wordfence' ),
			'aios'      => array( 'aios' ),
		);
	}

	private function reader( string $name ) {
		return 'wordfence' === $name ? $this->wordfence() : $this->aios();
	}

	/**
	 * @dataProvider readers
	 */
	public function test_a_time_that_is_no_number_is_no_empty_log( string $name ): void {
		$reader = $this->reader( $name );
		foreach ( array( '2026-12-01 10:00:00', 'yesterday', '0', '0.000000', '-5', '' ) as $value ) {
			$this->db->oldest   = $value;
			$this->db->any_row  = true;
			$this->assertNull( $reader->read( $this->since() ), "'{$value}' cannot be read, and is no empty log." );
		}
	}

	/**
	 * @dataProvider readers
	 */
	public function test_a_table_with_rows_that_have_no_usable_time_cannot_be_read_and_is_not_empty( string $name ): void {
		// All rows have time 0 or NULL: the statement for the oldest time finds none. The table is not empty.
		$reader             = $this->reader( $name );
		$this->db->oldest   = null;
		$this->db->any_row  = true;
		$this->assertNull( $reader->read( $this->since() ) );
		$this->assertCount( 1, $this->db->starting( 'SELECT id FROM' ), 'One cheap statement tells the empty table from this one.' );
		$this->assertStringEndsWith( 'LIMIT 1', $this->db->starting( 'SELECT id FROM' )[0] );
	}

	/**
	 * @dataProvider readers
	 */
	public function test_a_really_empty_table_is_an_empty_log( string $name ): void {
		$reader            = $this->reader( $name );
		$this->db->oldest  = null;
		$this->db->any_row = false;
		$this->assertSame(
			array(
				'rows'   => array(),
				'proxy'  => array(),
				'oldest' => 0,
			),
			$reader->read( $this->since() )
		);
	}

	/**
	 * @dataProvider readers
	 */
	public function test_a_failed_check_for_any_row_cannot_be_read( string $name ): void {
		$reader                   = $this->reader( $name );
		$this->db->oldest         = null;
		$this->db->missing_column = 'SELECT id FROM'; // Only the check for any row fails.
		$this->assertNull( $reader->read( $this->since() ) );
	}

	public function test_wordfence_ignores_a_row_with_ctime_0_when_it_asks_for_the_oldest_time(): void {
		$this->db->oldest = (string) ( self::NOW - 86400 ) . '.5';
		$result           = $this->wordfence()->read( $this->since() );
		$this->assertSame( self::NOW - 86400, $result['oldest'], 'The good rows beside a row with 0 give their time.' );
		$this->assertSame( 'SELECT MIN(ctime) FROM `wp_wfHits` WHERE ctime > 0', $this->db->starting( 'SELECT MIN' )[0] );
	}
}
