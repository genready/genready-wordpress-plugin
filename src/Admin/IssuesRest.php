<?php
/**
 * REST routes of the tab "Site issues" (namespace genready/v1).
 *
 * @package GenReady
 */

namespace GenReady\Admin;

use GenReady\Onboarding\PageUrl;

defined( 'ABSPATH' ) || exit;

/**
 * Gives the pages of one problem with their edit links, and forgets the stored list. The rules of Rest apply here
 * too: manage_options, the nonce of wp.apiFetch, and never the status 401 or 403.
 */
final class IssuesRest {
	/**
	 * The problems of the whole site.
	 *
	 * @var Issues
	 */
	private $issues;

	/**
	 * Set the part.
	 *
	 * @param Issues $issues The problems of the whole site.
	 */
	public function __construct( Issues $issues ) {
		$this->issues = $issues;
	}

	/**
	 * Register the routes. Hooked on rest_api_init.
	 */
	public function register(): void {
		$this->route(
			'/issues/pages',
			'GET',
			'pages',
			array(
				'issue' => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
		$this->route( '/issues/refresh', 'POST', 'refresh' );
	}

	/**
	 * GET /issues/pages. To find the post behind an address takes database queries, so the tab asks for
	 * the pages of one problem when a person opens them.
	 *
	 * @param \WP_REST_Request $request The request: issue (ID in the list).
	 * @return array|\WP_Error Plain text: pages (each: name, url and edit, '' when there is no link) and note.
	 */
	public function pages( $request ) {
		$data = $this->issues->data();
		if ( isset( $data['message'] ) ) {
			return self::error( $data['message'] );
		}
		$by_id = array_column( $data['list']['issues'] ?? array(), null, 'id' );
		$id    = $request->get_param( 'issue' );
		$issue = is_string( $id ) ? ( $by_id[ $id ] ?? null ) : null;
		if ( null === $issue ) {
			return self::error( __( 'This problem is not in the list any more. Load the page again.', 'genready' ) );
		}
		$pages = array_map( array( self::class, 'page' ), $issue['urls'] );
		return array(
			'pages' => $pages,
			'note'  => self::note( count( $pages ), $issue ),
		);
	}

	/**
	 * POST /issues/refresh. The tab loads again after it.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array array( 'ok' => true ).
	 */
	public function refresh( $request ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- REST callback signature.
		$this->issues->forget();
		return array( 'ok' => true );
	}

	/**
	 * One page. An address of another site is text only.
	 *
	 * @param string $url Page address from the server.
	 */
	private static function page( string $url ): array {
		$ours = PageUrl::is_on_site( $url );
		return array(
			'name' => $ours ? PageUrl::label( $url ) : $url,
			'url'  => $ours ? $url : '',
			'edit' => $ours ? PageUrl::edit_link( $url ) : '',
		);
	}

	/**
	 * How many pages the list leaves out, or ''.
	 *
	 * @param int   $shown Number of pages in the list.
	 * @param array $issue The problem.
	 */
	private static function note( int $shown, array $issue ): string {
		if ( $issue['count'] <= $shown ) {
			return '';
		}
		$text = $issue['exact']
			/* translators: 1: number of pages in the list, 2: number of pages with the problem. */
			? __( 'You see %1$s of %2$s pages.', 'genready' )
			/* translators: 1: number of pages in the list, 2: estimated number of pages with the problem. */
			: __( 'You see %1$s of about %2$s pages.', 'genready' );
		return sprintf( $text, number_format_i18n( $shown ), number_format_i18n( $issue['count'] ) );
	}

	/**
	 * Register one route.
	 *
	 * @param string $path     Route path.
	 * @param string $method   HTTP method.
	 * @param string $callback Method of this class.
	 * @param array  $args     Arguments.
	 */
	private function route( string $path, string $method, string $callback, array $args = array() ): void {
		register_rest_route(
			Rest::NS,
			$path,
			array(
				'methods'             => $method,
				'callback'            => array( $this, $callback ),
				'permission_callback' => array( Rest::class, 'permission' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * A sentence as a REST error.
	 *
	 * @param string $message Plain text.
	 */
	private static function error( string $message ): \WP_Error {
		return new \WP_Error( 'genready_error', $message, array( 'status' => 400 ) );
	}
}
