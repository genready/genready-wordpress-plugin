<?php
/**
 * Finds the rules in .htaccess that can refuse an AI bot.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * A rule in .htaccess refuses a bot before WordPress starts, so the recorder never sees it. This class
 * reads the file when the owner opens the tab (never on a visit) and tests each user agent pattern
 * against the real user agent text of the 17 bots (Catalog::USER_AGENTS). It only reads: it never
 * writes the file.
 *
 * What it reports: a RewriteCond on the user agent, when the next RewriteRule refuses ([F], [G],
 * [R=4xx]), and SetEnvIf or BrowserMatch on the user agent, when a "Deny from env=" or a
 * "Require not env" for the variable is in the same file. The words on the screen say "can refuse",
 * because other conditions can apply (the path, the address). So a condition on another variable
 * (REQUEST_URI, REMOTE_ADDR...) does not count, and it does not hide the user agent condition
 * beside it.
 *
 * Which bots a rule can refuse: the conditions of a rule are groups. Conditions joined with [OR] are
 * one group, and the groups are joined with AND, as in Apache. A bot can be refused when each group
 * can be true for it. A positive pattern is true for the bots that it matches. A negated pattern
 * ("!Googlebot") is true for the others. So "allow Googlebot, block other bots" does not name
 * Googlebot. A condition that we cannot test counts as true, except a negated one: it counts as
 * false (a false alarm is worse than a missed rule), and incomplete() gives true.
 * A rule that lets bots pass (only conditions on the user agent, a pattern for every page, the
 * target "-", and [L] or [END]) takes those bots away from the rewrite rules after it. A SetEnvIf
 * that removes a variable ("!name") takes its bots away from the sets before it.
 * A rule with only negated user agent conditions, no other condition, a pattern for every page and a
 * refusal ("!Googlebot" and [F]) refuses all other bots: they are reported, with the line of each condition.
 * With another kind of condition beside it, or for a part of the pages, it is silent.
 * RewriteEngine is one setting of the whole file: the last line decides for all rewrite rules (Apache keeps
 * the rules and the last line wins). Only a line outside of a block, or in an IfModule for mod_rewrite, counts.
 * Rewrite rules in "<IfModule !mod_rewrite.c>" are not run, and are not reported.
 *
 * What it does not see (a missed rule is better than a false alarm for a cache plugin):
 * - a RewriteCond on %{ENV:name} that follows a SetEnvIf (the value of the variable would need a
 *   second test; the plugins that we know use "Deny from env" instead);
 * - "Require expr", "<If>" and "<RequireNone>" with a user agent test;
 * - a RewriteCond test that is not a regex (< > -f -d -eq -strmatch expr), a rule of another file (an Include, or the .htaccess of a sub folder), the main server
 *   configuration, and a firewall or a cache of the host.
 * - "=text" compares the whole text. No real user agent equals a short text, so it finds almost
 *   nothing, as Apache does.
 *
 * The lines are read by HtaccessReader and the patterns are tested by PatternMatcher (small backtrack
 * limit, no JIT, restored afterwards also when something throws). A file with 10,000 bad lines still
 * ends in a short time: after MAX_PATTERNS patterns or MAX_SECONDS the rest of the file is not
 * tested, what was found stays, and incomplete() gives true. The time limit covers the whole find():
 * the reader of the lines, the loop over the statements and the patterns. The loops keep their lists as
 * maps of at most 17 bots and never copy a list that grows, so the time grows with the size of the file only.
 */
class ServerRules {
	/** The largest file that we read. */
	const MAX_BYTES = 1048576;
	/** The text of a rule that we give back is cut at this length (and '...' is added). */
	const MAX_TEXT = 300;
	/** The two forms of the user agent in a RewriteCond (lower case). */
	const USER_AGENT_VARIABLES = array( '%{http_user_agent}', '%{http:user-agent}' );
	/**
	 * A RewriteRule pattern that matches every page: ".*", "^.*$", "(.*)", ".?" ("^" and "$" are tested apart).
	 * The home page has an empty path in .htaccess, so "." and ".+" do not match it. They cover all pages but
	 * one, which is close enough to say that a rule lets a bot pass (or refuses it), so they stay.
	 */
	const EVERY_PAGE = '/^\^?\(?\.[*+?]?\)?\$?$/';
	/** Flags of a rule that stop it from letting a bot pass: it redirects, chains or skips. */
	const NOT_PASSING_FLAGS = '/^(?:r|redirect|c|chain|s|skip)(?:=|$)/';

