<?php
/**
 * The sentences of the tab "AI bots".
 *
 * @package GenReady
 */

namespace GenReady\Bots;

use GenReady\Bots\Logs\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the data of Report into plain text. Names, rules and reasons come from other plugins and from
 * strangers, so the view escapes everything that comes out of here.
 *
 * What we do not know has two places. gaps(): something on this site can hide a refusal, so it stands
 * beside "No refusal seen". limits(): what this check can never see, or how it fills a gap.
 */
final class Texts {
	/** Early firewalls whose refusals the recorder sees: Jetpack starts WordPress to write its log. */
	const SEEN_EARLY = array( 'jetpack', 'jetpack-protect' );

	/** Parts of Report that can hide a refusal when they fail, while the rest of the screen still works. */
	const HIDING_PARTS = array( 'early', 'wordfence_log', 'aios_log' );

	/**
	 * What happened to a visit: words first, then the code.
	 *
	 * @param int|null $status Status, or null when we do not know it.
	 * @param bool     $later  Whether a plugin answered with 503.
	 */
	public static function status( ?int $status, bool $later ): string {
		if ( $later ) {
			return __( 'told to come back later (error 503: service unavailable)', 'genready' );
		}
		switch ( $status ) {
			case null:
				return __( 'refused', 'genready' );
			case 401:
				return __( 'refused (error 401: login required)', 'genready' );
			case 403:
				return __( 'refused (error 403: access forbidden)', 'genready' );
			case 429:
				return __( 'told to slow down (error 429: too many requests)', 'genready' );
			case 451:
				return __( 'refused (error 451: unavailable for legal reasons)', 'genready' );
			default:
				/* translators: %d: error number, for example 418. */
				return sprintf( __( 'refused (error %d)', 'genready' ), $status );
		}
	}

	/**
	 * How many visits, and what happened to them.
	 *
	 * @param array $line Line of Report::data().
	 */
	public static function refusals( array $line ): string {
		$status  = self::status( $line['status'], $line['later'] );
		$refused = number_format_i18n( $line['refused'] );
		if ( null === $line['total'] ) {
			/* translators: 1: a number, 2: what happened, for example "refused (error 403: access forbidden)". */
			return sprintf( _n( '%1$s time: %2$s', '%1$s times: %2$s', $line['refused'], 'genready' ), $refused, $status );
		}
		/* translators: 1: number of refused visits, 2: number of all visits, 3: what happened, for example "refused (error 403: access forbidden)". */
		return sprintf( _n( '%1$s of %2$s visit: %3$s', '%1$s of %2$s visits: %3$s', $line['total'], 'genready' ), $refused, number_format_i18n( $line['total'] ), $status );
	}

	/**
	 * Why a line names more than one bot. The owner can block one of them on purpose, and the line can then
	 * be right to stay: the log cannot say that it was not the other one.
	 *
	 * @param array $line Line of Report::data().
	 * @return string '' for the line of one bot.
	 */
	public static function could_be( array $line ): string {
		if ( ! $line['could_be'] ) {
			return '';
		}
		$text = $line['shared']
			? __( 'These bots use the same addresses, and the log does not say which one it was.', 'genready' )
			/* translators: %s: names of bots. */
			: sprintf( __( 'We do not know which of its bots it was: %s.', 'genready' ), wp_sprintf( '%l', $line['could_be'] ) );
		if ( ! $line['chosen'] ) {
			return $text . ' ' . __( 'If you block one of them on purpose and it was that one, nothing is wrong.', 'genready' );
		}
		/* translators: %s: name of a bot, or names. */
		return $text . ' ' . sprintf( _n( 'You block %s on purpose. If it was that one, nothing is wrong.', 'You block %s on purpose. If it was one of these, nothing is wrong.', count( $line['chosen'] ), 'genready' ), wp_sprintf( '%l', $line['chosen'] ) );
	}

	/**
	 * The words for the bots of a line that a block list or a log uses. The label is the name of a company.
	 *
	 * @param array $line Line of Report::data().
	 * @return string '' when the label is the only name, as for Googlebot.
	 */
	public static function names( array $line ): string {
		if ( array( $line['label'] ) === $line['names'] ) {
			return '';
		}
		/* translators: %s: name of a bot, or names, for example "OAI-SearchBot". */
		return sprintf( _n( 'Name in block lists: %s', 'Names in block lists: %s', count( $line['names'] ), 'genready' ), wp_sprintf( '%l', $line['names'] ) );
	}

