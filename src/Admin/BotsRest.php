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

defined( 'ABSPATH' ) || exit;

/**
 * Turn the check on and off, and keep which refusals the owner wants. The rules of Rest apply here too:
 * manage_options, the nonce of wp.apiFetch, and never the status 401 or 403.
 */
final class BotsRest {
	/** Start of the key of a company line, see Report::data(). */
	const LIST_KEY = 'list:';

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
	 * Set the parts.
	 *
	 * @param Check     $check The switch.
	 * @param EarlyFile $file  The must-use file.
	 */
	public function __construct( Check $check, EarlyFile $file ) {
		$this->check = $check;
		$this->file  = $file;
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
	 * Whether a line can have this key: a bot id or "list:" and a list id, each also with ":later".
	 *
	 * @param mixed $key Value from a request or from the option.
	 */
	private static function is_key( $key ): bool {
		if ( ! is_string( $key ) ) {
			return false;
		}
		$name = substr( $key, -strlen( Tally::LATER ) ) === Tally::LATER ? substr( $key, 0, -strlen( Tally::LATER ) ) : $key;
		if ( 0 === strpos( $name, self::LIST_KEY ) ) {
			return array() !== Catalog::bots_of_list( substr( $name, strlen( self::LIST_KEY ) ) );
		}
		return isset( Catalog::BOTS[ $name ] );
	}

	/**
	 * Register one route.
	 *
	 * @param string $path     Route path.
	 * @param string $callback Method of this class.
	 * @param array  $args     Arguments.
	 */
	private function route( string $path, string $callback, array $args = array() ): void {
		register_rest_route(
			Rest::NS,
			$path,
			array(
				'methods'             => 'POST',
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
