<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey\Functions;
use GenReady\Bots\Lists;
use GenReady\Bots\Logs\AllInOneSecurity;
use GenReady\Bots\Logs\Wordfence;
use GenReady\Bots\Report;
use GenReady\Tests\Fixtures\BrokenRules;

require_once __DIR__ . '/ReportTestCase.php';

/** The other parts of the screen, and what happens when one of them fails. */
class ReportTest extends ReportTestCase {
	const DENY_GPT = "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} (GPTBot|CCBot) [NC]\nRewriteRule .* - [F]\n";
	const DENY_ALL = "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} (gpt|perplexity) [NC]\nRewriteRule .* - [F]\n";

	private function htaccess( string $text, string $folder = '' ): void {
		file_put_contents( $this->root . $folder . '/.htaccess', $text );
	}

	public function test_a_quiet_site_has_every_key(): void {
		$data = $this->data();
		$this->assertSame(
			array( 'available', 'on', 'mode', 'problem', 'counted_since', 'visits', 'refused', 'training', 'on_purpose', 'clear', 'unread', 'none', 'no_list', 'unsure', 'server_errors', 'rules', 'rules_readable', 'rules_incomplete', 'early', 'proxy', 'caches', 'unconfirmed', 'low_memory', 'visitors', 'failed' ),
			array_keys( $data )
		);
		$this->assertSame( array( true, true, 'early', '', 0 ), array( $data['available'], $data['on'], $data['mode'], $data['problem'], $data['visits'] ) );
		$this->assertSame( array( 'WP Rocket' ), $data['caches'] );
		$this->assertSame( array(), $data['failed'] );
		$this->assertSame( array(), $data['clear'] );
		$this->assertCount( 13, $data['none'], '15 bots with a list, two labels of two bots.' );
	}

	public function test_a_multisite_runs_nothing(): void {
		$this->multisite = true;
		$this->htaccess( self::DENY_ALL );
		$this->early( 'wordfence' );
		$data = $this->data();
		$this->assertFalse( $data['available'] );
		$this->assertFalse( $data['on'] );
		$this->assertSame( array(), $data['rules'] );
		$this->assertSame( array(), $data['early'] );
		$this->assertSame( array(), $data['caches'] );
		$this->assertSame( array(), $this->db->statements );
	}

	public function test_opening_the_screen_deletes_old_rows_only_while_the_check_is_on(): void {
		$this->data();
		$this->assertCount( 1, $this->db->starting( 'DELETE' ) );
		$this->check->on      = false;
		$this->db->statements = array();
		$this->data();
		$this->assertSame( array(), $this->db->statements );
	}

	public function test_the_queries_of_a_normal_look(): void {
		$this->visits( 'Googlebot', 5 );
		$this->refusals( 'ChatGPT-User', 2, 'alpha', array( 'path' => '/a' ) );
		$this->data();
		$this->assertCount( 5, $this->db->statements, 'Delete, totals, the first day, the pages of one line, and the days of the list.' );

	}

	public function test_counted_since_names_the_first_day_inside_the_window(): void {
		$this->visits( 'Googlebot', 5, array( 'day' => '2026-12-26' ) );
		$this->visits( 'Googlebot', 5 );
		$this->assertSame( strtotime( '2026-12-26 00:00:00 UTC' ), $this->data()['counted_since'] );
	}

	public function test_counted_since_includes_the_first_day_of_the_window(): void {
		$this->visits( 'Googlebot', 5, array( 'day' => '2026-12-21' ) );
		$this->assertSame( self::SINCE, $this->data()['counted_since'] );
	}

	public function test_counted_since_is_empty_when_the_counts_go_back_further(): void {
		$this->visits( 'Googlebot', 5 );
		$this->counted_long_ago();
		$this->assertSame( 0, $this->data()['counted_since'] );
	}

	public function test_counted_since_is_empty_without_a_count(): void {
		$this->assertSame( 0, $this->data()['counted_since'], 'Nothing was counted.' );
		$this->visits( 'Googlebot', 5 );
		$this->db->fail_on = 'SELECT bot';
		$this->assertSame( 0, $this->data()['counted_since'], 'The counts cannot be read.' );
		$this->check->on = false;
		$this->assertSame( 0, $this->data()['counted_since'], 'The check is off.' );
	}