	/**
	 * The folder of WordPress, with a slash at the end.
	 *
	 * @var string
	 */
	private $abspath;
	/**
	 * Reads the lines.
	 *
	 * @var HtaccessReader
	 */
	private $reader;
	/**
	 * Tests the patterns, for the last find().
	 *
	 * @var PatternMatcher
	 */
	private $matcher;

	/**
	 * Constructor.
	 *
	 * @param string $abspath Folder of WordPress. Empty: ABSPATH.
	 */
	public function __construct( string $abspath = '' ) {
		$this->abspath = '' === $abspath ? ABSPATH : $abspath;
		$this->reader  = new HtaccessReader();
		$this->matcher = $this->new_matcher();
	}

	/**
	 * The tester of the patterns for one find(). Protected, so a test can give a short time.
	 *
	 * @return PatternMatcher
	 */
	protected function new_matcher(): PatternMatcher {
		return new PatternMatcher();
	}

	/**
	 * The .htaccess files of the WordPress folder and of the site root, each once.
	 * The root is another folder only when WordPress lives in its own folder (the address of the
	 * site is the address of WordPress minus a sub folder). get_home_path() lives in an admin file,
	 * so we compute the same from the two addresses and the folder. No other file is read.
	 *
	 * @return string[] Existing, readable files. A file that cannot be read is left out.
	 */
	public function files(): array {
		$files = array();
		$seen  = array();
		foreach ( array( $this->abspath, $this->site_root() ) as $folder ) {
			$file = rtrim( $folder, '/\\' ) . '/.htaccess';
			$real = is_file( $file ) && is_readable( $file ) ? realpath( $file ) : false;
			if ( false === $real || isset( $seen[ $real ] ) ) {
				continue;
			}
			$seen[ $real ] = true;
			$files[]       = $file;
		}
		return $files;
	}