	/**
	 * When the last refusal was. The steps send the owner to an entry of a log, or to the host, so it needs the exact
	 * time in the time zone of the site, as the log of All-In-One Security shows it.
	 *
	 * @param int $time Unix time.
	 * @param int $now  Unix time.
	 */
	public static function last_refused( int $time, int $now ): string {
		/* translators: 1: a time, for example "3 days", 2: date and time with the time zone. */
		return sprintf( __( 'Last refused: %1$s ago (%2$s)', 'genready' ), human_time_diff( $time, $now ), self::moment( $time ) );
	}

	/**
	 * Who refused.
	 *
	 * @param array $cause slug, name and rule of a line.
	 */
	public static function cause( array $cause ): string {
		if ( '' === $cause['slug'] ) {
			return __( 'WordPress, your theme or a plugin that we could not name', 'genready' );
		}
		if ( '' === $cause['rule'] ) {
			return $cause['name'];
		}
		if ( Report::WORDFENCE === $cause['slug'] ) {
			/* translators: 1: name of a plugin, 2: the reason that the plugin gives. */
			return sprintf( __( '%1$s, reason "%2$s"', 'genready' ), $cause['name'], $cause['rule'] );
		}
		/* translators: 1: name of a plugin, 2: name of its rule. */
		return sprintf( __( '%1$s, rule "%2$s"', 'genready' ), $cause['name'], $cause['rule'] );
	}

	/**
	 * A line without a warning, in one sentence.
	 *
	 * @param array $line Line of Report::data().
	 */
	public static function quiet_line( array $line ): string {
		/* translators: 1: name of a bot, 2: for example "14 of 20 visits: refused (error 403: access forbidden)", 3: name of a plugin, or a list of names. */
		return sprintf( __( '%1$s, %2$s, by %3$s', 'genready' ), $line['label'], self::refusals( $line ), wp_sprintf( '%l', array_values( array_unique( array_map( array( self::class, 'cause' ), $line['by'] ) ) ) ) );
	}

	/**
	 * Where the number of a line comes from, when a log gave a part of it.
	 *
	 * @param array   $line  Line of Report::data().
	 * @param array[] $early The early firewalls of Report::data().
	 * @return string '' when WordPress saw all these visits.
	 */
	public static function from_log( array $line, array $early ): string {
		if ( 0 === $line['from_log'] ) {
			return '';
		}
		$names = array();
		$since = 0;
		foreach ( $early as $tool ) {
			if ( $tool['log_read'] && in_array( $tool['slug'], array_column( $line['by'], 'slug' ), true ) ) {
				$names[] = $tool['name'];
				$since   = max( $since, $tool['log_since'] );
			}
		}
		$name = wp_sprintf( '%l', $names );
		if ( $line['from_log'] >= $line['refused'] ) {
			/* translators: %s: name of a plugin. */
			$text = sprintf( __( 'This number comes from the log of %s. It can include requests for other addresses, for example the login page.', 'genready' ), $name );
		} else {
			/* translators: 1: a number, 2: name of a plugin. */
			$text = sprintf( _n( '%1$s of these comes from the log of %2$s. The log can include requests for other addresses, for example the login page.', '%1$s of these come from the log of %2$s. The log can include requests for other addresses, for example the login page.', $line['from_log'], 'genready' ), number_format_i18n( $line['from_log'] ), $name );
		}
		// The counts can be younger than the log, so the period of this number needs its own words.
		/* translators: %d: number of days. */
		$covers = sprintf( _n( 'The log covers the last %d day.', 'The log covers the last %d days.', Report::DAYS, 'genready' ), Report::DAYS );
		return $text . ' ' . ( $since > 0 ? self::log_start( $since ) : $covers );
	}