	public function test_the_file_and_log_checks_run_while_the_check_is_off(): void {
		$this->check->on = false;
		$this->htaccess( self::DENY_ALL );
		$this->wordfence_log( array( $this->wordfence_row( 'Googlebot', 9, 403 ) ) );
		$data = $this->data();
		$this->assertFalse( $data['on'] );
		$this->assertCount( 1, $data['rules'] );
		$this->assertCount( 1, $data['early'] );
		$line = $data['refused'][0];
		$this->assertSame( array( 'Googlebot', 9 ), array( $line['key'], $line['refused'] ) );
		$this->assertNull( $line['total'], 'Nobody counted the other visits.' );
		$this->assertSame( array(), $data['clear'] );
		$this->assertSame( array(), $data['unread'] );
		$this->assertSame( array(), $data['none'], 'We do not know of "no visit" when nobody counts.' );
		$this->assertSame( array(), $data['no_list'] );
	}

	public function test_a_problem_of_the_check_is_in_the_data(): void {
		$this->check->problem = 'no_table';
		$data                 = $this->data();
		$this->assertSame( 'no_table', $data['problem'] );
		$this->assertSame( array(), $data['none'] );
		$this->assertSame( array(), $this->db->statements );
	}

	public function test_a_check_that_does_not_count_calls_no_bot_clear(): void {
		$this->check->problem = 'not_started';
		$this->visits( 'Googlebot', 5 );
		$this->refusals( 'bingbot', 5 );
		$data = $this->data();
		$this->assertSame( array(), $data['clear'] );
		$this->assertSame( array(), $data['none'] );
		$this->assertSame( array( 'bingbot' ), $this->keys( $data['refused'] ), 'Refusals from before the problem stay.' );
	}

	// The rules.

	public function test_a_rule_warns_unless_it_names_training_bots_only(): void {
		$this->htaccess( self::DENY_GPT . self::DENY_ALL );
		$data = $this->data();
		$this->assertSame( array( false, true ), array_column( $data['rules'], 'warn' ) );
		$this->assertSame( array( 2, 5 ), array_column( $data['rules'], 'line' ) );
		$this->assertSame( '.htaccess', $data['rules'][0]['file'] );
		$this->assertSame( array( 'ChatGPT', 'Perplexity', 'GPTBot' ), $data['rules'][1]['labels'] );
		$this->assertTrue( $data['rules_readable'] );
		$this->assertFalse( $data['rules_incomplete'] );
	}

	public function test_two_files_have_a_short_name_each(): void {
		mkdir( $this->root . '/core' );
		$this->htaccess( self::DENY_ALL );
		$this->htaccess( self::DENY_GPT, '/core' );
		$this->options = array( 'home' => 'https://example.com', 'siteurl' => 'https://example.com/core' );
		$this->rules   = new \GenReady\Bots\ServerRules( $this->root . '/core/' );
		$data          = $this->data();
		$this->assertSame( array( 'core/.htaccess', '.htaccess' ), array_column( $data['rules'], 'file' ) );
		$this->assertStringNotContainsString( basename( $this->root ), (string) json_encode( $data ) );
	}

	public function test_nginx_does_not_read_the_rules(): void {
		$this->htaccess( self::DENY_ALL );
		$this->site['software'] = 'nginx/1.27';
		$data                   = $this->data();
		$this->assertFalse( $data['rules_readable'] );
		$this->assertSame( array(), $data['rules'] );
	}

	public function test_an_incomplete_look_at_the_rules_is_in_the_data(): void {
		$this->htaccess( "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} !(broken [NC]\nRewriteRule .* - [F]\n" );
		$this->assertTrue( $this->data()['rules_incomplete'] );
	}

	public function test_one_incomplete_file_of_two_counts(): void {
		mkdir( $this->root . '/core' );
		$this->htaccess( self::DENY_ALL );
		$this->htaccess( "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} !(broken [NC]\nRewriteRule .* - [F]\n", '/core' );
		$this->options = array( 'home' => 'https://example.com', 'siteurl' => 'https://example.com/core' );
		$this->rules   = new \GenReady\Bots\ServerRules( $this->root . '/core/' );
		$data          = $this->data();
		$this->assertTrue( $data['rules_incomplete'] );
		$this->assertCount( 1, $data['rules'] );
	}

