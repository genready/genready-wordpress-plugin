<?php
/**
 * The judge of the tests on real sites (run.sh). It reads saved files only, so each check can run on every
 * machine: php check.php <what> <arguments>. PHP 7.4 or newer.
 *
 * A check prints "state<TAB>evidence". States: pass, fail, info (nothing to judge). An empty or missing input is
 * always a fail: a check that saw nothing proves nothing.
 */

namespace GenReady\IntegrationTests;

use GenReady\Bots\Catalog;
use GenReady\Bots\IpRanges;

define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__, 2 ) . '/src/Bots/Catalog.php';
require_once dirname( __DIR__, 2 ) . '/src/Bots/IpRanges.php';

const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

/** The columns of the table. A new one can hold an address, so it must be looked at by a person first. */
const COLUMNS = 'day bot confirmed outcome status blocked_by path_hash path visits last_at';

// ---------------------------------------------------------------- Visitors

function user_agent( string $name ): string {
	return 'browser' === $name ? BROWSER : Catalog::USER_AGENTS[ $name ];
}

function published(): array {
	return json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/data/bot-lists.json' ), true );
}

/** A published address of a bot, or of "cloudflare": the second one of its first IPv4 range, or the only one. */
function address( string $name ): string {
	$data = published();
	foreach ( 'cloudflare' === $name ? $data['cloudflare'] : $data['lists'][ Catalog::BOTS[ $name ]['list'] ] as $prefix ) {
		list( $ip, $length ) = explode( '/', $prefix );
		if ( false === strpos( $ip, ':' ) ) {
			return (int) $length < 31 ? long2ip( ip2long( $ip ) + 1 ) : $ip;
		}
	}
	throw new \RuntimeException( "no IPv4 address for $name" );
}

// ---------------------------------------------------------------- The tab as text

function words( ?\DOMNode $node ): string {
	return $node ? trim( (string) preg_replace( '/\s+/u', ' ', $node->textContent ) ) : '';
}

/**
 * The tab "AI bots" as lines of text, one for each thing that it says, for example
 * "line: Your site refuses Googlebot > by: Wordfence Security". The first line is "tab: on" or "tab: off".
 */
function flat( string $html ): string {
	$document = new \DOMDocument();
	libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="utf-8">' . ( '' === trim( $html ) ? '<p></p>' : $html ) );
	$xpath = new \DOMXPath( $document );
	$has   = static function ( string $name ): string {
		return "contains(concat(' ', normalize-space(@class), ' '), ' genready-bots__$name ')";
	};
	$all   = static function ( string $path, ?\DOMNode $in = null ) use ( $xpath ): array {
		return iterator_to_array( $in ? $xpath->query( $path, $in ) : $xpath->query( $path ), false );
	};
	if ( ! $all( '//*[@id="genready-bots"]' ) ) {
		return 'no tab: ' . substr( words( $document->documentElement ), 0, 300 ) . "\n";
	}
	$off = $all( '//*[@id="genready-bots-intro"]' );
	$out = array( 'tab: ' . ( $off ? 'off' : ( $all( '//button[@data-genready-bots="ask"]' ) ? 'on' : 'unknown' ) ) );
	$add = static function ( string $kind, array $nodes ) use ( &$out ) {
		foreach ( $nodes as $node ) {
			$out[] = $kind . words( $node );
		}
	};
	$add( 'card: ', $all( '//*[@id="genready-bots"]//h2' ) );
	$add( 'period: ', $all( "//*[{$has( 'period' )}]" ) );
	$add( 'notice: ', $all( "//*[{$has( 'notice' )}]//strong" ) );
	foreach ( $all( "//*[{$has( 'line' )}]" ) as $line ) {
		$title = ( $all( "self::*[{$has( 'line--rule' )}]", $line ) ? 'rule: ' : 'line: ' ) . words( $all( 'h3', $line )[0] ?? null ) . ' > ';
		foreach ( $all( 'p', $line ) as $p ) {
			$text = words( $p );
			if ( 'Refused by:' !== $text ) {
				$out[] = $title . preg_replace( '/^Refused by: /', 'by: ', $text );
			}
		}
		$add( $title . 'by: ', $all( "ul[{$has( 'list' )}]/li", $line ) );
		$add( $title . 'step: ', $all( './/details//ol/li', $line ) );
		$add( $title . 'page: ', $all( './/details//ul//code', $line ) );
	}
	foreach ( $all( "//*[{$has( 'visitor' )}]" ) as $bot ) {
		$add( 'visitor: ' . words( $all( "*[{$has( 'name' )}]", $bot )[0] ?? null ) . ' > ', $all( 'p', $bot ) );
	}
	foreach ( $all( "//*[{$has( 'clear' )}]" ) as $clear ) {
		$out[] = 'clear: ' . words( $all( 'h3', $clear )[0] ?? null ) . ' > ' . words( $all( 'p', $clear )[0] ?? null );
	}
	$add( 'gap: ', $all( "//*[{$has( 'gaps' )}]//li" ) );
	foreach ( $all( "//dl[{$has( 'facts' )}]/div" ) as $group ) {
		$add( 'group: ' . words( $all( 'dt', $group )[0] ?? null ) . ' > ', $all( 'dd/p', $group ) ? $all( 'dd/p', $group ) : $all( 'dd', $group ) );
	}
	$add( 'unconfirmed: ', $all( "//section/p[{$has( 'quiet' )}]" ) );
	$add( 'limit: ', $all( "//*[{$has( 'limits' )}]//li" ) );
	return implode( "\n", $out ) . "\n";
}

