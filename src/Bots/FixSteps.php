<?php
/**
 * What the owner changes to let a bot in.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

use GenReady\Bots\Logs\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Steps for the plugins that we tested, else general steps. Each step list is the smallest change: allow the
 * bot, or turn off one rule. No step says to end the protection, or to remove a line of .htaccess: a line
 * that refuses an AI bot often refuses attackers too. A step can have more lines after its text, joined with
 * "\n": these are lines for the file, and the view shows them as code.
 *
 * The names of menus and settings are those of Wordfence 9.2.1, All-In-One Security 5.5.1 and Kadence
 * Security 10.0.10. They stay in English on purpose when a language has no translation of them.
 */
final class FixSteps {
	/** Folder of Kadence Security. */
	const KADENCE = 'better-wp-security';

	/** Names that Kadence Security had. It writes the current one in .htaccess, and old files have the others. */
	const KADENCE_NAMES = array( 'Kadence Security', 'Solid Security', 'iThemes Security', 'Better WP Security' );

	/** Name in .htaccess => name in the list of plugins, for a plugin that writes an old name in the file. */
	const PLUGIN_NAMES = array( 'All In One WP Security' => 'All-In-One Security (AIOS)' );

	/** All-In-One Security: rule in its log => section and setting in AIOS, Firewall, PHP rules. */
	const AIOS_PHP_RULES = array(
		'Block fake Googlebots'     => array( 'Internet bot settings', 'Block fake Googlebots' ),
		'Bad query strings'         => array( 'URL security', 'Deny bad query strings' ),
		'Advanced character filter' => array( 'String filtering', 'Enable advanced character string filter' ),
	);

	/** All-In-One Security: rule of the 6G firewall in its log => setting behind "Show advanced options". */
	const AIOS_6G_RULES = array(
		'Block request strings'  => 'Block request strings',
		'Block query strings'    => 'Block query strings',
		'Block referrer strings' => 'Block referrers',
	);

	/**
	 * The steps for one cause of a line.
	 *
	 * @param string $slug  Plugin folder, or '' for a cause without a name.
	 * @param string $rule  Name of the rule or reason text of the plugin, or ''.
	 * @param bool   $later Whether the answer was 503.
	 * @param string $name  Name of the plugin, for the general steps.
	 * @param string $proxy Kind of the proxy whose address the plugin saw, see address(). Only for a cause without a rule.
	 * @return string[] Plain text.
	 */
	public static function steps( string $slug, string $rule, bool $later, string $name = '', string $proxy = '' ): array {
		if ( Report::WORDFENCE === $slug ) {
			$steps = self::wordfence( $rule );
		} elseif ( Report::AIOS === $slug ) {
			$steps = '' === $rule && '' !== $proxy
				? array_merge( self::address( $slug, $proxy ), array( __( 'After the next refusal, this tab can name the rule. It then shows the steps for that rule.', 'genready' ) ) )
				: self::aios( $rule );
		} elseif ( self::KADENCE === $slug ) {
			$steps = self::kadence();
		} else {
			$steps = self::general( $name );
		}
		if ( $later ) {
			array_unshift( $steps, self::maintenance( $slug ) );
		}
		$steps[] = __( 'Come back to this tab after some days. "Last refused" shows if it worked.', 'genready' );
		return $steps;
	}

