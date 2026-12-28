<?php
/**
 * What the owner changes to let a bot in.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Steps for the plugins that we tested, else general steps. Each step list is the smallest change: allow the
 * bot, or turn off one rule. No step says to end the protection.
 *
 * The names of menus and settings are those of Wordfence 9.2.1, All-In-One Security 5.5.1 and Kadence
 * Security 10.0.10. They stay in English on purpose when a language has no translation of them.
 */
final class FixSteps {
	/** Folder of Kadence Security. */
	const KADENCE = 'better-wp-security';

	/** Names that Kadence Security had. It writes the current one in .htaccess, and old files have the others. */
	const KADENCE_NAMES = array( 'Kadence Security', 'Solid Security', 'iThemes Security', 'Better WP Security' );

	/** All-In-One Security: rule in its log => section and setting in AIOS, Firewall, PHP rules. */
	const AIOS_PHP_RULES = array(
		'Block fake Googlebots'     => array( 'Internet bot settings', 'Block fake Googlebots' ),
		'Bad query strings'         => array( 'URL security', 'Deny bad query strings' ),
		'Advanced character filter' => array( 'String filtering', 'Enable advanced character string filter' ),
		'Proxy comment posting'     => array( 'Comment protection', 'Forbid proxy comment posting' ),
	);

	/** All-In-One Security: rule of the 6G firewall in its log => setting behind "Show advanced options". */
	const AIOS_6G_RULES = array(
		'Block user-agents'      => 'Block user-agents',
		'Block request strings'  => 'Block request strings',
		'Block query strings'    => 'Block query strings',
		'Block referrer strings' => 'Block referrers',
		'Block request methods'  => 'Block request methods',
	);

	/**
	 * The steps for one cause of a line.
	 *
	 * @param string $slug  Plugin folder, or '' for a cause without a name.
	 * @param string $rule  Name of the rule or reason text of the plugin, or ''.
	 * @param bool   $later Whether the answer was 503.
	 * @param string $name  Name of the plugin, for the general steps.
	 * @return string[] Plain text.
	 */
	public static function steps( string $slug, string $rule, bool $later, string $name = '' ): array {
		if ( Report::WORDFENCE === $slug ) {
			$steps = self::wordfence( $rule );
		} elseif ( Report::AIOS === $slug ) {
			$steps = self::aios( $rule );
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
				/* translators: %s: name of a plugin. */
				array_unshift( $steps, sprintf( __( '%s wrote this part of the file. Look in its settings for a list of blocked bots and change it there. If you change the file yourself, the plugin can write the line again.', 'genready' ), $rule['by'] ) );
			}
		}
		$steps[] = __( 'Load this tab again. The warning is gone when the rule no longer fits the bot.', 'genready' );
		return $steps;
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
				__( 'Allow the country that the bot comes from. Wordfence itself recommends to allow the United States, because Google and many other bots are there.', 'genready' ),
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
			__( 'For a firewall rule, click "Add Param to Firewall Allowlist" in the details of the visit, if Wordfence shows it.', 'genready' ),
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
				$steps[1] .= ' ' . __( 'This rule looks up the name that belongs to the address of the visitor. When the lookup fails, it refuses the real Googlebot.', 'genready' );
			}
			return $steps;
		}
		if ( isset( self::AIOS_6G_RULES[ $rule ] ) ) {
			/* translators: %s: name of a setting. */
			return self::aios_php_rules( sprintf( __( 'Click "nG firewall rules", then "Show advanced options", and turn off only "%s".', 'genready' ), self::AIOS_6G_RULES[ $rule ] ) );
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
				__( 'Open AIOS and look in the menus Firewall and Brute Force.', 'genready' ),
				/* translators: %s: name of a rule. */
				sprintf( __( 'Find the rule "%s" and turn off only this rule.', 'genready' ), $rule ),
				__( 'Save the settings of that page.', 'genready' ),
			);
		}
		return array(
			__( 'Open AIOS, Dashboard, and click the tab Audit logs. Look for an entry at the time of the last refusal. It names the rule.', 'genready' ),
			__( 'Turn off only that rule. Most rules are in AIOS, Firewall, on the tab PHP rules.', 'genready' ),
			__( 'If there is no entry, look at the tabs Locked IP addresses and Permanent block list in AIOS, Dashboard. Release the address that was locked at that time.', 'genready' ),
		);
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
			__( 'Take this bot off the list, or allow it. If one rule blocks it, turn off only that rule and leave the rest on.', 'genready' ),
		);

		/* translators: %s: name of a plugin. */
		$steps[] = '' === $name ? __( 'If you do not find it, ask the person who looks after your site. Give them the name of the bot, the error number and the time of the last refusal.', 'genready' ) : sprintf( __( 'If you do not find it, ask the support of %s. Give them the name of the bot, the error number and the time of the last refusal.', 'genready' ), $name );
		return $steps;
	}

	/**
	 * Steps to change a line in .htaccess by hand.
	 *
	 * @param array $rule Rule of Report::data().
	 * @return string[]
	 */
	private static function edit_file( array $rule ): array {
		$is_condition = 1 === preg_match( '/^\s*RewriteCond\b/i', $rule['text'] );
		// A condition with "!" fits everybody except the names in it.
		$is_negated = 1 === preg_match( '/^\s*RewriteCond\s+\S+\s+["\']?!/i', $rule['text'] );

		$steps = array(
			/* translators: %s: name of a file, for example .htaccess. */
			sprintf( __( 'Make a copy of the file %s first. A mistake in it can stop your whole site. If you never changed this file, send these steps to your host or your developer.', 'genready' ), $rule['file'] ),
			/* translators: %d: line number. */
			sprintf( __( 'Open the file and go to line %d.', 'genready' ), $rule['line'] ),
			$is_negated
				? __( 'The "!" means "everybody except". Add the name of the bot that you want to let in to the names in this line, with a "|" between them.', 'genready' )
				: __( 'Take out only the part that fits the bot, and the "|" beside it. A general word such as "bot" or "crawl" fits many bots at once.', 'genready' ),
		);
		if ( $is_condition ) {
			$steps[] = __( 'If no name is left in the line, do not remove this line alone: the RewriteRule below it can then refuse every visitor. Remove that RewriteRule and all RewriteCond lines directly above it together.', 'genready' );
		} else {
			$steps[] = __( 'If the whole line is about this bot, remove the line.', 'genready' );
		}
		$steps[] = __( 'Save the file and open your home page. If you see an error, put the copy back.', 'genready' );
		return $steps;
	}
}
