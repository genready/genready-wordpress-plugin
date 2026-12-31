<?php
/**
 * Counts the visit of a bot when the request ends.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a request is a visit of a known bot to a page, and stores it. start.php calls
 * it at shutdown and catches everything that it throws. The cheap questions come first.
 *
 * The address of the visitor is compared with the published lists and then dropped: it is not
 * in the visit that record() returns, and the store never gets it.
 */
final class Recorder {
	/** Paths of WordPress that are no page. The site can live in a subfolder. */
	const NOT_COUNTED = '~/(?:wp-login\.php|xmlrpc\.php|wp-cron\.php|wp-admin|wp-json)(?:/|$)~iD';

	/** Constants that WordPress sets for a request that is no page. */
	const NO_PAGE_CONSTANTS = array( 'REST_REQUEST', 'DOING_CRON', 'DOING_AJAX', 'XMLRPC_REQUEST', 'WP_CLI' );

	/** Where WordPress keeps the file that it loads now. Plugins overwrite $plugin, so the safe copy comes first. */
	const LOADING_GLOBALS = array( '_wp_plugin_file', 'mu_plugin', 'network_plugin', 'plugin' );

	/** Two plugins with the same firewall code, which PHP loads from one of them. */
	const JETPACKS = array( 'jetpack', 'jetpack-protect' );

	/** The early firewall that both of them write into wp-content. */
	const JETPACK_FILE = '~[/\\\\]jetpack-waf[/\\\\]bootstrap\.php$~D';

	/** Errors that end a request. */
	const FATAL_ERRORS = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	/**
	 * Address lists.
	 *
	 * @var Lists
	 */
	private $lists;

	/**
	 * Table of the counts.
	 *
	 * @var VisitStore
	 */
	private $store;

	/**
	 * Finds the plugin that refused.
	 *
	 * @var Culprit
	 */
	private $culprit;

	/**
	 * Set the parts. Nothing is read here.
	 *
	 * @param Lists      $lists   Address lists.
	 * @param VisitStore $store   Table of the counts.
	 * @param Culprit    $culprit Finds the plugin that refused.
	 */
	public function __construct( Lists $lists, VisitStore $store, Culprit $culprit ) {
		$this->lists   = $lists;
		$this->store   = $store;
		$this->culprit = $culprit;
	}

	/**
	 * Count the request when it is a visit of a known bot to a page.
	 *
	 * @param array    $server  The values of $_SERVER, as the visitor sent them.
	 * @param int      $status  HTTP status of the answer.
	 * @param string[] $headers headers_list().
	 * @param string[] $early   get_included_files() up to wp-settings.php.
	 * @param int      $now     Unix time.
	 * @return array|null The visit that went to the store (bot, confirmed, outcome, status, blocked_by, path), or null.
	 */
	public function record( array $server, int $status, array $headers, array $early, int $now ): ?array {
		$agent = $server['HTTP_USER_AGENT'] ?? null;
		$uri   = $server['REQUEST_URI'] ?? null;
		if ( 'GET' !== ( $server['REQUEST_METHOD'] ?? null ) || ! is_string( $agent ) || ! is_string( $uri ) || '' === $uri ) {
			return null;
		}
		$bot = Catalog::match_bot( $agent );
		if ( '' === $bot ) {
			return null;
		}
		// A request can name the full address (http://example.com/a). The page is the part after the host.
		$parts = explode( '?', (string) preg_replace( '~^[a-z][a-z0-9+.-]*://[^/?#]*~i', '', $uri ), 2 );
		parse_str( $parts[1] ?? '', $query );
		$path = self::without_query( $parts[0] );
		if ( ! self::is_page( $path, $query ) ) {
			return null;
		}
		$outcome = Catalog::outcome( $status, Catalog::kind( self::content_type( $headers ) ), $path );
		if ( '' === $outcome || ! self::has_database() ) {
			return null;
		}

		$blocked_by = '';
		if ( ( 'refused' === $outcome || 503 === $status ) && ! self::ended_by_fatal_error() ) {
			$preview    = isset( $query['preview_id'], $query['preview_nonce'] );
			$blocked_by = $this->blocked_by( $status, $path, $early, $preview );
		}
		$visit = array(
			'bot'        => $bot,
			'confirmed'  => $this->is_confirmed( $bot, $server ),
			'outcome'    => $outcome,
			'status'     => $status,
			'blocked_by' => $blocked_by,
			'path'       => $path,
		);
		$this->store->add( $visit, $now );
		return $visit;
	}

	/**
	 * The path without an encoded query or fragment (%3F, %23). A broken link can hold one, with
	 * values that must not be stored.
	 *
	 * @param string $path Path of the request.
	 */
	private static function without_query( string $path ): string {
		$path = (string) preg_replace( '~(?:#|%3F|%23).*~is', '', $path );
		return '' === $path ? '/' : $path;
	}

