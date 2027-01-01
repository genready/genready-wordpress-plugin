<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Admin\RecentReports;
use GenReady\Admin\Reports;
use GenReady\Api\ApiError;
use GenReady\Editor\EditorRest;
use GenReady\Editor\PageScans;

require_once __DIR__ . '/RestTestCase.php';

class EditorRestTest extends RestTestCase {
	const OTHER_ID = '66666666-7777-4888-9999-000000000000';
	const TOKEN    = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ';
	const PAGE     = 'https://example.com/pricing/';

	private function routes(): EditorRest {
		$scans = $this->scans();
		return new EditorRest( $this->store, $this->rest(), new Reports( $this->store, $this->client, $scans ), $scans, new PageScans() );
	}

	private function report( string $scan ) {
		return $this->routes()->report( new FakeRequest( array( 'post' => 5, 'scan' => $scan ) ) );
	}

	private function list_has( string $id, ?int $score = null, int $at = 1000 ): void {
		$this->options['genready_settings']     = array( 'last_report_id' => $id, 'last_report_url' => self::PAGE, 'reports_domain' => 'd1' );
		$this->options[ RecentReports::OPTION ] = array( array( 'id' => $id, 'url' => self::PAGE, 'at' => $at, 'score' => $score ) );
	}

	private function no_calls(): void {
		$this->assertSame( array(), array_merge( $this->client->requests, $this->client->publics ) );
	}

	public function test_a_scan_uses_the_address_of_the_post(): void {
		$this->connect();
		$this->client->request_result = array( 'reportId' => self::REPORT_ID );
		$this->assertSame( array( 'scan' => self::REPORT_ID ), $this->routes()->scan( new FakeRequest( array( 'post' => 5, 'url' => 'https://example.com/other/' ) ) ) );
		$this->assertSame( self::PAGE, $this->client->requests[0][2]['url'] );
		$this->assertSame( self::REPORT_ID, $this->options['genready_settings']['last_report_id'], 'the Overview opens with it' );
	}

	public function test_a_scan_without_an_account_gives_its_id_too(): void {
		$this->client->public_result = array( 'scanId' => strtoupper( self::OTHER_ID ), 'scanToken' => self::TOKEN );
		$this->assertSame( array( 'scan' => self::OTHER_ID ), $this->routes()->scan( new FakeRequest( array( 'post' => 5 ) ) ) );
		$this->assertSame( self::PAGE, $this->client->publics[0][2]['pageUrl'] );
	}

	public static function closed(): array {
		return array(
			'draft'    => array( 'draft', '' ),
			'future'   => array( 'future', '' ),
			'private'  => array( 'private', '' ),
			'pending'  => array( 'pending', '' ),
			'password' => array( 'publish', 'secret' ),
		);
	}

	/** @dataProvider closed */
	public function test_a_page_that_is_not_public_starts_no_scan( string $status, string $password ): void {
		$this->connect();
		$this->post_facts[5] = array( $status, $password );
		$result              = $this->routes()->scan( new FakeRequest( array( 'post' => 5 ) ) );
		$this->assertSame( 'Publish this page first. GenReady can scan only public pages.', $result->get_error_message() );
		$this->assertSame( array( 'status' => 400, 'genready_code' => 'NOT_PUBLIC' ), $result->get_error_data() );
		$this->no_calls();
	}

	public function test_a_post_that_is_gone_or_links_to_another_site_starts_no_scan(): void {
		$this->connect();
		$this->assertInstanceOf( \WP_Error::class, $this->routes()->scan( new FakeRequest( array( 'post' => 99 ) ) ) );
		$this->posts[5] = 'https://shop.example.org/pricing/'; // A plugin can change the address of a post.
		$this->assertSame( 'GenReady can scan only the pages of this site.', $this->routes()->scan( new FakeRequest( array( 'post' => 5 ) ) )->get_error_message() );
		$this->no_calls();
	}

	public function test_no_credits_left_says_so(): void {
		$this->connect();
		$this->client->request_result = new ApiError( 402, 'CREDITS_EXHAUSTED', '' );
		$result                       = $this->routes()->scan( new FakeRequest( array( 'post' => 5 ) ) );
		$this->assertSame( 'Your GenReady plan has no scans left for now.', $result->get_error_message() );
		$this->assertSame( array( 'status' => 402, 'genready_code' => 'CREDITS_EXHAUSTED' ), $result->get_error_data() );
	}

