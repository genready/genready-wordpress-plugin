<?php
/**
 * Tests Apache patterns against the user agent texts of the 17 bots.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * One object for the test of one file. Apache patterns are PCRE. Each pattern runs with a small
 * backtrack limit, set by set_limits() and restored by restore_limits(), and without the JIT (the JIT does not
 * stop every slow pattern in every build). The pattern itself says so, see NO_JIT. After MAX_PATTERNS patterns or after the time
 * limit (MAX_SECONDS for the whole find(), also the reading of the lines) the patterns are not tested any more: they give null, and incomplete() gives true.
 */
class PatternMatcher {
	/** The most patterns that we test in one file. */
	const MAX_PATTERNS = 10000;
	/** The most time that one file may take. */
	const MAX_SECONDS = 1.5;
	/** The backtrack limit for the test of one pattern. */
	const BACKTRACK_LIMIT = 10000;
	/**
	 * The start of each pattern: PCRE does not use the JIT for it. Never change the setting pcre.jit instead. On a server that
	 * forbids executable memory (Apache of Ubuntu 26.04), PHP gives one warning for each process and stops the JIT by
	 * itself. A change of the setting starts the JIT again, also when PHP takes the change back at the end of the request.
	 * The next pattern of WordPress or of any plugin then gives the same warning again, after each visit of our tab.
	 */
	const NO_JIT = '(*NO_JIT)';
	/** Characters that can stand around a pattern. The first that is not in the pattern is the delimiter. */
	const DELIMITERS = '~#%!@;,`\'"&=:_/|';
	/** A RewriteCond test that is no regex: a comparison, a file test or an expression. */
	const NOT_A_REGEX = '/^(?:[<>]|-[a-zA-Z]$|-(?:eq|ne|lt|le|gt|ge|strmatch|strcmatch|fnmatch|ipmatch)(?:\s|$)|expr(?:\s|$))/';

	/**
	 * Whether a limit stopped the test, or a pattern for a negation could not be tested.
	 *
	 * @var bool
	 */
	private $incomplete = false;
	/**
	 * The patterns that were tested.
	 *
	 * @var int
	 */
	private $tested = 0;
	/**
	 * The time (microtime) at which the test stops.
	 *
	 * @var float
	 */
	private $deadline;

	/**
	 * Constructor: the time starts now. The limit is for the whole find(): ServerRules gives the
	 * deadline to the reader of the lines too.
	 *
	 * @param float $seconds The time that the file may take.
	 */
	public function __construct( float $seconds = self::MAX_SECONDS ) {
		$this->deadline = microtime( true ) + $seconds;
	}

	/**
	 * The time at which the test stops.
	 *
	 * @return float Microtime.
	 */
	public function deadline(): float {
		return $this->deadline;
	}

	/**
	 * Whether the time is over. If so, the result is incomplete.
	 *
	 * @return bool
	 */
	public function out_of_time(): bool {
		if ( microtime( true ) < $this->deadline ) {
			return false;
		}
		$this->incomplete = true;
		return true;
	}

	/**
	 * Whether the result of the test can miss rules.
	 *
	 * @return bool
	 */
	public function incomplete(): bool {
		return $this->incomplete;
	}

	/** Says that the result can miss rules. */
	public function mark_incomplete(): void {
		$this->incomplete = true;
	}

	/**
	 * The bots that a RewriteCond pattern matches.
	 *
	 * @param string $pattern The pattern (the text after a "!" is the pattern of a negation).
	 * @param bool   $nocase  With [NC].
	 * @return int|null A mask of bots (bit n is the bot n of the catalog), or null when the pattern cannot be tested
	 *                       (a comparison or a file test, "expr", a pattern that PCRE cannot
	 *                       compile or finish, or a limit was reached).
	 */
	public function condition( string $pattern, bool $nocase ): ?int {
		if ( '=' === substr( $pattern, 0, 1 ) ) {
			$text = substr( $pattern, 1 );
			return $this->bots_where(
				function ( $user_agent ) use ( $text, $nocase ) {
					return ( $nocase ? 0 === strcasecmp( $user_agent, $text ) : $user_agent === $text ) ? 1 : 0;
				}
			);
		}
		return 1 === preg_match( self::NOT_A_REGEX, $pattern ) ? null : $this->regex( $pattern, $nocase );
	}

