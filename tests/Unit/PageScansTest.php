<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Editor\PageScans;
use GenReady\Tests\Fixtures\FakePosts;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/fixtures/FakePosts.php';

class PageScansTest extends TestCase {
	use FakePosts;

	const A   = '11111111-2222-3333-4444-555555555555';
	const B   = '66666666-7777-4888-9999-000000000000';
	const URL = 'https://example.com/pricing/';

	/** @var PageScans */
	private $scans;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->fake_posts();
		Monkey\Functions\when( 'home_url' )->alias( function ( $path = '' ) { return 'https://example.com' . $path; } );
		Monkey\Functions\when( 'wp_parse_url' )->alias( function ( $url, $component = -1 ) { return parse_url( $url, $component ); } );
		Monkey\Functions\when( 'get_option' )->alias( function ( $k, $d = false ) { return 'permalink_structure' === $k ? '/%postname%/' : $d; } );
		$this->scans = new PageScans();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function entry( string $id, int $at, ?int $score, string $url = self::URL ): array {
		return array( 'id' => $id, 'url' => $url, 'at' => $at, 'score' => $score );
	}

	public function test_the_score_stays_with_the_page(): void {
		$this->scans->remember( 'http://www.example.com/pricing', self::A, 72, 1000, 'd1', 4 );
		$this->assertSame( array( 'last' => array( 'id' => self::A, 'score' => 72, 'problems' => 4, 'at' => 1000 ), 'waiting' => null ), $this->scans->latest( 5, 'd1', array() ) );
	}

	public function test_a_scan_of_another_account_does_not_count(): void {
		$this->scans->remember( self::URL, self::A, 72, 1000, 'd1', 4 );
		$this->assertNull( $this->scans->latest( 5, 'd2', array() )['last'] );
		$this->assertNull( $this->scans->latest( 5, '', array() )['last'] );
	}

	public function test_a_scan_of_this_account_replaces_one_of_another_account(): void {
		$this->scans->remember( self::URL, self::B, 80, 2000, 'd1', 1 );
		$this->scans->remember( self::URL, self::A, 72, 1000, 'd2', 4 );
		$this->assertSame( self::A, $this->scans->latest( 5, 'd2', array() )['last']['id'] );
	}

	// Review Focus 3: a "duplicate post" plugin copies all fields.
	public function test_a_copied_field_does_not_count(): void {
		$this->scans->remember( self::URL, self::A, 72, 1000, 'd1', 4 );
		$this->posts[6]     = 'https://example.com/pricing-copy/';
		$this->post_meta[6] = $this->post_meta[5];
		$this->assertNull( $this->scans->latest( 6, 'd1', array() )['last'] );
		$this->assertNotNull( $this->scans->latest( 5, 'd1', array() )['last'] );
	}

	public function test_an_older_scan_does_not_replace_a_newer_one(): void {
		$this->scans->remember( self::URL, self::B, 80, 2000, 'd1', 1 );
		$this->scans->remember( self::URL, self::A, 72, 1000, 'd1', 4 );
		$this->assertSame( self::B, $this->scans->latest( 5, 'd1', array() )['last']['id'] );
	}

	public function test_another_language_of_the_page_does_not_count(): void {
		$this->scans->remember( self::URL . '?lang=de', self::A, 72, 1000, 'd1', 4 );
		$this->assertSame( array(), $this->post_meta );
		$this->assertNull( $this->scans->latest( 5, 'd1', array( $this->entry( self::A, 1000, 72, self::URL . '?lang=de' ) ) )['last'] );
	}

	public function test_an_address_without_a_post_writes_nothing(): void {
		$this->scans->remember( 'https://example.com/category/news/', self::A, 72, 1000, 'd1', 4 );
		$this->scans->remember( self::URL, self::A, 101, 1000, 'd1', 4 );
		$this->assertSame( array(), $this->post_meta );
	}

	// Review Focus 1: the person loaded the editor again while the scan ran.
	public function test_a_scan_that_nobody_read_yet_waits(): void {
		$this->scans->remember( self::URL, self::A, 72, 1000, 'd1', 4 );
		$latest = $this->scans->latest( 5, 'd1', array( $this->entry( self::B, 2000, null ), $this->entry( self::A, 1000, 72 ) ) );
		$this->assertSame( array( self::A, self::B ), array( $latest['last']['id'], $latest['waiting']['id'] ) );
		$this->assertSame( array( 'id' => self::B, 'at' => 2000 ), $latest['waiting'] );
	}