	/**
	 * The steps for a plugin that sees the address of a proxy and not of the visitor. A rule that tests the address
	 * can then refuse a real bot, so this setting comes before any rule.
	 *
	 * @param string $slug Report::WORDFENCE or Report::AIOS.
	 * @param string $kind Kind of Report::data(): only for Cloudflare we know the right choice.
	 * @return string[] Plain text.
	 */
	public static function address( string $slug, string $kind ): array {
		$is_cloudflare = Log::CLOUDFLARE === $kind;
		$warning       = __( 'This is right only if every visit comes through Cloudflare. Otherwise a visitor can pretend to have another address. If you do not know, ask your host.', 'genready' );
		$ask           = __( 'Ask your host which choice gives the address of the visitor. With a wrong choice, a visitor can pretend to have another address.', 'genready' );
		if ( Report::WORDFENCE === $slug ) {
			return array(
				__( 'Open Wordfence, All Options, and find "How does Wordfence get IPs".', 'genready' ),
				$is_cloudflare ? __( 'Choose the line that starts with "Use the Cloudflare".', 'genready' ) . ' ' . $warning : $ask,
				__( 'Click Save Changes.', 'genready' ),
			);
		}
		return array(
			__( 'Open AIOS, Settings, and click the tab Advanced settings.', 'genready' ),
			$is_cloudflare ? __( 'At "IP address detection settings", choose "HTTP_CF_CONNECTING_IP".', 'genready' ) . ' ' . $warning : __( 'Find "IP address detection settings".', 'genready' ) . ' ' . $ask,
			// Its page shows the option of WordPress, but its firewall reads its own file. Only a save writes both (seen with 5.5.1).
			__( 'Click Save settings, also if the right choice is already selected. The firewall of AIOS can still use the old one.', 'genready' ),
		);
	}

	/**
	 * The steps for a rule in .htaccess.
	 *
	 * @param array $rule Rule of Report::data().
	 * @return string[] Plain text.
	 */
	public static function rule_steps( array $rule ): array {
		if ( in_array( $rule['by'], self::KADENCE_NAMES, true ) ) {
			$steps = array(
				__( 'Open Security, Firewall, and click Configure, then Ban Users.', 'genready' ),
				__( 'Remove the bot from "Ban User Agents". If it is not in that list, the line comes from the "Default Ban List": turn off that list.', 'genready' ),
				__( 'Save the settings. The plugin then writes the .htaccess file again.', 'genready' ),
			);
		} else {
			$steps = self::edit_file( $rule );
			// WordPress writes no rule about bots. Somebody put the line into its part of the file.
			if ( '' !== $rule['by'] && 'WordPress' !== $rule['by'] ) {
				array_unshift(
					$steps,
					/* translators: %s: name of a plugin. */
					sprintf( __( 'Look for %s in your list of plugins. If it is there, take the bot off its list of blocked bots and stop here. The plugin writes the file again, so a change in the file does not stay.', 'genready' ), self::plugin_name( $rule['by'] ) ),
					__( 'If no plugin has this name, change the file yourself with the next steps.', 'genready' )
				);
			}
		}
		$steps[] = __( 'Load this tab again. The warning is gone when the rule no longer fits the bot.', 'genready' );
		return $steps;
	}

	/**
	 * The name of a plugin as the owner sees it in the list of plugins.
	 *
	 * @param string $by Name from the comment in .htaccess.
	 */
	public static function plugin_name( string $by ): string {
		return self::PLUGIN_NAMES[ $by ] ?? $by;
	}

	/**
	 * The first step for the answer 503.
	 *
	 * @param string $slug Plugin folder.
	 */
	private static function maintenance( string $slug ): string {
		if ( Report::AIOS === $slug ) {
			return __( 'First look if a maintenance mode is on: open AIOS, Tools, and click the tab Visitor lockout. "Enable maintenance mode" gives every visitor this answer. Turn it off when your work on the site is done.', 'genready' );
		}
		return __( 'First look if a maintenance mode is on, in a plugin or at your host. It gives every visitor this answer. Turn it off when your work on the site is done.', 'genready' );
	}