/**
 * Does the tab say this? $wanted: whole lines of flat(). A "*" at the end: the line starts like this. A "!" at the start:
 * no line is like this. $got and $expected: the answers of the visits, so the text cannot be right by accident.
 */
function judge_says( string $tab, string $got, string $expected, array $wanted ): array {
	$lines = array_filter( explode( "\n", $tab ) );
	if ( ! preg_match( '/^tab: (on|off|unknown)$/m', $tab ) || ! $wanted ) {
		return array( 'fail', 'the tab did not open: ' . substr( trim( $tab ), 0, 300 ) );
	}
	if ( $got !== $expected ) {
		return array( 'fail', "the visits gave '$got', wanted '$expected'" );
	}
	$bad = array();
	foreach ( $wanted as $want ) {
		$absent = '!' === $want[0];
		$want   = $absent ? substr( $want, 1 ) : $want;
		$prefix = '*' === substr( $want, -1 ) ? substr( $want, 0, -1 ) : null;
		$found  = array_filter(
			$lines,
			static function ( $line ) use ( $want, $prefix ) {
				return null === $prefix ? $line === $want : 0 === strpos( $line, $prefix );
			}
		);
		if ( $absent === (bool) $found ) {
			$kind  = strtok( $want, ' ' );
			$near  = array_filter(
				$lines,
				static function ( $line ) use ( $kind ) {
					return 0 === strpos( $line, $kind ) && false === strpos( $line, '> step: ' );
				}
			);
			$bad[] = $absent ? 'must not be there: ' . implode( ' / ', $found ) : "missing: $want; there is: " . ( $near ? implode( ' / ', $near ) : 'nothing like it' );
		}
	}
	return $bad ? array( 'fail', implode( ' ;; ', $bad ) ) : array( 'pass', ( '' === $got ? '' : "visits: $got; " ) . 'the tab: ' . implode( ' / ', $wanted ) );
}

/** Equal and not empty. */
function judge_same( string $got, string $wanted, string $what ): array {
	if ( '' === trim( $got ) || '' === trim( $wanted ) ) {
		return array( 'fail', "$what: there is nothing to compare, got '$got', wanted '$wanted'" );
	}
	return $got === $wanted ? array( 'pass', "$what: $got" ) : array( 'fail', "$what: got '$got', wanted '$wanted'" );
}

// ---------------------------------------------------------------- Addresses and warnings

/**
 * What looks like an address. A version can have four numbers too, so the first line skips "Chrome/140.0.0.0" and
 * "version 8.5.4.1". The name before the "/" must be a word of its own: in "/ip/192.0.2.1" and "http://192.0.2.1" the
 * address counts.
 */
const ADDRESS = '~(?:(?<![\w./:-])[a-z][\w+-]*/|\bversion:?\s+)\d{1,3}(?:\.\d{1,3}){3}(?![\w.]*\w)(*SKIP)(*FAIL)
	|(?<![\w.:])[0-9a-f:]*:[0-9a-f:.]+
	|(?<![\w.])\d{1,3}(?:\.\d{1,3}){3}(?![\w.]*\w)~ix';