	public function test_the_result_has_the_problems_and_how_to_fix_them(): void {
		$this->connect();
		$this->list_has( self::REPORT_ID );
		$this->client->request_result = report_fixture();
		$result                       = $this->report( self::REPORT_ID );
		$this->assertSame( array( 'complete', 72, 'Fair', 'genready-band--fair', 1000 ), array( $result['state'], $result['last']['score'], $result['last']['band'], $result['last']['bandClass'], $result['last']['at'] ) );
		$this->assertSame( array( 'name', 'verdict', 'reason', 'how', 'label' ), array_keys( $result['problems'][0] ) );
		$this->assertSame( 'Fail', $result['problems'][0]['label'] );
		$this->assertSame( 'Warning', end( $result['problems'] )['label'] );
		$this->assertSame( count( $result['problems'] ), $result['last']['problems'] );
		$how = array_column( $result['problems'], 'how', 'name' );
		$this->assertSame( 'Add JSON-LD.', $how['Schema Markup'] );
		$this->assertSame( GENREADY_API_BASE . '/report/' . self::REPORT_ID, $result['link'] );
	}

	public function test_a_second_scan_says_what_changed(): void {
		$this->connect();
		$this->list_has( self::REPORT_ID );
		$this->client->request_result = report_fixture();
		$first                        = $this->report( self::REPORT_ID );
		$this->assertNull( $first['last']['progress'] );

		$this->list_has( self::OTHER_ID, null, 1060 );
		$better                                = report_fixture( array( 'reportId' => self::OTHER_ID ) );
		$better['scores']['overall']           = 85;
		$better['scores']['details']           = array_map( static function ( $detail ) { return array( 'verdict' => 'pass' ) + $detail; }, $better['scores']['details'] );
		$this->client->request_result          = $better;
		$progress                              = $this->report( self::OTHER_ID )['last']['progress'];
		$this->assertSame( array( '13 points higher than in the scan before (72)', 'up' ), array( $progress['text'], $progress['tone'] ) );
		$this->assertContains( 'Schema Markup', $progress['lists'][0]['names'] );
		$this->assertCount( 1, $progress['lists'] );
		$this->assertSame( $progress, $this->report( self::OTHER_ID )['last']['progress'], 'the same scan again' );
	}

	public function test_without_an_account_the_full_report_opens_in_wordpress(): void {
		$this->scans()->remember( self::REPORT_ID, self::PAGE, self::TOKEN );
		$this->client->public_result = report_fixture();
		$result                      = $this->report( self::REPORT_ID );
		$this->assertSame( 'complete', $result['state'] );
		$this->assertSame( 'https://example.com/wp-admin/options-general.php?page=genready&scan=' . self::REPORT_ID, $result['link'] );
	}

	public function test_a_scan_that_runs_is_pending(): void {
		$this->connect();
		$this->list_has( self::REPORT_ID );
		$this->client->request_result = array( 'reportId' => self::REPORT_ID, 'status' => 'analyzing' );
		$this->assertSame( array( 'state' => 'pending' ), $this->report( self::REPORT_ID ) );
	}

	public function test_a_failed_scan_says_why(): void {
		$this->connect();
		$this->list_has( self::REPORT_ID );
		$this->client->request_result = new ApiError( 422, 'ANALYSIS_FAILED', 'The page did not load.' );
		$this->assertSame( array( 'state' => 'failed', 'message' => 'The page did not load.' ), $this->report( self::REPORT_ID ) );
	}

	public function test_a_failed_scan_is_not_offered_again(): void {
		$this->connect();
		$this->list_has( self::REPORT_ID );
		$this->assertSame( self::REPORT_ID, $this->routes()->current( 5 )['waiting']['id'] );
		$this->client->request_result = new ApiError( 422, 'ANALYSIS_FAILED', 'The page did not load.' );
		$this->report( self::REPORT_ID );
		$this->assertNull( $this->routes()->current( 5 )['waiting'] );
		$this->assertSame( 'failed', $this->report( self::REPORT_ID )['state'], 'an editor that is still open can ask again' );

		$this->list_has( self::OTHER_ID );
		$this->assertSame( self::OTHER_ID, $this->routes()->current( 5 )['waiting']['id'], 'the next scan' );
	}

	public function test_an_unknown_scan_makes_no_call(): void {
		$this->connect();
		$this->list_has( self::REPORT_ID );
		$this->assertSame( 'gone', $this->report( self::OTHER_ID )['state'] );
		$this->assertSame( 'gone', $this->report( '' )['state'] );
		$this->no_calls();
	}

	public function test_an_old_scan_of_this_account_still_has_its_problems(): void {
		$this->connect();
		$this->list_has( self::OTHER_ID, 50, 900 );
		$this->options[ RecentReports::OPTION ][0]['url'] = 'https://example.com/about/';
		( new PageScans() )->remember( self::PAGE, self::REPORT_ID, array( 'score' => 72, 'problems' => 4 ), 1000, 'd1' );
		$before                       = array( $this->options, $this->post_meta );
		$this->client->request_result = report_fixture();
		$result                       = $this->report( self::REPORT_ID );
		$this->assertSame( array( 'complete', 1000 ), array( $result['state'], $result['last']['at'] ) );
		$this->assertSame( $before, array( $this->options, $this->post_meta ), 'the list, the last scan and the field stay' );
	}

