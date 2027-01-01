<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Admin\Issues;
use GenReady\Admin\Reports;
use GenReady\Api\ApiError;
use GenReady\Connection\TokenStore;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/fixtures/doubles.php';
require_once dirname( __DIR__ ) . '/fixtures/fix-plan.php';

class IssuesTest extends TestCase {
	const PLAN = '/api/v1/domains/d1/fix-plan';
	const NONE = 'No completed site analysis for this domain. Run one from the dashboard first.';

	/** @var array */
	private $options = array();
	/** @var array */
	private $transients = array();
	/** @var TokenStore */
	private $store;
	/** @var FakeClient */
	private $client;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options    = array();
		$this->transients = array();
		$opts             = &$this->options;
		$trans            = &$this->transients;
		Monkey\Functions\when( 'wp_salt' )->justReturn( str_repeat( 's', 64 ) );
		Monkey\Functions\when( 'get_option' )->alias( function ( $k, $d = false ) use ( &$opts ) { return $opts[ $k ] ?? $d; } );
		Monkey\Functions\when( 'update_option' )->alias( function ( $k, $v ) use ( &$opts ) { $opts[ $k ] = $v; return true; } );
		Monkey\Functions\when( 'get_transient' )->alias( function ( $k ) use ( &$trans ) { return $trans[ $k ] ?? false; } );
		Monkey\Functions\when( 'set_transient' )->alias( function ( $k, $v ) use ( &$trans ) { $trans[ $k ] = $v; return true; } );
		Monkey\Functions\when( 'delete_transient' )->alias( function ( $k ) use ( &$trans ) { unset( $trans[ $k ] ); return true; } );
		Monkey\Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Monkey\Functions\when( '__' )->returnArg( 1 );
		Monkey\Functions\when( 'sanitize_text_field' )->alias( function ( $v ) { return trim( strip_tags( (string) $v ) ); } );
		Monkey\Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		$this->store  = new TokenStore();
		$this->client = new FakeClient();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function connect( string $domain_id = 'd1' ): void {
		$this->store->save( array( 'method' => 'api_key', 'api_key' => 'gr_live_abcdefghijklmnop', 'domain_id' => $domain_id ) );
	}

	private function issues(): Issues {
		return new Issues( $this->store, $this->client, new Reports( $this->store, $this->client ) );
	}

	/** Answer each path: an array or an ApiError. */
	private function answers( array $by_path ): void {
		$this->client->on_request = function () use ( $by_path ): void {
			$last                         = $this->client->requests[ count( $this->client->requests ) - 1 ];
			$this->client->request_result = $by_path[ $last[1] ] ?? array();
		};
	}

	public function test_without_a_connection_it_makes_no_call(): void {
		$this->assertSame( array( 'state' => 'disconnected' ), $this->issues()->data() );
		$this->assertSame( array(), $this->client->requests );
	}

	public function test_the_list_is_trimmed_and_keeps_the_order_of_the_server(): void {
		$this->connect();
		$this->answers( array( self::PLAN => fix_plan_fixture() ) );
		$data = $this->issues()->data();
		$this->assertSame( array( 'list', 'd1' ), array( $data['state'], $data['domain_id'] ) );
		$this->assertSame( array( array( 'GET', self::PLAN, null ) ), $this->client->requests );
		$list = $data['list'];
		$this->assertSame( array( 1798452000, 42, 1, '', false ), array( $list['scanned_at'], $list['pages'], $list['failed'], $list['blocked'], $list['unchecked'] ) );
		$this->assertSame( array_column( fix_plan_fixture()['actions'], 'id' ), array_column( $list['issues'], 'id' ) );
		$this->assertSame(
			array(
				'id'       => 'issue-heading-structure',
				'name'     => 'Heading Structure',
				'severity' => 'high',
				'count'    => 12,
				'exact'    => false,
				'problem'  => 'Headings skip a level <script>alert(1)</script>.',
				'how'      => 'Use one <h1> <script>alert(1)</script>.',
				'urls'     => array( 'https://example.com/pricing/', 'https://example.com/category/news/' ),
				'fix'      => null,
			),
			$list['issues'][1]
		);
	}

