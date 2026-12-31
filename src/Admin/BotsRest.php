<?php
/**
 * REST routes of the tab "AI bots".
 *
 * @package GenReady
 */

namespace GenReady\Admin;

use GenReady\Bots\Catalog;
use GenReady\Bots\Check;
use GenReady\Bots\EarlyFile;
use GenReady\Bots\Tally;
use GenReady\Bots\Texts;
use GenReady\Bots\VisitList;
use GenReady\Bots\VisitStore;

defined( 'ABSPATH' ) || exit;

/**
 * Turn the check on and off, keep which refusals the owner wants, and give the pages of a bot. The rules of Rest apply here too:
 * manage_options, the nonce of wp.apiFetch, and never the status 401 or 403.
 */
final class BotsRest {
	/** How many pages of a bot the tab shows. */
	const PAGES = 20;

	/**
	 * The switch.
	 *
	 * @var Check
	 */
	private $check;
	/**
	 * The must-use file.
	 *
	 * @var EarlyFile
	 */
	private $file;
	/**
	 * The counts.
	 *
	 * @var VisitStore
	 */
	private $store;

	/**
	 * Set the parts.
	 *
	 * @param Check      $check The switch.
	 * @param EarlyFile  $file  The must-use file.
	 * @param VisitStore $store The counts.
	 */
	public function __construct( Check $check, EarlyFile $file, VisitStore $store ) {
		$this->check = $check;
		$this->file  = $file;
		$this->store = $store;
	}

	/**
	 * Register the routes. Hooked on rest_api_init.
	 */
	public function register(): void {
		$this->route( '/bots/on', 'on' );
		$this->route( '/bots/off', 'off' );
		$this->route(
			'/bots/purpose',
			'purpose',
			array(
				'key' => array(
					'type'     => 'string',
					'required' => true,
				),
				'on'  => array(
					'type'     => 'boolean',
					'required' => true,
				),
			)
		);
		$this->route(
			'/bots/pages',
			'pages',
			array(
				'bot' => array(
					'type'     => 'string',
					'required' => true,
				),
			),
			'GET'
		);
	}

	/**
	 * POST /bots/on. "Try again" calls it too, while the check is on.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array|\WP_Error
	 */
	public function on( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- REST callback signature.
		if ( ! Check::available() ) {
			return self::multisite();
		}
		$result = $this->check->turn_on();
		return isset( $result['error'] ) ? self::error( $result['error'] ) : array( 'ok' => true );
	}

	/**
	 * POST /bots/off.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array|\WP_Error 'notice' is there when our file stays.
	 */
	public function off( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- REST callback signature.
		if ( ! Check::available() ) {
			return self::multisite();
		}
		$this->check->turn_off();
		if ( $this->check->is_on() ) {
			return self::error( __( 'WordPress could not save the setting, so the check is still on. Your counts are still there. Try again.', 'genready' ) );
		}
		if ( ! in_array( $this->file->state(), array( 'current', 'old' ), true ) ) {
			return array( 'ok' => true );
		}
		return array(
			'ok'     => true,
			/* translators: %s: name of a file. */
			'notice' => sprintf( __( 'The check is off and the counts are deleted. WordPress could not delete our file %s. It does nothing now, and you can delete it.', 'genready' ), 'wp-content/mu-plugins/' . EarlyFile::NAME ),
		);
	}

	/**
	 * POST /bots/purpose. Each write keeps only keys that exist, so the option cannot grow without a limit.
	 *
	 * @param \WP_REST_Request $request The request: key (of a line in Report::data()) and on.
	 * @return array|\WP_Error
	 */
	public function purpose( $request ) {
		if ( ! Check::available() ) {
			return self::multisite();
		}
		$key = $request->get_param( 'key' );
		if ( ! self::is_key( $key ) ) {
			return self::error( __( 'GenReady does not know this bot. Load the page again.', 'genready' ) );
		}
		$stored = get_option( Check::PURPOSE, array() );
		$keys   = array_unique( array_filter( is_array( $stored ) ? $stored : array(), array( self::class, 'is_key' ) ) );
		$keys   = array_values( array_diff( $keys, array( $key ) ) );
		if ( true === $request->get_param( 'on' ) ) {
			$keys[] = $key;
		}
		update_option( Check::PURPOSE, $keys, false );
		// The answer of update_option() is false too when nothing changed.
		if ( get_option( Check::PURPOSE, array() ) !== $keys ) {
			return self::error( __( 'WordPress could not save your choice. Try again.', 'genready' ) );
		}
		return array( 'ok' => true );
	}

