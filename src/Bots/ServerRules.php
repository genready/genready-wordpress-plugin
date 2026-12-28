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
 * because other conditions can apply (the path, the address, a condition that is joined with AND).
 * So a condition on another variable (REQUEST_URI, REMOTE_ADDR...) does not count, and it does not
 * hide the user agent condition beside it.
 *
 * What it does not see (a missed rule is better than a false alarm for a cache plugin):
 * - a RewriteCond on %{ENV:name} that follows a SetEnvIf (the value of the variable would need a
 *   second test; the plugins that we know use "Deny from env" instead);
 * - "Require expr", "<If>" and "<RequireNone>" with a user agent test;
 * - a pattern with "!" in front, a RewriteCond test that is not a regex (< > -f -d -eq -strmatch
 *   expr), a rule of another file (an Include, or the .htaccess of a sub folder), the main server
 *   configuration, and a firewall or a cache of the host.
 * - "=text" compares the whole text. No real user agent equals a short text, so it finds almost
 *   nothing, as Apache does.
 *
 * Apache patterns are PCRE. Each pattern runs with a small backtrack limit and without the JIT (the
 * JIT does not stop every slow pattern), both restored afterwards also when something throws. A
 * file with 10,000 bad lines still ends in a short time: after MAX_PATTERNS patterns or MAX_SECONDS
 * the rest of the file is not tested, what was found stays, and incomplete() gives true.
 */
class ServerRules {
	/** The largest file that we read. */
	const MAX_BYTES = 1048576;
	/** Apache refuses a longer line (and the page of the site gives a 500), so we skip it. */
	const MAX_LINE = 8192;
	/** The text of a rule that we give back is cut at this length (and '...' is added). */
	const MAX_TEXT = 300;
	/** The most patterns that we test in one file. */
	const MAX_PATTERNS = 10000;
	/** The most time that one file may take. */
	const MAX_SECONDS = 1.5;
	/** The backtrack limit for the test of one pattern. */
	const BACKTRACK_LIMIT = 10000;
	/** The most words that we read from a line. */
	const MAX_WORDS = 16;
	/** Characters that can stand around a pattern. The first that is not in the pattern is the delimiter. */
	const DELIMITERS = '~#%!@;,`\'"&=:_/|';
	/** The directives that we read. */
	const DIRECTIVES = array( 'rewritecond', 'rewriterule', 'setenvif', 'setenvifnocase', 'browsermatch', 'browsermatchnocase', 'deny', 'require' );
	/** The two forms of the user agent in a RewriteCond (lower case). */
	const USER_AGENT_VARIABLES = array( '%{http_user_agent}', '%{http:user-agent}' );
	/** A RewriteCond test that is no regex: a comparison, a file test or an expression. */
	const NOT_A_REGEX = '/^(?:[<>]|-[a-zA-Z]$|-(?:eq|ne|lt|le|gt|ge|strmatch|strcmatch|fnmatch|ipmatch)(?:\s|$)|expr(?:\s|$))/';
	/** The text after a plugin name in a marker that is not part of the name. */
	const MARKER_NOTE = '/\s+-\s+Do not modify or remove this line$/';

	/**
	 * The folder of WordPress, with a slash at the end.
	 *
	 * @var string
	 */
	private $abspath;
	/**
	 * Whether the last find() stopped before the end or did not read the file.
	 *
	 * @var bool
	 */
	private $incomplete = false;
	/**
	 * The patterns that the last find() tested.
	 *
	 * @var int
	 */
	private $tested = 0;
	/**
	 * Start time of the last find().
	 *
	 * @var float
	 */
	private $started = 0.0;