/** Every IPv4 and IPv6 address in a text. */
function addresses( string $text ): array {
	preg_match_all( ADDRESS, $text, $found );
	return array_values(
		array_unique(
			array_filter(
				$found[0],
				static function ( $word ) {
					return '::' !== $word && false !== filter_var( $word, FILTER_VALIDATE_IP );
				}
			)
		)
	);
}

/**
 * No address of a visitor in our table, our options, our texts and the PHP log.
 *
 * $columns: names of the columns. $rows: all rows as text. $options: "name<TAB>value" lines. $tabs: all saved texts of the tab.
 * $log: the PHP log. A line that names another plugin and not ours is not from us.
 */
function judge_leaks( string $columns, string $rows, string $options, string $tabs, string $log ): array {
	$count = count( array_filter( explode( "\n", $rows ) ) );
	$names = array();
	$found = array();
	if ( trim( $columns ) !== COLUMNS ) {
		return array( 'fail', "the table has other columns: '$columns'" );
	}
	foreach ( array_filter( explode( "\n", $options ) ) as $line ) {
		list( $name, $value ) = explode( "\t", $line, 2 ) + array( '', '' );
		$names[]              = $name;
		if ( 'genready_bot_lists' === $name ) {
			// The published ranges. Nothing else may be in this option.
			$data = unserialize( $value, array( 'allowed_classes' => false ) );
			if ( ! is_array( $data ) || array( 'format', 'date', 'lists', 'cloudflare' ) !== array_keys( $data ) ) {
				$found[] = 'unknown data in genready_bot_lists';
			}
			continue;
		}
		$found = array_merge( $found, addresses( $value ) );
	}
	if ( ! $count || ! in_array( 'genready_bots_on', $names, true ) || ! preg_match( '/^tab: (on|unknown)$/m', $tabs ) ) {
		return array( 'fail', "nothing to search: $count rows, options: " . implode( ', ', $names ) . ', text of the tab: ' . substr( trim( $tabs ), 0, 200 ) );
	}
	$found = array_merge( $found, addresses( $rows ), addresses( $tabs ) );
	foreach ( explode( "\n", $log ) as $line ) {
		if ( ! preg_match( '~/plugins/(?!genready/)~', $line ) || is_ours( $line ) ) {
			$found = array_merge( $found, addresses( $line ) );
		}
	}
	if ( $found ) {
		return array( 'fail', 'found: ' . implode( ', ', array_unique( $found ) ) );
	}
	return array( 'pass', "no address in $count rows, in " . count( $names ) . ' options (' . implode( ', ', $names ) . '), in the texts of the tab and in ' . substr_count( $log, "\n" ) . ' lines of the PHP log' );
}

function is_ours( string $line ): bool {
	return 1 === preg_match( '~plugins/genready/|0-genready-bots|GenReady\\\\|genready_|<code>genready</code>~', $line );
}

/** No warning, notice or error from our plugin. $canary: a message that the test sent, to prove that the log works. */
function judge_warnings( string $canary, string $log ): array {
	$lines = array_filter( explode( "\n", $log ) );
	$ours  = array_values( array_filter( $lines, __NAMESPACE__ . '\is_ours' ) );
	if ( '' === $canary || false === strpos( $log, $canary ) ) {
		return array( 'fail', 'the log does not work: the test message is not in it' );
	}
	if ( $ours ) {
		return array( 'fail', count( $ours ) . ' lines from GenReady: ' . implode( ' // ', array_slice( $ours, 0, 3 ) ) );
	}
	return array( 'pass', count( $lines ) . ' lines in the logs of PHP and Apache (with the test message), none from GenReady' );
}

/** $caught: the lines of caught.php. $ran: "yes" when start.php came there. $canary: as in judge_warnings(). */
function judge_quiet( string $canary, array $caught, string $ran ): array {
	$others = array_values(
		array_filter(
			$caught,
			static function ( $line ) use ( $canary ) {
				return '' === $canary || false === strpos( $line, $canary );
			}
		)
	);
	if ( count( $others ) === count( $caught ) || 'yes' !== $ran ) {
		return array( 'fail', 'caught.php does not work: ' . ( 'yes' === $ran ? 'the test message is not there' : 'start.php did not come there' ) );
	}
	if ( $others ) {
		return array( 'fail', count( $others ) . ' warnings inside the recorder: ' . implode( ' // ', array_slice( array_unique( $others ), 0, 3 ) ) );
	}
	return array( 'pass', 'no warning inside the recorder (the test message is there)' );
}