	/**
	 * Steps for Wordfence.
	 *
	 * @param string $reason Reason text of its log.
	 * @return string[]
	 */
	private static function wordfence( string $reason ): array {
		if ( false !== stripos( $reason, 'country blocking' ) ) {
			return array(
				__( 'Open Wordfence, Firewall, and click the tab Blocking.', 'genready' ),
				__( 'Find the country rule in the list "Current blocks".', 'genready' ),
				__( 'Allow the United States first. Most of these bots come from there.', 'genready' ),
			);
		}
		$limit = self::wordfence_limit( $reason );
		if ( '' !== $limit ) {
			return array(
				__( 'Open Wordfence, Firewall, and click All Firewall Options.', 'genready' ),
				/* translators: %s: name of a setting. */
				sprintf( __( 'Open the section Rate Limiting and choose a higher number at "%s".', 'genready' ), $limit ),
				__( 'For Googlebot, set "How should we treat Google\'s crawlers" to "Verified Google crawlers will not be rate-limited".', 'genready' ),
				__( 'Click Save Changes.', 'genready' ),
			);
		}
		if ( false !== stripos( $reason, 'range not allowed' ) || false !== stripos( $reason, 'advanced blocking' ) ) {
			return array(
				__( 'Open Wordfence, Firewall, and click the tab Blocking.', 'genready' ),
				__( 'Look in the list "Current blocks" at the rules of the type "Advanced Block". One of them fits this bot.', 'genready' ),
				__( 'Select that rule and click Unblock. If you need it for other visitors, make a new rule that does not fit the bot.', 'genready' ),
			);
		}
		return array(
			__( 'Open Wordfence, Tools, and click the tab Live Traffic.', 'genready' ),
			__( 'Find a blocked visit of this bot and click it. Wordfence shows the reason there.', 'genready' ),
			__( 'For a blocked address, open Wordfence, Firewall, and click the tab Blocking. Select the address in the list "Current blocks" and click Unblock.', 'genready' ),
			__( 'For a firewall rule, look at the address of the blocked visit. If it has strange text in it, for example after a "?", change nothing: anyone can send a bot to such an address, and the rule is right to refuse it.', 'genready' ),
			__( 'If the address is a normal page of your site, open the details of the visit. Click "Add Param to Firewall Allowlist" there, if Wordfence shows it.', 'genready' ),
		);
	}

	/**
	 * The setting of Wordfence that limits how many pages a visitor may open.
	 *
	 * @param string $reason Reason text of its log.
	 * @return string '' for another reason.
	 */
	private static function wordfence_limit( string $reason ): string {
		if ( false === stripos( $reason, 'exceeded the maximum' ) || false === stripos( $reason, 'per minute' ) ) {
			return '';
		}
		if ( false !== stripos( $reason, 'global' ) ) {
			return __( "If anyone's requests exceed", 'genready' );
		}
		$not_found = false !== stripos( $reason, 'page not found' );
		if ( false !== stripos( $reason, 'human' ) ) {
			return $not_found ? __( "If a human's pages not found (404s) exceed", 'genready' ) : __( "If a human's page views exceed", 'genready' );
		}
		return $not_found ? __( "If a crawler's pages not found (404s) exceed", 'genready' ) : __( "If a crawler's page views exceed", 'genready' );
	}

