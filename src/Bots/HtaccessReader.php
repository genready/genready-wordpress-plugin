<?php
/**
 * Reads the lines of an .htaccess file as Apache does.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the text of the file into the statements that ServerRules needs: the rewrite rules,
 * the SetEnvIf and BrowserMatch lines and the lines that refuse by a variable. It joins lines
 * that end in a backslash, reads quotes, follows the markers "# BEGIN name" and "# END name",
 * and marks the rewrite rules that Apache does not run ("RewriteEngine Off", and a block
 * "<IfModule !mod_rewrite.c>"). It never reads a file.
 */
class HtaccessReader {
	/** Apache refuses a longer line (and the page of the site gives a 500), so we skip it. */
	const MAX_LINE = 8192;
	/** The most words that we read from a line. */
	const MAX_WORDS = 16;
	/** The longest name of a marker. */
	const MAX_NAME = 100;
	/** The directives that we read. */
	const DIRECTIVES = array( 'rewritecond', 'rewriterule', 'rewriteengine', 'setenvif', 'setenvifnocase', 'browsermatch', 'browsermatchnocase', 'deny', 'require' );
	/** The text after a plugin name in a marker that is not part of the name. */
	const MARKER_NOTE = 'Do not modify or remove this line';
	/** The deepest list of open markers and blocks that we keep. Deeper ones are only counted (a hostile file). */
	const MAX_DEPTH = 50;
	/** How many lines we read between two looks at the clock. */
	const CLOCK_EVERY = 256;
	/** The name of the module of the rewrite rules. */
	const REWRITE_MODULE = '/^(?:mod_rewrite(?:\.c)?|rewrite_module)$/i';

	/**
	 * The names of the open markers, the outermost first.
	 *
	 * @var string[]
	 */
	private $markers = array();
	/**
	 * The markers that were opened beyond MAX_DEPTH and are not closed.
	 *
	 * @var int
	 */
	private $marker_extra = 0;
	/**
	 * The open blocks, each array( name in lower case, true when it is an IfModule for no mod_rewrite, true when it is for mod_rewrite ).
	 *
	 * @var array[]
	 */
	private $blocks = array();
	/**
	 * The blocks that were opened beyond MAX_DEPTH and are not closed.
	 *
	 * @var int
	 */
	private $block_extra = 0;
	/**
	 * How many open blocks are for no mod_rewrite.
	 *
	 * @var int
	 */
	private $without_rewrite = 0;
	/**
	 * How many open blocks are not for mod_rewrite (the blocks beyond MAX_DEPTH count).
	 *
	 * @var int
	 */
	private $other_blocks = 0;
	/**
	 * Whether the last statements() stopped at its deadline.
	 *
	 * @var bool
	 */
	private $stopped = false;

	/**
	 * The lines that matter, with markers and continuations resolved.
	 *
	 * RewriteEngine is one setting of the whole file: Apache keeps the rules and the last line wins.
	 * Only a line outside of a block or inside an IfModule for mod_rewrite counts.
	 *
	 * @param string $content  Text of the file.
	 * @param float  $deadline Time (microtime) at which to stop, or 0 for no limit.
	 * @return array[] Each: line, by (name of the marker around it, or ''), name (lower case), args
	 *                 (words), text (the joined line), rewrite (false: Apache does not run rewrite rules here).
	 */
	public function statements( string $content, float $deadline = 0.0 ): array {
		$this->markers         = array();
		$this->marker_extra    = 0;
		$this->blocks          = array();
		$this->block_extra     = 0;
		$this->without_rewrite = 0;
		$this->other_blocks    = 0;
		$this->stopped         = false;
		$out                   = array();
		$engine                = true;
		$count                 = 0;
		foreach ( $this->logical_lines( $content ) as $entry ) {
			if ( $deadline > 0 && 0 === $count % self::CLOCK_EVERY && microtime( true ) >= $deadline ) {
				$this->stopped = true;
				break;
			}
			++$count;
			list( $number, $text ) = $entry;
			$text                  = trim( $text, " \t" );
			if ( strlen( $text ) > self::MAX_LINE ) {
				continue;
			}
			$first = substr( $text, 0, 1 );
			if ( '#' === $first ) {
				$this->marker( $text );
				continue;
			}
			if ( '<' === $first ) {
				$this->block( $text );
				continue;
			}
			$parts = preg_split( '/[ \t]+/', $text, 2 );
			$name  = strtolower( (string) $parts[0] );
			if ( ! in_array( $name, self::DIRECTIVES, true ) ) {
				continue;
			}
			$args = $this->words( $parts[1] ?? '' );
			if ( 'rewriteengine' === $name && 0 === $this->other_blocks ) {
				$engine = 'off' !== strtolower( $args[0] ?? 'on' );
			}
			$out[] = array(
				'line'    => $number,
				'by'      => $this->markers ? end( $this->markers ) : '',
				'name'    => $name,
				'args'    => $args,
				'text'    => $text,
				'rewrite' => 0 === $this->without_rewrite,
			);
		}
		return $engine ? $out : array_map( array( $this, 'without_rewrite' ), $out );
	}

	/**
	 * Whether the last statements() stopped at its deadline before the end of the file.
	 *
	 * @return bool
	 */
	public function stopped(): bool {
		return $this->stopped;
	}