/** Known addresses stay in the results: published ones of the bots, documentation and private ones. Every other one gets a word. */
function mask( string $text ): string {
	static $known = null;
	$known = $known ?? array_merge( array( '192.0.2.0/24', '198.51.100.0/24', '203.0.113.0/24', '198.18.0.0/15', '10.0.0.0/8', '127.0.0.0/8', '2001:db8::/32' ), ...array_values( published()['lists'] ) );
	return (string) preg_replace_callback(
		ADDRESS,
		static function ( array $found ) use ( $known ): string {
			return array() === addresses( $found[0] ) || IpRanges::contains( $known, $found[0] ) ? $found[0] : '<address>';
		},
		$text
	);
}

// ---------------------------------------------------------------- The names in "How to fix"

function plain( string $text ): string {
	return (string) preg_replace( '/\s+/u', ' ', strtr( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), array( '\u0026' => '&', "\\'" => "'", '’' => "'" ) ) );
}

/**
 * Are the menus, tabs and buttons that FixSteps names still in the other plugin? Many screens are made by a script, so this looks
 * in the page, then in the scripts of that plugin that the page loads, then in all its files. A text in no place: renamed (fail).
 * A text in the files only: info, because we do not know that the owner sees it.
 *
 * $names: rows of fix-steps.tsv (plugin, page, text). $pages: folder with the saved pages. $root: the WordPress folder.
 */