	/**
	 * What we could not check.
	 *
	 * @param string $part Name in 'failed' of Report::data().
	 */
	public static function failed( string $part ): string {
		switch ( $part ) {
			case 'check':
				return __( 'We could not check if the counting is on.', 'genready' );
			case 'counts':
				return __( 'We could not check the counts in your database.', 'genready' );
			case 'early':
				return __( 'We could not check if a firewall runs before WordPress. Such a firewall can refuse a bot before we see the visit.', 'genready' );
			case 'wordfence_log':
				return __( 'We could not check the log of Wordfence. Refusals that are only in this log are missing here.', 'genready' );
			case 'aios_log':
				return __( 'We could not check the log of All-In-One Security. Refusals that are only in this log are missing here.', 'genready' );
			case 'lines':
				return __( 'We could not check which bots were refused.', 'genready' );
			case 'visitors':
				return __( 'We could not check which bots visited your site.', 'genready' );
			case 'rules':
				return __( 'We could not check the rules in your .htaccess file.', 'genready' );
			case 'caches':
				return __( 'We could not check which page cache you use.', 'genready' );
			default:
				return __( 'We could not check one part of this page.', 'genready' );
		}
	}

	/**
	 * What can hide a refusal on this site.
	 *
	 * @param array $data Report::data().
	 * @return string[]
	 */
	public static function gaps( array $data ): array {
		$parts = array_diff( array_intersect( self::HIDING_PARTS, $data['failed'] ), self::misses_only_names( $data ) ? array( 'aios_log' ) : array() );
		$gaps  = array_map( array( self::class, 'failed' ), array_values( $parts ) );
		foreach ( $data['early'] as $tool ) {
			if ( ! $tool['log_read'] && ! in_array( $tool['slug'], self::SEEN_EARLY, true ) ) {
				$gaps[] = self::unread_tool( $tool );
			}
		}
		if ( $data['on'] && 'late' === $data['mode'] ) {
			$gaps[] = __( 'Our small file is not in wp-content/mu-plugins, so the check starts together with your other plugins. A plugin that starts earlier can refuse a bot without a count.', 'genready' );
		}
		if ( $data['on'] && $data['low_memory'] ) {
			$gaps[] = __( 'Your site gives WordPress little memory. When it runs short, the check skips the visit, so counts can be missing.', 'genready' );
		}
		return $gaps;
	}

	/**
	 * Refusals of an early plugin that did not see the address of the visitor. Nobody else counts them, so they are a
	 * gap. FixSteps::address() has the steps.
	 *
	 * @param array $proxy Row of 'proxy' of Report::data() that is not counted.
	 * @return string[] Paragraphs.
	 */
	public static function proxy( array $proxy ): array {
		if ( Report::KIND_LOOPBACK === $proxy['kind'] ) {
			return array(
				/* translators: %s: name of a plugin. */
				sprintf( __( 'Visits reach your site through another program on the same server, for example Nginx, Varnish or a tunnel. With its setting REMOTE_ADDR, %s logs the address of your server for each of them. We then cannot see in its log which AI bots it refused.', 'genready' ), $proxy['name'] ),
			);
		}
		$count         = number_format_i18n( $proxy['count'] );
		$is_cloudflare = Log::CLOUDFLARE === $proxy['kind'];
		if ( Report::WORDFENCE === $proxy['slug'] ) {
			$text = $is_cloudflare
				/* translators: 1: name of a plugin, 2: a number. */
				? sprintf( _n( '%1$s refused %2$s visit that used the name of an AI bot, but it saw the address of Cloudflare and not of the visitor. We cannot tell if it was the real bot.', '%1$s refused %2$s visits that used the name of an AI bot, but it saw the address of Cloudflare and not of the visitors. We cannot tell if they were the real bots.', $proxy['count'], 'genready' ), $proxy['name'], $count )
				/* translators: 1: name of a plugin, 2: a number. */
				: sprintf( _n( '%1$s refused %2$s visit that used the name of an AI bot, but it saw the address of a server in front of your site and not of the visitor. We cannot tell if it was the real bot.', '%1$s refused %2$s visits that used the name of an AI bot, but it saw the address of a server in front of your site and not of the visitors. We cannot tell if they were the real bots.', $proxy['count'], 'genready' ), $proxy['name'], $count );
		} else {
			$text = $is_cloudflare
				/* translators: 1: name of a plugin, 2: a number. */
				? sprintf( _n( '%1$s refused %2$s visit, but it saw the address of Cloudflare and not of the visitor. We cannot tell if it was an AI bot.', '%1$s refused %2$s visits, but it saw the address of Cloudflare and not of the visitors. We cannot tell if they were AI bots.', $proxy['count'], 'genready' ), $proxy['name'], $count )
				/* translators: 1: name of a plugin, 2: a number. */
				: sprintf( _n( '%1$s refused %2$s visit, but it saw the address of a server in front of your site and not of the visitor. We cannot tell if it was an AI bot.', '%1$s refused %2$s visits, but it saw the address of a server in front of your site and not of the visitors. We cannot tell if they were AI bots.', $proxy['count'], 'genready' ), $proxy['name'], $count );
		}
		return array_values( array_filter( array( $text, self::proxy_rules( $proxy, true ), self::proxy_time( $proxy ) ) ) );
	}