	public function test_only_llms_txt_and_blocked_search_bots_have_a_one_click_fix(): void {
		$data              = fix_plan_fixture();
		$data['actions'][] = array_merge( $data['actions'][0], array( 'id' => 'check-ai-training-access' ) );
		$this->assertSame(
			array(
				'check-ai-access'          => 'robots',
				'issue-heading-structure'  => null,
				'check-llms-txt-missing'   => 'llms',
				'check-ai-training-access' => null,
			),
			array_column( Issues::summarize( $data )['issues'], 'fix', 'id' )
		);
	}

	public function test_blocked_search_bots_are_one_problem_with_one_fix(): void {
		$site = array( 'id' => 'check-ai-access', 'metric' => 'AI Access Rules', 'verifyUrls' => array() );
		$page = array( 'id' => 'issue-ai-access-rules', 'metric' => 'AI Access Rules', 'verifyUrls' => array( 'https://example.com/shop/' ) );

		// The pages come from the second entry, because the first has none.
		$both = Issues::summarize( array( 'actions' => array( $site, $page ) ) )['issues'];
		$this->assertSame( array( 'check-ai-access' ), array_column( $both, 'id' ) );
		$this->assertSame( array( 'robots', array( 'https://example.com/shop/' ) ), array( $both[0]['fix'], $both[0]['urls'] ) );

		// The server could not check robots.txt for the whole site, so only the entry of the pages comes.
		$one = Issues::summarize( array( 'actions' => array( $page ) ) )['issues'];
		$this->assertSame( array( 'issue-ai-access-rules', 'robots' ), array( $one[0]['id'], $one[0]['fix'] ) );
	}

	public function test_a_tip_without_a_problem_text_shows_the_tip(): void {
		$tip = array( 'id' => 'issue-quick-win', 'metric' => 'Quick Win', 'problem' => '', 'fix' => 'Add a summary at the top.' );
		$one = Issues::summarize( array( 'actions' => array( $tip ) ) )['issues'][0];
		$this->assertSame( array( 'Add a summary at the top.', '' ), array( $one['problem'], $one['how'] ) );
	}

	public function test_a_blocked_newest_scan_and_an_unchecked_robots_txt(): void {
		$list = Issues::summarize( fix_plan_fixture( array( 'blockedRun' => array( 'siteAnalysisId' => 'x', 'error' => 'robots.txt does not allow us.' ), 'accessUnverified' => true, 'analyzedAt' => null ) ) );
		$this->assertSame( array( 0, 'robots.txt does not allow us.', true ), array( $list['scanned_at'], $list['blocked'], $list['unchecked'] ) );
	}

	public function test_the_free_plan_cannot_start_a_site_scan(): void {
		$this->connect();
		foreach ( array( 'free' => false, 'pro1' => true, '' => true ) as $plan => $can ) {
			$this->transients = array();
			$this->answers( array( '/api/v1/usage' => '' === $plan ? new ApiError( 500, 'INTERNAL_ERROR', 'x' ) : array( 'plan' => $plan ) ) );
			$this->assertSame( $can, $this->issues()->can_start(), "plan '$plan'" );
		}
	}

	/** @dataProvider missing_plans */
	public function test_a_404_says_why_there_is_no_list( string $message, string $plan, array $expected, int $calls ): void {
		$this->connect();
		$this->answers(
			array(
				self::PLAN      => new ApiError( 404, 'NOT_FOUND', $message ),
				'/api/v1/usage' => array( 'plan' => $plan ),
			)
		);
		$this->assertEquals( $expected + array( 'domain_id' => 'd1' ), $this->issues()->data() );
		$this->assertCount( $calls, $this->client->requests, 'the plan matters only when there was never a site scan' );
		$this->assertArrayNotHasKey( Issues::CACHE, $this->transients, 'a new site scan shows at once' );
	}