function judge_texts( string $slug, array $names, string $pages, string $root ): array {
	$steps  = plain( (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Bots/FixSteps.php' ) . file_get_contents( dirname( __DIR__, 2 ) . '/src/Bots/Texts.php' ) );
	$folder = "$root/wp-content/plugins/$slug";
	$files  = null;
	$places = array(
		'on the page'            => array(),
		'in a script of the page' => array(),
		'only in the files'      => array(),
		'NOWHERE'                => array(),
	);
	foreach ( $names as $row ) {
		list( $plugin, $page, $text ) = explode( "\t", $row );
		if ( $plugin !== $slug ) {
			continue;
		}
		if ( false === strpos( $steps, $text ) ) {
			return array( 'fail', "FixSteps.php does not say \"$text\" any more: change fix-steps.tsv" );
		}
		$html    = (string) @file_get_contents( $pages . '/' . preg_replace( '/[^a-z0-9]+/i', '-', $page ) . '.html' );
		$scripts = '';
		preg_match_all( "~<script[^>]+src=[\"'][^\"']*(/wp-content/plugins/" . preg_quote( $slug, '~' ) . "/[^\"'?]+\.js)~", $html, $sources );
		foreach ( array_unique( $sources[1] ) as $source ) {
			$scripts .= @file_get_contents( $root . $source );
		}
		if ( false !== strpos( plain( $html ), $text ) ) {
			$places['on the page'][] = $text;
		} elseif ( false !== strpos( plain( $scripts ), $text ) ) {
			$places['in a script of the page'][] = $text;
		} else {
			$files = $files ?? plain( all_code( $folder ) );
			$places[ false !== strpos( $files, $text ) ? 'only in the files' : 'NOWHERE' ][] = $text;
		}
	}
	if ( ! array_merge( ...array_values( $places ) ) ) {
		return array( 'fail', "no names for $slug" );
	}
	$parts = array();
	foreach ( array_filter( $places ) as $place => $texts ) {
		$parts[] = count( $texts ) . " $place" . ( in_array( $place, array( 'only in the files', 'NOWHERE' ), true ) ? ': "' . implode( '", "', $texts ) . '"' : '' );
	}
	return array( $places['NOWHERE'] ? 'fail' : ( $places['only in the files'] ? 'info' : 'pass' ), implode( '; ', $parts ) );
}

function all_code( string $folder ): string {
	$text = '';
	if ( is_dir( $folder ) ) {
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $folder, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$text .= preg_match( '/\.(php|js|json)$/', $file->getFilename() ) ? file_get_contents( $file->getPathname() ) . "\n" : '';
		}
	}
	return $text;
}

// ---------------------------------------------------------------- "How to fix" for a rule in .htaccess

/**
 * Does what the steps of FixSteps::rule_steps() say, as an owner who reads them and wants to let one bot in. It takes
 * the line number, the place and the new lines out of the text. A step that it does not know, or that the tab does not
 * show, throws: a new text needs a person who looks at it, and then a change here.
 */
function follow_steps( array $steps, string $tab, string $file, string $bot ): string {
	$lines = explode( "\n", $file );
	$at    = null;  // The line that the steps talk about, from 0.
	$mark  = '';    // The variable of a SetEnvIf line.
	$added = false;
	$last  = static function ( string $pattern, int $end ) use ( &$lines ): int {
		$found = preg_grep( $pattern, array_slice( $lines, 0, $end ) );
		if ( ! $found ) {
			throw new \RuntimeException( "no line like $pattern" );
		}
		return max( array_keys( $found ) );
	};
	foreach ( $steps as $step ) {
		if ( false === strpos( $tab, '> step: ' . trim( (string) preg_replace( '/\s+/u', ' ', $step ) ) . "\n" ) ) {
			throw new \RuntimeException( "the tab does not show this step: $step" );
		}
		$new  = explode( "\n", $step );
		$text = array_shift( $new );
		if ( $new ) {
			$new = preg_grep( '/' . preg_quote( $bot, '/' ) . '/', $new );
			if ( 1 !== count( $new ) || null === $at || false === strpos( $text, 'Keep only the lines of the bots that you want to let in.' ) ) {
				throw new \RuntimeException( "not one line for $bot: $step" );
			}
			if ( 0 === strpos( $text, 'Add these lines directly above that RewriteRule.' ) ) {
				array_splice( $lines, $at, 0, $new );
			} elseif ( 0 === strpos( $text, 'Add these lines directly below it.' ) ) {
				array_splice( $lines, $at + 1, 0, $new );
			} else {
				throw new \RuntimeException( "unknown place: $text" );
			}
			$added = true;
		} elseif ( preg_match( '/^Open the file and go to line (\d+)\. (Find the first line below it that starts with RewriteRule\.|The word at its end is the name of a mark )/', $text, $found ) ) {
			$at = $found[1] - 1;
			if ( 0 === strpos( $found[2], 'The word' ) ) {
				$mark = (string) preg_replace( '/^.*\s/', '', rtrim( $lines[ $at ] ) );
				continue;
			}
			do {
				if ( ! isset( $lines[ ++$at ] ) ) {
					throw new \RuntimeException( 'no RewriteRule below the line' );
				}
			} while ( 0 !== strpos( ltrim( $lines[ $at ] ), 'RewriteRule' ) );
		} elseif ( null !== $at && 0 === strpos( $text, 'Look at the last RewriteCond line above that RewriteRule. If OR is in the brackets at its end, take it out: [NC,OR] becomes [NC], and [OR] goes away.' ) ) {
			$cond           = $last( '/^\s*RewriteCond\s/', $at );
			$lines[ $cond ] = preg_replace( array( '/,OR\]\s*$/', '/\s*\[OR\]\s*$/' ), array( ']', '' ), $lines[ $cond ] );
		} elseif ( '' !== $mark && 'Find the last line in the file that gives the same mark. It starts with SetEnvIf or BrowserMatch.' === $text ) {
			$at = $last( '/^\s*(SetEnvIf|BrowserMatch).*\s' . preg_quote( $mark, '/' ) . '\s*$/', count( $lines ) );
		} elseif ( ! preg_match( '/^(Make a copy of the file \.htaccess first\.|Save the file and open your home page\.|Load this tab again\.) /', $text ) ) {
			throw new \RuntimeException( "unknown step: $text" );
		}
	}
	if ( ! $added ) {
		throw new \RuntimeException( 'the steps add no line' );
	}
	return implode( "\n", $lines );
}

// ---------------------------------------------------------------- Speed

function quantile( array $values, float $q ): float {
	sort( $values );
	$at  = ( count( $values ) - 1 ) * $q;
	$low = (int) floor( $at );
	return $values[ $low ] + ( $at - $low ) * ( $values[ (int) ceil( $at ) ] - $values[ $low ] );
}

/** Median with its 95% interval (bootstrap, always the same random numbers). */
function interval( array $values, int $rounds = 2000 ): array {
	mt_srand( 1 );
	$values  = array_values( $values );
	$count   = count( $values );
	$medians = array();
	for ( $round = 0; $round < $rounds; $round++ ) {
		$picks = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$picks[] = $values[ mt_rand( 0, $count - 1 ) ];
		}
		$medians[] = quantile( $picks, 0.5 );
	}
	return array( quantile( $values, 0.5 ), quantile( $medians, 0.025 ), quantile( $medians, 0.975 ) );
}