	// Apache also applies the .htaccess of the folder above, and we do not read that one.
	public function test_a_site_in_a_folder_is_an_incomplete_look(): void {
		$this->htaccess( '' );
		foreach ( array( 'https://example.com/blog' => true, 'https://example.com/blog/' => true, 'https://example.com/' => false, 'https://example.com' => false ) as $home => $incomplete ) {
			$this->options = array( 'home' => $home, 'siteurl' => $home );
			$this->assertSame( $incomplete, $this->data()['rules_incomplete'], $home );
		}
	}

	public function test_a_file_that_is_too_big_is_an_incomplete_look(): void {
		$this->htaccess( self::DENY_ALL . str_repeat( "# a comment\n", 100000 ) );
		$data = $this->data();
		$this->assertSame( array(), $data['rules'] );
		$this->assertTrue( $data['rules_incomplete'], 'read() gives an empty text for it, as for an empty file.' );
	}

	public function test_a_file_that_we_may_not_read_is_an_incomplete_look(): void {
		$this->htaccess( self::DENY_ALL );
		chmod( $this->root . '/.htaccess', 0000 );
		if ( is_readable( $this->root . '/.htaccess' ) ) {
			$this->markTestSkipped( 'This user can read every file.' );
		}
		$this->assertTrue( $this->data()['rules_incomplete'] );
	}

	public function test_an_empty_file_is_a_complete_look(): void {
		$this->htaccess( '' );
		$this->assertFalse( $this->data()['rules_incomplete'] );
	}

	// The early firewalls and their logs.

	public function test_an_early_firewall_with_a_log(): void {
		$this->wordfence_log( array(), array( 'oldest' => self::SINCE + 5 ) );
		$this->early( '', 'tool.php' );
		$this->assertSame(
			array(
				array( 'slug' => 'wordfence', 'file' => 'wordfence-waf.php', 'name' => 'Wordfence Security', 'log_read' => true, 'log_since' => self::SINCE + 5, 'log_empty' => false, 'learning' => false ),
				array( 'slug' => '', 'file' => 'tool.php', 'name' => '', 'log_read' => false, 'log_since' => 0, 'log_empty' => false, 'learning' => false ),
			),
			$this->data()['early']
		);
	}

	public function test_a_log_that_covers_the_window_has_no_start(): void {
		$this->wordfence_log( array(), array( 'oldest' => self::SINCE ) );
		$this->assertSame( 0, $this->data()['early'][0]['log_since'] );
	}

	public function test_an_empty_log_is_not_a_log_of_the_whole_window(): void {
		$this->early( self::AIOS );
		$this->aios_log( array(), array( 'oldest' => 0 ) );
		$early = $this->data()['early'][0];
		$this->assertSame( array( true, 0, true ), array( $early['log_read'], $early['log_since'], $early['log_empty'] ) );
	}

	public function test_a_log_that_cannot_be_read_keeps_the_note_and_the_counts(): void {
		$this->refusals( 'Googlebot', 5, 'wordfence' );
		$this->early( 'wordfence' );
		$data = $this->data();
		$this->assertFalse( $data['early'][0]['log_read'] );
		$this->assertSame( 5, $data['refused'][0]['refused'] );
		$this->assertSame( array(), $data['failed'], 'log_read says it.' );
	}

	public function test_the_refusals_with_the_address_of_a_proxy(): void {
		$this->early( self::AIOS );
		$rules = array( 'Block fake Googlebots' => 20, 'Block request strings' => 10, 'Bad query strings' => 6, 'Blocked IPs' => 4 );
		$this->aios_log( array(), array( 'proxy' => array( $this->proxy_rows( 40, 'cloudflare', $rules ) ) ) );
		$this->wordfence_log( array() );
		$want = array(
			'slug'       => self::AIOS,
			'name'       => 'All-In-One Security (AIOS)',
			'kind'       => 'cloudflare',
			'count'      => 40,
			'last_at'    => self::NOW - 60,
			'rules'      => array( 'Block fake Googlebots', 'Block request strings', 'Bad query strings' ),
			'googlebots' => 20,
			'counted'    => false,
		);
		$this->assertSame( array( $want ), $this->data()['proxy'] );
	}

