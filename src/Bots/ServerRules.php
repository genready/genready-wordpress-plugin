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
 * refusal ("!Googlebot" and [F]) refuses all other bots: they are reported in one finding, with the line of the
 * first condition.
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
 * - the .htaccess of a folder above the site. When the address of the site has a path (example.com/blog),
 *   Apache applies that file too. It can belong to another site, so we do not read it: is_in_folder() is true
 *   then, and RuleList says that the look was not complete;
 * - "=text" compares the whole text. No real user agent equals a short text, so it finds almost
 *   nothing, as Apache does.
 *
 * The lines are read by HtaccessReader and the patterns are tested by PatternMatcher (no JIT, and a small backtrack
 * limit, restored afterwards also when something throws). A file with 10,000 bad lines still
 * ends in a short time: after MAX_PATTERNS patterns or MAX_SECONDS the rest of the file is not
 * tested, what was found stays, and incomplete() gives true. The time limit covers the whole find():
 * the reader of the lines, the loop over the statements and the patterns. The loops keep their lists as
 * masks of at most 17 bots and never copy a list that grows, so the time grows with the size of the file only.
 *
 * Memory: the text is read line by line (never split into an array), the statements are never kept in a list,
 * and only what can matter is kept: the conditions of one rule (conditions on other variables that follow each
 * other count as one), the lines that set or remove a variable that the file refuses (at most MAX_SETS), and at
 * most MAX_FINDINGS findings. More findings: the first ones in the order of the lines, and incomplete() gives true.
 * When the time ends, the first pass (refusals and RewriteEngine) gives no finding if it did not reach the end; the
 * rule pass keeps the findings of the rules before the stop, but gives no variable finding (a later line can remove
 * the variable; the same when MAX_SETS drops lines). The text of a line is read again, for the findings only. A list of tens of thousands of "Deny from address"
 * lines needs under 1 MB on top of the text; the worst hostile file needs about 7 MB.
 */
