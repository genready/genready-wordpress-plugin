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
		$this->scans->remember( 'http://www.example.com/pricing', self::A, array( 'score' => 72, 'problems' => 4 ), 1000, 'd1' );
		$this->assertSame( array( 'last' => array( 'id' => self::A, 'score' => 72, 'problems' => 4, 'at' => 1000 ), 'waiting' => null ), $this->scans->latest( 5, 'd1', array() ) );
	}

	public function test_a_scan_of_another_account_does_not_count(): void {
		$this->scans->remember( self::URL, self::A, array( 'score' => 72, 'problems' => 4 ), 1000, 'd1' );
		$this->assertNull( $this->scans->latest( 5, 'd2', array() )['last'] );
		$this->assertNull( $this->scans->latest( 5, '', array() )['last'] );
	}

	public function test_a_scan_of_this_account_replaces_one_of_another_account(): void {
		$this->scans->remember( self::URL, self::B, array( 'score' => 80, 'problems' => 1 ), 2000, 'd1' );
		$this->scans->remember( self::URL, self::A, array( 'score' => 72, 'problems' => 4 ), 1000, 'd2' );
		$this->assertSame( self::A, $this->scans->latest( 5, 'd2', array() )['last']['id'] );
	}

	// Review Focus 3: a "duplicate post" plugin copies all fields.
	public function test_a_copied_field_does_not_count(): void {
		$this->scans->remember( self::URL, self::A, array( 'score' => 72, 'problems' => 4 ), 1000, 'd1' );
		$this->posts[6]     = 'https://example.com/pricing-copy/';
		$this->post_meta[6] = $this->post_meta[5];
		$this->assertNull( $this->scans->latest( 6, 'd1', array() )['last'] );
		$this->assertNotNull( $this->scans->latest( 5, 'd1', array() )['last'] );
	}

	public function test_an_older_scan_does_not_replace_a_newer_one(): void {
		$this->scans->remember( self::URL, self::B, array( 'score' => 80, 'problems' => 1 ), 2000, 'd1' );
		$this->scans->remember( self::URL, self::A, array( 'score' => 72, 'problems' => 4 ), 1000, 'd1' );
		$this->assertSame( self::B, $this->scans->latest( 5, 'd1', array() )['last']['id'] );
	}

	public function test_another_language_of_the_page_does_not_count(): void {
		$this->scans->remember( self::URL . '?lang=de', self::A, array( 'score' => 72, 'problems' => 4 ), 1000, 'd1' );
		$this->assertSame( array(), $this->post_meta );
		$this->assertNull( $this->scans->latest( 5, 'd1', array( $this->entry( self::A, 1000, 72, self::URL . '?lang=de' ) ) )['last'] );
	}

	public function test_an_address_without_a_post_writes_nothing(): void {
		$this->scans->remember( 'https://example.com/category/news/', self::A, array( 'score' => 72, 'problems' => 4 ), 1000, 'd1' );
		$this->scans->remember( self::URL, self::A, array( 'score' => 101, 'problems' => 4 ), 1000, 'd1' );
		$this->assertSame( array(), $this->post_meta );
	}

	// Review Focus 1: the person loaded the editor again while the scan ran.
	public function test_a_scan_that_nobody_read_yet_waits(): void {
		$this->scans->remember( self::URL, self::A, array( 'score' => 72, 'problems' => 4 ), 1000, 'd1' );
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

	/** A result with the verdict of each check by key. The check "h" has the name "Name h". */
	private function scan( string $id, int $at, int $score, array $verdicts, string $domain = 'd1' ): void {
		$names = array();
		foreach ( array_keys( $verdicts ) as $key ) {
			$names[ $key ] = "Name $key";
		}
		$this->scans->remember( self::URL, $id, array( 'score' => $score, 'problems' => 1, 'checks' => $verdicts, 'names' => $names ), $at, $domain );
	}

	private function two_scans(): array {
		$this->scan( self::A, 1000, 72, array( 'h' => 'fail', 'l' => 'warn', 'm' => 'pass', 'x' => 'warn' ) );
		$this->scan( self::B, 2000, 85, array( 'h' => 'pass', 'l' => 'pass', 'm' => 'warn', 'x' => 'warn' ) );
		return array( 'score' => 72, 'at' => 1000, 'solved' => array( 'Name h', 'Name l' ), 'new' => array( 'Name m' ), 'same' => false );
	}

	public function test_a_second_scan_is_compared_with_the_scan_before(): void {
		$this->scan( self::A, 1000, 72, array( 'h' => 'fail' ) );
		$this->assertNull( $this->scans->progress( self::A, 5, 'd1', array() ) );
		$before = $this->two_scans();
		$this->assertSame( $before, $this->scans->progress( self::B, 5, 'd1', array() ) );
		$this->assertNull( $this->scans->progress( self::A, 5, 'd1', array() ), 'the older scan' );
	}

	// Review Focus 1: the Overview and the editor read the same scan, and a cached report of 1.6 has no keys.
	public function test_the_same_scan_again_keeps_its_comparison(): void {
		$before = $this->two_scans();
		$this->scan( self::B, 2000, 85, array( 'h' => 'pass', 'l' => 'pass', 'm' => 'warn', 'x' => 'warn' ) );
		$this->assertSame( $before, $this->scans->progress( self::B, 5, 'd1', array() ) );
		$this->scan( self::B, 2000, 85, array() );
		$this->assertSame( $before, $this->scans->progress( self::B, 5, 'd1', array() ) );
		$this->assertSame( 'pass', $this->post_meta[5][ PageScans::META ]['checks']['h'] );
	}

	// Review Focus 2.
	public function test_a_new_account_keeps_the_comparison(): void {
		$before = $this->two_scans();
		$this->scans->remember( self::URL, self::B, array( 'score' => 85, 'problems' => null ), 2000, 'd2' );
		$this->assertSame( $before, $this->scans->progress( self::B, 5, 'd2', array() ) );
		$this->assertSame( 1, $this->scans->latest( 5, 'd2', array() )['last']['problems'] );
	}

	// Review Focus 4.
	public function test_a_check_that_only_one_scan_has_does_not_count(): void {
		$this->scan( self::A, 1000, 72, array( 'h' => 'warn', 'old' => 'fail' ) );
		$this->scan( self::B, 2000, 74, array( 'h' => 'warn', 'added' => 'fail' ) );
		$this->assertSame( array( 'score' => 72, 'at' => 1000, 'solved' => array(), 'new' => array(), 'same' => false ), $this->scans->progress( self::B, 5, 'd1', array() ) );
	}

	public function test_no_check_changed_needs_the_same_checks(): void {
		$this->scan( self::A, 1000, 72, array( 'h' => 'warn', 'm' => 'pass' ) );
		$this->scan( self::B, 2000, 74, array( 'm' => 'pass', 'h' => 'warn' ) );
		$this->assertTrue( $this->scans->progress( self::B, 5, 'd1', array() )['same'] );
	}

	public function test_a_failure_that_is_a_warning_now_is_not_solved(): void {
		$this->scan( self::A, 1000, 72, array( 'h' => 'fail' ) );
		$this->scan( self::B, 2000, 76, array( 'h' => 'warn' ) );
		$this->assertSame( array( 'score' => 72, 'at' => 1000, 'solved' => array(), 'new' => array(), 'same' => false ), $this->scans->progress( self::B, 5, 'd1', array() ) );
	}

	// Review Focus 3.
	public function test_a_field_of_1_6_gives_the_scores_only(): void {
		$this->post_meta[5][ PageScans::META ] = array( 'post' => 5, 'id' => self::A, 'score' => 72, 'problems' => 4, 'at' => 1000, 'domain' => 'd1' );
		$this->scan( self::B, 2000, 85, array( 'h' => 'pass' ) );
		$this->assertSame( array( 'score' => 72, 'at' => 1000, 'solved' => null, 'new' => null, 'same' => false ), $this->scans->progress( self::B, 5, 'd1', array() ) );
	}

	public static function broken_parts(): array {
		$good = array( 'score' => 60, 'at' => 500, 'solved' => array( 'H' ), 'new' => array(), 'same' => false );
		return array(
			'text'             => array( array( 'before' => 'x' ) ),
			'score too high'   => array( array( 'before' => array( 'score' => 101 ) + $good ) ),
			'time as text'     => array( array( 'before' => array( 'at' => '1' ) + $good ) ),
			'solved as text'   => array( array( 'before' => array( 'solved' => 'x' ) + $good ) ),
			'name is a number' => array( array( 'before' => array( 'solved' => array( 1 ) ) + $good ) ),
			'no lists'         => array( array( 'before' => array( 'score' => 60, 'at' => 500 ) ) ),
		);
	}

	// Review Focus 5.
	/** @dataProvider broken_parts */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'broken_parts' )]
	public function test_a_broken_comparison_is_dropped_but_the_score_stays( array $part ): void {
		$this->post_meta[5][ PageScans::META ] = $part + array( 'post' => 5, 'id' => self::A, 'score' => 72, 'problems' => 4, 'at' => 1000, 'domain' => 'd1' );
		$this->assertNull( $this->scans->progress( self::A, 5, 'd1', array() ) );
		$this->assertSame( 72, $this->scans->latest( 5, 'd1', array() )['last']['score'] );
	}

	public function test_broken_checks_count_as_unknown(): void {
		foreach ( array( 'x', array( 'h' => 'bad' ), array( 'h' => array() ) ) as $checks ) {
			$this->post_meta[5][ PageScans::META ] = array( 'post' => 5, 'id' => self::A, 'score' => 72, 'problems' => 4, 'at' => 1000, 'domain' => 'd1', 'checks' => $checks );
			$this->scan( self::B, 2000, 85, array( 'h' => 'pass' ) );
			$this->assertNull( $this->scans->progress( self::B, 5, 'd1', array() )['solved'] );
		}
	}

	public function test_a_copied_field_has_no_comparison(): void {
		$this->two_scans();
		$this->posts[6]     = 'https://example.com/pricing-copy/';
		$this->post_meta[6] = $this->post_meta[5];
		$this->assertNull( $this->scans->progress( self::B, 6, 'd1', array() ) );
	}

	public function test_the_list_gives_the_score_before_without_a_post(): void {
		$blog   = 'https://example.com/';
		$scores = array( 'score' => 72, 'at' => 1000, 'solved' => null, 'new' => null, 'same' => false );
		$list   = array( $this->entry( self::B, 2000, 85, $blog ), $this->entry( self::A, 1000, 72, 'http://www.example.com' ) );
		$this->assertSame( $scores, $this->scans->progress( self::B, 0, 'd1', $list ) );
		$this->assertNull( $this->scans->progress( self::A, 0, 'd1', $list ), 'a newer scan is in the list' );
		$this->assertNull( $this->scans->progress( self::B, 0, 'd1', array( $list[0], $this->entry( self::A, 0, 72, $blog ) ) ), 'the time is not known' );
		$this->assertNull( $this->scans->progress( self::B, 0, 'd1', array( $list[0], $this->entry( self::A, 1000, null, $blog ) ) ), 'no score' );
		$this->assertNull( $this->scans->progress( self::B, 0, 'd1', array( $list[0], $this->entry( self::A, 1000, 72 ) ) ), 'another page' );
		$this->assertNull( $this->scans->progress( self::B, 0, 'd1', array( $list[0], $this->entry( self::A, 1000, 72, $blog . '?lang=de' ) ) ), 'another language' );
		$this->assertNull( $this->scans->progress( self::B, 0, 'd1', array() ) );
	}

	// "Connect" clears the list of the scans without an account, so only the page knows the scan before.
	public function test_a_scan_without_an_account_counts_after_connect(): void {
		$this->scan( self::A, 1000, 72, array( 'h' => 'fail' ), '' );
		$this->scan( self::B, 2000, 85, array( 'h' => 'pass' ), 'd1' );
		$this->assertSame( array( 72, array( 'Name h' ) ), array_values( array_intersect_key( $this->scans->progress( self::B, 5, 'd1', array() ), array( 'score' => 1, 'solved' => 1 ) ) ) );
	}

	public function test_a_scan_of_another_account_or_a_newer_one_is_not_the_scan_before(): void {
		$this->scan( self::A, 1000, 72, array( 'h' => 'fail' ), 'd1' );
		$this->scan( self::B, 2000, 85, array( 'h' => 'pass' ), 'd2' );
		$this->assertNull( $this->scans->progress( self::B, 5, 'd2', array() ) );
		$this->scan( self::A, 3000, 72, array( 'h' => 'fail' ), '' );
		$this->scan( self::B, 2000, 85, array( 'h' => 'pass' ), 'd2' ); // An earlier report of the account.
		$this->assertNull( $this->scans->progress( self::B, 5, 'd2', array() ) );
	}

	public function test_a_newer_scan_that_only_the_list_knows_is_compared_with_the_field(): void {
		$this->scan( self::A, 1000, 72, array( 'h' => 'fail' ) );
		$list = array( $this->entry( self::B, 2000, 85 ), $this->entry( self::A, 1000, 72 ) );
		$this->assertSame( 72, $this->scans->progress( self::B, 5, 'd1', $list )['score'] );
		$this->assertNull( $this->scans->progress( self::A, 5, 'd1', $list ) );
	}

	public function test_the_names_are_always_a_list(): void {
		$this->two_scans();
		$this->post_meta[5][ PageScans::META ]['before']['solved'] = array( 1 => 'H' );
		$this->assertSame( array( 'H' ), $this->scans->progress( self::B, 5, 'd1', array() )['solved'] );
	}

	// GenReady could not do these checks. They show as a warning, but they say nothing about the page.
	public function test_a_check_that_genready_could_not_do_is_not_compared(): void {
		$detail = static function ( array $more ): array { return $more + array( 'name' => 'N', 'category' => 'crawlability', 'verdict' => 'warn' ); };
		Monkey\Functions\when( 'wp_strip_all_tags' )->returnArg();
		Monkey\Functions\when( 'esc_url_raw' )->returnArg();
		$report = \GenReady\Admin\Reports::summarize(
			array(
				'scores' => array(
					'overall'        => 74,
					'details'        => array(
						'robots_txt'  => $detail( array( 'accessUnverified' => true ) ),
						'llm_txt'     => $detail( array( 'accessUnverified' => true ) ),
						'ttfb'        => $detail( array( 'ms' => 0 ) ),
						'xml_sitemap' => $detail( array() ),
						'https'       => $detail( array() ),
					),
					'agentReadiness' => array( 'standards' => array( 'mcp_server_card' => array( 'name' => 'MCP', 'status' => 'unknown' ), 'nlweb' => array( 'name' => 'NLWeb', 'status' => 'not_detected' ) ) ),
				),
			)
		);
		$this->assertSame( array( 'https' => 'warn', 'nlweb' => 'warn' ), PageScans::result( $report )['checks'] );
		$this->assertCount( 7, PageScans::problems( $report ), 'they still show as a warning' );

		$known = \GenReady\Admin\Reports::summarize( array( 'scores' => array( 'overall' => 80, 'details' => array( 'robots_txt' => $detail( array( 'accessUnverified' => false ) ), 'ttfb' => $detail( array( 'ms' => 1200 ) ), 'xml_sitemap' => $detail( array( 'verdict' => 'pass' ) ) ) ) ) );
		$this->assertSame( array( 'robots_txt' => 'warn', 'ttfb' => 'warn', 'xml_sitemap' => 'pass' ), PageScans::result( $known )['checks'] );
	}

	public function test_the_post_is_found_from_the_address_in_the_list(): void {
		$before = $this->two_scans();
		$this->assertSame( $before, $this->scans->progress( self::B, 0, 'd1', array( $this->entry( self::B, 2000, 85 ) ) ) );
	}

	public function test_a_result_has_the_verdict_and_the_name_of_each_check(): void {
		$check  = static function ( string $key, string $verdict ): array { return array( 'name' => "Name $key", 'verdict' => $verdict, 'reason' => '', 'how' => '', 'fix' => null, 'key' => $key ); };
		$result = PageScans::result( array( 'overall' => 72, 'sections' => array( 'content' => array( $check( 'h', 'fail' ), array( 'name' => 'Old', 'verdict' => 'warn' ) ), 'agents' => array( $check( 'm', 'pass' ) ) ) ) );
		$this->assertSame( array( 'score' => 72, 'problems' => 2, 'checks' => array( 'h' => 'fail', 'm' => 'pass' ), 'names' => array( 'h' => 'Name h', 'm' => 'Name m' ) ), $result );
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