	/**
	 * The proxy that hides the rule of a line. When All-In-One Security runs inside WordPress, the recorder counts
	 * its refusals with the right address, and only its log cannot say which rule it was. Only a 403 can come from
	 * a rule.
	 *
	 * @param array   $line    Line of Report::data().
	 * @param array[] $proxies The rows of 'proxy' of Report::data().
	 * @return array|null Row, or null.
	 */
	public static function hiding_proxy( array $line, array $proxies ): ?array {
		if ( $line['later'] || Tally::FIREWALL_STATUS !== $line['status'] ) {
			return null;
		}
		foreach ( $proxies as $proxy ) {
			foreach ( $line['by'] as $cause ) {
				if ( $proxy['counted'] && '' === $cause['rule'] && $cause['slug'] === $proxy['slug'] ) {
					return $proxy;
				}
			}
		}
		return null;
	}

	/**
	 * Why a line does not name the rule.
	 *
	 * @param array $line  Line of Report::data().
	 * @param array $proxy Result of hiding_proxy().
	 * @return string[] Paragraphs.
	 */
	public static function hidden_rule( array $line, array $proxy ): array {
		$text = Log::CLOUDFLARE === $proxy['kind']
			/* translators: %s: name of a plugin. */
			? sprintf( __( 'We count the refusals of %s ourselves. Its log has the address of Cloudflare and not of the visitor, so the log cannot give the rule for each bot.', 'genready' ), $proxy['name'] )
			/* translators: %s: name of a plugin. */
			: sprintf( __( 'We count the refusals of %s ourselves. Its log has the address of a server in front of your site and not of the visitor, so the log cannot give the rule for each bot.', 'genready' ), $proxy['name'] );
		/* translators: 1: a number. */
		$seen = sprintf( _n( 'The log has %s such refusal, of people and bots together.', 'The log has %s such refusals, of people and bots together.', $proxy['count'], 'genready' ), number_format_i18n( $proxy['count'] ) );
		return array( $text, trim( $seen . ' ' . self::proxy_rules( $proxy, in_array( 'Googlebot', $line['names'], true ) ) ), self::proxy_time( $proxy ) );
	}

	/**
	 * Whether the log of All-In-One Security failed, but hides no refusal: when the plugin does not run before
	 * WordPress, the recorder counts its refusals, and the log only gives the names of the rules.
	 *
	 * @param array $data Report::data().
	 */
	private static function misses_only_names( array $data ): bool {
		return in_array( 'aios_log', $data['failed'], true ) && ! in_array( 'early', $data['failed'], true ) && ! in_array( Report::AIOS, array_column( $data['early'], 'slug' ), true );
	}

	/**
	 * What this check cannot see, and how it fills a gap.
	 *
	 * @param array $data Report::data().
	 * @return string[]
	 */
	public static function limits( array $data ): array {
		$limits = self::logs( $data );
		if ( self::misses_only_names( $data ) ) {
			$limits[] = __( 'We could not check the log of All-In-One Security. We still count its refusals, but the name of its rule is missing.', 'genready' );
		}
		$limits[] = self::cache_note( $data['caches'] );
		if ( array_filter( array_column( $data['early'], 'log_read' ) ) ) {
			$limits[] = __( 'A page cache can load a page again in the background. The log of a firewall can then show a refusal that the bot did not see.', 'genready' );
		}
		if ( in_array( 'caches', $data['failed'], true ) ) {
			$limits[] = self::failed( 'caches' );
		}
		$limits[] = __( 'A refusal by your host or by Cloudflare never reaches WordPress, so it is not in these numbers.', 'genready' );
		$limits[] = __( 'Some plugins send a bot to another page and give no error. We do not see that as a refusal.', 'genready' );
		$limits[] = __( 'Some plugins show a block page or a test page without an error number. We count that as a page.', 'genready' );
		return $limits;
	}