	/**
	 * Whether the database still answers. When the connection is lost, each query of $wpdb prints
	 * an error page and ends PHP, also in get_option(). So this must come before the first one.
	 * Only this method with false does not do that. A replacement of $wpdb can lack it.
	 */
	private static function has_database(): bool {
		$db = $GLOBALS['wpdb'] ?? null;
		return is_object( $db ) && ( ! method_exists( $db, 'check_connection' ) || $db->check_connection( false ) );
	}

	/**
	 * Whether the request asks for a page: not the login, the admin area, REST, XML-RPC or cron.
	 *
	 * @param string $path  Path of the request.
	 * @param array  $query Query of the request.
	 */
	private static function is_page( string $path, array $query ): bool {
		foreach ( self::NO_PAGE_CONSTANTS as $name ) {
			if ( defined( $name ) && constant( $name ) ) {
				return false;
			}
		}
		return ! isset( $query['rest_route'] ) && 1 !== preg_match( self::NOT_COUNTED, rawurldecode( $path ) );
	}

	/**
	 * The Content-Type of the answer. Without a header, PHP sends its default.
	 *
	 * @param string[] $headers headers_list().
	 */
	private static function content_type( array $headers ): string {
		foreach ( $headers as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				return substr( $header, 13 );
			}
		}
		return (string) ini_get( 'default_mimetype' );
	}

	/**
	 * Whether the address of the visitor is on the published list of the bot.
	 *
	 * @param string $bot    Bot id.
	 * @param array  $server The values of $_SERVER.
	 */
	private function is_confirmed( string $bot, array $server ): bool {
		if ( null === Catalog::BOTS[ $bot ]['list'] ) {
			return false; // The operator publishes no list, so do not read the lists.
		}
		return $this->lists->confirms( $bot, VisitorAddress::find( $server, $this->lists->cloudflare() ) );
	}

	/**
	 * Whether PHP ended the request with an error. Then the plugin on the hook has a bug. It did not refuse.
	 */
	private static function ended_by_fatal_error(): bool {
		$error = error_get_last();
		return null !== $error && 0 !== ( $error['type'] & self::FATAL_ERRORS );
	}

	/**
	 * The plugin that refused, or ''.
	 *
	 * @param int      $status  HTTP status.
	 * @param string   $path    Path of the request.
	 * @param string[] $early   Files that ran before WordPress.
	 * @param bool     $preview The request has preview_id and preview_nonce.
	 */
	private function blocked_by( int $status, string $path, array $early, bool $preview ): string {
		$stack   = (array) ( $GLOBALS['wp_current_filter'] ?? array() );
		$filters = (array) ( $GLOBALS['wp_filter'] ?? array() );
		$loading = self::loading_file();
		$name    = $this->culprit->find( $stack, $filters, $loading, $preview );

		$early_jetpack = 403 === $status && ! $stack && '' === $loading && self::is_early_jetpack( $path, $early );
		if ( ! $early_jetpack && ! in_array( $name, self::JETPACKS, true ) ) {
			return $name;
		}
		$active = self::active_jetpacks();
		if ( count( $active ) > 1 ) {
			return '';
		}
		return $early_jetpack ? (string) reset( $active ) : $name;
	}

	/**
	 * The file that WordPress loads now, or ''. WordPress unsets these globals when it has loaded
	 * the plugins. A plugin can leave a variable with the same name, so later they mean nothing.
	 */
	private static function loading_file(): string {
		if ( did_action( 'plugins_loaded' ) ) {
			return '';
		}
		foreach ( self::LOADING_GLOBALS as $name ) {
			if ( isset( $GLOBALS[ $name ] ) && is_string( $GLOBALS[ $name ] ) && '' !== $GLOBALS[ $name ] ) {
				return $GLOBALS[ $name ];
			}
		}
		return '';
	}

	/**
	 * Whether the early firewall of Jetpack can be the one that refused. To write its log, it loads
	 * wp-config.php and with it WordPress, and refuses after that. So WordPress has loaded
	 * (wp_loaded), but never read the request (parse_request). A normal visit goes through
	 * wp-load.php. This keeps out a theme that refuses. A PHP file that somebody calls
	 * directly does not read the request either.
	 *
	 * @param string   $path  Path of the request.
	 * @param string[] $early Files that ran before WordPress.
	 */
	private static function is_early_jetpack( string $path, array $early ): bool {
		return did_action( 'wp_loaded' )
			&& ! did_action( 'parse_request' )
			&& '.php' !== strtolower( substr( $path, -4 ) )
			&& array() !== preg_grep( self::JETPACK_FILE, $early )
			&& ! in_array( 'wp-load.php', array_map( 'basename', $early ), true );
	}

	/**
	 * Which of the two Jetpack plugins are active.
	 *
	 * @return string[] Plugin folders.
	 */
	private static function active_jetpacks(): array {
		$folders = array_map( 'dirname', array_filter( (array) get_option( 'active_plugins', array() ), 'is_string' ) );
		return array_values( array_intersect( self::JETPACKS, $folders ) );
	}
}
