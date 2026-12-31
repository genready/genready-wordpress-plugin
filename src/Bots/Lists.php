<?php
/**
 * The published address lists of the AI bots.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

use GenReady\Api\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Two copies of the lists exist: the file that the release ships (data/bot-lists.json)
 * and the newest one that refresh() stored in an option. The copy with the newer date
 * answers. Nothing is read before the first question, and then once for each instance,
 * so a visitor who is no bot causes no read. A missing or broken copy confirms nothing.
 * Only the ranges that IpRanges::valid() accepts are used. A download or a stored copy with
 * one range that is wider than IpRanges::MIN_DOWNLOAD_LENGTH is refused as a whole, so the
 * last good copy stays: a list without one of its ranges would call a real bot unconfirmed,
 * and a wide range is more likely a mistake than a new network. If an operator does publish
 * such a range one day, the lists stay as they are until an update of the plugin raises the limit.
 * No address of a visitor is stored: the lists hold the published ranges of the operators only.
 */
class Lists {
	const OPTION = 'genready_bot_lists';

	/** Biggest list file in bytes, the shipped one and a download. */
	const MAX_BYTES = 200000;

	/**
	 * Path of the shipped file.
	 *
	 * @var string
	 */
	private $file;

	/**
	 * The copy that answers (date, lists, cloudflare). Null until the first question.
	 *
	 * @var array|null
	 */
	private $data = null;

	/**
	 * Index of all lists for lists_of(). Null until the first lists_of(): confirms(), which the
	 * recorder calls on a visit, never builds it.
	 *
	 * @var array|null
	 */
	private $index = null;

	/**
	 * Set the file. Nothing is read here.
	 *
	 * @param string $file Path of the shipped list file. Default: data/bot-lists.json of the plugin.
	 */
	public function __construct( string $file = '' ) {
		$this->file = '' === $file ? dirname( __DIR__, 2 ) . '/data/bot-lists.json' : $file;
	}

	/**
	 * Whether the address is on the published list of the bot. A bot without a list
	 * (the operator publishes none) and an unknown bot are never confirmed.
	 *
	 * @param string $bot Bot id of Catalog::BOTS.
	 * @param string $ip  Address of the visitor.
	 */
	public function confirms( string $bot, string $ip ): bool {
		$list = Catalog::BOTS[ $bot ]['list'] ?? null;
		if ( null === $list ) {
			return false;
		}
		return IpRanges::contains( $this->data()['lists'][ $list ] ?? array(), $ip );
	}

	/**
	 * All lists that hold the address. It can be more than one: OpenAI publishes a part of the ranges of
	 * GPTBot for OAI-SearchBot too, and an address then proves neither of the two. The answer of the first call
	 * needs an index of all prefixes (built once, about as long as one scan). Each next call is a few hash look-ups.
	 *
	 * @param string $ip Address.
	 * @return string[] List ids in the order of Catalog::BOTS. Empty when no list holds it.
	 */
	public function lists_of( string $ip ): array {
		if ( null === $this->index ) {
			$this->index = IpIndex::build( $this->data()['lists'] );
		}
		return IpIndex::find( $this->index, $ip );
	}

	/**
	 * The published ranges of Cloudflare.
	 *
	 * @return string[] Prefixes. Empty when no copy is good.
	 */
	public function cloudflare(): array {
		return $this->data()['cloudflare'];
	}

