<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use Brain\Monkey\Functions;
use GenReady\Bots\Culprit;
use GenReady\Bots\Lists;
use GenReady\Bots\Recorder;
use GenReady\Bots\VisitStore;
use GenReady\Tests\Fixtures\RecordingWpdb;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/RecordingWpdb.php';

/** What record() counts and stores. StartTest runs the shutdown function in its own process. */
class RecorderTest extends TestCase {
	/** 2026-12-27 12:00:00 UTC. */
	const NOW = 1798372800;

	const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
	const GPTBOT    = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.4; +https://openai.com/gptbot';
	const BROWSER   = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

	const HTML = array( 'X-Powered-By: PHP', 'Content-Type: text/html; charset=UTF-8' );

	/** Files that ran before wp-settings.php when Jetpack refuses early, as on the test site: no wp-load.php. */
	const JETPACK_EARLY = array(
		'/srv/site/wp-content/jetpack-waf/bootstrap.php',
		'/srv/site/wp-content/plugins/jetpack/vendor/composer/autoload_classmap.php',
		'/srv/site/wp-content/plugins/jetpack/jetpack_vendor/automattic/jetpack-waf/src/class-waf-runtime.php',
		'/srv/site/wp-content/jetpack-waf/rules/rules.php',
		'/srv/site/wp-content/jetpack-waf/rules/block-ip.php',
		'/srv/site/wp-content/plugins/jetpack/jetpack_vendor/automattic/jetpack-waf/src/class-waf-blocklog-manager.php',
		'/srv/site/wp-config.php',
	);

	/** Hooks that ran when WordPress has loaded, but did not read the request. */
	const LOADED = array(
		'plugins_loaded' => 1,
		'init'           => 1,
		'wp_loaded'      => 1,
	);

	/** Globals of WordPress that a test sets. */
	const GLOBALS_OF_WP = array( 'wpdb', 'wp_filter', 'wp_current_filter', '_wp_plugin_file', 'mu_plugin', 'network_plugin', 'plugin' );

	/** @var string A wp-content folder outside our plugin: our own files never count. */
	private static $content;
	/** @var RecordingWpdb */
	private $db;
	/** @var int[] Hook => how often it ran. */
	private $ran = array();
	/** @var string[] The option active_plugins. */
	private $active = array();

	public static function setUpBeforeClass(): void {
		self::$content = sys_get_temp_dir() . '/genready-recorder-' . uniqid( '', true );
		mkdir( self::$content . '/mu-plugins', 0777, true );
		foreach ( array( 'alpha', 'wordfence', 'jetpack', 'jetpack-protect' ) as $plugin ) {
			mkdir( self::$content . '/plugins/' . $plugin, 0777, true );
			touch( self::$content . "/plugins/$plugin/main.php" );
		}
	}