	public function test_a_deleted_old_scan_keeps_the_list(): void {
		$this->connect();
		$this->list_has( self::OTHER_ID, 50, 900 );
		( new PageScans() )->remember( self::PAGE, self::REPORT_ID, array( 'score' => 72, 'problems' => 4 ), 1000, 'd1' );
		$before                       = $this->options;
		$this->client->request_result = new ApiError( 404, 'NOT_FOUND', '' );
		$result                       = $this->report( self::REPORT_ID );
		$this->assertSame( 'gone', $result['state'] );
		$this->assertStringNotContainsString( 'removed', $result['message'] );
		$this->assertSame( $before, $this->options );
	}

	public function test_an_old_scan_without_an_account_has_no_problems(): void {
		( new PageScans() )->remember( self::PAGE, self::REPORT_ID, array( 'score' => 72, 'problems' => 4 ), 1000, '' );
		$result = $this->report( self::REPORT_ID );
		$this->assertSame( 'gone', $result['state'] );
		$this->assertSame( 'The problems of this scan are no longer available. Scan the page again to see them.', $result['message'] );
		$this->no_calls();
	}

	public function test_only_an_administrator_who_may_edit_the_post_gets_the_routes(): void {
		$may = array();
		Monkey\Functions\when( 'current_user_can' )->alias( function ( $capability, $post = 0 ) use ( &$may ) { return in_array( $post ? "$capability $post" : $capability, $may, true ); } );
		$request = new FakeRequest( array( 'post' => 5 ) );
		$this->assertFalse( EditorRest::permission( $request ) );
		$may = array( 'edit_post 5' );
		$this->assertFalse( EditorRest::permission( $request ) );
		$may = array( 'manage_options' );
		$this->assertFalse( EditorRest::permission( $request ) );
		$may = array( 'manage_options', 'edit_post 5' );
		$this->assertTrue( EditorRest::permission( $request ) );
	}

	public function test_to_read_the_current_state_makes_no_call(): void {
		( new PageScans() )->remember( self::PAGE, self::REPORT_ID, array( 'score' => 72, 'problems' => 4 ), 1000, '' );
		$this->scans()->remember( self::OTHER_ID, self::PAGE, self::TOKEN );
		$current = $this->routes()->current( 5 );
		$this->assertSame( array( self::REPORT_ID, self::OTHER_ID ), array( $current['last']['id'], $current['waiting']['id'] ) );
		$this->connect();
		$this->list_has( self::REPORT_ID, 64 );
		$this->assertSame( 64, $this->routes()->current( 5 )['last']['score'] );
		$this->no_calls();
	}

	public function test_the_routes_check_their_arguments(): void {
		$routes = array();
		Monkey\Functions\when( 'register_rest_route' )->alias( function ( $ns, $path, $args ) use ( &$routes ) { $routes[ $path ] = $args; return true; } );
		$this->routes()->register();
		$this->assertSame( array( '/editor/scan', '/editor/report' ), array_keys( $routes ) );
		$this->assertSame( array( 'POST', 'GET' ), array_column( $routes, 'methods' ) );
		foreach ( $routes as $route ) {
			$this->assertSame( array( EditorRest::class, 'permission' ), $route['permission_callback'] );
			$this->assertSame( array( 'integer', true ), array( $route['args']['post']['type'], $route['args']['post']['required'] ) );
		}
		$this->assertFalse( ( $routes['/editor/report']['args']['scan']['validate_callback'] )( '../x' ) );
	}

	/** WordPress finds no post for the address of the blog page, and for the shop page of a shop plugin. */
	public function test_the_score_of_a_blog_page_stays_with_the_page(): void {
		Monkey\Functions\when( 'url_to_postid' )->justReturn( 0 );
		$this->connect();
		$this->list_has( self::REPORT_ID );
		$this->client->request_result = report_fixture();
		$this->assertSame( 'complete', $this->report( self::REPORT_ID )['state'] );
		$this->options[ RecentReports::OPTION ] = array();
		$this->options['genready_settings']     = array( 'reports_domain' => 'd1' );
		$last                                   = $this->routes()->current( 5 )['last'];
		$this->assertSame( array( self::REPORT_ID, 72, 1000 ), array( $last['id'], $last['score'], $last['at'] ) );
		$this->assertIsInt( $last['problems'] );
	}

	public function test_a_scan_of_another_page_is_not_kept_with_this_one(): void {
		$this->posts[6] = 'https://example.com/about/';
		$this->connect();
		$this->list_has( self::REPORT_ID );
		$this->client->request_result = report_fixture();
		$this->routes()->report( new FakeRequest( array( 'post' => 6, 'scan' => self::REPORT_ID ) ) );
		$this->assertArrayNotHasKey( 6, $this->post_meta );
	}
}
