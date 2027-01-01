<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Admin\Issues;
use GenReady\Admin\IssuesRest;
use GenReady\Admin\Reports;

require_once __DIR__ . '/RestTestCase.php';
require_once dirname( __DIR__ ) . '/fixtures/fix-plan.php';

class IssuesRestTest extends RestTestCase {
	const HEADINGS = 'issue-heading-structure';

	protected function setUp(): void {
		parent::setUp();
		Monkey\Functions\when( 'number_format_i18n' )->alias( 'number_format' );
		Monkey\Functions\when( 'url_to_postid' )->alias( function ( $url ) { return '/pricing/' === parse_url( $url, PHP_URL_PATH ) ? 5 : 0; } );
		Monkey\Functions\when( 'get_edit_post_link' )->alias( function ( $id ) { return "https://example.com/wp-admin/post.php?post=$id&action=edit"; } );
		$this->connect();
		$this->client->request_result = fix_plan_fixture();
	}

	private function issues_rest(): IssuesRest {
		return new IssuesRest( new Issues( $this->store, $this->client, new Reports( $this->store, $this->client ) ) );
	}

	/** @return array|\WP_Error */
	private function pages( $issue = self::HEADINGS ) {
		return $this->issues_rest()->pages( new FakeRequest( array( 'issue' => $issue ) ) );
	}

	/** Change the problem "Heading Structure" of the site scan. */
	private function headings( array $change ): void {
		$data                         = fix_plan_fixture();
		$data['actions'][1]           = array_merge( $data['actions'][1], $change );
		$this->client->request_result = $data;
	}

	public function test_the_pages_of_a_problem_with_their_edit_links(): void {
		$this->assertSame(
			array(
				'pages' => array(
					array( 'name' => '/pricing/', 'url' => 'https://example.com/pricing/', 'edit' => 'https://example.com/wp-admin/post.php?post=5&action=edit' ),
					array( 'name' => '/category/news/', 'url' => 'https://example.com/category/news/', 'edit' => '' ), // An archive.
				),
				'note'  => 'You see 2 of about 12 pages.',
			),
			$this->pages()
		);
	}

	public function test_the_note_says_when_pages_are_left_out(): void {
		$this->headings( array( 'affectedPageCount' => 60, 'confidence' => 'exact' ) );
		$this->assertSame( 'You see 2 of 60 pages.', $this->pages()['note'] );
		$this->transients = array();
		$this->headings( array( 'affectedPageCount' => 2, 'confidence' => 'exact' ) );
		$this->assertSame( '', $this->pages()['note'] );
	}

	public function test_an_address_of_another_site_is_text_without_a_link(): void {
		$this->headings( array( 'verifyUrls' => array( 'https://other.example/pricing/', 'javascript:alert(1)' ) ) );
		$pages = $this->pages()['pages'];
		$this->assertSame( array( 'https://other.example/pricing/', 'javascript:alert(1)' ), array_column( $pages, 'name' ) );
		$this->assertSame( array( '', '' ), array_column( $pages, 'url' ) );
		$this->assertSame( array( '', '' ), array_column( $pages, 'edit' ) );
	}

	public function test_the_pages_load_also_when_the_cache_ended(): void {
		$this->pages();
		$this->pages();
		$this->assertCount( 1, $this->client->requests );
		unset( $this->transients[ Issues::CACHE ] );
		$this->assertCount( 2, $this->pages()['pages'] );
		$this->assertCount( 2, $this->client->requests );
	}

	public function test_a_problem_that_is_gone_gives_a_clear_error(): void {
		foreach ( array( 'gone', null, array( 'x' ) ) as $id ) {
			$this->assert_error( $this->pages( $id ), 'This problem is not in the list any more. Load the page again.' );
		}
	}

	public function test_without_an_answer_of_genready_it_says_so(): void {
		$this->client->request_result = new \GenReady\Api\ApiError( null, 'TIMEOUT', 'x' );
		$this->assert_error( $this->pages(), 'GenReady did not answer. Try again.' );
	}

	public function test_refresh_forgets_the_list(): void {
		$this->pages();
		$this->assertSame( array( 'ok' => true ), $this->issues_rest()->refresh( new FakeRequest() ) );
		$this->assertArrayNotHasKey( Issues::CACHE, $this->transients );
	}

	public function test_both_routes_are_for_administrators(): void {
		$routes = array();
		Monkey\Functions\when( 'register_rest_route' )->alias( function ( $ns, $path, $args ) use ( &$routes ) { $routes[ $ns . $path ] = array( $args['methods'], $args['permission_callback'] ); } );
		$this->issues_rest()->register();
		$permission = array( \GenReady\Admin\Rest::class, 'permission' );
		$this->assertSame( array( 'genready/v1/issues/pages' => array( 'GET', $permission ), 'genready/v1/issues/refresh' => array( 'POST', $permission ) ), $routes );
	}
}