	/**
	 * Constructor.
	 *
	 * @param string $abspath Folder of WordPress. Empty: ABSPATH.
	 */
	public function __construct( string $abspath = '' ) {
		$this->abspath = '' === $abspath ? ABSPATH : $abspath;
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
		$this->incomplete = false;
		$this->tested     = 0;
		$this->started    = microtime( true );
		if ( strlen( $content ) > self::MAX_BYTES ) {
			$this->incomplete = true;
			return array();
		}
		$old = $this->set_pcre_limits();
		try {
			return $this->scan( $content );
		} finally {
			$this->restore_pcre_limits( $old );
		}
	}

	/**
	 * Whether the last find() could have missed rules: the file was too large, or the limits
	 * of patterns and time stopped the test before the end.
	 *
	 * @return bool
	 */
	public function incomplete(): bool {
		return $this->incomplete;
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
	 * Reads the lines and gives the findings. Protected, so a test can make it throw.
	 *
	 * @param string $content Text of the file.
	 * @return array[] As find().
	 */
	protected function scan( string $content ): array {
		$found     = array();
		$pending   = array();
		$sets      = array();
		$refusals  = array();
		$statements = $this->statements( $content );
		foreach ( $statements as $s ) {
			switch ( $s['name'] ) {
				case 'rewritecond':
					$condition = $this->condition( $s );
					if ( null !== $condition ) {
						$pending[] = $condition;
					}
					break;
				case 'rewriterule':
					if ( $pending && $this->rule_refuses( $s['args'] ) ) {
						foreach ( $pending as $condition ) {
							$found[] = $this->finding( $condition, $this->condition_bots( $condition['pattern'], $condition['nocase'] ) );
						}
					}
					$pending = array();
					break;
				case 'deny':
				case 'require':
					$refusals = array_merge( $refusals, $this->refused_variables( $s ) );
					break;
				default:
					$set = $this->variable_set( $s );
					if ( null !== $set ) {
						$sets[] = $set;
					}
			}
		}
		foreach ( $sets as $set ) {
			if ( array_intersect( $set['vars'], $refusals ) ) {
				$found[] = $this->finding( $set, $this->regex_bots( $set['pattern'], $set['nocase'] ) );
			}
		}
		$found = array_values( array_filter( $found ) );
		usort(
			$found,
			function ( $a, $b ) {
				return $a['line'] <=> $b['line'];
			}
		);
		return $found;
	}

	// The lines.

	/**
	 * The lines that matter, with markers and continuations resolved.
	 *
	 * @param string $content Text of the file.
	 * @return array[] Each: line, by, name (lower case), args (words), text.
	 */
	private function statements( string $content ): array {
		$out   = array();
		$stack = array();
		foreach ( $this->logical_lines( $content ) as $entry ) {
			list( $number, $text ) = $entry;
			$text                  = trim( $text, " \t" );
			if ( '#' === substr( $text, 0, 1 ) ) {
				$stack = $this->marker( $text, $stack );
				continue;
			}
			$parts = preg_split( '/[ \t]+/', $text, 2 );
			$name  = strtolower( (string) $parts[0] );
			if ( strlen( $text ) > self::MAX_LINE || ! in_array( $name, self::DIRECTIVES, true ) ) {
				continue;
			}
			$out[] = array(
				'line' => $number,
				'by'   => $stack ? end( $stack ) : '',
				'name' => $name,
				'args' => $this->words( $parts[1] ?? '' ),
				'text' => $text,
			);
		}
		return $out;
	}

	/**
	 * Joins the lines that end in a backslash, as Apache does. The next line loses its leading blanks.
	 *
	 * @param string $content Text of the file.
	 * @return array[] Each: number of the first line, text.
	 */
	private function logical_lines( string $content ): array {
		$lines = explode( "\n", $content );
		$count = count( $lines );
		$out   = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$number = $i + 1;
			$parts  = array( rtrim( $lines[ $i ], "\r" ) );
			while ( $i + 1 < $count && $this->continues( end( $parts ) ) ) {
				$parts[ count( $parts ) - 1 ] = substr( end( $parts ), 0, -1 );
				$parts[]                      = ltrim( rtrim( $lines[ ++$i ], "\r" ), " \t" );
			}
			$out[] = array( $number, implode( '', $parts ) );
		}
		return $out;
	}