	public function test_a_scan_that_is_older_than_the_last_result_does_not_wait(): void {
		$latest = $this->scans->latest( 5, 'd1', array( $this->entry( self::B, 2000, 80 ), $this->entry( self::A, 1000, null ) ) );
		$this->assertSame( self::B, $latest['last']['id'] );
		$this->assertNull( $latest['waiting'] );
	}

	// A site from before the list: Reports::recent() gives its last scan without a time and a score.
	public function test_a_scan_without_a_time_and_a_score_does_not_wait(): void {
		$this->assertSame( array( 'last' => null, 'waiting' => null ), $this->scans->latest( 5, 'd1', array( $this->entry( self::A, 0, null ) ) ) );
	}

	public function test_a_scan_from_version_1_5_shows_from_the_list(): void {
		$this->assertSame( array( 'id' => self::A, 'score' => 72, 'problems' => null, 'at' => 1000 ), $this->scans->latest( 5, 'd1', array( $this->entry( self::A, 1000, 72 ) ) )['last'] );
	}

	public function test_a_scan_of_another_page_does_not_show(): void {
		$list = array( $this->entry( self::A, 1000, 72, 'https://example.com/about/' ), $this->entry( self::B, 2000, null, 'https://example.com/about/' ) );
		$this->assertSame( array( 'last' => null, 'waiting' => null ), $this->scans->latest( 5, 'd1', $list ) );
	}

	public static function broken(): array {
		$good = array( 'post' => 5, 'id' => self::A, 'score' => 72, 'problems' => 4, 'at' => 1000, 'domain' => 'd1' );
		return array(
			'no field'        => array( '' ),
			'empty'           => array( array() ),
			'only an ID'      => array( array( 'post' => 5, 'id' => self::A ) ),
			'score too high'  => array( array( 'score' => 101 ) + $good ),
			'score as text'   => array( array( 'score' => '72' ) + $good ),
			'ID is no UUID'   => array( array( 'id' => '<script>' ) + $good ),
			'time as text'    => array( array( 'at' => 'now' ) + $good ),
			'problems as text' => array( array( 'problems' => 'many' ) + $good ),
		);
	}

	/** @dataProvider broken */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'broken' )]
	public function test_a_broken_field_is_no_scan( $value ): void {
		$this->post_meta[5][ PageScans::META ] = $value;
		$this->assertSame( array( 'last' => null, 'waiting' => null ), $this->scans->latest( 5, 'd1', array() ) );
	}

	public function test_problems_come_failures_first_without_passed_checks(): void {
		$check = static function ( string $name, string $verdict ): array { return array( 'name' => $name, 'verdict' => $verdict, 'reason' => 'R', 'how' => '', 'fix' => null ); };
		$list  = PageScans::problems( array( 'sections' => array( 'content' => array( $check( 'A', 'warn' ), $check( 'B', 'pass' ) ), 'crawlability' => array( $check( 'C', 'fail' ) ), 'agents' => array() ) ) );
		$this->assertSame( array( 'C', 'A' ), array_column( $list, 'name' ) );
		$this->assertSame( array( 'name', 'verdict', 'reason', 'how' ), array_keys( $list[0] ) );
		$this->assertSame( array(), PageScans::problems( array() ) );
	}

	public function test_the_field_is_hidden_and_only_for_administrators(): void {
		$args = null;
		Monkey\Functions\when( 'register_post_meta' )->alias( function ( $type, $key, $value ) use ( &$args ) { $args = array( $type, $key, $value ); return true; } );
		Monkey\Functions\when( 'current_user_can' )->alias( function ( $capability ) { return 'manage_options' !== $capability; } );
		$this->scans->register_meta();
		$this->assertSame( array( '', '_genready_scan' ), array( $args[0], $args[1] ) );
		$this->assertFalse( $args[2]['show_in_rest'] );
		$this->assertFalse( ( $args[2]['auth_callback'] )() );
	}
}