	public function test_inside_wordpress_the_refusals_behind_a_proxy_are_counted(): void {
		$this->refusals( 'Googlebot', 4, self::AIOS );
		$this->aios_log( array(), array( 'proxy' => array( $this->proxy_rows( 13 ) ) ) );
		$this->assertSame( array( true ), array_column( $this->data()['proxy'], 'counted' ) );
	}

	// All In One Security then logs the public address of the server, which is on no list and is no proxy that we know.
	public function test_a_program_in_front_on_the_same_server(): void {
		$this->site['loopback'] = true;
		$this->options['aio_wp_security_configs'] = array( 'aiowps_ip_retrieve_method' => '0' );
		$this->aios_log( array() );
		$this->assertSame( array(), $this->data()['proxy'], 'Not early: the recorder sees the refusals.' );
		$this->early( self::AIOS );
		$this->assertSame( array( 'loopback' ), array_column( $this->data()['proxy'], 'kind' ) );
		$this->aios_log( array( $this->aios_row( 'googlebot', 2 ) ) );
		$this->assertSame( array(), $this->data()['proxy'], 'The log has the addresses of bots, so the setting is right.' );
		$this->aios_log( array(), array( 'proxy' => array( $this->proxy_rows( 13 ) ) ) );
		$this->assertSame( array( 'cloudflare' ), array_column( $this->data()['proxy'], 'kind' ) );
		$this->aios_log( array(), array( 'oldest' => 0 ) );
		$this->assertSame( array(), $this->data()['proxy'], 'An empty log hides nothing.' );
	}

	/** The option of All In One Security, and whether it proves that the plugin uses REMOTE_ADDR. */
	public function address_settings(): array {
		$key = 'aiowps_ip_retrieve_method';
		return array(
			'REMOTE_ADDR'           => array( array( $key => '0' ), true ),
			'REMOTE_ADDR, a number' => array( array( $key => 0 ), true ),
			'empty'                 => array( array( $key => '' ), true ),
			'no such key'           => array( array( 'other' => '1' ), true ),
			'Cloudflare'            => array( array( $key => '1' ), false ),
			'X-Forwarded-For'       => array( array( $key => '2' ), false ),
			'an array as value'     => array( array( $key => array( '0' ) ), false ),
			'an object as value'    => array( array( $key => new \stdClass() ), false ),
			'no option'             => array( false, false ),
			'a text'                => array( 'broken', false ),
			'an object'             => array( new \stdClass(), false ),
		);
	}

	/** @dataProvider address_settings */
	public function test_a_program_in_front_is_a_gap_only_with_remote_addr( $option, bool $is_gap ): void {
		$this->site['loopback'] = true;
		$this->options['aio_wp_security_configs'] = $option;
		$this->early( self::AIOS );
		$this->aios_log( array() );
		$data = $this->data();
		$this->assertSame( $is_gap ? array( 'loopback' ) : array(), array_column( $data['proxy'], 'kind' ) );
		$this->assertSame( array(), $data['failed'] );
	}

	public function test_the_settings_of_all_in_one_security_are_read_only_when_needed(): void {
		$names = array();
		Functions\when( 'get_option' )->alias( function ( $name, $fallback = false ) use ( &$names ) { $names[] = $name; return $fallback; } );
		$this->early( self::AIOS );
		$this->aios_log( array() );
		$this->data();
		$this->site['loopback'] = true;
		$this->aios_log( array( $this->aios_row( 'googlebot', 2 ) ) );
		$this->data();
		$this->assertNotContains( 'aio_wp_security_configs', $names );
		$this->aios_log( array() );
		$this->data();
		$this->assertContains( 'aio_wp_security_configs', $names );
	}

