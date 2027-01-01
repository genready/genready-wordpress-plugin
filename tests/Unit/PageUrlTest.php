<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Onboarding\PageUrl;
use PHPUnit\Framework\TestCase;

class PageUrlTest extends TestCase {
	/** @var string */
	private $permalinks = '/%postname%/';
	/** @var string */
	private $home = 'https://example.com';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->permalinks = '/%postname%/';
		$this->home       = 'https://example.com';
		$links            = &$this->permalinks;
		$home             = &$this->home;
		Monkey\Functions\when( 'home_url' )->alias( function ( $path = '' ) use ( &$home ) { return $home . $path; } );
		Monkey\Functions\when( 'wp_parse_url' )->alias( function ( $url, $component = -1 ) { return parse_url( $url, $component ); } );
		Monkey\Functions\when( 'get_option' )->alias( function ( $k, $d = false ) use ( &$links ) { return 'permalink_structure' === $k ? $links : $d; } );
		Monkey\Functions\when( '__' )->returnArg( 1 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_accepts_pages_on_this_site_with_or_without_www(): void {
		$this->assertTrue( PageUrl::is_on_site( 'https://example.com/pricing/' ) );
		$this->assertTrue( PageUrl::is_on_site( 'http://www.example.com/a' ) );
		$this->assertTrue( PageUrl::is_on_site( 'https://WWW.EXAMPLE.COM/a' ) );
		$this->home = 'https://www.example.com';
		$this->assertTrue( PageUrl::is_on_site( 'https://example.com/' ) );
	}

	public function test_refuses_other_hosts_schemes_and_long_addresses(): void {
		foreach ( array( '', '/pricing/', 'https://example.org/', 'https://shop.example.com/', 'https://example.com.evil.test/', 'ftp://example.com/', 'javascript:alert(1)', 'https://example.com/' . str_repeat( 'a', 2048 ) ) as $url ) {
			$this->assertFalse( PageUrl::is_on_site( $url ), $url );
		}
	}

	public function test_refuses_another_port_a_user_part_and_a_backslash(): void {
		foreach ( array( 'https://example.com:2083/', 'https://example.com:443/', 'https://user@example.com/', 'https://user:pass@example.com/', 'https://evil.test\\@example.com/', 'https://example.com\\pricing' ) as $url ) {
			$this->assertFalse( PageUrl::is_on_site( $url ), $url );
		}
		$this->home = 'http://localhost:8080';
		$this->assertTrue( PageUrl::is_on_site( 'http://localhost:8080/sample-page/' ) );
		$this->assertFalse( PageUrl::is_on_site( 'http://localhost/sample-page/' ) );
		$this->assertFalse( PageUrl::is_on_site( 'http://localhost:2083/' ) );
	}

	public function test_an_address_belongs_to_a_post_only_with_the_same_query(): void {
		$links = array( 5 => 'https://example.com/pricing/', 6 => 'https://example.com/?page_id=6' );
		Monkey\Functions\when( 'get_permalink' )->alias( function ( $id ) use ( $links ) { return $links[ $id ] ?? false; } );
		$this->assertTrue( PageUrl::is_address_of( 'http://www.example.com/pricing#top', 5 ) );
		$this->assertFalse( PageUrl::is_address_of( 'https://example.com/pricing/?lang=de', 5 ) );
		$this->assertFalse( PageUrl::is_address_of( 'https://example.com/about/', 5 ) );
		$this->assertFalse( PageUrl::is_address_of( 'https://example.com/pricing/', 7 ), 'no such post' );
		$this->permalinks = '';
		$this->assertTrue( PageUrl::is_address_of( 'https://example.com/?page_id=6', 6 ) );
		$this->assertFalse( PageUrl::is_address_of( 'https://example.com/?page_id=5', 6 ) );
	}

	// Review Focus 5.
	public function test_home_test_ignores_scheme_www_case_slash_query_and_fragment(): void {
		foreach ( array( 'https://example.com/', 'https://example.com', 'http://www.EXAMPLE.com/', 'https://example.com/?utm_source=x', 'https://example.com/#top' ) as $url ) {
			$this->assertTrue( PageUrl::is_home( $url ), $url );
		}
		foreach ( array( 'https://example.com/pricing/', 'https://example.org/', 'not a url' ) as $url ) {
			$this->assertFalse( PageUrl::is_home( $url ), $url );
		}
	}

	public function test_same_page_ignores_scheme_www_case_slash_and_fragment(): void {
		$this->assertTrue( PageUrl::same_page( 'https://example.com/pricing/', 'http://www.EXAMPLE.com/pricing#plans' ) );
		$this->assertFalse( PageUrl::same_page( 'https://example.com/pricing/', 'https://example.com/' ) );
		$this->assertFalse( PageUrl::same_page( 'not a url', 'not a url' ) );
		$this->permalinks = '';
		$this->assertFalse( PageUrl::same_page( 'https://example.com/?page_id=2', 'https://example.com/?page_id=3' ), 'with plain permalinks the query names the page' );
	}

	public function test_home_test_with_a_home_in_a_subfolder(): void {
		$this->home = 'https://example.com/blog';
		$this->assertTrue( PageUrl::is_home( 'https://example.com/blog/' ) );
		$this->assertFalse( PageUrl::is_home( 'https://example.com/' ) );
	}

	// Review Focus 2.
	public function test_plain_permalink_pages_are_not_the_home_page(): void {
		$this->permalinks = '';
		$this->assertTrue( PageUrl::is_on_site( 'https://example.com/?page_id=2' ) );
		$this->assertFalse( PageUrl::is_home( 'https://example.com/?page_id=2' ) );
		$this->assertTrue( PageUrl::is_home( 'https://example.com/' ) );
		$this->assertSame( '/?page_id=2', PageUrl::label( 'https://example.com/?page_id=2' ) );
	}

	public function test_labels(): void {
		$this->assertSame( 'Home page', PageUrl::label( 'https://example.com/' ) );
		$this->assertSame( '/pricing/', PageUrl::label( 'https://example.com/pricing/' ) );
	}

	public function test_the_home_page_of_a_language_is_not_the_home_page(): void {
		$this->assertSame( '/?lang=de', PageUrl::label( 'https://example.com/?lang=de' ) );
		$this->assertSame( 'Home page', PageUrl::label( 'https://example.com/' ) );
	}

	public function test_a_label_is_readable_in_other_alphabets(): void {
		$this->assertSame( '/цени/', PageUrl::label( 'https://example.com/%D1%86%D0%B5%D0%BD%D0%B8/' ) );
		// No text, a control character and a character that turns the direction stay as they are.
		foreach ( array( '/%FF/', '/a%0Ab/', '/%E2%80%AEgnp/' ) as $path ) {
			$this->assertSame( $path, PageUrl::label( 'https://example.com' . $path ) );
		}
	}

	public function test_suggestions_are_published_pages_and_posts_without_a_password(): void {
		$args = null;
		Monkey\Functions\expect( 'get_posts' )->once()->andReturnUsing(
			function ( $a ) use ( &$args ) {
				$args = $a;
				return array( 3, 4, 5, 6 );
			}
		);
		Monkey\Functions\when( 'get_permalink' )->alias(
			function ( $id ) {
				$map = array(
					3 => 'https://example.com/about/',
					4 => 'https://example.com/about/',
					5 => 'https://cdn.example.net/x/',
					6 => false,
				);
				return $map[ $id ];
			}
		);
		Monkey\Functions\expect( 'wp_remote_request' )->never();
		$this->assertSame( array( 'https://example.com/about/' ), PageUrl::suggestions() );
		$this->assertSame( array( 'page', 'post' ), $args['post_type'] );
		$this->assertSame( 'publish', $args['post_status'] );
		$this->assertFalse( $args['has_password'] );
		$this->assertSame( 50, $args['numberposts'] );
		$this->assertSame( 'modified', $args['orderby'] );
		$this->assertSame( 'DESC', $args['order'] );
		$this->assertSame( 'ids', $args['fields'] );
	}

	/** /pricing/ is post 5, as url_to_postid() finds it with each scheme and with www. */
	private function posts(): void {
		Monkey\Functions\when( 'url_to_postid' )->alias( function ( $url ) { return '/pricing/' === parse_url( $url, PHP_URL_PATH ) ? 5 : 0; } );
	}

	public function test_the_edit_link_of_a_page(): void {
		$this->posts();
		Monkey\Functions\when( 'get_edit_post_link' )->alias( function ( $id, $context ) { return 'raw' === $context ? "https://example.com/wp-admin/post.php?post=$id&action=edit" : 'wrong context'; } );
		foreach ( array( 'https://example.com/pricing/', 'http://example.com/pricing/', 'https://www.example.com/pricing/' ) as $url ) {
			$this->assertSame( 'https://example.com/wp-admin/post.php?post=5&action=edit', PageUrl::edit_link( $url ), $url );
		}
		$this->assertSame( '', PageUrl::edit_link( 'https://example.com/category/news/' ) );
		$this->assertSame( '', PageUrl::edit_link( 'https://other.example/pricing/' ), 'another site' );
	}

	public function test_no_edit_link_when_the_person_may_not_edit(): void {
		$this->posts();
		Monkey\Functions\when( 'get_edit_post_link' )->justReturn( null );
		$this->assertSame( '', PageUrl::edit_link( 'https://example.com/pricing/' ) );
	}

	public function test_the_blog_page_is_a_post(): void {
		$options = array( 'show_on_front' => 'page', 'page_on_front' => 9, 'page_for_posts' => 7, 'permalink_structure' => '/%postname%/' );
		Monkey\Functions\when( 'get_option' )->alias( function ( $k, $d = false ) use ( &$options ) { return $options[ $k ] ?? $d; } );
		Monkey\Functions\when( 'url_to_postid' )->justReturn( 0 ); // As WordPress.
		Monkey\Functions\when( 'get_permalink' )->alias( function ( $id ) { return 7 === $id ? 'https://example.com/blog/' : false; } );
		$this->assertSame( 7, PageUrl::post_id( 'https://example.com/blog' ) );
		$this->assertSame( 0, PageUrl::post_id( 'https://example.com/category/news/' ) );
		$this->assertSame( 9, PageUrl::post_id( 'https://example.com/' ) );
		$options['show_on_front'] = 'posts';
		$this->assertSame( 0, PageUrl::post_id( 'https://example.com/blog/' ) );
	}

	public function test_a_static_home_page_is_a_post_and_a_list_of_posts_is_not(): void {
		$this->posts();
		$options = array( 'show_on_front' => 'page', 'page_on_front' => '9' );
		Monkey\Functions\when( 'get_option' )->alias( function ( $name ) use ( &$options ) { return $options[ $name ] ?? false; } );
		$this->assertSame( 9, PageUrl::post_id( 'https://example.com/' ) );
		$options['show_on_front'] = 'posts';
		$this->assertSame( 0, PageUrl::post_id( 'https://example.com/' ) );
	}
}
