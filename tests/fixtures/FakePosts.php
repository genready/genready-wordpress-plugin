<?php
namespace GenReady\Tests\Fixtures;

use Brain\Monkey;

/**
 * Posts with an address, and their hidden fields, for the tests of the scans of a page.
 */
trait FakePosts {
	/** @var array<int, string> Address by post ID. */
	protected $posts = array( 5 => 'https://example.com/pricing/' );
	/** @var array<int, string[]> Status, password and type of a post that is not a public page without a password. */
	protected $post_facts = array();
	/** @var array<int, array<string, mixed>> Hidden fields by post ID. */
	protected $post_meta = array();

	protected function fake_posts(): void {
		$posts = &$this->posts;
		$facts = &$this->post_facts;
		$meta  = &$this->post_meta;
		$path  = function ( $url ) { return rtrim( (string) parse_url( $url, PHP_URL_PATH ), '/' ); };
		Monkey\Functions\when( 'get_permalink' )->alias( function ( $post ) use ( &$posts ) { return $posts[ is_object( $post ) ? $post->ID : $post ] ?? false; } );
		Monkey\Functions\when( 'get_post' )->alias(
			function ( $id ) use ( &$posts, &$facts ) {
				return isset( $posts[ $id ] ) ? new \WP_Post( $id, ...( $facts[ $id ] ?? array() ) ) : null;
			}
		);
		Monkey\Functions\when( 'is_post_publicly_viewable' )->alias( function ( $post ) { return 'publish' === $post->post_status; } );
		// As WordPress: it finds the post with each scheme, with www., and with any query.
		Monkey\Functions\when( 'url_to_postid' )->alias(
			function ( $url ) use ( &$posts, $path ) {
				foreach ( $posts as $id => $address ) {
					if ( '' !== $path( $url ) && $path( $address ) === $path( $url ) ) {
						return $id;
					}
				}
				return 0;
			}
		);
		Monkey\Functions\when( 'get_post_meta' )->alias( function ( $id, $key = '', $single = false ) use ( &$meta ) { return $meta[ $id ][ $key ] ?? ''; } );
		Monkey\Functions\when( 'update_post_meta' )->alias( function ( $id, $key, $value ) use ( &$meta ) { $meta[ $id ][ $key ] = $value; return true; } );
	}
}