	public function test_no_address_leaves_the_real_readers(): void {
		$lists                    = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/data/bot-lists.json' ), true );
		$ip                       = explode( '/', $lists['lists']['googlebot'][0] )[0];
		$db                       = new \GenReady\Tests\Fixtures\LogDb();
		$db->tables               = array( 'wp_aiowps_audit_log' );
		$db->oldest               = (string) ( self::NOW - 9 * 86400 );
		$db->log_rows             = array(
			array( 'created' => (string) ( self::NOW - 9 ), 'ip' => $ip, 'details' => '{"firewall_event":{"rule_name":"Block fake Googlebots"}}' ),
			array( 'created' => (string) ( self::NOW - 9 ), 'ip' => '10.0.0.7', 'details' => '{}' ),
		);
		$GLOBALS['wpdb']          = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test double.
		$this->check->on          = false;
		$this->early( self::AIOS );
		$report = new Report( $this->check, new \GenReady\Bots\VisitStore(), new \GenReady\Bots\ServerRules( $this->root ), $this->firewall, new Wordfence( new Lists(), self::NOW ), new AllInOneSecurity( new Lists(), self::NOW ), $this->caches, array( 'included' => array( '/a/wp-settings.php' ), 'abspath' => $this->root, 'plugins_dir' => '', 'software' => '', 'memory' => 0 ) );
		$data   = $report->data( self::NOW );
		$this->assertSame( 1, $this->line( $data, 'Googlebot' )['refused'] );
		$this->assertSame( 1, $data['proxy'][0]['count'] );
		$this->assertStringNotContainsString( $ip, (string) json_encode( $data ) );
		$this->assertStringNotContainsString( '10.0.0.7', (string) json_encode( $data ) );
	}

	// A part that fails.

	public function test_a_failing_part_does_not_break_the_others(): void {
		$this->refusals( 'Googlebot', 5 );
		$this->rules = new BrokenRules( $this->root );
		$data        = $this->data();
		$this->assertSame( array(), $data['rules'] );
		$this->assertSame( array( 'Googlebot' ), $this->keys( $data['refused'] ) );
		$this->assertSame( array( 'rules' ), $data['failed'] );
	}

	public function test_failing_caches_and_a_failing_look_for_early_files(): void {
		$this->refusals( 'Googlebot', 5 );
		$this->caches->throws   = true;
		$this->firewall->throws = true;
		$data                   = $this->data();
		$this->assertSame( array( 'early', 'caches' ), $data['failed'] );
		$this->assertCount( 1, $data['refused'] );
	}

	public function test_a_list_of_files_without_wordpress_is_a_failed_look(): void {
		$this->firewall         = new \GenReady\Bots\EarlyFirewall();
		$this->site['included'] = array( '/somewhere/index.php' );
		$this->assertSame( array( 'early' ), $this->data()['failed'] );
	}

	public function test_a_failing_log_keeps_the_counts(): void {
		$this->refusals( 'Googlebot', 5, 'wordfence' );
		$this->early( 'wordfence' );
		$this->wordfence->answer = new \RuntimeException( 'log' );
		$data                    = $this->data();
		$this->assertSame( array( 'wordfence_log' ), $data['failed'] );
		$this->assertFalse( $data['early'][0]['log_read'] );
		$this->assertSame( 5, $data['refused'][0]['refused'] );
	}

	public function test_counts_that_cannot_be_read_are_not_a_site_without_visits(): void {
		$this->visits( 'Googlebot', 5 );
		$this->db->fail_on = 'SUM(visits)';
		$data              = $this->data();
		$this->assertSame( array( 'counts' ), $data['failed'] );
		$this->assertSame( array(), $data['none'] );
		$this->assertSame( array(), $data['clear'] );
	}

	// Names and memory.