	/**
	 * The early firewalls whose log fills the gap.
	 *
	 * @param array $data Report::data().
	 * @return string[]
	 */
	public static function logs( array $data ): array {
		$notes = array();
		foreach ( $data['early'] as $tool ) {
			if ( ! $tool['log_read'] ) {
				continue; // See gaps().
			}
			/* translators: %s: name of a plugin. */
			$text = sprintf( __( '%s runs before WordPress. We read its log to fill the gap.', 'genready' ), $tool['name'] );
			if ( $tool['log_empty'] ) {
				$text .= ' ' . __( 'Its log has no entry yet.', 'genready' );
			} elseif ( $tool['log_since'] > 0 ) {
				$text .= ' ' . self::log_start( $tool['log_since'] );
			}
			if ( ! $tool['log_empty'] && self::found_nothing( $data, $tool['slug'] ) ) {
				$text .= ' ' . __( 'We found no confirmed refusal of an AI bot in it. We cannot confirm every bot, so a refusal can be missing.', 'genready' );
			}
			$notes[] = $text;
		}
		return $notes;
	}

	/**
	 * Whether a log that we read has no confirmed refusal of an AI bot. A row with an address that we cannot
	 * confirm is not in the data: always for Meta and ByteDance, and for each bot behind an unknown proxy.
	 *
	 * @param array  $data Report::data().
	 * @param string $slug Plugin folder.
	 */
	private static function found_nothing( array $data, string $slug ): bool {
		// A refusal with the address of a proxy can be one of a bot.
		if ( array_intersect( array( 'lines', 'wordfence_log', 'aios_log' ), $data['failed'] ) || in_array( $slug, array_column( $data['proxy'], 'slug' ), true ) ) {
			return false;
		}
		foreach ( array_merge( $data['refused'], $data['training'], $data['on_purpose'] ) as $line ) {
			if ( in_array( $slug, array_column( $line['by'], 'slug' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * What we know of the rules in .htaccess, besides the rules with a warning.
	 *
	 * @param array $data Report::data().
	 * @return string[]
	 */
	public static function rules( array $data ): array {
		if ( in_array( 'rules', $data['failed'], true ) ) {
			return array(); // See failed().
		}
		if ( ! $data['rules_readable'] ) {
			return array( __( 'Your server runs Nginx, which does not use this file. We cannot check the rules of Nginx. Your host can.', 'genready' ) );
		}
		$texts = array();
		foreach ( $data['rules'] as $rule ) {
			if ( ! $rule['warn'] ) {
				/* translators: 1: name of a file, 2: line number, 3: names of bots. */
				$texts[] = sprintf( __( '%1$s, line %2$d: can refuse %3$s. These are training bots, so this is no warning.', 'genready' ), $rule['file'], $rule['line'], wp_sprintf( '%l', $rule['labels'] ) );
			}
		}
		if ( $data['rules_incomplete'] ) {
			$texts[] = __( 'We could not check all rules, so one that refuses a bot can be missing here.', 'genready' );
		} elseif ( ! $data['rules'] ) {
			$texts[] = __( 'We found no rule that can refuse an AI bot.', 'genready' );
		}
		return $texts;
	}

	/**
	 * The days that the counts cover.
	 *
	 * @param array $data Report::data().
	 * @return string '' when nothing was counted.
	 */
	public static function period( array $data ): string {
		if ( ! $data['on'] || 0 === $data['visits'] + $data['unconfirmed'] ) {
			return '';
		}
		if ( 0 === $data['counted_since'] ) {
			/* translators: %d: number of days. */
			return sprintf( _n( 'Last %d day', 'Last %d days', Report::DAYS, 'genready' ), Report::DAYS );
		}
		// The counts have days in UTC. In America, midnight in UTC is still the day before.
		/* translators: %s: a date. */
		return sprintf( __( 'Since %s', 'genready' ), self::day( $data['counted_since'], new \DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * Whether the list of visitors has something to show: a bot that came, or a number that we cannot confirm.
	 *
	 * @param array $data Report::data().
	 */
	public static function has_visitors( array $data ): bool {
		return null !== $data['visitors'] && ( $data['visitors']['groups'] || array_sum( array_column( $data['visitors']['not_confirmed'], 'visits' ) ) > 0 );
	}

	/**
	 * The time that the list of visitors covers.
	 *
	 * @param int $since Key 'since' of VisitList::build().
	 */
	public static function visit_period( int $since ): string {
		if ( 0 === $since ) {
			/* translators: %d: number of days. */
			return sprintf( _n( 'Last %d day', 'Last %d days', VisitList::DAYS, 'genready' ), VisitList::DAYS );
		}
		/* translators: %s: a date. */
		return sprintf( __( 'Since %s', 'genready' ), self::day( $since, new \DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * Why the numbers can be too low.
	 *
	 * @param string[] $caches Names of the page caches of this site.
	 */
	public static function cache_note( array $caches ): string {
		if ( ! $caches ) {
			return __( 'A page cache can answer a visit before WordPress starts. We do not see these visits, so the real numbers can be higher.', 'genready' );
		}
		/* translators: %s: name of a page cache plugin, or a list of names. */
		return sprintf( _n( '%s answers many visits from its cache. We see only visits that reach WordPress, so the real numbers can be higher.', '%s answer many visits from their caches. We see only visits that reach WordPress, so the real numbers can be higher.', count( $caches ), 'genready' ), wp_sprintf( '%l', $caches ) );
	}

	/**
	 * How many visits of a bot, or of a page, WordPress saw.
	 *
	 * @param int $visits Number.
	 */
	public static function visits_seen( int $visits ): string {
		/* translators: %s: a number. */
		return sprintf( _n( '%s visit seen', '%s visits seen', $visits, 'genready' ), number_format_i18n( $visits ) );
	}

	/**
	 * When a bot came last.
	 *
	 * @param int $time Unix time.
	 * @param int $now  Unix time.
	 */
	public static function last_visit( int $time, int $now ): string {
		/* translators: %s: a time, for example "3 days". */
		return sprintf( __( 'Last visit: %s ago', 'genready' ), human_time_diff( $time, $now ) );
	}

	/**
	 * What the bars of a bot show, for a screen reader.
	 *
	 * @param array $days Key 'days' of a row of VisitList: visits, or null for a day before the first count.
	 */
	public static function days_seen( array $days ): string {
		$counted = array_filter( $days, 'is_int' );
		/* translators: 1: number of days with a visit, 2: number of all days. */
		return sprintf( _n( 'Visits on %1$s of %2$s day', 'Visits on %1$s of %2$s days', count( $counted ), 'genready' ), number_format_i18n( count( array_filter( $counted ) ) ), number_format_i18n( count( $counted ) ) );
	}

	/**
	 * What a bot got in place of the page: words first, then the code.
	 *
	 * @param string $outcome Outcome of VisitStore.
	 * @param int    $status  HTTP status.
	 * @return string '' when the bot got the page.
	 */
	public static function answer( string $outcome, int $status ): string {
		if ( 'read' === $outcome ) {
			return '';
		}
		if ( 'refused' === $outcome || 503 === $status ) {
			return self::status( $status, 503 === $status );
		}
		if ( 'not_found' === $outcome ) {
			return 410 === $status ? __( 'the page was removed (error 410: gone)', 'genready' ) : __( 'the page does not exist (error 404: not found)', 'genready' );
		}
		/* translators: %d: error number, for example 500. */
		return sprintf( __( 'your site failed to answer (error %d: server error)', 'genready' ), $status );
	}

	/**
	 * An early firewall whose refusals nobody can count.
	 *
	 * @param array $tool Early firewall of Report::data().
	 */
	private static function unread_tool( array $tool ): string {
		if ( $tool['learning'] ) {
			/* translators: %s: name of a plugin. */
			return sprintf( __( '%s is in learning mode. It does not log the visits that it refuses early, so we cannot count them.', 'genready' ), $tool['name'] );
		}
		if ( '' === $tool['slug'] ) {
			/* translators: %s: name of a file. */
			return sprintf( __( 'A firewall or another tool runs before WordPress (file %s). It can refuse a bot before we see the visit.', 'genready' ), $tool['file'] );
		}
		if ( in_array( $tool['slug'], array( Report::WORDFENCE, Report::AIOS ), true ) ) {
			/* translators: %s: name of a plugin. */
			return sprintf( __( '%s runs before WordPress, and we could not read its log. It can refuse a bot before we see the visit.', 'genready' ), $tool['name'] );
		}
		/* translators: %s: name of a plugin. */
		return sprintf( __( '%s runs before WordPress. It can refuse a bot before we see the visit.', 'genready' ), $tool['name'] );
	}

	/**
	 * What we know of the refusals of a plugin that saw the address of a proxy.
	 *
	 * @param array $proxy         Row of 'proxy' of Report::data().
	 * @param bool  $is_for_google Whether the text can name Googlebot.
	 * @return string One paragraph.
	 */
	private static function proxy_rules( array $proxy, bool $is_for_google ): string {
		$quoted = array();
		foreach ( $proxy['rules'] as $rule ) {
			/* translators: %s: name of a rule of another plugin. */
			$quoted[] = sprintf( __( '"%s"', 'genready' ), $rule );
		}
		$texts = array();
		if ( $quoted && Report::WORDFENCE === $proxy['slug'] ) {
			/* translators: %s: a reason, or reasons, each in quotation marks. */
			$texts[] = sprintf( _n( 'The reason was %s.', 'The reasons, most refusals first: %s.', count( $quoted ), 'genready' ), wp_sprintf( '%l', $quoted ) );
		} elseif ( $quoted ) {
			/* translators: %s: name of a rule, or names, each in quotation marks. */
			$texts[] = sprintf( _n( 'The rule was %s.', 'The rules, most refusals first: %s.', count( $quoted ), 'genready' ), wp_sprintf( '%l', $quoted ) );
		}
		if ( $proxy['googlebots'] > 0 && $is_for_google ) {
			$texts[] = 1 === count( $quoted )
				? __( 'It tests each visitor that calls itself Googlebot.', 'genready' )
				/* translators: 1: name of a rule, 2: a number. */
				: sprintf( _n( 'The rule "%1$s" tests each visitor that calls itself Googlebot. It refused %2$s visit.', 'The rule "%1$s" tests each visitor that calls itself Googlebot. It refused %2$s visits.', $proxy['googlebots'], 'genready' ), Report::FAKE_GOOGLEBOTS, number_format_i18n( $proxy['googlebots'] ) );
			$texts[] = Log::CLOUDFLARE === $proxy['kind']
				/* translators: %s: name of a plugin. */
				? sprintf( __( 'As long as %s sees the address of Cloudflare, this rule can refuse the real Googlebot too.', 'genready' ), $proxy['name'] )
				/* translators: %s: name of a plugin. */
				: sprintf( __( 'As long as %s sees the address of a server in front of your site, this rule can refuse the real Googlebot too.', 'genready' ), $proxy['name'] );
		}
		return implode( ' ', $texts );
	}

	/**
	 * When the plugin last saw the address of a proxy. Old entries stay in the window after the owner corrected
	 * the setting. Without the time it looks as if the change did not work.
	 *
	 * @param array $proxy Row of 'proxy' of Report::data().
	 */
	private static function proxy_time( array $proxy ): string {
		/* translators: 1: date and time with the time zone, 2: number of days. */
		return sprintf( _n( 'The last such entry in its log: %1$s. After you change the setting, entries from before stay here for %2$d day.', 'The last such entry in its log: %1$s. After you change the setting, entries from before stay here for %2$d days.', Report::DAYS, 'genready' ), self::moment( $proxy['last_at'] ), Report::DAYS );
	}

	/**
	 * The first day of a log.
	 *
	 * @param int $time Unix time.
	 */
	private static function log_start( int $time ): string {
		/* translators: %s: a date. */
		return sprintf( __( 'The log starts on %s.', 'genready' ), self::day( $time ) );
	}

	/**
	 * Date, time with seconds and time zone of the site.
	 *
	 * @param int $time Unix time.
	 */
	private static function moment( int $time ): string {
		$zone = wp_timezone_string();
		$zone = 1 === preg_match( '/^[+-]/', $zone ) ? 'UTC' . $zone : $zone;
		/* translators: 1: a date, 2: a time, for example 17:14:05, 3: a time zone, for example Europe/Berlin. */
		return sprintf( __( '%1$s, %2$s, time zone %3$s', 'genready' ), self::day( $time ), (string) wp_date( 'H:i:s', $time ), $zone );
	}

	/**
	 * A day in the format of the site.
	 *
	 * @param int                $time Unix time.
	 * @param \DateTimeZone|null $zone Null: the time zone of the site.
	 */
	private static function day( int $time, ?\DateTimeZone $zone = null ): string {
		return (string) wp_date( (string) get_option( 'date_format', 'F j, Y' ), $time, $zone );
	}
}