	public static function tearDownAfterClass(): void {
		foreach ( glob( self::$content . '/plugins/*' ) as $dir ) {
			unlink( $dir . '/main.php' );
			rmdir( $dir );
		}
		rmdir( self::$content . '/plugins' );
		rmdir( self::$content . '/mu-plugins' );
		rmdir( self::$content );
	}

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->db        = new RecordingWpdb();
		$GLOBALS['wpdb'] = $this->db;
		Functions\when( 'wp_normalize_path' )->returnArg();
		Functions\when( 'did_action' )->alias(
			function ( $hook ) {
				return $this->ran[ $hook ] ?? 0;
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) {
				return 'active_plugins' === $name ? $this->active : $fallback;
			}
		);
	}

	protected function tearDown(): void {
		foreach ( self::GLOBALS_OF_WP as $name ) {
			unset( $GLOBALS[ $name ] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/** WordPress loads this plugin now. */
	private function loading( string $plugin ): void {
		$GLOBALS['_wp_plugin_file'] = self::$content . "/plugins/$plugin/main.php";
	}

	private function record( int $status, array $server = array(), array $headers = self::HTML, array $early = array() ): ?array {
		$server  += array(
			'REQUEST_METHOD'  => 'GET',
			'REQUEST_URI'     => '/',
			'HTTP_USER_AGENT' => self::GOOGLEBOT,
			'REMOTE_ADDR'     => '66.249.66.1',
		);
		$recorder = new Recorder( new Lists(), new VisitStore(), new Culprit( self::$content . '/plugins', self::$content . '/mu-plugins' ) );
		return $recorder->record( $server, $status, $headers, $early, self::NOW );
	}

	public function test_a_refused_googlebot_is_stored(): void {
		$this->loading( 'alpha' );
		$this->assertSame(
			array(
				'bot'        => 'Googlebot',
				'confirmed'  => true,
				'outcome'    => 'refused',
				'status'     => 403,
				'blocked_by' => 'alpha',
				'path'       => '/',
			),
			$this->record( 403 )
		);
		$this->assertStringContainsString( "('2026-12-27', 'Googlebot', 1, 'refused', 403, 'alpha', ", $this->db->starting( 'INSERT' )[0] );
	}

	public function test_a_false_googlebot_is_not_confirmed(): void {
		$visit = $this->record( 403, array( 'REMOTE_ADDR' => '8.8.8.8' ) );
		$this->assertFalse( $visit['confirmed'] );
		$this->assertStringContainsString( "'Googlebot', 0, 'refused'", $this->db->starting( 'INSERT' )[0] );
	}

	public function test_a_visit_with_no_address_is_not_confirmed(): void {
		$this->assertFalse( $this->record( 403, array( 'REMOTE_ADDR' => null ) )['confirmed'] );
	}

	public function test_a_bot_without_a_list_is_not_confirmed_and_reads_no_option(): void {
		Functions\expect( 'get_option' )->never();
		$this->assertFalse( $this->record( 200, array( 'HTTP_USER_AGENT' => 'Bytespider' ) )['confirmed'] );
	}

	public function test_the_address_and_the_query_are_not_in_the_visit_or_the_table(): void {
		$visit = $this->record( 403, array( 'REQUEST_URI' => '/page?ip=66.249.66.1', 'HTTP_X_FORWARDED_FOR' => '66.249.66.2' ) );
		$this->assertSame( '/page', $visit['path'] );
		$this->assertStringNotContainsString( '66.249.66', json_encode( array( $visit, $this->db->statements ) ) );
	}

	/** @dataProvider addresses_of_a_page */
	public function test_the_path_holds_no_query_and_no_host( string $uri, string $path ): void {
		$this->assertSame( $path, $this->record( 403, array( 'REQUEST_URI' => $uri ) )['path'] );
	}

	public function addresses_of_a_page(): array {
		return array(
			'encoded question mark'          => array( '/page%3Fip=1.2.3.4&token=abc', '/page' ),
			'encoded question mark, small'   => array( '/page%3fip=1.2.3.4?x=1', '/page' ),
			'encoded hash'                   => array( '/page%23token', '/page' ),
			'other codes stay'               => array( '/caf%C3%A9', '/caf%C3%A9' ),
			'full address'                   => array( 'http://example.com/a?b=1', '/a' ),
			'full address, port, upper case' => array( 'HTTPS://example.com:8443/a', '/a' ),
			'full address without a path'    => array( 'http://example.com', '/' ),
			'full address, only a query'     => array( 'http://example.com?a=1', '/' ),
			'an address in the path'         => array( '/go/http://example.com/a', '/go/http://example.com/a' ),
		);
	}

	public function test_the_login_of_a_full_address_is_not_counted(): void {
		$this->assertNull( $this->record( 403, array( 'REQUEST_URI' => 'http://example.com/wp-login.php' ) ) );
		$this->assertNull( $this->record( 200, array( 'REQUEST_URI' => 'http://example.com/robots.txt' ) ) );
	}

	/** @dataProvider connections */
	public function test_the_database_connection_is_checked_once( bool $alive ): void {
		$this->db        = new class() extends RecordingWpdb {
			public $alive;
			public $checks = array();
			public function check_connection( $allow_bail = true ) {
				$this->checks[] = $allow_bail;
				return $this->alive;
			}
		};
		$this->db->alive = $alive;
		$GLOBALS['wpdb'] = $this->db;
		$this->assertSame( $alive, null !== $this->record( 403 ) );
		$this->assertNull( $this->record( 301 ), 'No check for a request that does not count.' );
		$this->assertSame( array( false ), $this->db->checks );
		$this->assertCount( (int) $alive, $this->db->starting( 'INSERT' ) );
	}

	public function connections(): array {
		return array( 'alive' => array( true ), 'lost' => array( false ) );
	}

	public function test_a_read_page_has_no_culprit(): void {
		$this->loading( 'alpha' );
		$visit = $this->record( 200, array( 'HTTP_USER_AGENT' => self::GPTBOT ) );
		$this->assertSame( array( 'GPTBot', 'read', '' ), array( $visit['bot'], $visit['outcome'], $visit['blocked_by'] ) );
	}

	public function test_a_503_keeps_the_name(): void {
		$this->loading( 'wordfence' );
		$visit = $this->record( 503 );
		$this->assertSame( array( 'server_error', 503, 'wordfence' ), array( $visit['outcome'], $visit['status'], $visit['blocked_by'] ) );
	}

	public function test_a_500_has_no_name(): void {
		$this->loading( 'alpha' );
		$visit = $this->record( 500 );
		$this->assertSame( array( 'server_error', '' ), array( $visit['outcome'], $visit['blocked_by'] ) );
	}

	public function test_no_content_type_header_uses_default_mimetype(): void {
		$old = ini_set( 'default_mimetype', 'text/html' );
		try {
			$this->assertSame( 'read', $this->record( 200, array(), array( 'X-Powered-By: PHP' ) )['outcome'] );
			ini_set( 'default_mimetype', 'application/json' );
			$this->assertNull( $this->record( 200, array(), array() ) );
		} finally {
			ini_set( 'default_mimetype', $old );
		}
	}

	public function test_the_name_of_the_content_type_header_can_have_any_case(): void {
		$this->assertNull( $this->record( 200, array(), array( 'content-type: application/rss+xml' ) ) );
	}

	/** @dataProvider not_counted */
	public function test_not_counted( int $status, array $server ): void {
		$this->assertNull( $this->record( $status, $server ) );
		$this->assertSame( array(), $this->db->statements );
	}

	public function not_counted(): array {
		$cases = array(
			'POST'                => array( 403, array( 'REQUEST_METHOD' => 'POST' ) ),
			'HEAD'                => array( 403, array( 'REQUEST_METHOD' => 'HEAD' ) ),
			'no method'           => array( 403, array( 'REQUEST_METHOD' => null ) ),
			'redirect'            => array( 301, array() ),
			'browser'             => array( 403, array( 'HTTP_USER_AGENT' => self::BROWSER ) ),
			'user agent array'    => array( 403, array( 'HTTP_USER_AGENT' => array( self::GOOGLEBOT ) ) ),
			'no user agent'       => array( 403, array( 'HTTP_USER_AGENT' => null ) ),
			'address is an array' => array( 403, array( 'REQUEST_URI' => array( '/' ) ) ),
			'no address'          => array( 403, array( 'REQUEST_URI' => '' ) ),
			'read robots.txt'     => array( 200, array( 'REQUEST_URI' => '/robots.txt' ) ),
		);
		$paths = array( '/wp-login.php', '/wp-login.php?action=register', '/blog/wp-admin/x', '/wp-admin', '/WP-Admin/', '/wp%2Dadmin/', '/wp-admin/admin-ajax.php?action=x', '/xmlrpc.php', '/wp-json', '/wp-json/wp/v2/posts', '/index.php/wp-json/wp/v2/posts', '/?rest_route=/x', '/blog/?a=1&rest_route=/x', '/wp-cron.php?doing_wp_cron=1', '/a.css' );
		foreach ( $paths as $path ) {
			$cases[ $path ] = array( 403, array( 'REQUEST_URI' => $path ) );
		}
		return $cases;
	}

	/** @dataProvider counted_paths */
	public function test_a_page_with_a_name_that_looks_like_wordpress_counts( string $path ): void {
		$this->assertSame( 'refused', $this->record( 403, array( 'REQUEST_URI' => $path ) )['outcome'] );
	}

	public function counted_paths(): array {
		return array(
			array( '/wp-admin-tips/' ),
			array( '/my-wp-login.php-guide/' ),
			array( '/guide?next=/wp-admin/' ),
			array( '/wp-json-explained' ),
		);
	}

	public function test_a_refused_robots_txt_counts(): void {
		$this->assertSame( 'refused', $this->record( 403, array( 'REQUEST_URI' => '/robots.txt' ), array( 'Content-Type: text/plain' ) )['outcome'] );
	}

	/** @dataProvider loading_globals */
	public function test_the_file_that_loads_now( array $globals, string $name ): void {
		foreach ( $globals as $key => $value ) {
			$GLOBALS[ $key ] = is_string( $value ) ? str_replace( '{plugins}', self::$content . '/plugins', $value ) : $value;
		}
		$this->assertSame( $name, $this->record( 403 )['blocked_by'] );
	}

	public function loading_globals(): array {
		$alpha     = '{plugins}/alpha/main.php';
		$wordfence = '{plugins}/wordfence/main.php';
		return array(
			'the safe copy wins'        => array( array( '_wp_plugin_file' => $alpha, 'plugin' => $wordfence ), 'alpha' ),
			'a plugin overwrote $plugin' => array( array( '_wp_plugin_file' => $alpha, 'plugin' => array( 1 ) ), 'alpha' ),
			'must-use'                  => array( array( 'mu_plugin' => $alpha ), 'alpha' ),
			'network'                   => array( array( 'network_plugin' => $alpha ), 'alpha' ),
			'plugin'                    => array( array( 'plugin' => $alpha ), 'alpha' ),
			'not text'                  => array( array( 'plugin' => array( $alpha ) ), '' ),
			'nothing'                   => array( array(), '' ),
		);
	}

	public function test_after_the_plugins_loaded_a_left_over_variable_gives_no_name(): void {
		$this->ran['plugins_loaded'] = 1;
		$GLOBALS['plugin']           = self::$content . '/plugins/alpha/main.php';
		$this->assertSame( '', $this->record( 403 )['blocked_by'] );
	}

	/** @dataProvider active_jetpacks */
	public function test_an_early_jetpack_refusal_gets_its_name( array $active, string $name ): void {
		$this->active = $active;
		$this->ran    = self::LOADED;
		$this->assertSame( $name, $this->record( 403, array(), self::HTML, self::JETPACK_EARLY )['blocked_by'] );
	}

	public function active_jetpacks(): array {
		return array(
			'jetpack' => array( array( 'alpha/alpha.php', 'jetpack/jetpack.php' ), 'jetpack' ),
			'protect' => array( array( 'jetpack-protect/jetpack-protect.php' ), 'jetpack-protect' ),
			'both'    => array( array( 'jetpack/jetpack.php', 'jetpack-protect/jetpack-protect.php' ), '' ),
			'none'    => array( array( 'alpha/alpha.php', 'jetpack-boost/jetpack-boost.php' ), '' ),
		);
	}

	/** @dataProvider no_early_jetpack */
	public function test_each_condition_of_early_jetpack_is_needed( int $status, string $path, array $early, array $stack ): void {
		$this->active                 = array( 'jetpack/jetpack.php' );
		$this->ran                    = self::LOADED;
		$GLOBALS['wp_current_filter'] = $stack;
		$this->assertSame( '', $this->record( $status, array( 'REQUEST_URI' => $path ), self::HTML, $early )['blocked_by'] );
	}

	public function no_early_jetpack(): array {
		return array(
			'another status'       => array( 503, '/', self::JETPACK_EARLY, array() ),
			'a PHP file'           => array( 403, '/tool.php?x=1', self::JETPACK_EARLY, array() ),
			'no early file'        => array( 403, '/', array( '/srv/site/wp-config.php' ), array() ),
			'another early file'   => array( 403, '/', array( '/srv/site/jetpack_vendor/bootstrap.php' ), array() ),
			'a normal visit'       => array( 403, '/', array_merge( self::JETPACK_EARLY, array( '/srv/site/index.php', '/srv/site/wp-blog-header.php', '/srv/site/wp-load.php' ) ), array() ),
			'a hook runs'          => array( 403, '/', self::JETPACK_EARLY, array( 'init' ) ),
		);
	}

	public function test_a_refusal_before_wordpress_has_loaded_is_not_from_early_jetpack(): void {
		$this->active = array( 'jetpack/jetpack.php' );
		$this->ran    = array( 'plugins_loaded' => 1 );
		$this->assertSame( '', $this->record( 403, array(), self::HTML, self::JETPACK_EARLY )['blocked_by'] );
	}

	public function test_a_plugin_that_loads_beside_early_jetpack_keeps_its_name(): void {
		$this->active = array( 'jetpack/jetpack.php' );
		$this->loading( 'alpha' );
		$this->assertSame( 'alpha', $this->record( 403, array(), self::HTML, self::JETPACK_EARLY )['blocked_by'] );
	}

	public function test_a_theme_refusal_beside_early_jetpack_gets_no_name(): void {
		$this->active = array( 'jetpack/jetpack.php' );
		$this->ran    = self::LOADED + array( 'parse_request' => 1 );
		$this->assertSame( '', $this->record( 403, array(), self::HTML, self::JETPACK_EARLY )['blocked_by'] );
	}

	public function test_jetpack_and_protect_share_code_so_both_active_gives_no_name(): void {
		$this->loading( 'jetpack' );
		$this->active = array( 'jetpack/jetpack.php' );
		$this->assertSame( 'jetpack', $this->record( 403 )['blocked_by'] );
		$this->active[] = 'jetpack-protect/jetpack-protect.php';
		$this->assertSame( '', $this->record( 403 )['blocked_by'] );
		$this->loading( 'alpha' );
		$this->assertSame( 'alpha', $this->record( 403 )['blocked_by'], 'Another plugin keeps its name.' );
	}
}