	/**
	 * Download the newest lists and store them. A bad answer keeps the lists that exist.
	 * The request sends no address of the site: the user agent is our own. It follows no redirect,
	 * and needs HTTPS on a live site.
	 *
	 * @param callable|null $may_store Asked after the download: false stores nothing. Null: always store.
	 * @return bool True when a copy was stored.
	 */
	public function refresh( ?callable $may_store = null ): bool {
		if ( ! Client::is_allowed_base( $this->api_base() ) ) {
			return false;
		}
		$response = wp_remote_get(
			$this->api_base() . '/api/bot-lists.json',
			array(
				'user-agent'          => 'GenReady-WordPress/' . GENREADY_VERSION,
				'limit_response_size' => self::MAX_BYTES + 1,
				'timeout'             => 10,
				'redirection'         => 0,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || strlen( $body ) > self::MAX_BYTES ) {
			return false;
		}
		$copy = self::clean( json_decode( $body, true ) );
		if ( null === $copy || ( null !== $may_store && ! $may_store() ) ) {
			return false;
		}
		update_option( self::OPTION, $copy, false );
		$this->data  = null;
		$this->index = null;
		return true;
	}

	/**
	 * The GenReady address. A method, so tests can use another one.
	 */
	protected function api_base(): string {
		return GENREADY_API_BASE;
	}

	/**
	 * The copy that answers: the newer of the stored and the shipped one.
	 * The stored copy needs a newer date, so the same day gives the shipped one.
	 *
	 * @return array date, lists and cloudflare.
	 */
	private function data(): array {
		if ( null === $this->data ) {
			$shipped    = $this->shipped();
			$stored     = self::clean( get_option( self::OPTION, false ) );
			$this->data = $stored && ( ! $shipped || strcmp( $stored['date'], $shipped['date'] ) > 0 ) ? $stored : $shipped;
			if ( ! $this->data ) {
				$this->data = array(
					'date'       => '',
					'lists'      => array(),
					'cloudflare' => array(),
				);
			}
		}
		return $this->data;
	}

	/**
	 * The shipped file, or null when it is missing, too big or broken.
	 */
	private function shipped(): ?array {
		if ( ! is_file( $this->file ) || ! is_readable( $this->file ) || filesize( $this->file ) > self::MAX_BYTES ) {
			return null;
		}
		$text = file_get_contents( $this->file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		return false === $text ? null : self::clean( json_decode( $text, true ), false );
	}

	/**
	 * Check a list file, a download or a stored copy, and keep the good part of it.
	 * It holds only the lists of the bots of Catalog::BOTS and only valid prefixes.
	 *
	 * @param mixed $data   Decoded JSON.
	 * @param bool  $filter False for the shipped file: it is tested before a release, and
	 *                      contains() skips a bad prefix anyway, so the check of every prefix
	 *                      (most of the time of a first question) is left out. A date after
	 *                      tomorrow (UTC) is refused only when this is true: the shipped file
	 *                      must not depend on the clock of the server.
	 * @return array|null date, lists and cloudflare, or null: no format 1, no date,
	 *                    or a list or the Cloudflare ranges missing, without a valid prefix
	 *                    or (not for the shipped file) with one that is too wide.
	 */
	private static function clean( $data, bool $filter = true ): ?array {
		if ( ! is_array( $data ) || 1 !== ( $data['format'] ?? null ) || ! is_string( $data['date'] ?? null )
			|| 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $data['date'] ) || ! is_array( $data['lists'] ?? null ) ) {
			return null;
		}
		if ( $filter && strcmp( $data['date'], gmdate( 'Y-m-d', time() + 86400 ) ) > 0 ) {
			return null; // A date after tomorrow (UTC) would win over every later release.
		}
		$lists = array();
		foreach ( array_unique( array_filter( array_column( Catalog::BOTS, 'list' ) ) ) as $id ) {
			$lists[ $id ] = self::prefixes( $data['lists'][ $id ] ?? null, $filter );
			if ( ! $lists[ $id ] ) {
				return null;
			}
		}
		$cloudflare = self::prefixes( $data['cloudflare'] ?? null, $filter );
		if ( ! $cloudflare ) {
			return null;
		}
		return array(
			'format'     => 1,
			'date'       => $data['date'],
			'lists'      => $lists,
			'cloudflare' => $cloudflare,
		);
	}

	/**
	 * The valid prefixes of a list, trimmed and without doubles.
	 *
	 * @param mixed $values List from JSON.
	 * @param bool  $filter False: keep the list as it is, when it holds strings.
	 * @return string[] Empty when one prefix is too wide, see the comment of the class.
	 */
	private static function prefixes( $values, bool $filter = true ): array {
		if ( ! is_array( $values ) ) {
			return array();
		}
		if ( ! $filter ) {
			return array_values( array_filter( $values, 'is_string' ) );
		}
		$kept = array();
		foreach ( $values as $value ) {
			if ( IpRanges::is_too_wide( $value ) ) {
				return array();
			}
			if ( IpRanges::valid( $value ) ) {
				$kept[ trim( $value ) ] = true;
			}
		}
		return array_map( 'strval', array_keys( $kept ) );
	}
}