	/**
	 * Steps for All-In-One Security.
	 *
	 * @param string $rule Name of the rule in its log.
	 * @return string[]
	 */
	private static function aios( string $rule ): array {
		if ( isset( self::AIOS_PHP_RULES[ $rule ] ) ) {
			list( $section, $setting ) = self::AIOS_PHP_RULES[ $rule ];

			/* translators: 1: name of a section, 2: name of a setting. */
			$steps = self::aios_php_rules( sprintf( __( 'Click "%1$s" and turn off "%2$s". Leave the other rules on.', 'genready' ), $section, $setting ) );
			if ( 'Block fake Googlebots' === $rule ) {
				$steps[1] .= ' ' . __( 'This rule looks up the name that belongs to the address of the visitor. When this lookup goes wrong, the rule can refuse the real Googlebot.', 'genready' );
				return $steps;
			}
			return array_merge( self::right_or_wrong( $rule ), $steps );
		}
		if ( isset( self::AIOS_6G_RULES[ $rule ] ) ) {
			/* translators: %s: name of a setting. */
			$steps = self::aios_php_rules( sprintf( __( 'Click "nG firewall rules", then "Show advanced options", and turn off only "%s".', 'genready' ), self::AIOS_6G_RULES[ $rule ] ) );
			return array_merge( self::right_or_wrong( $rule ), $steps );
		}
		if ( 'Block request methods' === $rule ) {
			return array(
				__( 'Open AIOS, Firewall, and click the tab PHP rules.', 'genready' ),
				__( 'Click "nG firewall rules", then "Show advanced options", and find "Block request methods". Each method has a switch of its own: DEBUG, MOVE, PUT and TRACK.', 'genready' ),
				__( 'A bot reads a page with the method GET, which is not in this list. So leave the switches on. Turn off PUT only if a shop or another service needs it.', 'genready' ),
				__( 'If you change a switch, click Save PHP firewall settings.', 'genready' ),
			);
		}
		if ( 'Blocked user agents' === $rule || 'Blocked IPs' === $rule ) {
			return array(
				__( 'Open AIOS, Firewall, and click the tab Block & allow lists.', 'genready' ),
				'Blocked IPs' === $rule
					? __( 'Look at "Enter IP addresses" in the block list. Remove the address or range that belongs to the bot.', 'genready' )
					: __( 'Look at "Enter user agents". Remove the line that fits the bot. A general word such as "bot" fits many bots at once.', 'genready' ),
				__( 'Click Save settings.', 'genready' ),
			);
		}
		if ( '' !== $rule ) {
			return array(
				/* translators: %s: name of a rule. */
				sprintf( __( 'Open AIOS and find the rule "%s". Look in the menu Firewall first.', 'genready' ), $rule ),
				self::look_first(),
				__( 'If it blocks normal pages, turn off only this rule and save the settings.', 'genready' ),
			);
		}
		return array(
			__( 'Open AIOS, Dashboard, and click the tab Audit logs. Look for an entry at the time of the last refusal. It names the rule.', 'genready' ),
			self::look_first(),
			__( 'If it blocks normal pages, turn off only that rule. Most rules are in AIOS, Firewall, on the tab PHP rules.', 'genready' ),
			__( 'If there is no entry, look in AIOS, Dashboard, for the address that was blocked at that time. The button is "Unlock" on the tab Locked IP addresses and "Unblock" on the tab Permanent block list.', 'genready' ),
		);
	}

	/**
	 * The first steps for a rule of All-In-One Security that judges the request and not the visitor. A stranger can
	 * publish a link to the site such as "/?u=https:x". The real Googlebot follows it, and the rule refuses this one
	 * address correctly. Without these steps the owner turns the rule off for everybody. The log of the plugin has
	 * the time, the IP address and the rule, but not the address that was opened, and we keep no text after the "?".
	 * Only the server knows it. When nobody can tell, the rule stays on. "Block request strings" reads only the
	 * path, and we keep the path of most bots.
	 *
	 * @param string $rule Name of the rule in its log.
	 * @return string[]
	 */
	private static function right_or_wrong( string $rule ): array {
		if ( 'Block referrer strings' === $rule ) {
			$first = __( 'First find out if the rule is right. It looks at the page that a visit comes from, not at the bot. If the address of that page has strange text in it, the rule is right.', 'genready' );
			$ask   = __( 'Give your host the time, the time zone of your site and the IP address. Ask from which page the visit came.', 'genready' );
		} elseif ( 'Block request strings' === $rule ) {
			$first = __( 'First find out if the rule is right. It looks at the address that was opened, not at the bot. It reads the part after your domain, and never the text after a "?". Signs such as , : ; or [ in that part are enough for it. Anyone can publish a link to your site with such signs in it. When a bot follows that link, the rule is right to refuse it.', 'genready' );
			$ask   = __( 'If you see "Refused pages" below these steps, the address is in that list. If not, give your host the time, the time zone of your site and the IP address. Ask which address was opened.', 'genready' );
		} else {
			$first = __( 'First find out if the rule is right. It looks at the address that was opened, not at the bot. Anyone can publish a link to your site with strange text in it, for example after a "?". When a bot follows that link, the rule is right to refuse it.', 'genready' );
			$ask   = __( 'Give your host the time, the time zone of your site and the IP address. Ask for the full address that was opened, with the text after the "?".', 'genready' );
		}
		return array(
			$first,
			__( 'Open AIOS, Dashboard, and click the tab Audit logs. Find the entry with this rule at the time of the last refusal. It shows the time and the IP address of the visitor, but not the page.', 'genready' ),
			$ask,
			__( 'If the answer has strange text in it, leave the rule on and stop here. If you cannot find out, leave the rule on too.', 'genready' ),
			__( 'Go on only if a normal page of your site was refused.', 'genready' ),
		);
	}

