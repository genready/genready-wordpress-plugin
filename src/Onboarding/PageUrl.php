<?php
/**
 * Addresses of pages on this site.
 *
 * @package GenReady
 */

namespace GenReady\Onboarding;

defined( 'ABSPATH' ) || exit;

/**
 * The local checks of a page address (spec 4.1), the home page test (spec
 * 4.3) and the list of the URL field. It uses local data only and makes no
 * network call.
 */
final class PageUrl {
	/** Longest page address, in characters. */
	const MAX_LENGTH = 2048;
	/** Most entries in the list of the URL field. */
	const SUGGESTIONS = 50;

	/**
	 * Tell whether an address is an http or https page on this site's host and port.
	 * A user part or a backslash is refused: PHP and the WHATWG URL parser of
	 * the server read such an address as different hosts.
	 *
	 * @param string $url Page address.
	 */
	public static function is_on_site( string $url ): bool {
		if ( '' === $url || strlen( $url ) > self::MAX_LENGTH || false !== strpos( $url, '\\' ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		$home = wp_parse_url( home_url() );
		return is_array( $home ) && is_string( $home['host'] ?? null ) && self::host( $parts['host'] ) === self::host( $home['host'] )
			&& ( $parts['port'] ?? null ) === ( $home['port'] ?? null );
	}

	/**
	 * Tell whether an address is the home page.
	 *
	 * @param string $url Page address, for example the URL of a report.
	 */
	public static function is_home( string $url ): bool {
		$page = self::bare( $url );
		return '' !== $page && self::bare( home_url( '/' ) ) === $page;
	}

	/**
	 * The name of a page in a list. Plain text: callers escape it. An address with a query is not called the home
	 * page: with "?lang=de" a plugin can show another page.
	 *
	 * @param string $url Page address.
	 */
	public static function label( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( self::is_home( $url ) && ! isset( $parts['query'] ) ) {
			return __( 'Home page', 'genready' );
		}
		$path  = is_array( $parts ) && isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		$query = is_array( $parts ) && isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';
		$text  = rawurldecode( $path . $query );
		// Show other alphabets as letters, but no broken text and no control characters.
		return 1 === preg_match( '/\A[^\p{C}]+\z/u', $text ) ? $text : $path . $query;
	}

	/**
	 * Up to 50 public pages and posts for the datalist, newest change first.
	 * The list comes from the database. It makes no network call.
	 *
	 * @return string[]
	 */
	public static function suggestions(): array {
		$ids  = get_posts(
			array(
				'post_type'     => array( 'page', 'post' ),
				'post_status'   => 'publish',
				'has_password'  => false,
				'orderby'       => 'modified',
				'order'         => 'DESC',
				'numberposts'   => self::SUGGESTIONS,
				'fields'        => 'ids',
				'no_found_rows' => true,
			)
		);
		$urls = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$url = get_permalink( $id );
			if ( is_string( $url ) && self::is_on_site( $url ) && ! in_array( $url, $urls, true ) ) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	/**
	 * Tell whether two addresses name the same page. The scheme, a leading
	 * www., a trailing slash and the fragment do not count.
	 *
	 * @param string $first  Page address.
	 * @param string $second Page address.
	 */
	public static function same_page( string $first, string $second ): bool {
		$page = self::bare( $first );
		return '' !== $page && self::bare( $second ) === $page;
	}

	/**
	 * Tell whether an address is the address of a post. Another query is another page, for example a
	 * translation (?lang=de), so unlike same_page() the query counts.
	 *
	 * @param string $url     Page address.
	 * @param int    $post_id Post ID.
	 */
	public static function is_address_of( string $url, int $post_id ): bool {
		$link = get_permalink( $post_id );
		return is_string( $link ) && self::same_address( $url, $link );
	}

	/**
	 * Tell whether two addresses name the same page with the same query.
	 *
	 * @param string $first  Page address.
	 * @param string $second Page address.
	 */
	public static function same_address( string $first, string $second ): bool {
		return self::same_page( $first, $second )
			&& (string) wp_parse_url( $first, PHP_URL_QUERY ) === (string) wp_parse_url( $second, PHP_URL_QUERY );
	}

	/**
	 * The post behind an address of this site, or 0: an archive, a list of posts, a deleted page or another site.
	 *
	 * @param string $url Page address.
	 */
	public static function post_id( string $url ): int {
		if ( ! self::is_on_site( $url ) ) {
			return 0;
		}
		$id = (int) url_to_postid( $url );
		if ( $id > 0 || 'page' !== get_option( 'show_on_front' ) ) {
			return $id;
		}
		if ( self::is_home( $url ) ) {
			return (int) get_option( 'page_on_front' );
		}
		// WordPress finds no post for the page that shows the blog posts.
		$blog = (int) get_option( 'page_for_posts' );
		return $blog > 0 && self::same_page( $url, (string) get_permalink( $blog ) ) ? $blog : 0;
	}

	/**
	 * The address that edits the post behind a page address, or '' when there is no post or this person may not edit it.
	 *
	 * @param string $url Page address.
	 */
	public static function edit_link( string $url ): string {
		$id = self::post_id( $url );
		return $id > 0 ? (string) get_edit_post_link( $id, 'raw' ) : '';
	}

	/**
	 * A host in lower case without a leading www., as the server's normalizeHostname().
	 *
	 * @param string $host Host name.
	 */
	private static function host( string $host ): string {
		$host = strtolower( $host );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * The address without the scheme, a leading www., the fragment, a trailing
	 * slash and the query. With plain permalinks the query names the page, so
	 * it stays.
	 *
	 * @param string $url Address.
	 */
	private static function bare( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return '';
		}
		$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path  = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		$query = '' === (string) get_option( 'permalink_structure' ) && isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		return self::host( $parts['host'] ) . $port . $path . $query;
	}
}
