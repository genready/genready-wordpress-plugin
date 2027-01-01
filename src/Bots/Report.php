<?php
/**
 * The data of the tab "AI bots".
 *
 * @package GenReady
 */

namespace GenReady\Bots;

use GenReady\Bots\Logs\AllInOneSecurity;
use GenReady\Bots\Logs\Wordfence;
use GenReady\Compat\Caches;

defined( 'ABSPATH' ) || exit;

/**
 * Joins the counts, the rules in .htaccess, the firewalls that run before WordPress and two logs. It
 * gives data and no sentences: the view writes the words. All texts are plain and must be escaped.
 * No IP address and no full path is in the result.
 *
 * Each part runs alone. When one throws, its data is empty and its name is in 'failed', because an
 * empty list also means "nothing found". The names: check, counts, early,
 * wordfence_log, aios_log, lines, visitors, rules and caches.
 *
 * The rules, the early firewalls and the logs also run while the check is off. The window is the last
 * 7 days with today, in UTC, because VisitStore writes UTC days. The logs start at the same second.
 * The list of visitors has a longer window, see VisitList.
 */
class Report {
	const DAYS       = 7;
	const MAX_PAGES  = 5;
	const WORDFENCE  = 'wordfence';
	const AIOS       = 'all-in-one-wp-security-and-firewall';
	const DAY_LENGTH = 86400;

	/** Most rules that the screen names for the address of a proxy. */
	const MAX_RULES = 3;

	/** Rule of All-In-One Security that tests each visitor with the name Googlebot by its address. */
	const FAKE_GOOGLEBOTS = 'Block fake Googlebots';

	/**
	 * A program in front on the same server. For these two addresses, All-In-One Security asks a service for the
	 * public address of the server and logs that one, which we cannot tell from an unknown visitor.
	 */
	const LOOPBACK      = array( '127.0.0.1', '::1' );
	const KIND_LOOPBACK = 'loopback';

	/**
	 * A site with this memory limit or less often loses counts. start.php records nothing when less than
	 * 12 MB are free. 40 MB is what WordPress itself takes when nobody sets a limit. It leaves 28 MB for WordPress,
	 * the theme and all plugins, and a shop or a page builder needs more. With 64 MB they can use 52 MB.
	 */
	const LOW_MEMORY = 41943040;

	/**
	 * The switch.
	 *
	 * @var Check
	 */
	private $check;
	/**
	 * Table of the counts.
	 *
	 * @var VisitStore
	 */
	private $store;
	/**
	 * Rules in .htaccess.
	 *
	 * @var ServerRules
	 */
	private $rules;
	/**
	 * Firewalls that run before WordPress.
	 *
	 * @var EarlyFirewall
	 */
	private $firewall;
	/**
	 * Log of Wordfence.
	 *
	 * @var Wordfence
	 */
	private $wordfence;
	/**
	 * Log of All In One Security.
	 *
	 * @var AllInOneSecurity
	 */
	private $aios;
	/**
	 * Page caches.
	 *
	 * @var Caches
	 */
	private $caches;
	/**
	 * Values of the site, see the constructor.
	 *
	 * @var array
	 */
	private $site;
	/**
	 * Names of plugins.
	 *
	 * @var PluginNames
	 */
	private $names;
	/**
	 * The parts that failed.
	 *
	 * @var string[]
	 */
	private $failed = array();

	/**
	 * Set the parts. Nothing is read here.
	 *
	 * @param Check            $check     The switch.
	 * @param VisitStore       $store     Table of the counts.
	 * @param ServerRules      $rules     Rules in .htaccess.
	 * @param EarlyFirewall    $firewall  Firewalls that run before WordPress.
	 * @param Wordfence        $wordfence Log of Wordfence.
	 * @param AllInOneSecurity $aios      Log of All In One Security.
	 * @param Caches           $caches    Page caches.
	 * @param array            $site      included (get_included_files()), abspath, plugins_dir, software (SERVER_SOFTWARE),
	 *                                    memory (limit of a normal visit in bytes, -1 for none, 0 for not known) and
	 *                                    loopback (whether this request comes from the server itself, default false).
	 */
	public function __construct( Check $check, VisitStore $store, ServerRules $rules, EarlyFirewall $firewall, Wordfence $wordfence, AllInOneSecurity $aios, Caches $caches, array $site ) {
		$this->check     = $check;
		$this->store     = $store;
		$this->rules     = $rules;
		$this->firewall  = $firewall;
		$this->wordfence = $wordfence;
		$this->aios      = $aios;
		$this->caches    = $caches;
		$this->site      = $site;
		$this->names     = new PluginNames();
	}