	/**
	 * GET /bots/pages. The newest pages of one bot in the time of the list of visitors.
	 *
	 * @param \WP_REST_Request $request The request: bot (id in the catalog).
	 * @return array|\WP_Error Plain text: pages (each: page, last, seen and answer, '' when the bot got the page) and note.
	 */
	public function pages( $request ) {
		if ( ! Check::available() ) {
			return self::multisite();
		}
		$bot = $request->get_param( 'bot' );
		if ( ! is_string( $bot ) || 'engines' === ( Catalog::BOTS[ $bot ]['group'] ?? 'engines' ) ) {
			return self::error( __( 'GenReady does not know this bot. Load the page again.', 'genready' ) );
		}
		$now   = time();
		$found = $this->store->pages( $bot, gmdate( 'Y-m-d', VisitList::start( $now ) ), self::PAGES + 1 );
		if ( null === $found ) {
			return self::error( __( 'We could not read the pages of this bot. Try again.', 'genready' ) );
		}
		$pages = array();
		foreach ( array_slice( $found['pages'], 0, self::PAGES ) as $page ) {
			$pages[] = array(
				'page'   => $page['path'],
				'last'   => Texts::last_visit( $page['last_at'], $now ),
				'seen'   => Texts::visits_seen( $page['visits'] ),
				'answer' => Texts::answer( $page['outcome'], $page['status'] ),
			);
		}
		$notes = array();
		if ( count( $found['pages'] ) > self::PAGES ) {
			/* translators: %d: number of pages. */
			$notes[] = sprintf( __( 'These are the %d newest pages. The bot opened more.', 'genready' ), self::PAGES );
		}
		if ( $found['without_page'] > 0 ) {
			/* translators: %s: a number. */
			$notes[] = sprintf( _n( 'For %s visit we did not store the page.', 'For %s visits we did not store the page.', $found['without_page'], 'genready' ), number_format_i18n( $found['without_page'] ) );
		}
		return array(
			'pages' => $pages,
			'note'  => implode( ' ', $notes ),
		);
	}

	/**
	 * Whether a line can have this key: a bot id or "list:" and the ids for Tally::bots_of(), each also with ":later".
	 *
	 * @param mixed $key Value from a request or from the option.
	 */
	private static function is_key( $key ): bool {
		if ( ! is_string( $key ) ) {
			return false;
		}
		$name = substr( $key, -strlen( Tally::LATER ) ) === Tally::LATER ? substr( $key, 0, -strlen( Tally::LATER ) ) : $key;
		if ( 0 === strpos( $name, Tally::LIST_KEY ) ) {
			return array() !== Tally::bots_of( substr( $name, strlen( Tally::LIST_KEY ) ) );
		}
		return isset( Catalog::BOTS[ $name ] );
	}

	/**
	 * Register one route.
	 *
	 * @param string $path     Route path.
	 * @param string $callback Method of this class.
	 * @param array  $args     Arguments.
	 * @param string $method   HTTP method.
	 */
	private function route( string $path, string $callback, array $args = array(), string $method = 'POST' ): void {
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
	 * The error of a network.
	 */
	private static function multisite(): \WP_Error {
		return self::error( __( 'This check does not work on a multisite network yet.', 'genready' ) );
	}

	/**
	 * A sentence as a REST error.
	 *
	 * @param string $message Plain text for the owner.
	 */
	private static function error( string $message ): \WP_Error {
		return new \WP_Error( 'genready_error', $message, array( 'status' => 400 ) );
	}
}