	/**
	 * The text of a file.
	 *
	 * @param string $file Path from files().
	 * @return string The text, or '' when the file cannot be read or is larger than MAX_BYTES.
	 */
	public function read( string $file ): string {
		$size = is_file( $file ) && is_readable( $file ) ? filesize( $file ) : false;
		if ( false === $size || $size > self::MAX_BYTES ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- a local file; a failure gives false and is skipped.
		$text = @file_get_contents( $file, false, null, 0, self::MAX_BYTES + 1 );
		return is_string( $text ) && strlen( $text ) <= self::MAX_BYTES ? $text : '';
	}

	/**
	 * The rules that can refuse a bot.
	 *
	 * @param string $content Text of one .htaccess file.
	 * @return array[] Each: 'line' (the line of the condition or of the SetEnvIf), 'text' (that
	 *                 line, raw, cut at MAX_TEXT), 'bots' (ids in catalog order), 'by' (the name
	 *                 of the BEGIN marker around it, or ''). In the order of the lines.
	 */
	public function find( string $content ): array {
		$this->matcher = $this->new_matcher();
		if ( strlen( $content ) > self::MAX_BYTES ) {
			$this->matcher->mark_incomplete();
			return array();
		}
		$old = $this->matcher->set_limits();
		try {
			return $this->scan( $content );
		} finally {
			$this->matcher->restore_limits( $old );
		}
	}

	/**
	 * Whether the last find() could have missed rules: the file was too large, the limits of
	 * patterns and time stopped the test before the end, or a negated pattern could not be tested.
	 *
	 * @return bool
	 */
	public function incomplete(): bool {
		return $this->matcher->incomplete();
	}

	/**
	 * Whether the web server reads .htaccess. Nginx does not. Apache, LiteSpeed and OpenLiteSpeed do.
	 * With an unknown or empty text we show what the file says.
	 *
	 * @param string $software Text of SERVER_SOFTWARE.
	 * @return bool
	 */
	public function readable_by_server( string $software ): bool {
		return false === stripos( $software, 'nginx' );
	}

	/**
	 * Reads the statements and gives the findings. Protected, so a test can make it throw.
	 *
	 * @param string $content Text of the file.
	 * @return array[] As find().
	 */
	protected function scan( string $content ): array {
		$found      = array();
		$pending    = array();
		$passed     = array();
		$sets       = array();
		$refusals   = array();
		$statements = $this->reader->statements( $content, $this->matcher->deadline() );
		if ( $this->reader->stopped() ) {
			$this->matcher->mark_incomplete();
		}
		foreach ( $statements as $n => $s ) {
			if ( 0 === $n % HtaccessReader::CLOCK_EVERY && $this->matcher->out_of_time() ) {
				break;
			}
			if ( ! $s['rewrite'] && in_array( $s['name'], array( 'rewritecond', 'rewriterule' ), true ) ) {
				continue;
			}
			switch ( $s['name'] ) {
				case 'rewritecond':
					$pending[] = $this->condition( $s );
					break;
				case 'rewriterule':
					list( $new, $passed ) = $this->apply_rule( $s['args'], $pending, $passed );
					foreach ( $new as $finding ) {
						$found[] = $finding;
					}
					$pending = array();
					break;
				case 'deny':
				case 'require':
					foreach ( $this->refused_variables( $s ) as $name ) {
						$refusals[ $name ] = true;
					}
					break;
				case 'rewriteengine':
					break;
				default:
					$set = $this->variable_set( $s );
					if ( null !== $set ) {
						$sets[] = $set;
					}
			}
		}
		foreach ( $this->variable_findings( $sets, $refusals ) as $finding ) {
			$found[] = $finding;
		}
		usort(
			$found,
			function ( $a, $b ) {
				return $a['line'] <=> $b['line'];
			}
		);
		return $found;
	}

	// The rewrite rules.

	/**
	 * A RewriteCond.
	 *
	 * @param array $s A statement.
	 * @return array Line, by, text, kind ('ua' or 'other'), negated, pattern, nocase, or (joined with the next by [OR]).
	 */
	private function condition( array $s ): array {
		$args   = $s['args'];
		$flags  = $this->reader->flags( $args[2] ?? '' );
		$is_ua  = in_array( strtolower( $args[0] ?? '' ), self::USER_AGENT_VARIABLES, true ) && isset( $args[1] );
		$negate = $is_ua && '!' === substr( $args[1], 0, 1 );
		return array(
			'line'    => $s['line'],
			'by'      => $s['by'],
			'text'    => $s['text'],
			'kind'    => $is_ua ? 'ua' : 'other',
			'negated' => $negate,
			'pattern' => $is_ua ? substr( $args[1], $negate ? 1 : 0 ) : '',
			'nocase'  => (bool) array_intersect( $flags, array( 'nc', 'nocase' ) ),
			'or'      => (bool) array_intersect( $flags, array( 'or', 'ornext' ) ),
			'tested'  => null,
		);
	}

	/**
	 * What a RewriteRule does with the conditions before it.
	 *
	 * @param string[] $args    The words of the rule.
	 * @param array[]  $pending The conditions of the rule.
	 * @param string[] $passed  The bots that earlier rules let pass.
	 * @return array array( findings, passed bots )
	 */
	private function apply_rule( array $args, array $pending, array $passed ): array {
		if ( ! $pending || ! in_array( 'ua', array_column( $pending, 'kind' ), true ) ) {
			return array( array(), $passed );
		}
		$every_page = $this->matches_every_page( $args[0] ?? 'x' );
		if ( $this->rule_refuses( $args ) ) {
			return array( $this->refusals( $this->tested( $pending ), $passed, $every_page ), $passed );
		}
		if ( $every_page && $this->lets_pass( $args ) ) {
			$bots   = $this->rule_bots( $this->tested( $pending ), false );
			$passed = array_values( array_unique( array_merge( $passed, $bots ) ) );
		}
		return array( array(), $passed );
	}

	/**
	 * The findings of a rule that refuses: each positive user agent condition, with the bots that
	 * the whole rule can refuse and that no earlier rule lets pass. A rule for every page that has
	 * only negated user agent conditions refuses all other bots: each condition gets the finding.
	 *
	 * @param array[]  $pending    The conditions, tested.
	 * @param string[] $passed     The bots that earlier rules let pass.
	 * @param bool     $every_page Whether the rule is for every page.
	 * @return array[]
	 */
	private function refusals( array $pending, array $passed, bool $every_page ): array {
		$allowed = array_values( array_diff( $this->rule_bots( $pending, true ), $passed ) );
		$kinds   = array_column( $pending, 'kind' );
		$only    = $every_page && ! in_array( 'other', $kinds, true ) && ! in_array( false, array_column( $pending, 'negated' ), true );
		$found   = array();
		foreach ( $pending as $c ) {
			if ( $only ) {
				$found[] = $this->finding( $c, $allowed );
			} elseif ( ! $c['negated'] && 'ua' === $c['kind'] && null !== $c['tested'] ) {
				$found[] = $this->finding( $c, array_values( array_intersect( $c['tested'], $allowed ) ) );
			}
		}
		return array_values( array_filter( $found ) );
	}

	/**
	 * Adds the bots that each pattern of a user agent condition matches.
	 *
	 * @param array[] $pending The conditions.
	 * @return array[]
	 */
	private function tested( array $pending ): array {
		foreach ( $pending as $i => $c ) {
			if ( 'ua' === $c['kind'] ) {
				$pending[ $i ]['tested'] = $this->matcher->condition( $c['pattern'], $c['nocase'] );
			}
		}
		return $pending;
	}

	/**
	 * The bots for which every group of conditions can be true. Conditions joined with [OR] are one group.
	 * The group is a map (never more than 17 entries), so a file with many conditions takes linear time.
	 *
	 * @param array[] $pending The conditions, tested.
	 * @param bool    $lenient True: a condition that we cannot judge can be true (to find a refusal).
	 *                         False: it is not true (to find a pass).
	 * @return string[] Bot ids in catalog order.
	 */
	private function rule_bots( array $pending, bool $lenient ): array {
		$bots  = array_flip( array_keys( Catalog::USER_AGENTS ) );
		$group = array();
		$open  = false;
		foreach ( $pending as $c ) {
			foreach ( $this->condition_bots( $c, $lenient ) as $id ) {
				$group[ $id ] = true;
			}
			$open = $c['or'];
			if ( ! $open ) {
				$bots  = array_intersect_key( $bots, $group );
				$group = array();
			}
		}
		return array_keys( $open ? array_intersect_key( $bots, $group ) : $bots );
	}

	/**
	 * The bots for which one condition can be true.
	 *
	 * @param array $c       A tested condition.
	 * @param bool  $lenient See rule_bots().
	 * @return string[]
	 */
	private function condition_bots( array $c, bool $lenient ): array {
		$all    = array_keys( Catalog::USER_AGENTS );
		$tested = $c['tested'];
		if ( 'ua' === $c['kind'] && null !== $tested ) {
			return $c['negated'] ? array_diff( $all, $tested ) : $tested;
		}
		if ( $c['negated'] ) {
			$this->matcher->mark_incomplete();
			return array();
		}
		return $lenient ? $all : array();
	}

	/**
	 * Whether a RewriteRule answers with a refusal: [F], [G], or [R=4xx]. [R] and [R=3xx] redirect.
	 *
	 * @param string[] $args The words of the rule.
	 * @return bool
	 */
	private function rule_refuses( array $args ): bool {
		foreach ( $this->reader->flags( $args[2] ?? '' ) as $flag ) {
			if ( in_array( $flag, array( 'f', 'forbidden', 'g', 'gone' ), true ) || 1 === preg_match( '/^(?:r|redirect)\s*=\s*4\d\d$/', $flag ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a RewriteRule pattern matches every page.
	 *
	 * @param string $pattern The pattern.
	 * @return bool
	 */
	private function matches_every_page( string $pattern ): bool {
		return in_array( $pattern, array( '^', '$' ), true ) || 1 === preg_match( self::EVERY_PAGE, $pattern );
	}

	/**
	 * Whether a RewriteRule for every page lets the bots that its conditions name pass: the target "-",
	 * [L] or [END], and no redirect, chain or skip.
	 *
	 * @param string[] $args The words of the rule.
	 * @return bool
	 */
	private function lets_pass( array $args ): bool {
		if ( '-' !== ( $args[1] ?? '' ) ) {
			return false;
		}
		$flags = $this->reader->flags( $args[2] ?? '' );
		foreach ( $flags as $flag ) {
			if ( 1 === preg_match( self::NOT_PASSING_FLAGS, $flag ) ) {
				return false;
			}
		}
		return (bool) array_intersect( $flags, array( 'l', 'last', 'end' ) );
	}

	// The environment variables.

	/**
	 * The variables that a SetEnvIf or a BrowserMatch on the user agent sets or removes.
	 *
	 * @param array $s A statement.
	 * @return array|null The set, or null.
	 */
	private function variable_set( array $s ): ?array {
		$args   = $s['args'];
		$nocase = 'nocase' === substr( $s['name'], -6 );
		if ( 0 === strpos( $s['name'], 'browsermatch' ) ) {
			$pattern = $args[0] ?? '';
			$names   = array_slice( $args, 1 );
		} elseif ( 'user-agent' === strtolower( $args[0] ?? '' ) ) {
			$pattern = $args[1] ?? '';
			$names   = array_slice( $args, 2 );
		} else {
			return null;
		}
		$vars   = array();
		$unsets = array();
		foreach ( $names as $name ) {
			if ( '' === $name ) {
				continue;
			}
			$is_unset = '!' === $name[0];
			$base     = strtolower( explode( '=', $is_unset ? substr( $name, 1 ) : $name, 2 )[0] );
			if ( $is_unset ) {
				$unsets[] = $base;
			} else {
				$vars[] = $base;
			}
		}
		if ( ( ! $vars && ! $unsets ) || '' === $pattern ) {
			return null;
		}
		return array(
			'line'    => $s['line'],
			'by'      => $s['by'],
			'text'    => $s['text'],
			'pattern' => $pattern,
			'nocase'  => $nocase,
			'vars'    => $vars,
			'unsets'  => $unsets,
		);
	}

	/**
	 * The findings for the variables that the file refuses: the bots of the pattern, minus the bots
	 * that a later line removes from the variable. A removal that we cannot test takes all bots away.
	 * One pass from the end of the file: for each variable we keep the bots that later lines removed
	 * (a map of at most 17 bots). A variable that nothing refuses costs nothing.
	 *
	 * @param array[] $sets     Results of variable_set(), in the order of the file.
	 * @param array   $refusals The variables that the file refuses (names as keys).
	 * @return array[]
	 */
	private function variable_findings( array $sets, array $refusals ): array {
		$found   = array();
		$removed = array();
		for ( $i = count( $sets ) - 1; $i >= 0; $i-- ) {
			$set  = $sets[ $i ];
			$live = array_values(
				array_filter(
					$set['vars'],
					function ( $name ) use ( $refusals ) {
						return isset( $refusals[ $name ] );
					}
				)
			);
			$bots = $live ? $this->matcher->regex( $set['pattern'], $set['nocase'] ) : null;
			if ( $bots ) {
				$found[] = $this->finding( $set, $this->not_removed( $bots, $live, $removed ) );
			}
			$this->remove_variables( $set, $refusals, $removed );
		}
		return array_values( array_filter( $found ) );
	}

	/**
	 * The bots that stay for at least one of the variables.
	 *
	 * @param string[] $bots    Bot ids.
	 * @param string[] $live    Variables that the file refuses.
	 * @param array    $removed Variable => map of bot ids that later lines removed.
	 * @return string[]
	 */
	private function not_removed( array $bots, array $live, array $removed ): array {
		$stay = array();
		foreach ( $bots as $id ) {
			foreach ( $live as $name ) {
				if ( ! isset( $removed[ $name ][ $id ] ) ) {
					$stay[] = $id;
					break;
				}
			}
		}
		return $stay;
	}

	/**
	 * Notes the bots that a line removes from the variables that the file refuses.
	 *
	 * @param array $set      A result of variable_set().
	 * @param array $refusals The variables that the file refuses (names as keys).
	 * @param array $removed  Variable => map of bot ids, changed.
	 */
	private function remove_variables( array $set, array $refusals, array &$removed ): void {
		$names = array_filter(
			$set['unsets'],
			function ( $name ) use ( $refusals ) {
				return isset( $refusals[ $name ] );
			}
		);
		if ( ! $names ) {
			return;
		}
		$gone = $this->matcher->regex( $set['pattern'], $set['nocase'] );
		if ( null === $gone ) {
			$this->matcher->mark_incomplete();
			$gone = array_keys( Catalog::USER_AGENTS );
		}
		foreach ( $names as $name ) {
			$removed[ $name ] = array_fill_keys( $gone, true ) + ( $removed[ $name ] ?? array() );
		}
	}

	/**
	 * The variables that "Deny from env=name" or "Require not env name" refuse (lower case: Apache
	 * does not tell the case of a name apart). "env=!name" refuses when the variable is missing: skipped.
	 *
	 * @param array $s A statement.
	 * @return string[]
	 */
	private function refused_variables( array $s ): array {
		$args = $s['args'];
		$out  = array();
		if ( 'deny' === $s['name'] && 'from' === strtolower( $args[0] ?? '' ) ) {
			foreach ( $args as $arg ) {
				if ( 0 === stripos( $arg, 'env=' ) && '!' !== substr( $arg, 4, 1 ) && strlen( $arg ) > 4 ) {
					$out[] = strtolower( substr( $arg, 4 ) );
				}
			}
		}
		if ( 'require' === $s['name'] && 'not' === strtolower( $args[0] ?? '' ) && 'env' === strtolower( $args[1] ?? '' ) ) {
			$out = array_map( 'strtolower', array_slice( $args, 2 ) );
		}
		return $out;
	}

	/**
	 * One finding, or an empty array when no bot is left.
	 *
	 * @param array    $source A condition or a set.
	 * @param string[] $bots   Bot ids.
	 * @return array
	 */
	private function finding( array $source, array $bots ): array {
		if ( ! $bots ) {
			return array();
		}
		return array(
			'line' => $source['line'],
			'text' => $this->reader->cut( $source['text'], self::MAX_TEXT ),
			'bots' => $bots,
			'by'   => $source['by'],
		);
	}

	// The folders.

	/**
	 * The site root: the folder of WordPress minus the sub folder that the address of WordPress
	 * has more than the address of the site. WordPress in its own folder is the only case that
	 * has another root. In every other case, and when the two do not fit, it is the folder of WordPress.
	 *
	 * @return string Folder, or the folder of WordPress.
	 */
	private function site_root(): string {
		$home = $this->url_path( get_option( 'home' ) );
		$site = $this->url_path( get_option( 'siteurl' ) );
		if ( '' === $site || 0 !== strpos( $site, $home . '/' ) ) {
			return $this->abspath;
		}
		$sub  = substr( $site, strlen( $home ) );
		$base = rtrim( str_replace( '\\', '/', $this->abspath ), '/' );
		if ( false !== strpos( $sub, '..' ) || substr( $base, -strlen( $sub ) ) !== $sub ) {
			return $this->abspath;
		}
		return substr( $base, 0, -strlen( $sub ) );
	}

	/**
	 * The path of an address, without a slash at the end.
	 *
	 * @param mixed $url The value of an option.
	 * @return string
	 */
	private function url_path( $url ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- only the path is needed, and wp_parse_url() is not needed for that.
		$path = is_string( $url ) ? parse_url( $url, PHP_URL_PATH ) : null;
		return is_string( $path ) ? rtrim( $path, '/' ) : '';
	}
}