	/**
	 * What to look at before a rule of All-In-One Security goes off that we do not know.
	 */
	private static function look_first(): string {
		return __( 'Read what the rule protects. If that is the login page, comments or forms, leave the rule on. An AI bot does not need them.', 'genready' );
	}

	/**
	 * The way to a setting on the tab "PHP rules" of All-In-One Security.
	 *
	 * @param string $change What to change there.
	 * @return string[]
	 */
	private static function aios_php_rules( string $change ): array {
		return array(
			__( 'Open AIOS, Firewall, and click the tab PHP rules.', 'genready' ),
			$change,
			__( 'Click Save PHP firewall settings.', 'genready' ),
		);
	}

	/**
	 * Steps for Kadence Security.
	 *
	 * @return string[]
	 */
	private static function kadence(): array {
		return array(
			__( 'Open Security, Firewall, and click Logs. Look for an entry at the time of the last refusal.', 'genready' ),
			__( 'If an address was locked out, click IP Management, then Active Lockouts, and click Release Lockout. Look at Banned IPs there too.', 'genready' ),
			__( 'If the bot is blocked by its name, click Configure, then Ban Users, and remove the bot from "Ban User Agents". Save the settings.', 'genready' ),
		);
	}

	/**
	 * Steps for every other cause.
	 *
	 * @param string $name Name of the plugin, or ''.
	 * @return string[]
	 */
	private static function general( string $name ): array {
		$steps = array(
			'' === $name
				? __( 'Start with your security plugin. Then look at plugins that block bots, countries or fast visitors, and at your theme.', 'genready' )
				/* translators: %s: name of a plugin. */
				: sprintf( __( 'Open the settings of %s.', 'genready' ), $name ),
			__( 'Look for a list of blocked bots, user agents, addresses or countries. A log of blocked visits helps too.', 'genready' ),
			__( 'If one rule blocks it, first look at the address that was refused. If it has strange text in it, for example after a "?", leave the rule on: anyone can send a bot to such an address.', 'genready' ),
			__( 'Take this bot off the list, or allow it. If one rule blocks it, turn off only that rule and leave the rest on.', 'genready' ),
		);

		/* translators: %s: name of a plugin. */
		$steps[] = '' === $name ? __( 'If you do not find it, ask the person who looks after your site. Give them the name of the bot, the error number and the time of the last refusal.', 'genready' ) : sprintf( __( 'If you do not find it, ask the support of %s. Give them the name of the bot, the error number and the time of the last refusal.', 'genready' ), $name );
		return $steps;
	}

	/**
	 * Steps to change .htaccess by hand. They add a line and remove none, so what the file blocks stays blocked.
	 *
	 * @param array $rule Rule of Report::data().
	 * @return string[]
	 */
	private static function edit_file( array $rule ): array {
		$steps   = 1 === preg_match( '/^\s*RewriteCond\b/i', $rule['text'] ) ? self::add_condition( $rule ) : self::unset_variable( $rule );
		$steps[] = __( 'Save the file and open your home page. If you see an error, put the copy back.', 'genready' );
		array_unshift(
			$steps,
			/* translators: %s: name of a file, for example .htaccess. */
			sprintf( __( 'Make a copy of the file %s first. A mistake in it can stop your whole site. If you never changed this file, send these steps to your host or your developer.', 'genready' ), $rule['file'] )
		);
		return $steps;
	}