class ServerRules {
	/** The largest file that we read. */
	const MAX_BYTES = 1048576;
	/** The text of a rule that we give back is cut at this length (and '...' is added). */
	const MAX_TEXT = 300;
	/** The most findings that we give. More: the first ones in the order of the lines, and incomplete() gives true. */
	const MAX_FINDINGS = 50;
	/** The most lines that set or remove a refused variable that we keep. More: no variable finding, and incomplete(). */
	const MAX_SETS = 10000;
	/** Places in the list of a condition (a list uses less memory than a map). */
	const C_LINE    = 0;
	const C_BY      = 1;
	const C_UA      = 2;
	const C_NEGATED = 3;
	const C_PATTERN = 4;
	const C_NOCASE  = 5;
	const C_OR      = 6;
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
	 * Whether the site lives in a folder of its address, so that a file above it can hold rules too.
	 */
	public function is_in_folder(): bool {
		return '' !== $this->url_path( get_option( 'home' ) );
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
	 * The file is read in streams: first all lines that refuse by a variable (this pass also reads
	 * every RewriteEngine line, so the engine is known before the first rule is tested), then the
	 * rules (the statements are never kept in a list), then the text of the few lines that are named in
	 * the findings. Sets of bots are integers (masks). So the memory does not grow with the size of the file.
	 *
	 * When the time ends, a finding must not rest on a line that was not read:
	 * - the first pass stopped: the engine and the refusals are not known, so no finding;
	 * - the rule pass stopped: the findings of the rules before the stop stay (a later line cannot change
	 *   them), but no variable finding (a later line can remove the variable).
	 *
	 * @param string $content Text of the file.
	 * @return array[] As find().
	 */
	protected function scan( string $content ): array {
		$refusals = $this->refused_names( $content );
		if ( $this->reader->stopped() ) {
			$this->matcher->mark_incomplete();
			return array();
		}
		$found   = array();
		$pending = array();
		$passed  = 0;
		$sets    = array();
		$full    = false;
		$cut     = false;
		$names   = $this->reader->engine_on() ? HtaccessReader::RULES : HtaccessReader::VARIABLES;
		foreach ( $this->reader->statements( $content, $this->matcher->deadline(), $names ) as $n => $s ) {
			if ( 0 === $n % HtaccessReader::CLOCK_EVERY && $this->matcher->out_of_time() ) {
				$cut = true;
				break;
			}
			if ( 'rewritecond' === $s['name'] ) {
				$pending = $this->add_condition( $pending, $this->condition( $s ) );
			} elseif ( 'rewriterule' === $s['name'] ) {
				list( $new, $passed ) = $this->apply_rule( $s['args'], $pending, $passed, self::MAX_FINDINGS + 1 - count( $found ) );
				$found                = array_merge( $found, $new );
				$pending              = array();
			} else {
				$set  = $this->variable_set( $s, $refusals );
				$full = $full || ( null !== $set && count( $sets ) >= self::MAX_SETS );
				if ( null !== $set && ! $full ) {
					$sets[] = $set;
				}
			}
		}
		$cut = $cut || $this->reader->stopped();
		if ( $cut || $full ) {
			// A line that we did not read, or dropped, can remove a variable: no variable finding.
			$this->matcher->mark_incomplete();
			$sets = array();
		}
		return $this->finish( $content, array_merge( $found, $this->variable_findings( $sets ) ) );
	}

	/**
	 * The variables that the file refuses ("Deny from env=", "Require not env"), as keys.
	 *
	 * @param string $content Text of the file.
	 * @return array
	 */
	private function refused_names( string $content ): array {
		$names = array();
		foreach ( $this->reader->statements( $content, $this->matcher->deadline(), HtaccessReader::REFUSALS ) as $s ) {
			foreach ( $this->refused_variables( $s ) as $name ) {
				$names[ $name ] = true;
			}
		}
		return $names;
	}

	/**
	 * Adds a condition. Conditions on other variables that follow each other are one condition for
	 * our test (a group of them is true, or false, as one), so a list of thousands of addresses
	 * takes one place.
	 *
	 * @param array[] $pending The conditions of the rule so far.
	 * @param array   $c       The new condition.
	 * @return array[]
	 */
	private function add_condition( array $pending, array $c ): array {
		$last = count( $pending ) - 1;
		if ( $last >= 0 && ! $c[ self::C_UA ] && ! $pending[ $last ][ self::C_UA ] && ( $pending[ $last ][ self::C_OR ] || ! $c[ self::C_OR ] ) ) {
			$pending[ $last ][ self::C_OR ] = $c[ self::C_OR ];
			return $pending;
		}
		$pending[] = $c;
		return $pending;
	}

	/**
	 * The result: the first MAX_FINDINGS findings in the order of the lines, with the text of their lines.
	 *
	 * @param string  $content  Text of the file.
	 * @param array[] $findings Each: array( line, by, mask of bots ).
	 * @return array[] As find().
	 */
	private function finish( string $content, array $findings ): array {
		usort(
			$findings,
			function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);
		if ( count( $findings ) > self::MAX_FINDINGS ) {
			$this->matcher->mark_incomplete();
			$findings = array_slice( $findings, 0, self::MAX_FINDINGS );
		}
		$texts = $this->reader->texts( $content, array_column( $findings, 0 ) );
		$out   = array();
		foreach ( $findings as $f ) {
			$out[] = array(
				'line' => $f[0],
				'text' => $this->reader->cut( $texts[ $f[0] ] ?? '', self::MAX_TEXT ),
				'bots' => PatternMatcher::ids( $f[2] ),
				'by'   => $f[1],
			);
		}
		return $out;
	}

	// The rewrite rules.

	/**
	 * A RewriteCond.
	 *
	 * @param array $s A statement.
	 * @return array A list, see the constants C_*. A condition on another variable has nothing but the flags.
	 */
	private function condition( array $s ): array {
		$args  = $s['args'];
		$flags = $this->reader->flags( $args[2] ?? '' );
		$or    = (bool) array_intersect( $flags, array( 'or', 'ornext' ) );
		$is_ua = in_array( strtolower( $args[0] ?? '' ), self::USER_AGENT_VARIABLES, true ) && isset( $args[1] );
		if ( ! $is_ua ) {
			return array( 0, '', false, false, '', false, $or );
		}
		$negate = '!' === substr( $args[1], 0, 1 );
		return array(
			$s['line'],
			$s['by'],
			true,
			$negate,
			substr( $args[1], $negate ? 1 : 0 ),
			(bool) array_intersect( $flags, array( 'nc', 'nocase' ) ),
			$or,
		);
	}

	/**
	 * What a RewriteRule does with the conditions before it.
	 *
	 * @param string[] $args    The words of the rule.
	 * @param array[]  $pending The conditions of the rule.
	 * @param int      $passed  Mask of the bots that earlier rules let pass.
	 * @param int      $room    How many findings we still want (the most that this call gives).
	 * @return array array( findings, mask of passed bots )
	 */
	private function apply_rule( array $args, array $pending, int $passed, int $room ): array {
		if ( ! in_array( true, array_column( $pending, self::C_UA ), true ) ) {
			return array( array(), $passed );
		}
		$every_page = $this->matches_every_page( $args[0] ?? 'x' );
		if ( $this->rule_refuses( $args ) ) {
			return array( $room > 0 ? $this->refusals( $pending, $this->tested( $pending ), $passed, $every_page, $room ) : array(), $passed );
		}
		if ( $every_page && $this->lets_pass( $args ) ) {
			$passed |= $this->rule_bots( $pending, $this->tested( $pending ), false );
		}
		return array( array(), $passed );
	}

	/**
	 * The findings of a rule that refuses: each positive user agent condition, with the bots that
	 * the whole rule can refuse and that no earlier rule lets pass. A rule for every page that has
	 * only negated user agent conditions refuses all other bots: one finding, with the line of the
	 * first condition.
	 *
	 * @param array[] $pending    The conditions.
	 * @param array   $tested     Results of tested().
	 * @param int     $passed     Mask of the bots that earlier rules let pass.
	 * @param bool    $every_page Whether the rule is for every page.
	 * @param int     $room       The most findings to give.
	 * @return array[] Each: array( line, by, mask ).
	 */
	private function refusals( array $pending, array $tested, int $passed, bool $every_page, int $room ): array {
		$allowed = $this->rule_bots( $pending, $tested, true ) & ~$passed;
		if ( 0 === $allowed ) {
			return array();
		}
		$only = $every_page;
		foreach ( $pending as $c ) {
			$only = $only && $c[ self::C_UA ] && $c[ self::C_NEGATED ];
		}
		if ( $only ) {
			return array( $this->finding( $pending[0], $allowed ) );
		}
		$found = array();
		foreach ( $pending as $i => $c ) {
			if ( $c[ self::C_UA ] && ! $c[ self::C_NEGATED ] && null !== $tested[ $i ] && $tested[ $i ] & $allowed ) {
				$found[] = $this->finding( $c, $tested[ $i ] & $allowed );
				if ( count( $found ) >= $room ) {
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * The bots that the pattern of each user agent condition matches.
	 *
	 * @param array[] $pending The conditions.
	 * @return array Same keys: a mask, or null when the condition is on another variable or cannot be tested.
	 */
	private function tested( array $pending ): array {
		$tested = array();
		foreach ( $pending as $i => $c ) {
			$tested[ $i ] = $c[ self::C_UA ] ? $this->matcher->condition( $c[ self::C_PATTERN ], $c[ self::C_NOCASE ] ) : null;
		}
		return $tested;
	}

	/**
	 * The bots for which every group of conditions can be true. Conditions joined with [OR] are one
	 * group. A group is a mask, so a file with many conditions takes linear time and no memory.
	 *
	 * @param array[] $pending The conditions.
	 * @param array   $tested  Results of tested().
	 * @param bool    $lenient True: a condition that we cannot judge can be true (to find a refusal).
	 *                         False: it is not true (to find a pass).
	 * @return int Mask of bots.
	 */
	private function rule_bots( array $pending, array $tested, bool $lenient ): int {
		$bots  = PatternMatcher::all();
		$group = 0;
		$open  = false;
		foreach ( $pending as $i => $c ) {
			$group |= $this->condition_bots( $c, $tested[ $i ], $lenient );
			$open   = $c[ self::C_OR ];
			if ( ! $open ) {
				$bots &= $group;
				$group = 0;
			}
		}
		return $open ? $bots & $group : $bots;
	}

	/**
	 * The bots for which one condition can be true.
	 *
	 * @param array    $c       A condition.
	 * @param int|null $tested  Its result in tested().
	 * @param bool     $lenient See rule_bots().
	 * @return int Mask of bots.
	 */
	private function condition_bots( array $c, ?int $tested, bool $lenient ): int {
		if ( $c[ self::C_UA ] && null !== $tested ) {
			return $c[ self::C_NEGATED ] ? PatternMatcher::all() & ~$tested : $tested;
		}
		if ( $c[ self::C_NEGATED ] ) {
			$this->matcher->mark_incomplete();
			return 0;
		}
		return $lenient ? PatternMatcher::all() : 0;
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
	 * A SetEnvIf or a BrowserMatch on the user agent, when it sets or removes a variable that the file
	 * refuses. Other lines cannot matter and are not kept.
	 *
	 * @param array $s        A statement.
	 * @param array $refusals The variables that the file refuses (names as keys).
	 * @return array|null array( line, by, pattern, nocase, variables that it sets, variables that it removes ) or null.
	 *                    The variables are names joined by a blank (a name has no blank).
	 */
	private function variable_set( array $s, array $refusals ): ?array {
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
			$is_unset = '' !== $name && '!' === $name[0];
			$base     = strtolower( explode( '=', $is_unset ? substr( $name, 1 ) : $name, 2 )[0] );
			if ( isset( $refusals[ $base ] ) ) {
				if ( $is_unset ) {
					$unsets[] = $base;
				} else {
					$vars[] = $base;
				}
			}
		}
		if ( ( ! $vars && ! $unsets ) || '' === $pattern ) {
			return null;
		}
		return array( $s['line'], $s['by'], $pattern, $nocase, implode( ' ', $vars ), implode( ' ', $unsets ) );
	}

	/**
	 * The findings for the variables that the file refuses: the bots of the pattern, minus the bots
	 * that a later line removes from the variable. A removal that we cannot test takes all bots away.
	 * One pass from the end of the file: for each variable we keep the bots that later lines removed
	 * (a mask). Only lines that set or remove a refused variable are in the list.
	 *
	 * @param array[] $sets Results of variable_set(), in the order of the file.
	 * @return array[] Each: array( line, by, mask ).
	 */
	private function variable_findings( array $sets ): array {
		$found   = array();
		$removed = array();
		for ( $i = count( $sets ) - 1; $i >= 0; $i-- ) {
			list( $line, $by, $pattern, $nocase, $vars, $unsets ) = $sets[ $i ];
			$bots = '' === $vars ? null : $this->matcher->regex( $pattern, $nocase );
			if ( $bots ) {
				$stay = 0;
				foreach ( explode( ' ', $vars ) as $name ) {
					$stay |= $bots & ~( $removed[ $name ] ?? 0 );
				}
				if ( $stay ) {
					$found[] = array( $line, $by, $stay );
				}
			}
			if ( '' !== $unsets ) {
				$gone = $this->matcher->regex( $pattern, $nocase );
				if ( null === $gone ) {
					$this->matcher->mark_incomplete();
					$gone = PatternMatcher::all();
				}
				foreach ( explode( ' ', $unsets ) as $name ) {
					$removed[ $name ] = ( $removed[ $name ] ?? 0 ) | $gone;
				}
			}
		}
		return $found;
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
	 * A finding before its text is read.
	 *
	 * @param array $source A condition.
	 * @param int   $bots   Mask of bots.
	 * @return array array( line, by, mask )
	 */
	private function finding( array $source, int $bots ): array {
		return array( $source[ self::C_LINE ], $source[ self::C_BY ], $bots );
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