	/**
	 * A line goes on when it ends in one backslash that is no part of a pair.
	 *
	 * @param string $line A line.
	 * @return bool
	 */
	private function continues( string $line ): bool {
		$length = strlen( $line );
		return $length >= 2 && '\\' === $line[ $length - 1 ] && '\\' !== $line[ $length - 2 ];
	}

	/**
	 * Follows "# BEGIN name" and "# END name".
	 *
	 * @param string   $comment A comment line.
	 * @param string[] $stack   The names that are open.
	 * @return string[] The names that are open now.
	 */
	private function marker( string $comment, array $stack ): array {
		if ( 1 !== preg_match( '/^#\s*(BEGIN|END)\s+(.+)$/', $comment, $m ) ) {
			return $stack;
		}
		$name = $this->cut( trim( (string) preg_replace( self::MARKER_NOTE, '', trim( $m[2] ) ) ), 100 );
		if ( 'BEGIN' === $m[1] ) {
			$stack[] = $name;
			return $stack;
		}
		$at = array_search( $name, array_reverse( $stack, true ), true );
		return false === $at ? $stack : array_slice( $stack, 0, (int) $at );
	}

	/**
	 * The words of a line, with the quotes of Apache: a word in " or ' can hold blanks, and a
	 * backslash before the quote gives the quote. Outside of quotes a backslash and the next
	 * character stay in the word, so "\ " does not end it. Other backslash pairs stay as they are
	 * (PCRE reads them).
	 *
	 * @param string $text The text after the directive.
	 * @return string[]
	 */
	private function words( string $text ): array {
		$words  = array();
		$length = strlen( $text );
		$i      = 0;
		$count  = 0;
		while ( $i < $length && $count < self::MAX_WORDS ) {
			if ( ' ' === $text[ $i ] || "\t" === $text[ $i ] ) {
				++$i;
				continue;
			}
			$quote = $text[ $i ];
			if ( '"' === $quote || "'" === $quote ) {
				++$i;
				$words[] = $this->quoted_word( $text, $i, $quote );
			} else {
				$words[] = $this->plain_word( $text, $i );
			}
			++$count;
		}
		return $words;
	}

	/**
	 * A word in quotes. $i starts after the opening quote and ends after the closing one.
	 *
	 * @param string $text  The text.
	 * @param int    $i     Position, changed.
	 * @param string $quote The quote character.
	 * @return string
	 */
	private function quoted_word( string $text, int &$i, string $quote ): string {
		$length = strlen( $text );
		$word   = '';
		while ( $i < $length && $text[ $i ] !== $quote ) {
			if ( '\\' === $text[ $i ] && $i + 1 < $length ) {
				$word .= $text[ $i + 1 ] === $quote ? $quote : '\\' . $text[ $i + 1 ];
				$i    += 2;
				continue;
			}
			$word .= $text[ $i++ ];
		}
		++$i;
		return $word;
	}

	/**
	 * A word without quotes. $i ends at the blank after it.
	 *
	 * @param string $text The text.
	 * @param int    $i    Position, changed.
	 * @return string
	 */
	private function plain_word( string $text, int &$i ): string {
		$length = strlen( $text );
		$word   = '';
		while ( $i < $length && ' ' !== $text[ $i ] && "\t" !== $text[ $i ] ) {
			if ( '\\' === $text[ $i ] && $i + 1 < $length ) {
				$word .= $text[ $i ] . $text[ $i + 1 ];
				$i    += 2;
				continue;
			}
			$word .= $text[ $i++ ];
		}
		return $word;
	}

	// The rewrite rules.