	/**
	 * The bots that a regular expression of Apache matches.
	 *
	 * @param string $pattern The pattern, without delimiters.
	 * @param bool   $nocase  Without regard to case.
	 * @return int|null A mask of bots, or null when the pattern is empty, cannot be
	 *                       compiled or finished, or a limit was reached.
	 */
	public function regex( string $pattern, bool $nocase ): ?int {
		$delimiter = $this->delimiter( $pattern );
		if ( '' === $pattern || '' === $delimiter ) {
			return null;
		}
		$regex = $delimiter . self::NO_JIT . $pattern . $delimiter . ( $nocase ? 'i' : '' );
		return $this->bots_where(
			function ( $user_agent ) use ( $regex ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a pattern that does not compile gives false, and is skipped.
				return @preg_match( $regex, $user_agent );
			}
		);
	}

	/**
	 * Sets a small backtrack limit.
	 *
	 * @return array The old values, for restore_limits().
	 */
	public function set_limits(): array {
		$old = array(
			'pcre.backtrack_limit' => ini_get( 'pcre.backtrack_limit' ),
		);
		// phpcs:disable WordPress.PHP.IniSet.Risky,WordPress.PHP.NoSilencedErrors.Discouraged -- only for the test of the patterns, restored in restore_limits(). A host can forbid it: then the limits of patterns and time still apply.
		@ini_set( 'pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT );
		// phpcs:enable
		return $old;
	}

	/**
	 * Puts the old values back.
	 *
	 * @param array $old Result of set_limits().
	 */
	public function restore_limits( array $old ): void {
		// phpcs:disable WordPress.PHP.IniSet.Risky,WordPress.PHP.NoSilencedErrors.Discouraged -- the value that we changed.
		foreach ( $old as $name => $value ) {
			if ( false !== $value ) {
				@ini_set( $name, $value );
			}
		}
		// phpcs:enable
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
	 * The mask of all bots. A set of bots is an integer: bit n is the bot n of the catalog. It takes
	 * no memory, and the rules combine such sets many times.
	 *
	 * @return int
	 */
	public static function all(): int {
		return ( 1 << count( Catalog::USER_AGENTS ) ) - 1;
	}

	/**
	 * The ids of the bots of a mask, in catalog order.
	 *
	 * @param int $mask A mask of bots.
	 * @return string[]
	 */
	public static function ids( int $mask ): array {
		$ids = array();
		$bit = 1;
		foreach ( array_keys( Catalog::USER_AGENTS ) as $id ) {
			if ( $mask & $bit ) {
				$ids[] = $id;
			}
			$bit <<= 1;
		}
		return $ids;
	}

	/**
	 * The bots whose user agent text a test accepts. A test that gives false (an error of PCRE)
	 * gives null for the pattern. The limits of patterns and time are checked here.
	 *
	 * @param callable $test Gets the user agent text. Gives 1 or 0, or false for an error.
	 * @return int|null A mask of bots.
	 */
	private function bots_where( callable $test ): ?int {
		if ( $this->tested >= self::MAX_PATTERNS || $this->out_of_time() ) {
			$this->incomplete = true;
			return null;
		}
		++$this->tested;
		$mask = 0;
		$bit  = 1;
		foreach ( Catalog::USER_AGENTS as $user_agent ) {
			$result = $test( $user_agent );
			if ( false === $result ) {
				return null;
			}
			if ( $result ) {
				$mask |= $bit;
			}
			$bit <<= 1;
		}
		return $mask;
	}
}