	public function test_the_name_comes_from_get_plugins(): void {
		$this->plugins                   = array(
			'suite/addon.php'   => array( 'Name' => 'Suite Add-on' ),
			'suite/suite.php'   => array( 'Name' => "Suite <b>Pro</b> &amp;\n Co" ),
			'pair/one.php'      => array( 'Name' => 'Pair One' ),
			'pair/two.php'      => array( 'Name' => 'Pair Two' ),
			'single.php'        => array( 'Name' => 'Single File' ),
			'nameless/main.php' => array( 'Name' => '' ),
		);
		$this->options['active_plugins'] = array( 'suite/suite.php', 'single.php' );
		foreach ( array( 'suite' => 6, 'pair' => 5, 'single.php' => 4, 'nameless' => 3, 'deleted-plugin' => 2 ) as $slug => $count ) {
			$this->refusals( 'Googlebot', $count, (string) $slug );
		}
		$this->assertSame( array( 'Suite Pro & Co', 'Pair One', 'Single File', 'nameless', 'deleted-plugin' ), array_column( $this->data()['refused'][0]['by'], 'name' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_create_takes_the_memory_limit_from_before_the_admin_area(): void {
		define( 'WP_PLUGIN_DIR', $this->root . '/plugins' );
		define( 'WPMU_PLUGIN_DIR', $this->root . '/mu-plugins' );
		eval( 'class WP_Site_Health { public $php_memory_limit = "40M"; public static function get_instance() { return new self(); } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for the class of WordPress.
		Functions\when( 'wp_convert_hr_to_bytes' )->alias( function ( $value ) { return (int) $value * 1048576; } );
		Functions\when( 'plugin_basename' )->justReturn( 'genready/genready.php' );
		ini_set( 'memory_limit', '512M' );
		$data = Report::create()->data( self::NOW );
		$this->assertTrue( $data['available'] );
		$this->assertFalse( $data['on'] );
		$this->assertTrue( $data['low_memory'] );
		$this->assertSame( array( 'early' ), $data['failed'], 'No WordPress runs here.' );
	}

	public function test_rows_that_nobody_expects_do_not_break_the_screen(): void {
		$this->refusals( 'Googlebot', 5 );
		$this->wordfence_log( array( array( 'bot' => array() ) ) );
		$data = $this->data();
		$this->assertSame( array( 'wordfence_log' ), $data['failed'] );
		$this->assertSame( array( 'Googlebot' ), $this->keys( $data['refused'] ) );
	}

	/** @dataProvider memory_limits */
	public function test_a_small_memory_limit_is_told( int $limit, bool $low ): void {
		$this->site['memory'] = $limit;
		$this->assertSame( $low, $this->data()['low_memory'] );
	}

	public function memory_limits(): array {
		return array(
			'32 MB'        => array( 32 * 1048576, true ),
			'40 MB'        => array( 40 * 1048576, true ),
			'64 MB'        => array( 64 * 1048576, false ),
			'no limit'     => array( -1, false ),
			'not known'    => array( 0, false ),
		);
	}

	// The list of visitors.

	public function test_the_list_has_30_days_and_the_refusals_have_7(): void {
		$this->visits( 'GPTBot', 5, array( 'day' => '2026-12-10', 'last_at' => 1796900000 ) );
		$data = $this->data();
		$this->assertSame( 5, $data['visitors']['groups']['training'][0]['visits'] );
		$this->assertSame( 1796900000, $data['visitors']['groups']['training'][0]['last_at'] );
		$this->assertSame( 0, $data['visits'] );
		$this->assertSame( array(), $data['failed'] );
	}

	public function test_a_refused_visit_is_a_visit_too(): void {
		$this->refusals( 'Applebot', 2, 'alpha' );
		$this->visits( 'Applebot', 3 );
		$this->assertSame( 5, $this->data()['visitors']['groups']['search'][0]['visits'] );
	}

	public function test_a_refusal_that_only_a_log_knows_is_no_missing_bot(): void {
		$this->wordfence_log( array( $this->wordfence_row( 'Applebot', 4 ) ) );
		$visitors = $this->data()['visitors'];
		$this->assertSame( array( 'Apple' ), $visitors['logged'] );
		$this->assertNotContains( 'Apple', $visitors['none'] );
	}

	public function test_a_refusal_of_a_company_can_be_each_of_its_bots(): void {
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( 'anthropic', 3 ) ) );
		$visitors = $this->data()['visitors'];
		$this->assertSame( array( 'Claude', 'ClaudeBot' ), $visitors['maybe'] );
		$this->assertSame( array(), array_intersect( array( 'Claude', 'ClaudeBot' ), $visitors['none'] ) );
	}

	public function test_no_list_without_counts(): void {
		$this->visits( 'GPTBot', 5 );
		$this->check->problem = 'no_table';
		$this->assertNull( $this->data()['visitors'] );
		$this->check->problem = '';
		$this->check->on      = false;
		$data                 = $this->data();
		$this->assertNull( $data['visitors'] );
		$this->assertSame( array(), $data['failed'] );
	}

	public function test_a_failed_read_of_the_list_keeps_the_refusals(): void {
		$this->refusals( 'Googlebot', 5, 'alpha' );
		$this->db->fail_on = 'SELECT day, bot';
		$data              = $this->data();
		$this->assertNull( $data['visitors'] );
		$this->assertSame( array( 'visitors' ), $data['failed'] );
		$this->assertSame( array( 'Googlebot' ), $this->keys( $data['refused'] ) );
	}
}