/** Kind => number of pairs, page, visitor, second arm. The first arm is always "off". */
const SPEED_PLAN = array(
	'normal' => array( 1000, 'robots.txt', 'browser', 'on' ),   // The question. robots.txt: all of WordPress, without a theme.
	'same'   => array( 1000, 'robots.txt', 'browser', 'off2' ), // Twice without the check: the error of the measurement.
	'slow'   => array( 300, 'robots.txt', 'browser', 'slow' ),  // 1.5 ms too slow: the test must be able to fail.
	'bot'    => array( 300, '', 'Googlebot', 'on' ),            // For information: a real bot, with the lists and the database.
);
const SPEED_TIMED = 500;

/** Writes files for curl: warm.conf and visits-*.conf. The two visits of a pair are neighbours, in a random order. */
function write_speed_plan( string $url, string $visitor, string $folder ): void {
	$visit = static function ( $kind, $arm, $page, $who ) use ( $url, $visitor ) {
		$address = 'browser' === $who ? $visitor : address( $who );
		return "silent\noutput = \"/dev/null\"\nurl = \"$url/$page\"\nuser-agent = \"" . user_agent( $who ) . "\"\nheader = \"X-Test-Ip: $address\"\nheader = \"X-Pair: $kind\"\nheader = \"X-Arm: $arm\"\n";
	};
	mt_srand( 1 );
	$pairs = array();
	$warm  = array();
	foreach ( SPEED_PLAN as $kind => list( $count, $page, $who, $arm ) ) {
		for ( $i = 0; $i < $count; $i++ ) {
			$pair    = array( $visit( $kind, 'off', $page, $who ), $visit( $kind, $arm, $page, $who ) );
			$pairs[] = mt_rand( 0, 1 ) ? $pair : array_reverse( $pair );
			if ( $i < 20 ) {
				$warm = array_merge( $warm, $pair );
			}
		}
	}
	$timed = $visit( 'timed', 'timed', '', 'browser' );
	$warm  = array_merge( $warm, array_fill( 0, 20, $timed ) );
	shuffle( $pairs );
	$visits = array_merge( array_merge( ...$pairs ), array_fill( 0, SPEED_TIMED, $timed ) );
	file_put_contents( "$folder/warm.conf", implode( "next\n", $warm ) );
	foreach ( array_chunk( $visits, 500 ) as $number => $chunk ) {
		file_put_contents( sprintf( '%s/visits-%02d.conf', $folder, $number ), implode( "next\n", $chunk ) );
	}
}

/** Rows "kind arm status microseconds" in the order of the visits. Returns kind => differences in ms, or an error. */
function pairs( array $rows ): array {
	$pairs = array();
	$rows  = array_values(
		array_filter(
			$rows,
			static function ( $row ) {
				return 0 !== strpos( $row, 'timed ' );
			}
		)
	);
	foreach ( array_chunk( $rows, 2 ) as $pair ) {
		list( $kind, $arm, $code, $time )     = explode( ' ', $pair[0] ) + array( '', '', '', 0 );
		list( $kind2, $arm2, $code2, $time2 ) = explode( ' ', $pair[1] ?? '- - - 0' ) + array( '', '', '', 0 );
		if ( $kind !== $kind2 || ( 'off' === $arm ) === ( 'off' === $arm2 ) || '200' !== $code || '200' !== $code2 ) {
			return array( 'error' => 'not a clean pair: ' . implode( ' / ', $pair ) );
		}
		$pairs[ $kind ][] = ( 'off' === $arm ? $time2 - $time : $time - $time2 ) / 1000;
	}
	return $pairs;
}

/**
 * $timed: rows "mode nanoseconds" of our file, measured inside PHP. $counted: visits in our table: only the bot visits with the check on.
 * Both prove that the arm "on" really ran our code.
 */
