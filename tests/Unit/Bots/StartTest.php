<?php
namespace GenReady\Tests\Unit\Bots;

use GenReady\Bots\Catalog;
use PHPUnit\Framework\TestCase;

/**
 * Runs start.php in its own PHP process, on the small WordPress of tests/fixtures/bots-site.
 * PHP warnings are printed there, so each test that compares the page also proves "no warning".
 */
class StartTest extends TestCase {
	/** @var string The site, outside our plugin: our own files are no owner of a refusal. */
	private static $site;

	const FILES = array( 'index.php', 'wp-load.php', 'wp-config.php', 'wp-settings.php', 'wp-includes/revision.php', 'wp-content/jetpack-waf/bootstrap.php', 'wp-content/plugins/refuser/on-load.php', 'wp-content/plugins/refuser/on-init.php' );

	const BOT = array(
		'REQUEST_METHOD'  => 'GET',
		'REQUEST_URI'     => '/',
		'HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
		'REMOTE_ADDR'     => '66.249.66.1',
	);

	const BROWSER = array( 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140.0.0.0 Safari/537.36' ) + self::BOT;

	public static function setUpBeforeClass(): void {
		self::$site = sys_get_temp_dir() . '/genready-start-' . uniqid( '', true );
		foreach ( array( 'wp-includes', 'wp-content/jetpack-waf', 'wp-content/plugins/refuser', 'wp-content/mu-plugins' ) as $dir ) {
			mkdir( self::$site . '/' . $dir, 0777, true );
		}
		foreach ( self::FILES as $file ) {
			copy( dirname( __DIR__, 2 ) . '/fixtures/bots-site/' . $file, self::$site . '/' . $file );
		}
	}

	public static function tearDownAfterClass(): void {
		foreach ( self::FILES as $file ) {
			unlink( self::$site . '/' . $file );
		}
		foreach ( array( 'wp-includes', 'wp-content/jetpack-waf', 'wp-content/plugins/refuser', 'wp-content/plugins', 'wp-content/mu-plugins', 'wp-content' ) as $dir ) {
			rmdir( self::$site . '/' . $dir );
		}
		rmdir( self::$site );
	}

	/** @return array The result file of the small WordPress, and 'page': all that it printed. */
	private function visit( array $changes = array() ): array {
		$scenario = $changes + array(
			'mode'         => 'early',
			'server'       => self::BOT,
			'server_after' => array(),
			'status'       => 200,
			'plugins'      => array(),
			'options'      => array(),
			'define'       => array(),
			'db'           => 'good',
			'buffer'       => false,
			'early_jetpack' => false,
			'fatal'        => false,
			'free_memory'  => 0,
			'stored_lists' => '',
			'src'          => dirname( __DIR__, 3 ) . '/src/Bots',
			'fixtures'     => dirname( __DIR__, 2 ) . '/fixtures',
		);
		$out      = self::$site . '/result.json';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- the shutdown function needs its own process.
		exec( implode( ' ', array_map( 'escapeshellarg', array( PHP_BINARY, '-d', 'memory_limit=128M', self::$site . '/index.php', json_encode( $scenario ), $out ) ) ) . ' 2>&1', $lines, $code );
		$page = implode( "\n", $lines );
		$this->assertFileExists( $out, 'The last shutdown function did not run. Output: ' . $page );
		$this->assertSame( ! empty( $changes['fatal'] ) ? 255 : 0, $code, $page );
		$result = json_decode( file_get_contents( $out ), true );
		unlink( $out );
		return array( 'page' => $page ) + $result;
	}

	private function inserts( array $result ): array {
		return preg_grep( '/^INSERT/', $result['statements'] );
	}

	private function assertStored( string $values, array $result ): void {
		$inserts = $this->inserts( $result );
		$this->assertCount( 1, $inserts, $result['page'] );
		$this->assertStringContainsString( $values, reset( $inserts ) );
	}

	/** @dataProvider modes */
	public function test_a_read_page_is_stored_and_the_page_stays_the_same( string $mode ): void {
		$result = $this->visit( array( 'mode' => $mode ) );
		$this->assertStored( "'Googlebot', 1, 'read', 200, ''", $result );
		$this->assertSame( 'PAGE', $result['page'] );
		$this->assertSame( $mode, $result['mode'] );
	}

	/** @dataProvider modes */
	public function test_a_refusal_on_a_hook_gets_its_name( string $mode ): void {
		$result = $this->visit( array( 'mode' => $mode, 'plugins' => array( 'refuser/on-init.php' ), 'status' => 403 ) );
		$this->assertStored( "'refused', 403, 'refuser'", $result );
		$this->assertSame( 'NO', $result['page'] );
	}

	public function modes(): array {
		return array( array( 'early' ), array( 'late' ) );
	}

	/** @dataProvider previews */
	public function test_wordpress_is_a_second_owner_only_for_a_preview( string $uri, string $name ): void {
		$result = $this->visit(
			array(
				'server'  => array( 'REQUEST_URI' => $uri ) + self::BOT,
				'plugins' => array( 'refuser/on-init.php' ),
				'status'  => 403,
			)
		);
		$this->assertStored( "'refused', 403, '$name'", $result );
	}

	public function previews(): array {
		return array(
			'both values'      => array( '/?p=1&preview_id=1&preview_nonce=x', '' ),
			'no preview_nonce' => array( '/?p=1&preview_id=1', 'refuser' ),
			'no preview_id'    => array( '/?p=1&preview_nonce=x', 'refuser' ),
		);
	}

	public function test_a_refusal_while_a_plugin_loads_gets_its_name(): void {
		$result = $this->visit( array( 'plugins' => array( 'refuser/on-load.php' ) ) );
		$this->assertStored( "'refused', 403, 'refuser'", $result );
		$this->assertSame( 'NO', $result['page'] );
	}

	public function test_an_early_jetpack_refusal_gets_its_name(): void {
		$result = $this->visit(
			array(
				'early_jetpack' => true,
				'options'       => array( 'active_plugins' => array( 'jetpack/jetpack.php' ) ),
			)
		);
		$this->assertStored( "'refused', 403, 'jetpack'", $result );
		$this->assertSame( array( 'NO', array() ), array( $result['page'], $result['globals'] ) );
	}

	/** @dataProvider modes */
	public function test_a_normal_visitor_costs_one_file_and_nothing_else( string $mode ): void {
		$result = $this->visit( array( 'mode' => $mode, 'server' => self::BROWSER ) );
		$this->assertSame( array( 'start.php', 'Catalog.php' ), array_values( array_intersect( $result['files'], self::files_of_bots() ) ) );
		$this->assertSame( array(), $result['options'] );
		$this->assertSame( array(), $result['statements'] );
		$this->assertSame( 'PAGE', $result['page'] );
	}

	public function test_a_visit_that_is_no_get_loads_no_file(): void {
		$result = $this->visit( array( 'server' => array( 'REQUEST_METHOD' => 'POST' ) + self::BOT ) );
		$this->assertSame( array( 'start.php' ), array_values( array_intersect( $result['files'], self::files_of_bots() ) ) );
	}

	private static function files_of_bots(): array {
		return array_map( 'basename', glob( dirname( __DIR__, 3 ) . '/src/Bots/*.php' ) );
	}

	/** @dataProvider modes */
	public function test_no_global_variable_stays( string $mode ): void {
		$this->assertSame( array(), $this->visit( array( 'mode' => $mode ) )['globals'] );
	}

	public function test_a_second_start_does_nothing(): void {
		$result = $this->visit( array( 'mode' => 'both' ) );
		$this->assertCount( 1, $this->inserts( $result ) );
		$this->assertSame( 'early', $result['mode'] );
		$this->assertSame( array(), $result['globals'] );
	}

	/** @dataProvider user_agents_without_a_name */
	public function test_an_array_or_missing_user_agent_does_nothing( array $server ): void {
		$result = $this->visit( array( 'server' => $server ) );
		$this->assertSame( array( 'PAGE', array() ), array( $result['page'], $result['statements'] ) );
	}

	public function user_agents_without_a_name(): array {
		return array(
			'array'      => array( array( 'HTTP_USER_AGENT' => array( 'Googlebot' ) ) + self::BOT ),
			'missing'    => array( array_diff_key( self::BOT, array( 'HTTP_USER_AGENT' => 1 ) ) ),
			'no request' => array( array() ),
		);
	}

	public function test_no_status_does_nothing(): void {
		$result = $this->visit( array( 'status' => null ) );
		$this->assertSame( array( 'PAGE', array() ), array( $result['page'], $result['statements'] ) );
	}

	/** @dataProvider bad_databases */
	public function test_an_error_in_the_store_is_caught( string $db ): void {
		$result = $this->visit( array( 'db' => $db ) );
		$this->assertSame( 'PAGE', $result['page'] );
	}

	public function bad_databases(): array {
		return array( array( 'broken' ), array( 'missing' ) );
	}

	public function test_a_missing_file_of_the_plugin_is_no_error(): void {
		// An update of the plugin can replace the folder while a visit runs.
		$src = self::$site . '/src';
		mkdir( $src );
		foreach ( array( 'start.php', 'Catalog.php', 'Lists.php' ) as $file ) {
			copy( dirname( __DIR__, 3 ) . '/src/Bots/' . $file, "$src/$file" );
		}
		try {
			$this->assertSame( 'PAGE', $this->visit( array( 'src' => $src ) )['page'] );
			unlink( "$src/Catalog.php" );
			$this->assertSame( 'PAGE', $this->visit( array( 'src' => $src ) )['page'] );
		} finally {
			array_map( 'unlink', glob( "$src/*" ) );
			rmdir( $src );
		}
	}

	/** @dataProvider files_that_disappear */
	public function test_a_file_that_cannot_be_read_after_the_check_is_no_error( string $gone ): void {
		// A folder with the name of the file: is_readable() says yes, and reading it fails.
		$src = self::$site . '/src';
		mkdir( "$src/$gone", 0777, true );
		foreach ( glob( dirname( __DIR__, 3 ) . '/src/Bots/*.php' ) as $file ) {
			if ( basename( $file ) !== $gone ) {
				copy( $file, $src . '/' . basename( $file ) );
			}
		}
		try {
			$result = $this->visit( array( 'src' => $src, 'buffer' => true ) );
			$this->assertSame( array( 'PAGE', array() ), array( $result['page'], $result['statements'] ) );
		} finally {
			rmdir( "$src/$gone" );
			array_map( 'unlink', glob( "$src/*" ) );
			rmdir( $src );
		}
	}

	public function files_that_disappear(): array {
		return array( array( 'Catalog.php' ), array( 'Lists.php' ), array( 'Recorder.php' ) );
	}

	/** @dataProvider lost_connections */
	public function test_a_lost_database_connection_stops_before_the_first_query( array $changes, string $page ): void {
		$result = $this->visit( $changes + array( 'db' => 'lost' ) );
		$this->assertSame( array( $page, array() ), array( $result['page'], $result['options'] ) );
	}

	public function lost_connections(): array {
		return array(
			'page'          => array( array( 'buffer' => true ), 'PAGE' ),
			'early Jetpack' => array( array( 'early_jetpack' => true ), 'NO' ),
		);
	}

	/** @dataProvider free_memory */
	public function test_the_recorder_stops_when_memory_is_short( int $megabytes, bool $counted ): void {
		$file = self::$site . '/lists.txt';
		file_put_contents( $file, serialize( self::biggest_lists() ) );
		try {
			foreach ( array( true, false ) as $buffer ) {
				$result = $this->visit( array( 'buffer' => $buffer, 'free_memory' => $megabytes * 1048576, 'stored_lists' => $file ) );
				$this->assertSame( 'PAGE', $result['page'] );
				$this->assertCount( (int) $counted, $this->inserts( $result ) );
			}
		} finally {
			unlink( $file );
		}
	}

	public function free_memory(): array {
		return array(
			'1 MB'  => array( 1, false ),
			'8 MB'  => array( 8, false ),
			'39 MB' => array( 39, false ),
			'41 MB' => array( 41, true ),
		);
	}

	/** The stored copy that needs the most memory: a download of 1,000,000 bytes with the shortest different prefixes. */
	private static function biggest_lists(): array {
		$lists = array_fill_keys( array_unique( array_filter( array_column( Catalog::BOTS, 'list' ) ) ), array( '66.249.64.0/19' ) );
		$bytes = strlen( json_encode( $lists ) );
		for ( $a = 1; $bytes < 999000; $a++ ) {
			for ( $i = 0; $i < 1000 && $bytes < 999000; $i++ ) {
				$prefix               = sprintf( '%d.%d.%d.%d', $a % 100, $a / 100, $i / 100, $i % 100 );
				$lists['anthropic'][] = $prefix;
				$bytes               += strlen( $prefix ) + 3;
			}
		}
		return array( 'format' => 1, 'date' => gmdate( 'Y-m-d', time() + 86400 ), 'lists' => $lists, 'cloudflare' => array( '104.16.0.0/13' ) );
	}

	/** @dataProvider no_page_constants */
	public function test_a_request_that_is_no_page_is_not_counted( string $constant ): void {
		$this->assertSame( array(), $this->visit( array( 'define' => array( $constant ), 'status' => 403 ) )['statements'] );
	}

	public function no_page_constants(): array {
		return array( array( 'REST_REQUEST' ), array( 'DOING_CRON' ), array( 'DOING_AJAX' ), array( 'XMLRPC_REQUEST' ), array( 'WP_CLI' ) );
	}

	/** @dataProvider modes */
	public function test_a_later_change_of_the_request_values_does_not_count( string $mode ): void {
		$result = $this->visit(
			array(
				'mode'         => $mode,
				'server'       => array( 'HTTP_USER_AGENT' => 'GPTBot/1.4', 'REQUEST_URI' => "/it's", 'REMOTE_ADDR' => '8.8.8.8' ) + self::BOT,
				'server_after' => array( 'HTTP_USER_AGENT' => 'other', 'REQUEST_URI' => "/it\\'s", 'REMOTE_ADDR' => '66.249.66.1' ),
			)
		);
		$this->assertStored( "'GPTBot', 0, 'read', 200", $result );
		$result = $this->visit( array( 'mode' => $mode, 'server' => self::BROWSER, 'server_after' => self::BOT ) );
		$this->assertSame( array(), $result['statements'] );
	}

	public function test_output_that_waits_in_a_buffer_and_the_headers_stay(): void {
		$bot     = $this->visit( array( 'buffer' => true ) );
		$browser = $this->visit( array( 'buffer' => true, 'server' => self::BROWSER ) );
		$this->assertCount( 1, $this->inserts( $bot ) );
		$this->assertSame( array( 'PAGE', 1 ), array( $bot['page'], $bot['buffers'] ) );
		$this->assertSame( $browser['headers'], $bot['headers'] );
	}

	public function test_a_warning_of_php_is_not_printed(): void {
		// More variables than max_input_vars: parse_str() warns.
		$server = array( 'REQUEST_URI' => '/?' . str_repeat( 'a[]=1&', 1500 ) ) + self::BOT;
		$result = $this->visit( array( 'server' => $server ) );
		$this->assertSame( 'PAGE', $result['page'] );
		$this->assertCount( 1, $this->inserts( $result ) );
	}

	/** @dataProvider fatal_statuses */
	public function test_a_fatal_error_never_names_a_plugin( int $status, string $values ): void {
		$result = $this->visit( array( 'plugins' => array( 'refuser/on-init.php' ), 'status' => $status, 'fatal' => true ) );
		$this->assertStored( $values, $result );
		$this->assertSame( 'NO', $result['page'] );
	}

	public function fatal_statuses(): array {
		return array(
			array( 500, "'server_error', 500, ''" ),
			array( 503, "'server_error', 503, ''" ),
		);
	}
}
