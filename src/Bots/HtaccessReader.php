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
	const MARKER_NOTE = '/\s+-\s+Do not modify or remove this line$/';

	/**
	 * The lines that matter, with markers and continuations resolved.
	 *
	 * @param string $content Text of the file.
	 * @return array[] Each: line, by (name of the marker around it, or ''), name (lower case), args
	 *                 (words), text (the joined line), rewrite (false: Apache does not run rewrite rules here).
	 */
	public function statements( string $content ): array {
		$out     = array();
		$markers = array();
		$blocks  = array();
		$engine  = true;
		foreach ( $this->logical_lines( $content ) as $entry ) {
			list( $number, $text ) = $entry;
			$text                  = trim( $text, " \t" );
			if ( '#' === substr( $text, 0, 1 ) ) {
				$markers = $this->marker( $text, $markers );
				continue;
			}
			if ( '<' === substr( $text, 0, 1 ) ) {
				$blocks = $this->block( $text, $blocks );
				continue;
			}
			$parts = preg_split( '/[ \t]+/', $text, 2 );
			$name  = strtolower( (string) $parts[0] );
			if ( strlen( $text ) > self::MAX_LINE || ! in_array( $name, self::DIRECTIVES, true ) ) {
				continue;
			}
			$args = $this->words( $parts[1] ?? '' );
			if ( 'rewriteengine' === $name ) {
				$engine = 'off' !== strtolower( $args[0] ?? 'on' );
			}
			$out[] = array(
				'line'    => $number,
				'by'      => $markers ? end( $markers ) : '',
				'name'    => $name,
				'args'    => $args,
				'text'    => $text,
				'rewrite' => $engine && ! in_array( true, array_column( $blocks, 1 ), true ),
			);
		}
		return $out;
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
	 * @param string[] $markers The names that are open.
	 * @return string[] The names that are open now.
	 */
	private function marker( string $comment, array $markers ): array {
		if ( 1 !== preg_match( '/^#\s*(BEGIN|END)\s+(.+)$/', $comment, $m ) ) {
			return $markers;
		}
		$name = $this->cut( trim( (string) preg_replace( self::MARKER_NOTE, '', trim( $m[2] ) ) ), self::MAX_NAME );
		if ( 'BEGIN' === $m[1] ) {
			$markers[] = $name;
			return $markers;
		}
		$at = array_search( $name, array_reverse( $markers, true ), true );
		return false === $at ? $markers : array_slice( $markers, 0, (int) $at );
	}

	/**
	 * Follows the blocks "<Name ...>" and "</Name>".
	 *
	 * @param string $line   A line that starts with "<".
	 * @param array  $blocks The open blocks, each: array( name in lower case, true for an IfModule for no mod_rewrite ).
	 * @return array The open blocks now.
	 */
	private function block( string $line, array $blocks ): array {
		if ( 1 !== preg_match( '/^<(\/?)\s*([A-Za-z]+)\s*(.*?)\s*>?$/', $line, $m ) ) {
			return $blocks;
		}
		$name = strtolower( $m[2] );
		if ( '' === $m[1] ) {
			$blocks[] = array( $name, 'ifmodule' === $name && 1 === preg_match( '/^!\s*mod_rewrite(?:\.c)?$/i', trim( $m[3], " \t\"'" ) ) );
			return $blocks;
		}
		foreach ( array_reverse( array_keys( $blocks ) ) as $at ) {
			if ( $blocks[ $at ][0] === $name ) {
				return array_slice( $blocks, 0, $at );
			}
		}
		return $blocks;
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