	public static function missing_plans(): array {
		return array(
			'paid plan'    => array( self::NONE, 'pro1', array( 'state' => 'none' ), 3 ),
			'free plan'    => array( self::NONE, 'free', array( 'state' => 'upgrade' ), 3 ),
			'waiting'      => array( 'The site analysis is not finished (awaiting_curation), so there is no plan yet.', 'pro1', array( 'state' => 'waiting' ), 1 ),
			'paused'       => array( 'The site analysis is not finished (paused), so there is no plan yet.', 'pro1', array( 'state' => 'paused' ), 1 ),
			'running'      => array( 'The site analysis is not finished (analyzing), so there is no plan yet.', 'free', array( 'state' => 'running' ), 1 ),
			'broken'       => array( 'The newest site analysis failed, so there is no plan.', 'pro1', array( 'state' => 'failed' ), 1 ),
			'blocked'      => array( 'This site does not allow us in its robots.txt.', 'pro1', array( 'state' => 'refused', 'message' => 'This site does not allow us in its robots.txt.' ), 1 ),
			'site removed' => array( 'Domain not found', 'pro1', array( 'state' => 'error', 'message' => 'This site was removed from your GenReady account. Reconnect to add it again.' ), 1 ),
			'no message'   => array( '', 'pro1', array( 'state' => 'error', 'message' => 'This site was removed from your GenReady account. Reconnect to add it again.' ), 1 ),
		);
	}

	public function test_an_unknown_plan_does_not_send_a_person_to_the_prices(): void {
		$this->connect();
		$this->answers(
			array(
				self::PLAN      => new ApiError( 404, 'NOT_FOUND', self::NONE ),
				'/api/v1/usage' => new ApiError( 500, 'INTERNAL_ERROR', 'x' ),
			)
		);
		$this->assertSame( 'none', $this->issues()->data()['state'] );
	}

	public function test_other_errors_keep_their_plain_text(): void {
		$this->connect();
		$this->client->request_result = new ApiError( null, 'TIMEOUT', 'x' );
		$this->assertEquals( array( 'state' => 'error', 'message' => 'GenReady did not answer. Try again.', 'domain_id' => 'd1' ), $this->issues()->data() );
	}

	public function test_an_answer_without_a_list_is_an_error_and_not_a_site_without_problems(): void {
		$this->connect();
		foreach ( array( array(), array( 'actions' => 'x' ) ) as $answer ) {
			$this->client->request_result = $answer;
			$this->assertEquals( array( 'state' => 'error', 'message' => 'GenReady could not do this. Try again.', 'domain_id' => 'd1' ), $this->issues()->data() );
		}
		$this->assertArrayNotHasKey( Issues::CACHE, $this->transients );
	}

	public function test_the_cache_belongs_to_one_site(): void {
		$this->connect();
		$this->answers(
			array(
				self::PLAN                    => fix_plan_fixture(),
				'/api/v1/domains/d2/fix-plan' => fix_plan_fixture( array( 'actions' => array() ) ),
			)
		);
		$this->issues()->data();
		$this->assertCount( 3, $this->issues()->data()['list']['issues'] );
		$this->assertCount( 1, $this->client->requests );
		$this->connect( 'd2' );
		$this->assertSame( array(), $this->issues()->data()['list']['issues'] );
		$this->issues()->forget();
		$this->issues()->data();
		$this->assertCount( 3, $this->client->requests );
	}

	public function test_an_answer_with_wrong_fields_gives_a_shorter_list(): void {
		$this->assertSame( array(), Issues::summarize( array( 'actions' => 'x', 'blockedRun' => 'x' ) )['issues'] );
		$long = array_fill( 0, 60, 'https://example.com/' );
		$list = Issues::summarize(
			array(
				'completedPages' => 'many',
				'actions'        => array(
					'x',
					array( 'id' => 5, 'metric' => 'M' ),
					array( 'id' => 'a', 'metric' => 'M', 'affectedPageCount' => -4, 'verifyUrls' => array_merge( array( 1 ), $long ) ),
				),
			)
		);
		$this->assertSame( 0, $list['pages'] );
		$this->assertCount( 1, $list['issues'] );
		$this->assertSame( array( 'medium', 0, false, '', '' ), array( $list['issues'][0]['severity'], $list['issues'][0]['count'], $list['issues'][0]['exact'], $list['issues'][0]['problem'], $list['issues'][0]['how'] ) );
		$this->assertCount( 50, $list['issues'][0]['urls'] );
	}
}
