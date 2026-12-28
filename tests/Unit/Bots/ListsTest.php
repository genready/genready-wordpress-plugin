<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use Brain\Monkey\Functions;
use GenReady\Bots\Catalog;
use GenReady\Bots\Lists;
use PHPUnit\Framework\TestCase;

class ListsTest extends TestCase {
	/** @var array */
	private $options = array();
	/** @var array */
	private $updates = array();
	/** @var int Calls of get_option(). */
	private $reads = 0;
	/** @var string */
	private $dir;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = array();
		$this->updates = array();
		$this->reads   = 0;
		$this->dir     = sys_get_temp_dir() . '/genready-lists-' . uniqid( '', true );
		mkdir( $this->dir );
		$options = &$this->options;
		$updates = &$this->updates;
		$reads   = &$this->reads;
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) use ( &$options, &$reads ) {
				++$reads;
				return $options[ $key ] ?? $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $key, $value, $autoload = null ) use ( &$options, &$updates ) {
				$options[ $key ] = $value;
				$updates[]       = array( $key, $value, $autoload );
				return true;
			}
		);
		Functions\when( 'is_wp_error' )->alias(
			function ( $value ) {
				return $value instanceof \WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			function ( $response ) {
				return $response['response']['code'];
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			function ( $response ) {
				return $response['body'];
			}
		);
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
			unlink( $file );
		}
		rmdir( $this->dir );
		Monkey\tearDown();
		parent::tearDown();
	}

	/** A list file where each list id has one range of its own. */
	private function file_data( string $date = '2026-12-01', array $override = array() ): array {
		$lists = array();
		$index = 0;
		foreach ( array_unique( array_filter( array_column( Catalog::BOTS, 'list' ) ) ) as $id ) {
			$lists[ $id ] = array( '198.51.100.' . ( ++$index * 8 ) . '/29' );
		}
		$lists['gptbot'] = array( '198.51.100.0/29' );
		return array_merge(
			array(
				'format'     => 1,
				'date'       => $date,
				'bots'       => array(),
				'lists'      => $lists,
				'cloudflare' => array( '173.245.48.0/20' ),
			),
			$override
		);
	}

	private function shipped( array $data ): string {
		$path = $this->dir . '/bot-lists.json';
		file_put_contents( $path, json_encode( $data ) );
		return $path;
	}

	private function response( $body, int $code = 200 ): array {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => is_string( $body ) ? $body : json_encode( $body ),
		);
	}

	private function download( $response ): bool {
		Functions\when( 'wp_remote_get' )->justReturn( $response );
		return ( new Lists( $this->shipped( $this->file_data( '2026-01-01' ) ) ) )->refresh();
	}

	public function test_it_reads_nothing_until_it_is_asked(): void {
		new Lists( $this->dir . '/nope.json' );
		$this->assertSame( 0, $this->reads );
	}

	public function test_the_shipped_file_answers_when_no_copy_is_stored(): void {
		$lists = new Lists( $this->shipped( $this->file_data() ) );
		$this->assertTrue( $lists->confirms( 'GPTBot', '198.51.100.1' ) );
		$this->assertFalse( $lists->confirms( 'GPTBot', '203.0.113.1' ) );
		$this->assertSame( array( '173.245.48.0/20' ), $lists->cloudflare() );
	}

	public function test_the_real_shipped_file_confirms_a_googlebot_address(): void {
		$lists = new Lists();
		$this->assertTrue( $lists->confirms( 'Googlebot', '66.249.66.1' ) );
		$this->assertSame( array( 'googlebot' ), $lists->lists_of( '66.249.66.1' ) );
		$this->assertFalse( $lists->confirms( 'GPTBot', '66.249.66.1' ) );
		$this->assertNotSame( array(), $lists->cloudflare() );
	}

	public function test_it_reads_the_option_once_for_each_instance(): void {
		$lists = new Lists( $this->shipped( $this->file_data() ) );
		$lists->confirms( 'GPTBot', '198.51.100.1' );
		$lists->confirms( 'GPTBot', '198.51.100.2' );
		$lists->lists_of( '198.51.100.2' );
		$lists->cloudflare();
		$this->assertSame( 1, $this->reads );
	}

	public function test_the_newer_copy_answers(): void {
		$stored = $this->file_data( '2026-12-20', array( 'cloudflare' => array( '103.21.244.0/22' ) ) );
		$stored['lists']['gptbot'] = array( '203.0.113.0/24' );
		$this->options[ Lists::OPTION ] = $stored;

		$lists = new Lists( $this->shipped( $this->file_data( '2026-12-01' ) ) );
		$this->assertTrue( $lists->confirms( 'GPTBot', '203.0.113.9' ) );
		$this->assertFalse( $lists->confirms( 'GPTBot', '198.51.100.1' ) );
		$this->assertSame( array( '103.21.244.0/22' ), $lists->cloudflare() );

		$lists = new Lists( $this->shipped( $this->file_data( '2026-12-27' ) ) );
		$this->assertTrue( $lists->confirms( 'GPTBot', '198.51.100.1' ) );
		$this->assertFalse( $lists->confirms( 'GPTBot', '203.0.113.9' ) );
	}

	public function test_a_broken_stored_copy_is_ignored(): void {
		foreach ( array( 'text', 5, array(), $this->file_data( '2026-12-30', array( 'format' => 2 ) ), $this->file_data( 'tomorrow' ) ) as $broken ) {
			$this->options[ Lists::OPTION ] = $broken;
			$lists                          = new Lists( $this->shipped( $this->file_data() ) );
			$this->assertTrue( $lists->confirms( 'GPTBot', '198.51.100.1' ) );
		}
	}

	public function test_a_stored_copy_with_a_date_in_the_future_is_ignored(): void {
		$stored                         = $this->file_data( '2099-01-01' );
		$stored['lists']['gptbot']      = array( '203.0.113.0/24' );
		$this->options[ Lists::OPTION ] = $stored;
		$lists                          = new Lists( $this->shipped( $this->file_data( '2026-01-01' ) ) );
		$this->assertFalse( $lists->confirms( 'GPTBot', '203.0.113.9' ) );
		$this->assertTrue( $lists->confirms( 'GPTBot', '198.51.100.1' ) );
	}

	public function test_a_stored_copy_of_tomorrow_is_accepted_and_of_the_day_after_is_not(): void {
		$stored                    = $this->file_data( gmdate( 'Y-m-d', time() + 86400 ) );
		$stored['lists']['gptbot'] = array( '203.0.113.0/24' );
		$this->options[ Lists::OPTION ] = $stored;
		$this->assertTrue( ( new Lists( $this->shipped( $this->file_data( '2026-01-01' ) ) ) )->confirms( 'GPTBot', '203.0.113.9' ) );

		$stored['date']                 = gmdate( 'Y-m-d', time() + 2 * 86400 );
		$this->options[ Lists::OPTION ] = $stored;
		$this->assertFalse( ( new Lists( $this->shipped( $this->file_data( '2026-01-01' ) ) ) )->confirms( 'GPTBot', '203.0.113.9' ) );
	}

	public function test_refresh_refuses_a_date_in_the_future(): void {
		$this->assertFalse( $this->download( $this->response( $this->file_data( '2099-01-01' ) ) ) );
		$this->assertSame( array(), $this->updates );
		$this->assertArrayNotHasKey( Lists::OPTION, $this->options );
	}

	public function test_a_missing_or_broken_file_confirms_nothing_and_warns_never(): void {
		$missing = new Lists( $this->dir . '/nope.json' );
		$this->assertFalse( $missing->confirms( 'GPTBot', '198.51.100.1' ) );
		$this->assertSame( array(), $missing->lists_of( '198.51.100.1' ) );
		$this->assertSame( array(), $missing->cloudflare() );

		$path = $this->dir . '/bot-lists.json';
		foreach ( array( 'not json', '', '[]', '"x"', '{"format":1}', json_encode( $this->file_data( '2026-12-01', array( 'lists' => 'x' ) ) ) ) as $text ) {
			file_put_contents( $path, $text );
			$broken = new Lists( $path );
			$this->assertFalse( $broken->confirms( 'GPTBot', '198.51.100.1' ), $text );
			$this->assertSame( array(), $broken->cloudflare(), $text );
		}
		$this->assertFalse( ( new Lists( $this->dir ) )->confirms( 'GPTBot', '198.51.100.1' ), 'A folder.' );
	}

	public function test_a_file_over_the_limit_is_not_read(): void {
		$data            = $this->file_data();
		$data['padding'] = '';
		$path            = $this->shipped( $data );
		$data['padding'] = str_repeat( 'x', 200000 - filesize( $path ) );
		$path            = $this->shipped( $data );
		$this->assertSame( 200000, strlen( file_get_contents( $path ) ) );
		$this->assertNotSame( array(), ( new Lists( $path ) )->cloudflare(), 'The limit itself is good.' );
		$data['padding'] .= 'x';
		$path             = $this->shipped( $data );
		clearstatcache( true, $path ); // PHP 7.4 keeps the old size of a file that is written again.
		$this->assertSame( array(), ( new Lists( $path ) )->cloudflare() );
	}

	public function test_the_shipped_file_has_room_to_grow(): void {
		$this->assertLessThan( Lists::MAX_BYTES / 2, filesize( dirname( __DIR__, 3 ) . '/data/bot-lists.json' ), 'Near the limit the plugin would refuse its own lists. Raise it, and measure the memory in start.php again.' );
	}

	public function test_confirms_is_false_for_a_bot_without_a_list_and_for_an_unknown_bot(): void {
		$lists = new Lists( $this->shipped( $this->file_data() ) );
		$this->assertFalse( $lists->confirms( 'Bytespider', '198.51.100.1' ) );
		$this->assertFalse( $lists->confirms( 'meta-externalagent', '198.51.100.1' ) );
		$this->assertFalse( $lists->confirms( 'NotABot', '198.51.100.1' ) );
		$this->assertFalse( $lists->confirms( '', '' ) );
		$this->assertFalse( $lists->confirms( 'GPTBot', 'abc' ) );
	}

	public function test_one_list_confirms_every_bot_of_its_operator(): void {
		$lists = new Lists( $this->shipped( $this->file_data() ) );
		$ip    = $this->file_data()['lists']['anthropic'][0];
		$ip    = str_replace( '/29', '', $ip );
		foreach ( \GenReady\Bots\Tally::bots_of( 'anthropic' ) as $bot ) {
			$this->assertTrue( $lists->confirms( $bot, $ip ), $bot );
		}
		$this->assertSame( array( 'anthropic' ), $lists->lists_of( $ip ) );
		$this->assertSame( array(), $lists->lists_of( '203.0.113.1' ) );
		$this->assertSame( array(), $lists->lists_of( 'abc' ) );
	}

	public function test_a_list_with_a_bad_prefix_keeps_only_the_good_ones(): void {
		$data                  = $this->file_data();
		$data['lists']['gptbot'] = array( '0.0.0.0/0', 'x', 5, '198.51.100.0/29' );
		$lists                 = new Lists( $this->shipped( $data ) );
		$this->assertTrue( $lists->confirms( 'GPTBot', '198.51.100.1' ) );
		$this->assertFalse( $lists->confirms( 'GPTBot', '203.0.113.1' ), 'The prefix /0 does not count.' );
	}

	public function test_refresh_asks_the_server_and_stores_the_copy(): void {
		Functions\expect( 'wp_remote_get' )->once()->with(
			GENREADY_API_BASE . '/api/bot-lists.json',
			array(
				'user-agent'          => 'GenReady-WordPress/' . GENREADY_VERSION,
				'limit_response_size' => 200001,
				'timeout'             => 10,
				'redirection'         => 0,
			)
		)->andReturn( $this->response( $this->file_data( '2026-12-26', array( 'lists' => array_merge( $this->file_data()['lists'], array( 'gptbot' => array( '203.0.113.0/24', '203.0.113.0/33', 'x' ), 'other' => array( '1.1.1.0/24' ) ) ) ) ) ) );

		$lists = new Lists( $this->shipped( $this->file_data( '2026-01-01' ) ) );
		$this->assertTrue( $lists->refresh() );

		$this->assertCount( 1, $this->updates );
		$this->assertSame( Lists::OPTION, $this->updates[0][0] );
		$this->assertFalse( $this->updates[0][2], 'No autoload.' );
		$stored = $this->updates[0][1];
		$this->assertSame( '2026-12-26', $stored['date'] );
		$this->assertSame( array( '203.0.113.0/24' ), $stored['lists']['gptbot'], 'Only valid prefixes.' );
		$this->assertArrayNotHasKey( 'other', $stored['lists'], 'Only lists of known bots.' );
		$this->assertArrayNotHasKey( 'bots', $stored );

		$this->assertTrue( $lists->confirms( 'GPTBot', '203.0.113.5' ), 'The new copy answers at once.' );
		$this->assertTrue( ( new Lists( $this->shipped( $this->file_data( '2026-01-01' ) ) ) )->confirms( 'GPTBot', '203.0.113.5' ) );
	}

	/**
	 * @dataProvider bad_answers
	 */
	public function test_refresh_keeps_the_old_lists_for_a_bad_answer( callable $answer ): void {
		$this->assertFalse( $this->download( $answer( $this ) ) );
		$this->assertSame( array(), $this->updates );
		$this->assertArrayNotHasKey( Lists::OPTION, $this->options );
	}

	public function bad_answers(): array {
		$good = function ( array $override = array() ) {
			return function ( self $test ) use ( $override ) {
				return $test->response( $test->file_data( '2026-12-26', $override ) );
			};
		};
		$lists = function ( callable $change ) {
			return function ( self $test ) use ( $change ) {
				$data = $test->file_data( '2026-12-26' );
				return $test->response( $change( $data ) );
			};
		};
		return array(
			'WP_Error'          => array( function () { return new \WP_Error( 'http_request_failed', 'x' ); } ),
			'status 500'        => array( function ( self $test ) { return $test->response( $test->file_data( '2026-12-26' ), 500 ); } ),
			'status 404'        => array( function ( self $test ) { return $test->response( $test->file_data( '2026-12-26' ), 404 ); } ),
			'too big'           => array( function ( self $test ) { return $test->response( str_repeat( 'x', 200001 ) ); } ),
			'big json'          => array( function ( self $test ) { return $test->response( json_encode( array_merge( $test->file_data( '2026-12-26' ), array( 'p' => str_repeat( 'x', 200001 ) ) ) ) ); } ),
			'no json'           => array( function ( self $test ) { return $test->response( 'not json' ); } ),
			'json string'       => array( function ( self $test ) { return $test->response( '"x"' ); } ),
			'format 2'          => array( $good( array( 'format' => 2 ) ) ),
			'format as text'    => array( $good( array( 'format' => '1' ) ) ),
			'no date'           => array( $good( array( 'date' => 5 ) ) ),
			'bad date'          => array( $good( array( 'date' => 'soon' ) ) ),
			'missing list'      => array( $lists( function ( $d ) { unset( $d['lists']['gptbot'] ); return $d; } ) ),
			'list not an array' => array( $lists( function ( $d ) { $d['lists']['gptbot'] = 'x'; return $d; } ) ),
			'no valid prefix'   => array( $lists( function ( $d ) { $d['lists']['gptbot'] = array( '0.0.0.0/0', '::/0', 'x' ); return $d; } ) ),
			'IPv4 too wide'     => array( $lists( function ( $d ) { $d['lists']['gptbot'][] = '16.0.0.0/11'; return $d; } ) ),
			'IPv4, everybody'   => array( $lists( function ( $d ) { $d['lists']['gptbot'][] = '0.0.0.0/0'; return $d; } ) ),
			'IPv6 too wide'     => array( $lists( function ( $d ) { $d['lists']['gptbot'][] = '2600::/23'; return $d; } ) ),
			'IPv6, everybody'   => array( $lists( function ( $d ) { $d['lists']['gptbot'][] = ' ::/0 '; return $d; } ) ),
			'too wide, NUL'     => array( $lists( function ( $d ) { $d['lists']['gptbot'][] = "203.0.0.0/8\0"; return $d; } ) ),
			'too wide, spaces'  => array( $lists( function ( $d ) { $d['lists']['gptbot'][] = " \t203.0.0.0/8\x0B\r\n"; return $d; } ) ),
			'wide cloudflare'   => array( $lists( function ( $d ) { $d['cloudflare'][] = '104.0.0.0/8'; return $d; } ) ),
			'all /8 ranges'     => array( $lists( function ( $d ) { $d['lists']['gptbot'] = array_map( function ( $i ) { return "$i.0.0.0/8"; }, range( 0, 255 ) ); return $d; } ) ),
			'a redirect'        => array( function ( self $test ) { return $test->response( $test->file_data( '2026-12-26' ), 301 ); } ),
			'empty list'        => array( $lists( function ( $d ) { $d['lists']['gptbot'] = array(); return $d; } ) ),
			'no lists'          => array( $good( array( 'lists' => null ) ) ),
			'no cloudflare'     => array( $lists( function ( $d ) { unset( $d['cloudflare'] ); return $d; } ) ),
			'bad cloudflare'    => array( $good( array( 'cloudflare' => array( '0.0.0.0/0' ) ) ) ),
		);
	}

	/** The answer of the old way: the first list, in catalog order, whose prefixes hold the address. */
	public function test_the_widest_range_of_a_download(): void {
		$data                      = $this->file_data( '2026-12-26' );
		$data['lists']['gptbot'][] = '16.0.0.0/12';
		$data['lists']['gptbot'][] = '2600::/24';
		$this->assertTrue( $this->download( $this->response( $data ) ) );
		$this->assertSame( array( '198.51.100.0/29', '16.0.0.0/12', '2600::/24' ), $this->options[ Lists::OPTION ]['lists']['gptbot'] );
	}

	// One range that is too wide spoils the copy: the last good one stays, and a bot never loses its list.
	public function test_a_range_that_is_too_wide_keeps_the_last_good_copy(): void {
		$good                     = $this->file_data( '2026-12-20' );
		$good['lists']['gptbot']  = array( '203.0.113.0/24' );
		$this->assertTrue( $this->download( $this->response( $good ) ) );
		$wide                     = $this->file_data( '2026-12-26' );
		$wide['lists']['gptbot']  = array( '203.0.0.0/8' );
		$this->assertFalse( $this->download( $this->response( $wide ) ) );
		$this->assertSame( '2026-12-20', $this->options[ Lists::OPTION ]['date'] );
		$this->assertTrue( ( new Lists( $this->shipped( $this->file_data( '2026-01-01' ) ) ) )->confirms( 'GPTBot', '203.0.113.5' ) );
	}

	public function test_the_shipped_file_would_pass_as_a_download(): void {
		$body = (string) file_get_contents( dirname( __DIR__, 3 ) . '/data/bot-lists.json' );
		$this->assertTrue( $this->download( $this->response( $body ) ) );
		foreach ( json_decode( $body, true )['lists'] as $id => $prefixes ) {
			$this->assertCount( count( array_unique( $prefixes ) ), $this->options[ Lists::OPTION ]['lists'][ $id ], $id );
		}
	}

	/** @dataProvider addresses_of_genready */
	public function test_a_download_needs_https_on_a_live_site( string $base, string $type, bool $asks ): void {
		$calls = 0;
		Functions\when( 'wp_get_environment_type' )->justReturn( $type );
		Functions\when( 'wp_remote_get' )->alias( function () use ( &$calls ) { ++$calls; return $this->response( $this->file_data( '2026-12-26' ) ); } );
		$lists       = new class( $this->shipped( $this->file_data( '2026-01-01' ) ) ) extends Lists {
			/** @var string */
			public $base = '';
			protected function api_base(): string {
				return $this->base;
			}
		};
		$lists->base = $base;
		$this->assertSame( $asks, $lists->refresh() );
		$this->assertSame( $asks ? 1 : 0, $calls );
	}

	public function addresses_of_genready(): array {
		return array(
			'live site, http'        => array( 'http://genready.example', 'production', false ),
			'staging, http'          => array( 'http://genready.example', 'staging', false ),
			'development site, http' => array( 'http://127.0.0.1:5002', 'development', true ),
			'local site, http'       => array( 'http://127.0.0.1:5002', 'local', true ),
			'live site, https'       => array( 'HTTPS://genready.example', 'production', true ),
		);
	}

	// The plugin can be deleted while the download runs.
	public function test_a_download_asks_before_it_writes(): void {
		$log = array();
		Functions\when( 'wp_remote_get' )->alias( function () use ( &$log ) { $log[] = 'download'; return $this->response( $this->file_data( '2026-12-26' ) ); } );
		$lists = new Lists( $this->shipped( $this->file_data( '2026-01-01' ) ) );
		foreach ( array( false, true ) as $answer ) {
			$log = array();
			$this->assertSame( $answer, $lists->refresh( function () use ( &$log, $answer ) { $log[] = 'asked'; return $answer; } ) );
			$this->assertSame( array( 'download', 'asked' ), $log );
			$this->assertCount( $answer ? 1 : 0, $this->updates );
		}
	}

	/** @return string[] Every list that holds the address, in the order of the catalog. */
	private function scan( array $data, string $ip ): array {
		$ids = array();
		foreach ( array_unique( array_filter( array_column( Catalog::BOTS, 'list' ) ) ) as $id ) {
			if ( \GenReady\Bots\IpRanges::contains( $data['lists'][ $id ], $ip ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/** Bytes of an address plus or minus one. Null at the end of the address space. */
	private static function step( string $bytes, int $by ): ?string {
		for ( $i = strlen( $bytes ) - 1; $i >= 0; $i-- ) {
			$value = ord( $bytes[ $i ] ) + $by;
			if ( $value >= 0 && $value <= 255 ) {
				$bytes[ $i ] = chr( $value );
				return $bytes;
			}
			$bytes[ $i ] = chr( ( $value + 256 ) % 256 );
		}
		return null;
	}

	/** The same answer as scan(), from prefixes that were parsed once (the scan parses each prefix at each call: 10 ms). */
	private function quick_scan( array $parsed, string $ip ): array {
		$address = inet_pton( $ip );
		$ids     = array();
		foreach ( $parsed as $id => $prefixes ) {
			foreach ( $prefixes as $prefix ) {
				if ( strlen( $prefix[0] ) !== strlen( $address ) ) {
					continue;
				}
				$whole = $prefix[1] >> 3;
				$rest  = $prefix[1] & 7;
				$mask  = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
				if ( 0 === strncmp( $prefix[0], $address, $whole ) && ( 0 === $rest || ( ord( $prefix[0][ $whole ] ) & $mask ) === ( ord( $address[ $whole ] ) & $mask ) ) ) {
					$ids[] = $id;
					break;
				}
			}
		}
		return $ids;
	}

	/**
	 * The edges of every prefix of the shipped lists: first and last address, one before, one after.
	 * The reference is the scan with IpRanges::contains, which is slow and simple.
	 * Every prefix is checked against a quick reference. Every 25th prefix is also checked against
	 * the scan itself, and so is every prefix when GENREADY_FULL_SCAN=1 is set (about 80 seconds).
	 */
	public function test_lists_of_gives_the_same_answers_as_the_scan_at_the_edges_of_every_prefix(): void {
		$data   = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/data/bot-lists.json' ), true );
		$lists  = new Lists();
		$parsed = array();
		foreach ( array_unique( array_filter( array_column( Catalog::BOTS, 'list' ) ) ) as $id ) {
			foreach ( $data['lists'][ $id ] as $prefix ) {
				$parts            = explode( '/', $prefix );
				$address          = inet_pton( $parts[0] );
				$parsed[ $id ][] = array( $address, isset( $parts[1] ) ? (int) $parts[1] : 8 * strlen( $address ) );
			}
		}
		$full   = '1' === getenv( 'GENREADY_FULL_SCAN' );
		$checks = 0;
		$kinds  = array();
		$number = 0;
		foreach ( $data['lists'] as $prefixes ) {
			foreach ( $prefixes as $prefix ) {
				++$number;
				$parts   = explode( '/', $prefix );
				$network = inet_pton( $parts[0] );
				$bits    = isset( $parts[1] ) ? (int) $parts[1] : 8 * strlen( $network );
				$first   = $network;
				$last    = $network;
				for ( $i = 0; $i < strlen( $network ); $i++ ) {
					$keep       = max( 0, min( 8, $bits - 8 * $i ) );
					$mask       = ( 0xFF << ( 8 - $keep ) ) & 0xFF;
					$first[ $i ] = chr( ord( $network[ $i ] ) & $mask );
					$last[ $i ]  = chr( ord( $network[ $i ] ) | ( 0xFF ^ $mask ) );
				}
				foreach ( array( $first, $last, self::step( $first, -1 ), self::step( $last, 1 ) ) as $bytes ) {
					if ( null === $bytes ) {
						continue;
					}
					$ip     = inet_ntop( $bytes );
					$answer = $lists->lists_of( $ip );
					$this->assertSame( $this->quick_scan( $parsed, $ip ), $answer, $prefix . ' at ' . $ip );
					if ( $full || 0 === $number % 25 ) {
						$this->assertSame( $this->scan( $data, $ip ), $answer, 'The scan with IpRanges::contains: ' . $prefix . ' at ' . $ip );
					}
					++$checks;
					$kinds[ strlen( $bytes ) ] = true;
				}
			}
		}
		$this->assertGreaterThan( 7000, $checks );
		ksort( $kinds );
		$this->assertSame( array( 4, 16 ), array_keys( $kinds ), 'IPv4 and IPv6 are both checked.' );
	}

	public function test_lists_of_gives_the_same_answers_for_random_addresses_and_written_forms(): void {
		$data = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/data/bot-lists.json' ), true );
		$lists = new Lists();
		mt_srand( 11 );
		for ( $i = 0; $i < 200; $i++ ) {
			$ip = mt_rand( 1, 223 ) . '.' . mt_rand( 0, 255 ) . '.' . mt_rand( 0, 255 ) . '.' . mt_rand( 0, 255 );
			$this->assertSame( $this->scan( $data, $ip ), $lists->lists_of( $ip ), $ip );
		}
		$this->assertSame( array( 'googlebot' ), $lists->lists_of( '::ffff:66.249.66.1' ), 'IPv4 written as IPv6.' );
		foreach ( array( '', 'abc', '1.2.3', '::', '999.1.1.1' ) as $bad ) {
			$this->assertSame( array(), $lists->lists_of( $bad ) );
		}
	}

	public function test_all_lists_that_hold_an_address(): void {
		$data = $this->file_data();
		$data['lists']['anthropic'] = array( '198.51.100.0/24', '10.0.0.0/8' );
		$lists = new Lists( $this->shipped( $data ) );
		$this->assertSame( array( 'anthropic', 'gptbot' ), $this->scan( $data, '198.51.100.3' ) );
		$this->assertSame( array( 'anthropic', 'gptbot' ), $lists->lists_of( '198.51.100.3' ), 'Two companies, in the order of the catalog.' );
		$this->assertSame( array( 'anthropic' ), $lists->lists_of( '198.51.100.200' ) );
		$this->assertSame( array( 'anthropic' ), $lists->lists_of( '10.1.2.3' ) );
	}

	// OpenAI publishes a part of the ranges of GPTBot for OAI-SearchBot too.
	public function test_the_shipped_lists_have_an_address_of_two_bots_of_openai(): void {
		$data   = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/data/bot-lists.json' ), true );
		$shared = array_values( array_intersect( $data['lists']['gptbot'], $data['lists']['oai-searchbot'] ) );
		$this->assertNotSame( array(), $shared, 'When this fails, OpenAI has separated the ranges.' );
		$this->assertSame( array( 'oai-searchbot', 'gptbot' ), ( new Lists() )->lists_of( explode( '/', $shared[0] )[0] ) );
	}

	public function test_5000_unknown_addresses_are_quick(): void {
		$lists = new Lists();
		$start = microtime( true );
		for ( $i = 0; $i < 5000; $i++ ) {
			$lists->lists_of( '203.0.' . ( $i >> 8 ) . '.' . ( $i & 255 ) );
		}
		$this->assertLessThan( 1.5, microtime( true ) - $start, 'About 0.1 to 0.2 seconds on a normal server.' );
	}

	public function test_the_index_is_built_on_the_first_lists_of_and_never_by_confirms(): void {
		$lists = new Lists( $this->shipped( $this->file_data() ) );
		$ref   = new \ReflectionProperty( Lists::class, 'index' );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true ); // PHP 8.1 needs no call, and PHP 8.5 warns about it.
		}
		$lists->confirms( 'GPTBot', '198.51.100.1' );
		$this->assertNull( $ref->getValue( $lists ), 'confirms() builds no index: the recorder must not pay for it.' );
		$lists->lists_of( '198.51.100.1' );
		$this->assertNotNull( $ref->getValue( $lists ) );
	}

	public function test_a_new_download_replaces_the_index(): void {
		$lists = new Lists( $this->shipped( $this->file_data( '2026-01-01' ) ) );
		$this->assertSame( array( 'gptbot' ), $lists->lists_of( '198.51.100.1' ) );
		$new = $this->file_data( gmdate( 'Y-m-d' ) );
		$new['lists']['gptbot'] = array( '203.0.113.0/29' );
		Functions\when( 'wp_remote_get' )->justReturn( $this->response( $new ) );
		$this->assertTrue( $lists->refresh() );
		$this->assertSame( array( 'gptbot' ), $lists->lists_of( '203.0.113.1' ) );
		$this->assertSame( array(), $lists->lists_of( '198.51.100.1' ) );
	}

	public function test_the_recorder_files_never_use_the_index(): void {
		// start.php loads its files by name and has no IpIndex in its list: the recorder must not call lists_of().
		foreach ( array( 'start.php', 'Recorder.php', 'Culprit.php', 'VisitStore.php', 'VisitorAddress.php' ) as $file ) {
			$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/src/Bots/' . $file );
			$this->assertStringNotContainsString( 'lists_of', $source, $file );
			$this->assertStringNotContainsString( 'IpIndex', $source, $file );
		}
	}
}