	/**
	 * The report of this site.
	 */
	public static function create(): Report {
		$lists = new Lists();
		$site  = array(
			'included'    => get_included_files(),
			'abspath'     => ABSPATH,
			'plugins_dir' => WP_PLUGIN_DIR,
			'software'    => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'memory'      => self::memory_of_a_visit(),
			'loopback'    => isset( $_SERVER['REMOTE_ADDR'] ) && in_array( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ), self::LOOPBACK, true ),
		);
		return new self( Check::create(), new VisitStore(), new ServerRules(), new EarlyFirewall(), new Wordfence( $lists ), new AllInOneSecurity( $lists ), new Caches(), $site );
	}

	/**
	 * The data of the screen.
	 *
	 * A line (refused, training, on_purpose) has these keys:
	 * - key: bot id, or 'list:' and the list ids (see Tally::bots_of()) for a line that can mean more bots;
	 *   ':later' at the end for the answer 503.
	 * - label, names (bot ids, the words that block lists use), and could_be: the labels of the bots of a line that
	 *   can mean more bots, else empty. shared: true when these bots are on different lists.
	 * - chosen: the bots of could_be that the owner blocks on purpose (ids). undo: whether the owner made that
	 *   choice for this line.
	 * - refused, and from_log: how many of them only a log knows. A log can hold requests that are
	 *   no page visits, such as the login page.
	 * - total: all visits of the bot. read: the visits that got a page, so 0 means that the bot got none.
	 *   Both are null when we do not know them.
	 * - status: the most frequent one, or null. later: true for 503.
	 * - by: slug, name and rule of each cause, most refusals first. All are '' for a cause that we could not name.
	 * - last_at (Unix time) and pages (only in refused).
	 *
	 * @param int $now Unix time.
	 * @return array available, on, mode ('early' or 'late'), problem (Check::problem()), counted_since (Unix
	 *               time: start of the first day that has a count when it is inside the window, else 0), visits
	 *               (confirmed visits that WordPress saw), refused, training, on_purpose, clear, unread, none, no_list (labels, see
	 *               Tally::without_line(); all empty when the check does not count), unsure (labels, see
	 *               Tally::unsure()), server_errors (see Tally::server_errors()), rules,
	 *               rules_readable and rules_incomplete (see RuleList), early (EarlyFirewall::find() with name, log_read, log_since (0: the
	 *               log covers the window), log_empty and learning), proxy (see with_proxy()), caches, unconfirmed,
	 *               low_memory, visitors (VisitList::build(), or null without counts) and failed.
	 */
	public function data( int $now ): array {
		$data = self::nothing();
		if ( ! Check::available() ) {
			return $data;
		}
		$this->failed      = array();
		$data['available'] = true;
		$data              = array_merge( $data, $this->part( 'check', array( $this, 'check_state' ), array() ) );
		$start             = ( intdiv( $now, self::DAY_LENGTH ) - self::DAYS + 1 ) * self::DAY_LENGTH;
		$totals            = $data['on'] && 'no_table' !== $data['problem'] ? $this->totals( $now, $start ) : null;
		$first             = null !== $totals ? $this->store->first_day() : null;
		$tally             = new Tally( $totals ?? array() );

		$data['counted_since'] = self::inside( (string) $first, $start );

		$data['early'] = $this->part( 'early', array( $this, 'early' ), array() );
		$this->join_log(
			'wordfence_log',
			function ( array $data, Tally $tally ) use ( $start ) {
				return $this->join_wordfence( $data, $tally, $start );
			},
			$data,
			$tally
		);
		$this->join_log(
			'aios_log',
			function ( array $data, Tally $tally ) use ( $start ) {
				return $this->join_aios( $data, $tally, $start );
			},
			$data,
			$tally
		);
		$data['visits']      = $tally->visits();
		$data['unconfirmed'] = $tally->unconfirmed();
		$data                = $this->part(
			'lines',
			function () use ( $data, $tally, $first, $start ) {
				return $this->add_lines( $data, $tally, $first, $start );
			},
			$data
		);
		if ( null !== $totals ) {
			$data['visitors'] = $this->part(
				'visitors',
				function () use ( $data, $first, $now ) {
					return $this->visitors( $data, (string) $first, $now );
				},
				null
			);
		}
		$data               = array_merge( $data, $this->part( 'rules', array( new RuleList( $this->rules, $this->site['abspath'], $this->site['software'] ), 'data' ), array() ) );
		$data['caches']     = $this->part( 'caches', array( $this->caches, 'detected' ), array() );
		$data['low_memory'] = $this->site['memory'] > 0 && $this->site['memory'] <= self::LOW_MEMORY;
		$data['failed']     = $this->failed;
		return $data;
	}

	/**
	 * The result without a finding.
	 */
	private static function nothing(): array {
		return array(
			'available'        => false,
			'on'               => false,
			'mode'             => 'late',
			'problem'          => '',
			'counted_since'    => 0,
			'visits'           => 0,
			'refused'          => array(),
			'training'         => array(),
			'on_purpose'       => array(),
			'clear'            => array(),
			'unread'           => array(),
			'none'             => array(),
			'no_list'          => array(),
			'unsure'           => array(),
			'server_errors'    => array(),
			'rules'            => array(),
			'rules_readable'   => true,
			'rules_incomplete' => false,
			'early'            => array(),
			'proxy'            => array(),
			'caches'           => array(),
			'unconfirmed'      => 0,
			'low_memory'       => false,
			'visitors'         => null,
			'failed'           => array(),
		);
	}

	/**
	 * Run one part. An error in it costs only this part.
	 *
	 * @param string   $name     Name for 'failed'.
	 * @param callable $work     The part.
	 * @param mixed    $fallback Result when it throws.
	 * @return mixed
	 */
	private function part( string $name, callable $work, $fallback ) {
		try {
			return $work();
		} catch ( \Throwable $e ) {
			$this->failed[] = $name;
			return $fallback;
		}
	}

	/**
	 * The state of the switch.
	 */
	private function check_state(): array {
		return array(
			'on'      => $this->check->is_on(),
			'mode'    => $this->check->mode(),
			'problem' => $this->check->problem(),
		);
	}

	/**
	 * The counts of the window. Old rows are deleted first.
	 *
	 * @param int $now   Unix time.
	 * @param int $start Start of the window.
	 * @return array[]|null Null when they cannot be read.
	 */
	private function totals( int $now, int $start ): ?array {
		return $this->part(
			'counts',
			function () use ( $now, $start ) {
				$this->store->delete_old( $now );
				$rows = $this->store->totals( gmdate( 'Y-m-d', $start ) );
				if ( null === $rows ) {
					throw new \RuntimeException( 'The counts cannot be read.' );
				}
				return $rows;
			},
			null
		);
	}

	/**
	 * The firewalls that ran before WordPress, still without their logs.
	 *
	 * @return array[]
	 * @throws \RuntimeException When the list of files does not show the start of WordPress.
	 */
	private function early(): array {
		$found = $this->firewall->find( $this->site['included'], $this->site['abspath'], $this->site['plugins_dir'] );
		if ( null === $found ) {
			throw new \RuntimeException( 'wp-settings.php is not in the list.' );
		}
		$tools = array();
		foreach ( $found as $tool ) {
			$tools[] = array(
				'slug'      => $tool['slug'],
				'file'      => $tool['file'],
				'name'      => $this->names->name( $tool['slug'] ),
				'log_read'  => false,
				'log_since' => 0,
				'log_empty' => false,
				'learning'  => false,
			);
		}
		return $tools;
	}

	/**
	 * Read the log of a plugin and join it with the counts. When something throws, nothing of this log
	 * stays in the result: a half join would give false numbers.
	 *
	 * @param string   $name  Name for 'failed'.
	 * @param callable $join  Gets the data and a copy of the tally, and gives the data back.
	 * @param array    $data  Data of the screen, changed.
	 * @param Tally    $tally Counts, replaced by the copy.
	 */
	private function join_log( string $name, callable $join, array &$data, Tally &$tally ): void {
		$copy   = clone $tally;
		$joined = $this->part(
			$name,
			function () use ( $join, $data, $copy ) {
				return $join( $data, $copy );
			},
			null
		);
		if ( null !== $joined ) {
			$data  = $joined;
			$tally = $copy;
		}
	}

	/**
	 * Join the log of Wordfence. Only when it runs early: else the recorder sees all its refusals.
	 *
	 * @param array $data  Data of the screen.
	 * @param Tally $tally Counts, changed.
	 * @param int   $start Start of the window.
	 */
	private function join_wordfence( array $data, Tally $tally, int $start ): array {
		$place = array_search( self::WORDFENCE, array_column( $data['early'], 'slug' ), true );
		if ( false === $place ) {
			return $data;
		}
		// In learning mode Wordfence logs no early refusal, so its log would show too few.
		if ( $this->wordfence->learning() ) {
			$data['early'][ $place ]['learning'] = true;
			return $data;
		}
		$log = $this->wordfence->read( $start );
		if ( null === $log ) {
			return $data; // The key log_read stays false.
		}
		$tally->join_wordfence( self::WORDFENCE, $log['rows'] );
		$data['early'][ $place ] = self::with_log( $data['early'][ $place ], $log, $start );
		$data['proxy']           = $this->with_proxy( $data['proxy'], self::WORDFENCE, $log['proxy'], false );
		return $data;
	}

	/**
	 * Join the log of All In One Security: when it runs early, or when a counted refusal names it.
	 *
	 * @param array $data  Data of the screen.
	 * @param Tally $tally Counts, changed.
	 * @param int   $start Start of the window.
	 * @throws \RuntimeException When the log cannot be read and no early firewall can say so.
	 */
	private function join_aios( array $data, Tally $tally, int $start ): array {
		$place    = array_search( self::AIOS, array_column( $data['early'], 'slug' ), true );
		$is_early = false !== $place;
		if ( ! $is_early && ! $tally->names( self::AIOS ) ) {
			return $data;
		}
		$log = $this->aios->read( $start );
		if ( null === $log ) {
			if ( ! $is_early ) {
				throw new \RuntimeException( 'The log cannot be read.' );
			}
			return $data; // The key log_read stays false.
		}
		$tally->join_aios( self::AIOS, $log['rows'], $log['oldest'], $is_early );
		if ( $is_early ) {
			$data['early'][ $place ] = self::with_log( $data['early'][ $place ], $log, $start );
		}
		$proxies = $log['proxy'];
		if ( $is_early && ! empty( $this->site['loopback'] ) && ! $proxies && ! $log['rows'] && $log['oldest'] > 0 && self::aios_uses_remote_addr() ) {
			$proxies[] = array(
				'kind'    => self::KIND_LOOPBACK,
				'count'   => 0,
				'last_at' => 0,
				'rules'   => array(),
			);
		}
		$data['proxy'] = $this->with_proxy( $data['proxy'], self::AIOS, $proxies, ! $is_early );
		return $data;
	}

	/**
	 * Whether All-In-One Security takes the address of the visitor from REMOTE_ADDR. It keeps the number of its
	 * choice as a text: '0' is REMOTE_ADDR, and it uses that one too when the choice is empty or missing. With another
	 * choice, a program in front on the same server hides nothing.
	 *
	 * @return bool False also when the option has another shape: then we cannot prove it.
	 */
	private static function aios_uses_remote_addr(): bool {
		$settings = get_option( 'aio_wp_security_configs' );
		return is_array( $settings ) && in_array( $settings['aiowps_ip_retrieve_method'] ?? '', array( '0', 0, '' ), true );
	}

	/**
	 * Say in an early firewall what its log can tell.
	 *
	 * @param array $tool  Early firewall.
	 * @param array $log   Result of the reader.
	 * @param int   $start Start of the window.
	 */
	private static function with_log( array $tool, array $log, int $start ): array {
		return array_merge(
			$tool,
			array(
				'log_read'  => true,
				'log_since' => $log['oldest'] > $start ? $log['oldest'] : 0,
				'log_empty' => 0 === $log['oldest'],
			)
		);
	}

	/**
	 * Add the refusals that a log saw with the address of a proxy.
	 *
	 * @param array[] $found   The rows until now.
	 * @param string  $slug    Plugin folder.
	 * @param array[] $proxies The proxies of the log, see Logs\Log::read(), or one with KIND_LOOPBACK.
	 * @param bool    $counted Whether the recorder counts these refusals too, with the right address.
	 * @return array[] slug, name, kind (Log::CLOUDFLARE, Log::SERVER or KIND_LOOPBACK), count, last_at, rules (names or
	 *                 reasons, most refusals first, at most MAX_RULES), googlebots (refusals of the rule FAKE_GOOGLEBOTS) and
	 *                 counted.
	 */
	private function with_proxy( array $found, string $slug, array $proxies, bool $counted ): array {
		foreach ( $proxies as $proxy ) {
			$found[] = array(
				'slug'       => $slug,
				'name'       => $this->names->name( $slug ),
				'kind'       => $proxy['kind'],
				'count'      => $proxy['count'],
				'last_at'    => $proxy['last_at'],
				'rules'      => array_map( 'strval', array_slice( array_keys( $proxy['rules'] ), 0, self::MAX_RULES ) ),
				'googlebots' => self::AIOS === $slug ? ( $proxy['rules'][ self::FAKE_GOOGLEBOTS ] ?? 0 ) : 0,
				'counted'    => $counted,
			);
		}
		return $found;
	}

	/**
	 * Add the lines and the bots without one.
	 *
	 * @param array       $data  Data of the screen.
	 * @param Tally       $tally Counts and logs.
	 * @param string|null $first First day that has a count ('' for none). Null when the counts were not read.
	 * @param int         $start Start of the window.
	 */
	private function add_lines( array $data, Tally $tally, ?string $first, int $start ): array {
		$day     = gmdate( 'Y-m-d', $start );
		$counted = null !== $first;
		// Without an entry of a log, visits and refusals are of the same days.
		$covers  = $counted && ( ! $tally->has_logged() || ( '' !== $first && $first <= $day ) );
		$purpose = get_option( Check::PURPOSE, array() );
		$purpose = is_array( $purpose ) ? array_filter( $purpose, 'is_string' ) : array();
		foreach ( $tally->lines( $counted, $covers ) as $line ) {
			foreach ( $line['by'] as $i => $cause ) {
				$line['by'][ $i ] = array(
					'slug' => $cause['slug'],
					'name' => $this->names->name( $cause['slug'] ),
					'rule' => $cause['rule'],
				);
			}
			$line['undo']   = in_array( $line['key'], $purpose, true );
			$line['chosen'] = $line['could_be'] ? array_values( array_intersect( $line['names'], $purpose ) ) : array();
			// One blocked bot of two is no answer: the log cannot say that it was not the other one.
			$is_on_purpose = $line['undo'] || ( $line['could_be'] && $line['chosen'] === $line['names'] );
			$group         = Labels::only_training( $line['names'] ) ? 'training' : 'refused';
			$group         = $is_on_purpose ? 'on_purpose' : $group;

			$line['pages']    = 'refused' === $group && $counted ? $this->pages( $line, $day ) : array();
			$data[ $group ][] = $line;
		}
		$data['unsure']        = $tally->unsure();
		$data['server_errors'] = $tally->server_errors();
		// A check that does not count now must not call a bot clear.
		return $counted && '' === $data['problem'] ? array_merge( $data, $tally->without_line() ) : $data;
	}

	/**
	 * The bots that visited the site. A refusal that only a log knows is in no count of ours, but the list must not
	 * say that this bot never came.
	 *
	 * @param array  $data  Data of the screen, with its lines.
	 * @param string $first First day that has a count, or ''.
	 * @param int    $now   Unix time.
	 * @throws \RuntimeException When the counts cannot be read.
	 */
	private function visitors( array $data, string $first, int $now ): array {
		$rows = $this->store->days( gmdate( 'Y-m-d', VisitList::start( $now ) ) );
		if ( null === $rows ) {
			throw new \RuntimeException( 'The days cannot be read.' );
		}
		$logged = array();
		$maybe  = array();
		foreach ( array_merge( $data['refused'], $data['training'], $data['on_purpose'] ) as $line ) {
			if ( $line['from_log'] > 0 && $line['could_be'] ) {
				$maybe = array_merge( $maybe, $line['names'] );
			} elseif ( $line['from_log'] > 0 ) {
				$logged = array_merge( $logged, $line['names'] );
			}
		}
		return VisitList::build( $rows, $first, $now, $logged, $maybe );
	}

	/**
	 * The start of a day when it is inside the window.
	 *
	 * @param string $day   Y-m-d in UTC, or ''.
	 * @param int    $start Start of the window.
	 * @return int Unix time, or 0.
	 */
	private static function inside( string $day, int $start ): int {
		$time = '' === $day ? 0 : (int) strtotime( $day . ' 00:00:00 UTC' );
		return $time >= $start ? $time : 0;
	}

	/**
	 * The pages of a line. No query when the store cannot have one: it keeps no page of Google and
	 * Bing, none for a 503, and nothing of a refusal that only a log knows.
	 *
	 * @param array  $line Line.
	 * @param string $day  First day.
	 * @return string[]
	 */
	private function pages( array $line, string $day ): array {
		if ( $line['later'] || $line['refused'] === $line['from_log'] || 'engines' === Catalog::BOTS[ $line['names'][0] ]['group'] ) {
			return array();
		}
		return $this->store->refused_pages( $line['names'][0], $day, self::MAX_PAGES );
	}

	/**
	 * The memory limit of a normal visit in bytes. WordPress raises the limit in the admin area, so
	 * ini_get() would give another one here. Site Health keeps the value from before that.
	 *
	 * @return int -1 for no limit, 0 when we do not know it.
	 */
	private static function memory_of_a_visit(): int {
		$limit = class_exists( 'WP_Site_Health', false ) ? \WP_Site_Health::get_instance()->php_memory_limit : '';
		return is_string( $limit ) ? wp_convert_hr_to_bytes( $limit ) : 0;
	}
}