	/**
	 * Steps for a RewriteCond. One more condition that is false for the bot stops the rule for this bot only.
	 * It works for a list with [OR], for a word such as "bot", and for "everybody except" ("!"). With an [OR]
	 * in the condition above it, the new condition would do nothing.
	 *
	 * @param array $rule Rule of Report::data().
	 * @return string[]
	 */
	private static function add_condition( array $rule ): array {
		$lines = array();
		foreach ( $rule['bots'] as $bot ) {
			$lines[] = "RewriteCond %{HTTP_USER_AGENT} !$bot [NC]";
		}
		return array(
			/* translators: %d: line number. */
			sprintf( __( 'Open the file and go to line %d. Find the first line below it that starts with RewriteRule.', 'genready' ), $rule['line'] ),
			__( 'Look at the last RewriteCond line above that RewriteRule. If OR is in the brackets at its end, take it out: [NC,OR] becomes [NC], and [OR] goes away.', 'genready' ),
			self::with_lines( __( 'Add these lines directly above that RewriteRule. Keep only the lines of the bots that you want to let in.', 'genready' ), $lines ),
		);
	}

	/**
	 * Steps for a SetEnvIf or BrowserMatch. A later line takes the variable away from the bot.
	 *
	 * @param array $rule Rule of Report::data().
	 * @return string[]
	 */
	private static function unset_variable( array $rule ): array {
		$names = self::variables( $rule['text'] );
		$lines = array();
		foreach ( $rule['bots'] as $bot ) {
			$lines[] = "SetEnvIfNoCase User-Agent \"$bot\" !" . implode( ' !', $names ? $names : array( 'NAME' ) );
		}
		$steps = array(
			/* translators: %d: line number. */
			sprintf( __( 'Open the file and go to line %d. The word at its end is the name of a mark that the line gives to the bot. Another line in the file refuses every visitor with this mark.', 'genready' ), $rule['line'] ),
			__( 'Find the last line in the file that gives the same mark. It starts with SetEnvIf or BrowserMatch.', 'genready' ),
			self::with_lines( __( 'Add these lines directly below it. Keep only the lines of the bots that you want to let in.', 'genready' ), $lines ),
		);
		if ( ! $names ) {
			$steps[] = __( 'In the new lines, write the name of the mark in place of NAME. Keep the "!" before it.', 'genready' );
		}
		return $steps;
	}

	/**
	 * The variables that a SetEnvIf or BrowserMatch line sets.
	 *
	 * @param string $text The line, cut at ServerRules::MAX_TEXT.
	 * @return string[] Empty when the end of the line is not there.
	 */
	private static function variables( string $text ): array {
		$is_cut = strlen( $text ) >= ServerRules::MAX_TEXT && '...' === substr( $text, -3 );
		$start  = '/^\s*(?:SetEnvIf(?:NoCase)?\s+\S+|BrowserMatch(?:NoCase)?)\s+(?:"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|(?:\\\\.|[^\s\\\\])+)\s/i';
		if ( $is_cut || 1 !== preg_match( $start, $text, $found ) ) {
			return array();
		}
		preg_match_all( '/(?<=\s)([\w.-]+)(?:=(?:"[^"]*"|\S*))?(?=\s|$)/', ' ' . substr( $text, strlen( $found[0] ) ), $names );
		return $names[1];
	}

	/**
	 * A step with lines for the file, see the comment of the class. The lines look only at the name that a
	 * visitor gives, so the step says that a false bot passes too.
	 *
	 * @param string   $text  The step.
	 * @param string[] $lines Lines.
	 */
	private static function with_lines( string $text, array $lines ): string {
		return $text . ' ' . __( 'Anyone who uses the name of such a bot then passes this rule too.', 'genready' ) . "\n" . implode( "\n", $lines );
	}
}