	/**
	 * A RewriteCond on the user agent that is not negated.
	 *
	 * @param array $s A statement.
	 * @return array|null Pending condition, or null.
	 */
	private function condition( array $s ): ?array {
		$args = $s['args'];
		if ( count( $args ) < 2 || ! in_array( strtolower( $args[0] ), self::USER_AGENT_VARIABLES, true ) || '!' === substr( $args[1], 0, 1 ) ) {
			return null;
		}
		return array(
			'line'    => $s['line'],
			'by'      => $s['by'],
			'text'    => $s['text'],
			'pattern' => $args[1],
			'nocase'  => in_array( 'nc', $this->flags( $args[2] ?? '' ), true ) || in_array( 'nocase', $this->flags( $args[2] ?? '' ), true ),
		);
	}

	/**
	 * The flags of a rule or a condition: the last word, in [ ], lower case.
	 *
	 * @param string $word The word.
	 * @return string[] For example 'f', 'l', 'r=404'.
	 */
	private function flags( string $word ): array {
		if ( 1 !== preg_match( '/^\[(.*)\]$/s', $word, $m ) ) {
			return array();
		}
		return array_map( 'trim', explode( ',', strtolower( $m[1] ) ) );
	}

	/**
	 * Whether a RewriteRule answers with a refusal: [F], [G], or [R=4xx]. [R] and [R=3xx] redirect.
	 *
	 * @param string[] $args The words of the rule.
	 * @return bool
	 */
	private function rule_refuses( array $args ): bool {
		foreach ( $this->flags( $args[2] ?? '' ) as $flag ) {
			if ( in_array( $flag, array( 'f', 'forbidden', 'g', 'gone' ), true ) ) {
				return true;
			}
			if ( 1 === preg_match( '/^(?:r|redirect)\s*=\s*(4\d\d)$/', $flag ) ) {
				return true;
			}
		}
		return false;
	}

	// The environment variables.

	/**
	 * The variables that a SetEnvIf or a BrowserMatch on the user agent sets.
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
		$vars = array();
		foreach ( $names as $name ) {
			if ( '' !== $name && '!' !== $name[0] ) {
				$vars[] = strtolower( explode( '=', $name, 2 )[0] );
			}
		}
		if ( ! $vars || '' === $pattern ) {
			return null;
		}
		return array(
			'line'    => $s['line'],
			'by'      => $s['by'],
			'text'    => $s['text'],
			'pattern' => $pattern,
			'nocase'  => $nocase,
			'vars'    => $vars,
		);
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

	// The patterns.

	/**
	 * One finding, or an empty array when no bot matches.
	 *
	 * @param array    $source A pending condition or a set.
	 * @param string[] $bots   Bot ids.
	 * @return array
	 */
	private function finding( array $source, array $bots ): array {
		if ( ! $bots ) {
			return array();
		}
		return array(
			'line' => $source['line'],
			'text' => $this->cut( $source['text'], self::MAX_TEXT ),
			'bots' => $bots,
			'by'   => $source['by'],
		);
	}

	/**
	 * The bots that a RewriteCond pattern matches.
	 *
	 * @param string $pattern The pattern.
	 * @param bool   $nocase  With [NC].
	 * @return string[] Bot ids in catalog order.
	 */
	private function condition_bots( string $pattern, bool $nocase ): array {
		if ( '=' === substr( $pattern, 0, 1 ) ) {
			$text = substr( $pattern, 1 );
			return $this->bots_where(
				function ( $user_agent ) use ( $text, $nocase ) {
					return ( $nocase ? 0 === strcasecmp( $user_agent, $text ) : $user_agent === $text ) ? 1 : 0;
				}
			);
		}
		return 1 === preg_match( self::NOT_A_REGEX, $pattern ) ? array() : $this->regex_bots( $pattern, $nocase );
	}