	/**
	 * The flags of a rule or a condition: the word in [ ], lower case.
	 *
	 * @param string $word The word.
	 * @return string[] For example 'f', 'l', 'r=404'.
	 */
	public function flags( string $word ): array {
		if ( 1 !== preg_match( '/^\[(.*)\]$/s', $word, $m ) ) {
			return array();
		}
		return array_map( 'trim', explode( ',', strtolower( $m[1] ) ) );
	}

	/**
	 * Cuts a text at a length, not inside a UTF-8 character. A text that is not UTF-8 stays raw.
	 *
	 * @param string $text A text.
	 * @param int    $max  The most bytes.
	 * @return string The text, or its start and '...'.
	 */
	public function cut( string $text, int $max ): string {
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

	/**
	 * Joins the lines that end in a backslash, as Apache does. The next line loses its leading blanks.
	 *
	 * @param string $content Text of the file.
	 * @return \Generator Each: array( number of the first line, text ).
	 */
	private function logical_lines( string $content ): \Generator {
		$lines = explode( "\n", $content );
		$count = count( $lines );
		for ( $i = 0; $i < $count; $i++ ) {
			$number = $i + 1;
			$parts  = array( rtrim( $lines[ $i ], "\r" ) );
			while ( $i + 1 < $count && $this->continues( end( $parts ) ) ) {
				$parts[ count( $parts ) - 1 ] = substr( end( $parts ), 0, -1 );
				$parts[]                      = ltrim( rtrim( $lines[ ++$i ], "\r" ), " \t" );
			}
			yield array( $number, implode( '', $parts ) );
		}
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
	 * Follows "# BEGIN name" and "# END name". The list is a property, so a push does not copy it.
	 *
	 * @param string $comment A comment line.
	 */
	private function marker( string $comment ): void {
		if ( 1 !== preg_match( '/^#\s*(BEGIN|END)\s+(.+)$/', $comment, $m ) ) {
			return;
		}
		$name = $this->marker_name( $m[2] );
		if ( 'BEGIN' === $m[1] ) {
			if ( count( $this->markers ) < self::MAX_DEPTH ) {
				$this->markers[] = $name;
			} else {
				++$this->marker_extra;
			}
			return;
		}
		if ( $this->marker_extra > 0 ) {
			--$this->marker_extra;
			return;
		}
		for ( $at = count( $this->markers ) - 1; $at >= 0; $at-- ) {
			if ( $this->markers[ $at ] === $name ) {
				array_splice( $this->markers, $at );
				return;
			}
		}
	}

	/**
	 * The name of a marker, without the note that some plugins add.
	 *
	 * @param string $raw The text after BEGIN or END.
	 * @return string
	 */
	private function marker_name( string $raw ): string {
		$name = trim( $raw );
		$note = strlen( self::MARKER_NOTE );
		if ( substr( $name, -$note ) === self::MARKER_NOTE ) {
			$name = rtrim( substr( $name, 0, -$note ), " \t-" );
		}
		return $this->cut( $name, self::MAX_NAME );
	}

	/**
	 * Follows the blocks "<Name ...>" and "</Name>". The lists are properties, so a push does not copy them.
	 *
	 * @param string $line A line that starts with "<".
	 */
	private function block( string $line ): void {
		if ( 1 !== preg_match( '/^<(\/?)\s*([A-Za-z]+)(.*)$/s', $line, $m ) ) {
			return;
		}
		$name = strtolower( $m[2] );
		if ( '' !== $m[1] ) {
			$this->close_block( $name );
			return;
		}
		$argument = trim( rtrim( trim( $m[3] ), '>' ), " \t\"'" );
		$module   = 'ifmodule' === $name;
		$this->open_block(
			$name,
			$module && 1 === preg_match( '/^!\s*mod_rewrite(?:\.c)?$/i', $argument ),
			$module && 1 === preg_match( self::REWRITE_MODULE, $argument )
		);
	}

	/**
	 * Opens a block.
	 *
	 * @param string $name    Name in lower case.
	 * @param bool   $without True for an IfModule for no mod_rewrite.
	 * @param bool   $rewrite True for an IfModule for mod_rewrite.
	 */
	private function open_block( string $name, bool $without, bool $rewrite ): void {
		if ( count( $this->blocks ) >= self::MAX_DEPTH ) {
			++$this->block_extra;
			++$this->other_blocks;
			return;
		}
		$this->blocks[]         = array( $name, $without, $rewrite );
		$this->without_rewrite += (int) $without;
		$this->other_blocks    += $rewrite ? 0 : 1;
	}

	/**
	 * Closes the innermost block with this name. A block that was never opened closes nothing.
	 *
	 * @param string $name Name in lower case.
	 */
	private function close_block( string $name ): void {
		if ( $this->block_extra > 0 ) {
			--$this->block_extra;
			--$this->other_blocks;
			return;
		}
		for ( $at = count( $this->blocks ) - 1; $at >= 0; $at-- ) {
			if ( $this->blocks[ $at ][0] === $name ) {
				foreach ( array_splice( $this->blocks, $at ) as $block ) {
					$this->without_rewrite -= (int) $block[1];
					$this->other_blocks    -= $block[2] ? 0 : 1;
				}
				return;
			}
		}
	}

	/**
	 * A statement that Apache does not run as a rewrite rule.
	 *
	 * @param array $statement A statement.
	 * @return array The statement, with rewrite false.
	 */
	private function without_rewrite( array $statement ): array {
		$statement['rewrite'] = false;
		return $statement;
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
}