function judge_speed( array $pairs, array $timed, int $counted ): array {
	if ( isset( $pairs['error'] ) ) {
		return array( 'fail', $pairs['error'] );
	}
	$cost = array();
	foreach ( SPEED_PLAN as $kind => $plan ) {
		if ( count( $pairs[ $kind ] ?? array() ) !== $plan[0] ) {
			return array( 'fail', "$kind has " . count( $pairs[ $kind ] ?? array() ) . " pairs of $plan[0]" );
		}
		$cost[ $kind ] = interval( $pairs[ $kind ] );
	}
	$early = preg_grep( '/^early \d+$/', $timed );
	if ( SPEED_TIMED !== count( $early ) || count( $timed ) !== count( $early ) || SPEED_PLAN['bot'][0] !== $counted ) {
		return array( 'fail', 'the check did not run as planned: ' . count( $early ) . ' early starts in ' . count( $timed ) . ' of ' . SPEED_TIMED . " timed visits, $counted counted bot visits of " . SPEED_PLAN['bot'][0] );
	}
	$inside = array_map(
		static function ( $row ) {
			return (int) substr( $row, 6 ) / 1e6;
		},
		$timed
	);
	$direct = interval( $inside );
	$text   = static function ( array $c ): string {
		return sprintf( '%+.3f ms (95%% interval %+.3f to %+.3f)', $c[0], $c[1], $c[2] );
	};
	$note   = "normal visitor {$text( $cost['normal'] )}; clock inside PHP {$text( $direct )}, 95 of 100 visits below " . sprintf( '%.3f', quantile( $inside, 0.95 ) )
		. "; same thing twice {$text( $cost['same'] )}; with 1.5 ms more {$text( $cost['slow'] )}; bot {$text( $cost['bot'] )}";
	if ( max( abs( $cost['same'][1] ), abs( $cost['same'][2] ) ) >= 0.5 ) {
		return array( 'fail', "too much noise to judge: $note" );
	}
	if ( $cost['slow'][1] <= 1 ) {
		return array( 'fail', "the measurement does not see 1.5 ms, so it cannot judge: $note" );
	}
	return array( $cost['normal'][2] < 1 && $direct[2] < 1 ? 'pass' : 'fail', $note );
}

// ---------------------------------------------------------------- The table of all checks