	/**
	 * The bots that a regular expression of Apache matches. A pattern that PCRE cannot compile or
	 * cannot finish within the limits gives no bot.
	 *
	 * @param string $pattern The pattern, without delimiters.
	 * @param bool   $nocase  Without regard to case.
	 * @return string[] Bot ids in catalog order.
	 */
	private function regex_bots( string $pattern, bool $nocase ): array {
		$delimiter = $this->delimiter( $pattern );
		if ( '' === $pattern || '' === $delimiter ) {
			return array();
		}
		$regex = $delimiter . $pattern . $delimiter . ( $nocase ? 'i' : '' );
		return $this->bots_where(
			function ( $user_agent ) use ( $regex ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a pattern that does not compile gives false, and is skipped.
				return @preg_match( $regex, $user_agent );
			}
		);
	}

	/**
	 * The first delimiter that is not in the pattern.
	 *
	 * @param string $pattern The pattern.
	 * @return string The character, or '' when none fits (or the pattern holds a NUL byte).
	 */
	private function delimiter( string $pattern ): string {
		if ( false !== strpos( $pattern, "\0" ) ) {
			return '';
		}
		foreach ( str_split( self::DELIMITERS ) as $char ) {
			if ( false === strpos( $pattern, $char ) ) {
				return $char;
			}
		}
		return '';
	}

	/**
	 * The bots whose user agent text a test accepts. A test that gives false (an error of PCRE)
	 * stops the pattern: no bot. The limits of patterns and time are checked here.
	 *
	 * @param callable $test Gets the user agent text. Gives 1 or 0, or false for an error.
	 * @return string[]
	 */
	private function bots_where( callable $test ): array {
		if ( $this->tested >= self::MAX_PATTERNS || microtime( true ) - $this->started > self::MAX_SECONDS ) {
			$this->incomplete = true;
			return array();
		}
		++$this->tested;
		$bots = array();
		foreach ( Catalog::USER_AGENTS as $id => $user_agent ) {
			$result = $test( $user_agent );
			if ( false === $result ) {
				return array();
			}
			if ( $result ) {
				$bots[] = $id;
			}
		}
		return $bots;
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

	/**
	 * Cuts a text at a length, not inside a UTF-8 character. A text that is not UTF-8 stays raw.
	 *
	 * @param string $text A text.
	 * @param int    $max  The most bytes.
	 * @return string The text, or its start and '...'.
	 */
	private function cut( string $text, int $max ): string {
		if ( strlen( $text ) <= $max ) {
			return $text;
		}
		$back = 0;
		while ( $back < 3 && $max > 0 && 0x80 === ( ord( $text[ $max ] ) & 0xC0 ) ) {
			--$max;
			++$back;
		}
		return substr( $text, 0, $max ) . '...';
	}

	// The limits of PCRE.

	/**
	 * Sets a small backtrack limit and switches the JIT off.
	 *
	 * @return array The old values, for restore_pcre_limits().
	 */
	private function set_pcre_limits(): array {
		$old = array(
			'pcre.backtrack_limit' => ini_get( 'pcre.backtrack_limit' ),
			'pcre.jit'             => ini_get( 'pcre.jit' ),
		);
		// phpcs:disable WordPress.PHP.IniSet.Risky,WordPress.PHP.NoSilencedErrors.Discouraged -- only for the test of the patterns, restored in restore_pcre_limits(). A host can forbid it: then the limits of patterns and time still apply.
		@ini_set( 'pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT );
		@ini_set( 'pcre.jit', '0' );
		// phpcs:enable
		return $old;
	}

	/**
	 * Puts the old values back.
	 *
	 * @param array $old Result of set_pcre_limits().
	 */
	private function restore_pcre_limits( array $old ): void {
		// phpcs:disable WordPress.PHP.IniSet.Risky,WordPress.PHP.NoSilencedErrors.Discouraged -- the values that we changed.
		foreach ( $old as $name => $value ) {
			if ( false !== $value ) {
				@ini_set( $name, $value );
			}
		}
		// phpcs:enable
	}
}