/** Writes the result of a check. A check that runs on more than one site has one result: one "fail" makes it a fail. */
function add_result( string $folder, string $id, string $state, string $evidence ): void {
	$file   = "$folder/result-$id.json";
	$before = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
	if ( $before ) {
		$evidence = $before['evidence'] . ' ++ ' . $evidence;
		foreach ( array( 'fail', 'pass', 'info' ) as $strongest ) {
			if ( in_array( $strongest, array( $before['state'], $state ), true ) ) {
				$state = $strongest;
				break;
			}
		}
	}
	file_put_contents( $file, json_encode( compact( 'state', 'evidence' ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) );
}

/**
 * One row for each check of checks.tsv (id, jobs, gate or check, title). $only: one job, or '' for all.
 * Returns the table and whether a gate failed. A gate without a result is a failed gate, and so is a result without a row here.
 */
function summary( array $checks, string $results, string $only ): array {
	$rows   = array( 'bad' => array(), 'good' => array() );
	$failed = false;
	$known  = array();
	$seen   = 0;
	foreach ( $checks as $check ) {
		list( $id, $jobs, $kind, $title ) = explode( "\t", $check );
		foreach ( explode( ' ', $jobs ) as $job ) {
			if ( '' !== $only && $only !== $job ) {
				continue;
			}
			$seen++;
			$file         = "$results/$job/result-$id.json";
			$known[]      = $file;
			$result       = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
			$state        = $result['state'] ?? 'did not run';
			$is_good      = 'pass' === $state || ( 'gate' !== $kind && 'info' === $state );
			$failed       = $failed || ( 'gate' === $kind && ! $is_good );
			$where        = $is_good ? 'good' : 'bad';
			$rows[ $where ][] = row( $job, $id, $kind, $title, $is_good ? $state : strtoupper( $state ), $result['evidence'] ?? '' );
		}
	}
	foreach ( glob( "$results/" . ( '' === $only ? '*' : $only ) . '/result-*.json' ) as $file ) {
		if ( ! in_array( $file, $known, true ) ) {
			$failed        = true;
			$rows['bad'][] = row( basename( dirname( $file ) ), basename( $file ), 'gate', 'This result has no row in checks.tsv', 'UNKNOWN', '' );
		}
	}
	$failed = $failed || 0 === $seen;
	$head   = "| Job | Check | Kind | What | Result | Evidence |\n|---|---|---|---|---|---|\n";
	$text   = $failed ? "## A gate failed\n\n" : "## All gates passed\n\n";
	if ( $rows['bad'] ) {
		$text .= "### Not good (only a gate stops the release)\n\n$head" . implode( '', $rows['bad'] ) . "\n";
	}
	return array( $text . "### Good\n\n$head" . implode( '', $rows['good'] ), $failed );
}

function row( string $job, string $id, string $kind, string $title, string $state, string $evidence ): string {
	$evidence = strtr( (string) preg_replace( '/^(.{900}).+$/su', '$1...', $evidence ), array( '|' => '\|', '<' => '&lt;', '*' => '\*', "\n" => ' ' ) );
	return "| $job | $id | $kind | $title | **$state** | $evidence |\n";
}

// ---------------------------------------------------------------- Command line

function read( string $file ): string {
	return is_file( $file ) ? (string) file_get_contents( $file ) : '';
}

function lines( string $file ): array {
	return array_values( array_filter( explode( "\n", read( $file ) ) ) );
}

function main( array $args ): int {
	$what    = array_shift( $args );
	$verdict = null;
	switch ( $what ) {
		case 'agent': // name of a bot, or "browser"
			echo user_agent( $args[0] );
			return 0;
		case 'address': // name of a bot, or "cloudflare"
			echo address( $args[0] );
			return 0;
		case 'flat': // html file
			echo flat( read( $args[0] ) );
			return 0;
		case 'says': // text of the tab, answers, wanted answers, wanted lines...
			$verdict = judge_says( read( $args[0] ), $args[1], $args[2], array_slice( $args, 3 ) );
			break;
		case 'same': // got, wanted, what
			$verdict = judge_same( $args[0], $args[1], $args[2] );
			break;
		case 'leaks': // columns, file with rows, file with options, PHP log, texts of the tab...
			$verdict = judge_leaks( $args[0], read( $args[1] ), read( $args[2] ), implode( "\n", array_map( __NAMESPACE__ . '\read', array_slice( $args, 4 ) ) ), read( $args[3] ) );
			break;
		case 'warnings': // test message, logs...
			$verdict = judge_warnings( $args[0], implode( "\n", array_map( __NAMESPACE__ . '\read', array_slice( $args, 1 ) ) ) );
			break;
		case 'quiet': // test message, lines of caught.php, whether start.php came there
			$verdict = judge_quiet( $args[0], lines( $args[1] ), $args[2] );
			break;
		case 'texts': // plugin folder, folder with pages, WordPress folder
			$verdict = judge_texts( $args[0], lines( __DIR__ . '/fix-steps.tsv' ), $args[1], $args[2] );
			break;
		case 'follow': // answer of the step "rule-steps", text of the tab, .htaccess, name of a bot
			echo follow_steps( (array) ( json_decode( read( $args[0] ), true )['note'] ?? array() ), read( $args[1] ), read( $args[2] ), $args[3] );
			return 0;
		case 'plan': // url, address of the visitor, folder
			write_speed_plan( ...$args );
			return 0;
		case 'speed': // log of Apache, timed file, counted visits
			$verdict = judge_speed( pairs( lines( $args[0] ) ), lines( $args[1] ), (int) $args[2] );
			break;
		case 'result': // folder, id, state, evidence
			add_result( ...$args );
			return 0;
		case 'clean': // standard input: the log of a job, which everybody can read
			while ( false !== ( $line = fgets( STDIN ) ) ) {
				echo mask( $line );
			}
			return 0;
		case 'mask': // folder
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $args[0], \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( false === file_put_contents( $file->getPathname(), mask( read( $file->getPathname() ) ) ) ) {
					return 1;
				}
			}
			return 0;
		case 'summary': // folder with results, and a job for only one
			list( $text, $failed ) = summary( lines( __DIR__ . '/checks.tsv' ), $args[0], $args[1] ?? '' );
			echo $text;
			return $failed ? 1 : 0;
		default:
			fwrite( STDERR, "unknown check\n" );
			return 2;
	}
	echo $verdict[0], "\t", str_replace( "\n", ' ', $verdict[1] ), "\n";
	return 0;
}

exit( main( array_slice( $argv, 1 ) ) );
