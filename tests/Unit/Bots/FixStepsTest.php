<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use GenReady\Bots\Catalog;
use GenReady\Bots\FixSteps;
use GenReady\Bots\Logs\AllInOneSecurity;
use GenReady\Bots\ServerRules;
use GenReady\Tests\Fixtures\BotsScreen;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/bots-screen.php';

class FixStepsTest extends TestCase {
	use BotsScreen;

	const AIOS       = 'all-in-one-wp-security-and-firewall';
	const AIOS_RULES = array( 'Block fake Googlebots', 'Blocked user agents', 'Blocked IPs', 'Block user-agents', 'Block request strings', 'Block query strings', 'Block referrer strings', 'Block request methods', 'Bad query strings', 'Advanced character filter', 'A new rule', '' );
	const REASONS    = array( 'UA/Referrer/IP Range not allowed', 'blocked access via country blocking', 'Exceeded the maximum number of requests per minute for crawlers.', 'Exceeded the maximum number of page not found errors per minute for a crawler.', 'Exceeded the maximum global requests per minute for crawlers or humans.', 'Manual block by administrator', '' );

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->stub_texts();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private static function text( string $slug, string $rule = '', bool $later = false, string $name = '' ): string {
		return implode( "\n", FixSteps::steps( $slug, $rule, $later, $name ) );
	}

	/** Every list of steps that the class can give. */
	private function all_steps(): array {
		$lists = array();
		foreach ( array( false, true ) as $later ) {
			foreach ( self::AIOS_RULES as $rule ) {
				$lists[] = FixSteps::steps( self::AIOS, $rule, $later );
			}
			foreach ( self::REASONS as $reason ) {
				$lists[] = FixSteps::steps( 'wordfence', $reason, $later );
			}
			$lists[] = FixSteps::steps( 'better-wp-security', '', $later );
			$lists[] = FixSteps::steps( 'alpha', '', $later, 'Alpha Shield' );
			$lists[] = FixSteps::steps( '', '', $later );
		}
		foreach ( array( '', 'Kadence Security', 'Some Plugin', 'WordPress' ) as $by ) {
			$lists[] = FixSteps::rule_steps( $this->screen_rule( array( 'by' => $by ) ) );
		}
		$lists[] = FixSteps::rule_steps( $this->screen_rule( array( 'text' => 'SetEnvIfNoCase User-Agent "gptbot" bad' ) ) );
		foreach ( AllInOneSecurity::NO_PAGE_RULES as $rule ) {
			$lists[] = FixSteps::steps( self::AIOS, $rule, false );
		}
		foreach ( array( 'cloudflare', 'server', 'loopback' ) as $kind ) {
			$lists[] = FixSteps::address( self::AIOS, $kind );
			$lists[] = FixSteps::address( 'wordfence', $kind );
			$lists[] = FixSteps::steps( self::AIOS, '', false, '', $kind );
		}
		return $lists;
	}

	public function test_no_step_ends_the_protection(): void {
		foreach ( $this->all_steps() as $steps ) {
			$this->assertGreaterThan( 1, count( $steps ) );
			foreach ( $steps as $step ) {
				$this->assertDoesNotMatchRegularExpression( '/deactivat|uninstall|\bdelet/i', $step );
				$this->assertDoesNotMatchRegularExpression( '/(turn off|disable|remove) (the |your )?(wordfence|aios|kadence|plugin|firewall|security plugin|alpha)/i', $step );
				$this->assertDoesNotMatchRegularExpression( '/%\d?\$?[sd]|\x{2014}|!$/u', $step );
			}
		}
	}

	public function test_an_unknown_plugin_gets_general_steps_with_its_name(): void {
		$this->assertStringContainsString( 'Open the settings of Alpha Shield.', self::text( 'alpha', '', false, 'Alpha Shield' ) );
		$this->assertStringContainsString( 'your security plugin', self::text( '' ) );
	}

	public function test_a_rule_of_every_other_plugin_is_looked_at_before_it_goes_off(): void {
		foreach ( array( self::text( 'alpha', '', false, 'Alpha Shield' ), self::text( '' ) ) as $text ) {
			$this->assertStringContainsString( 'look at the address that was refused', $text );
			$this->assertStringContainsString( 'for example after a "?", leave the rule on', $text );
			$this->assertLessThan( strpos( $text, 'turn off only that rule' ), strpos( $text, 'leave the rule on' ) );
		}
	}

	public function test_later_starts_with_the_maintenance_mode(): void {
		foreach ( array( '', 'alpha', 'wordfence', self::AIOS, 'better-wp-security' ) as $slug ) {
			$this->assertStringContainsString( 'maintenance mode', FixSteps::steps( $slug, '', true )[0], $slug );
			$this->assertStringNotContainsString( 'maintenance mode', self::text( $slug ), $slug );
		}
		$this->assertStringContainsString( 'Visitor lockout', FixSteps::steps( self::AIOS, '', true )[0] );
	}

	public function test_the_fake_googlebot_rule_has_a_step_of_its_own(): void {
		$text = self::text( self::AIOS, 'Block fake Googlebots' );
		$this->assertStringContainsString( 'PHP rules', $text );
		$this->assertStringContainsString( 'Internet bot settings', $text );
		$this->assertStringContainsString( 'turn off "Block fake Googlebots"', $text );
	}

	public function test_a_rule_of_all_in_one_security_leads_to_its_setting(): void {
		$this->assertStringContainsString( 'Block & allow lists', self::text( self::AIOS, 'Blocked user agents' ) );
		$this->assertStringContainsString( 'nG firewall rules', self::text( self::AIOS, 'Block request strings' ) );
		$this->assertStringContainsString( 'turn off only "Block referrers"', self::text( self::AIOS, 'Block referrer strings' ) );
		$this->assertStringContainsString( 'Deny bad query strings', self::text( self::AIOS, 'Bad query strings' ) );
		$this->assertStringContainsString( 'Audit logs', self::text( self::AIOS ) );
		$this->assertStringContainsString( '"Unlock"', self::text( self::AIOS ) );
		$this->assertStringContainsString( '"Unblock"', self::text( self::AIOS ) );
		$this->assertStringContainsString( 'a switch of its own', self::text( self::AIOS, 'Block request methods' ) );
		$this->assertStringNotContainsString( 'turn off only "Block request methods"', self::text( self::AIOS, 'Block request methods' ) );
	}

	/** @return array<string,array{string}> */
	public function request_rules(): array {
		$rules = array_merge( array_keys( FixSteps::AIOS_PHP_RULES ), array_keys( FixSteps::AIOS_6G_RULES ) );
		$rules = array_diff( $rules, array( 'Block fake Googlebots' ) );
		return array_combine( $rules, array_map( function ( $rule ) { return array( $rule ); }, $rules ) );
	}

	// Anybody can publish a link such as https://site.example/?u=https:x. The real Googlebot follows it, and the
	// rule refuses this one address correctly. Then the rule must stay on.
	/** @dataProvider request_rules */
	public function test_a_rule_that_judges_the_request_is_looked_at_before_it_goes_off( string $rule ): void {
		$steps = FixSteps::steps( self::AIOS, $rule, false );
		$text  = implode( "\n", $steps );
		$this->assertStringContainsString( 'First find out if the rule is right.', $steps[0] );
		$this->assertStringContainsString( 'not at the bot', $steps[0] );
		$this->assertStringContainsString( 'Audit logs', $steps[1] );
		$this->assertStringContainsString( 'Find the entry with this rule at the time of the last refusal.', $steps[1] );
		$this->assertStringContainsStringIgnoringCase( 'give your host the time, the time zone of your site and the IP address', $steps[2] );
		$this->assertStringContainsString( 'leave the rule on and stop here', $steps[3] );
		$this->assertStringContainsString( 'If you cannot find out, leave the rule on too.', $steps[3] );
		$this->assertStringStartsWith( 'Go on only if a normal page of your site was refused.', $steps[4] );
		$this->assertLessThan( stripos( $text, 'and turn off' ), strpos( $text, 'leave the rule on' ) );
		$this->assertSame( 'Block referrer strings' !== $rule, false !== strpos( $steps[0], 'Anyone can publish a link' ), 'A link cannot choose the page that a bot comes from.' );
	}

	// This rule reads the path only, so the text after the "?" cannot be the reason.
	public function test_the_rule_for_request_strings_asks_for_the_path(): void {
		$steps = FixSteps::steps( self::AIOS, 'Block request strings', false );
		$this->assertStringContainsString( 'never the text after a "?"', $steps[0] );
		$this->assertStringContainsString( '"Refused pages"', $steps[2] );
		$this->assertStringNotContainsString( 'with the text after the "?"', implode( ' ', $steps ) );
		$this->assertStringContainsString( 'with the text after the "?"', self::text( self::AIOS, 'Block query strings' ) );
	}

	public function test_no_step_names_the_setting_of_a_rule_that_fits_no_bot(): void {
		foreach ( AllInOneSecurity::NO_BOT_RULES as $rule ) {
			$this->assertArrayNotHasKey( $rule, FixSteps::AIOS_6G_RULES );
			$this->assertStringContainsString( 'leave the rule on', self::text( self::AIOS, $rule ) );
		}
	}

	public function test_a_rule_that_judges_the_bot_has_no_such_step(): void {
		foreach ( array( 'Block fake Googlebots', 'Blocked user agents', 'Blocked IPs' ) as $rule ) {
			$this->assertStringNotContainsString( 'if the rule is right', self::text( self::AIOS, $rule ), $rule );
		}
	}

	public function test_a_firewall_rule_of_wordfence_is_looked_at_before_an_exception(): void {
		$text = self::text( 'wordfence' );
		$this->assertStringContainsString( 'anyone can send a bot to such an address', $text );
		$this->assertLessThan( strpos( $text, 'Add Param to Firewall Allowlist' ), strpos( $text, 'anyone can send a bot' ) );
	}

	// Such rows do not count (see AllInOneSecurity), so no line names these rules. If one does, the rule stays on.
	public function test_a_rule_that_blocks_no_page_stays_on(): void {
		foreach ( AllInOneSecurity::NO_PAGE_RULES as $rule ) {
			$text = self::text( self::AIOS, $rule );
			$this->assertStringContainsString( 'If that is the login page, comments or forms, leave the rule on.', $text );
			$this->assertLessThan( stripos( $text, 'turn off only' ), strpos( $text, 'leave the rule on' ), $rule );
		}
	}

	public function test_an_unknown_rule_is_looked_at_before_it_goes_off(): void {
		foreach ( array( 'A new rule', '' ) as $rule ) {
			$text = self::text( self::AIOS, $rule );
			$this->assertLessThan( stripos( $text, 'turn off only' ), strpos( $text, 'login page' ), $rule );
		}
	}

	/** The steps for a plugin that sees the address of a proxy. */
	public function test_the_address_setting_is_the_first_step(): void {
		$cloudflare = FixSteps::address( self::AIOS, 'cloudflare' );
		$this->assertSame( 'Open AIOS, Settings, and click the tab Advanced settings.', $cloudflare[0] );
		$this->assertStringContainsString( '"HTTP_CF_CONNECTING_IP"', $cloudflare[1] );
		$this->assertStringContainsString( 'only if every visit comes through Cloudflare', $cloudflare[1] );
		$this->assertStringEndsWith( 'If you do not know, ask your host.', $cloudflare[1] );
		$this->assertStringEndsWith( 'If you do not know, ask your host.', FixSteps::address( 'wordfence', 'cloudflare' )[1] );
		$this->assertSame( 'Click Save settings, also if the right choice is already selected. The firewall of AIOS can still use the old one.', $cloudflare[2] );
		foreach ( array( 'server', 'loopback' ) as $kind ) {
			$this->assertStringContainsString( 'Ask your host', FixSteps::address( self::AIOS, $kind )[1] );
			$this->assertStringNotContainsString( 'HTTP_CF', implode( ' ', FixSteps::address( self::AIOS, $kind ) ) );
		}
		$wordfence = FixSteps::address( 'wordfence', 'cloudflare' );
		$this->assertStringContainsString( '"How does Wordfence get IPs"', $wordfence[0] );
		$this->assertStringContainsString( '"Use the Cloudflare"', $wordfence[1] );
		$this->assertStringContainsString( 'Ask your host', FixSteps::address( 'wordfence', 'server' )[1] );
	}

	public function test_a_refusal_without_a_rule_starts_with_the_address_setting(): void {
		$steps = FixSteps::steps( self::AIOS, '', false, '', 'cloudflare' );
		$this->assertSame( FixSteps::address( self::AIOS, 'cloudflare' ), array_slice( $steps, 0, 3 ) );
		$this->assertStringContainsString( 'name the rule', $steps[3] );
		$this->assertStringNotContainsStringIgnoringCase( 'turn off', implode( ' ', $steps ) );
	}

	public function test_a_reason_of_wordfence_leads_to_its_setting(): void {
		$this->assertStringContainsString( 'Allow the United States first.', self::text( 'wordfence', 'blocked access via country blocking' ) );
		$this->assertStringContainsString( 'Advanced Block', self::text( 'wordfence', 'UA/Referrer/IP Range not allowed' ) );
		$this->assertStringContainsString( "If a crawler's page views exceed", self::text( 'wordfence', self::REASONS[2] ) );
		$this->assertStringContainsString( "If a crawler's pages not found (404s) exceed", self::text( 'wordfence', self::REASONS[3] ) );
		$this->assertStringContainsString( "If anyone's requests exceed", self::text( 'wordfence', self::REASONS[4] ) );
		$this->assertStringContainsString( 'Live Traffic', self::text( 'wordfence' ) );
	}

	public function test_kadence_has_the_lockouts_and_the_list_of_names(): void {
		$text = self::text( 'better-wp-security' );
		$this->assertStringContainsString( 'Release Lockout', $text );
		$this->assertStringContainsString( 'Ban User Agents', $text );
	}

	public function test_a_line_in_htaccess_needs_a_copy_first(): void {
		$steps = FixSteps::rule_steps( $this->screen_rule( array( 'file' => 'wp/.htaccess' ) ) );
		$this->assertStringContainsString( 'Make a copy of the file wp/.htaccess', $steps[0] );
		$this->assertStringContainsString( 'line 41', implode( "\n", $steps ) );
	}

	/** The lines that the steps add. */
	private function added( array $rule ): array {
		foreach ( FixSteps::rule_steps( $rule ) as $step ) {
			if ( false !== strpos( $step, "\n" ) ) {
				return array_slice( explode( "\n", $step ), 1 );
			}
		}
		return array();
	}

	private function find( string $file ): array {
		return ( new ServerRules( '/unused/' ) )->find( $file );
	}

	/** Do what the steps of a RewriteCond say, for one bot. */
	private function follow( string $file, array $rule, string $bot, bool $stray = true ): string {
		$lines = explode( "\n", $file );
		$at    = $rule['line'] - 1;
		while ( 0 !== strpos( trim( $lines[ $at ] ), 'RewriteRule' ) ) {
			++$at;
		}
		if ( $stray ) {
			$lines[ $at - 1 ] = str_replace( array( ',OR]', ' [OR]' ), array( ']', '' ), $lines[ $at - 1 ] );
		}
		$new = preg_grep( '/!' . preg_quote( $bot, '/' ) . ' /', $this->added( $rule ) );
		$this->assertCount( 1, $new, $bot );
		array_splice( $lines, $at, 0, $new );
		return implode( "\n", $lines );
	}

	/** @return array<string,array{string,string}> file, bot */
	public function rewrite_files(): array {
		$rule = "RewriteRule ^ - [F,L]\n";
		return array(
			'one bot in each line, joined with OR' => array( "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} sqlmap [NC,OR]\nRewriteCond %{HTTP_USER_AGENT} ChatGPT-User [NC,OR]\nRewriteCond %{HTTP_USER_AGENT} PerplexityBot [NC]\n$rule", 'ChatGPT-User' ),
			'the last line of the chain'           => array( "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} sqlmap [NC,OR]\nRewriteCond %{HTTP_USER_AGENT} PerplexityBot [NC]\n$rule", 'PerplexityBot' ),
			'a broad word'                         => array( "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} (bot|crawl|spider) [NC]\n$rule", 'Googlebot' ),
			'a stray OR in the last line'          => array( "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} ChatGPT-User [NC,OR]\nRewriteCond %{HTTP_USER_AGENT} PerplexityBot [NC,OR]\n$rule", 'ChatGPT-User' ),
			'a stray OR alone'                     => array( "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} ChatGPT-User [OR]\n$rule", 'ChatGPT-User' ),
			'everybody except'                     => array( "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} !(googlebot|mozilla/5.0.\\(windows) [NC]\n$rule", 'PerplexityBot' ),
			'another condition beside it'          => array( "RewriteEngine On\nRewriteCond %{REQUEST_URI} !^/robots.txt\nRewriteCond %{HTTP_USER_AGENT} bot [NC]\n$rule", 'bingbot' ),
		);
	}

	/** @dataProvider rewrite_files */
	public function test_the_added_line_lets_only_this_bot_in( string $file, string $bot ): void {
		$before = $this->find( $file );
		foreach ( $before as $i => $rule ) {
			if ( ! in_array( $bot, $rule['bots'], true ) ) {
				continue;
			}
			$rule  = $this->screen_rule( $rule );
			$new   = $this->follow( $file, $rule, $bot );
			$after = array_merge( array(), ...array_column( $this->find( $new ), 'bots' ) );
			$this->assertNotContains( $bot, $after );
			$others = array_diff( array_merge( ...array_column( $before, 'bots' ) ), array( $bot ) );
			$this->assertSame( array_values( array_unique( $others ) ), array_values( array_unique( $after ) ), 'The other bots stay blocked.' );
			foreach ( explode( "\n", $file ) as $line ) {
				$this->assertStringContainsString( trim( (string) preg_replace( '/,?\s*\[?,?OR\]/', '', $line ) ), $new, 'No line goes away.' );
			}
			return;
		}
		$this->fail( 'The file does not refuse ' . $bot );
	}

	// Joined with OR, the new line is true for all others, so nothing gets better.
	public function test_a_stray_or_has_a_step_because_the_line_does_nothing_with_it(): void {
		list( $file, $bot ) = $this->rewrite_files()['a stray OR in the last line'];
		$rule               = $this->screen_rule( $this->find( $file )[0] );
		$after              = $this->find( $this->follow( $file, $rule, $bot, false ) );
		$this->assertContains( $bot, $after[0]['bots'] );
		$text = implode( "\n", FixSteps::rule_steps( $rule ) );
		$this->assertStringContainsString( '[NC,OR]', $text );
		$this->assertLessThan( strpos( $text, 'RewriteCond %{HTTP_USER_AGENT} !' ), strpos( $text, '[NC,OR]' ) );
	}

	public function test_every_bot_is_let_in_by_its_own_line(): void {
		$file = "RewriteEngine On\nRewriteCond %{HTTP_USER_AGENT} .\nRewriteRule ^ - [F]\n";
		$rule = $this->screen_rule( $this->find( $file )[0] );
		$this->assertSame( array_keys( Catalog::BOTS ), $rule['bots'] );
		foreach ( $rule['bots'] as $bot ) {
			$this->assertNotContains( $bot, $this->find( $this->follow( $file, $rule, $bot ) )[0]['bots'] );
		}
	}

	/** @return array<string,array{string,string[]}> file, lines that the steps add for ChatGPT-User */
	public function variable_files(): array {
		$deny = "Order Allow,Deny\nAllow from all\nDeny from env=bad_bot\n";
		$new  = array( 'SetEnvIfNoCase User-Agent "ChatGPT-User" !bad_bot' );
		return array(
			'SetEnvIfNoCase'      => array( "SetEnvIfNoCase User-Agent \"(sqlmap|chatgpt)\" bad_bot\nSetEnvIfNoCase User-Agent \"nikto\" bad_bot\n$deny", $new ),
			'the same bot twice'  => array( "SetEnvIfNoCase User-Agent \"chatgpt\" bad_bot\nSetEnvIfNoCase User-Agent \"gpt\" bad_bot\n$deny", $new ),
			'BrowserMatch, value' => array( "BrowserMatchNoCase \"chat gpt|ChatGPT\" bad_bot=1 other !third\n$deny", array( 'SetEnvIfNoCase User-Agent "ChatGPT-User" !bad_bot !other' ) ),
			'no quotes'           => array( "BrowserMatch ChatGPT\\-User bad_bot\n$deny", $new ),
		);
	}

	/** @dataProvider variable_files */
	public function test_a_variable_is_taken_away_from_this_bot_only( string $file, array $want ): void {
		$rule = $this->screen_rule( $this->find( $file )[0] );
		$this->assertContains( 'ChatGPT-User', $rule['bots'] );
		$new = array_values( preg_grep( '/ChatGPT-User/', $this->added( $rule ) ) );
		$this->assertSame( $want, $new );
		$lines = explode( "\n", $file );
		$last  = max( array_keys( preg_grep( '/^(SetEnvIf|BrowserMatch)/', $lines ) ) );
		array_splice( $lines, $last + 1, 0, $new );
		$this->assertNotContains( 'ChatGPT-User', array_merge( array(), ...array_column( $this->find( implode( "\n", $lines ) ), 'bots' ) ) );
	}

	// find() cuts a long line, so the name at its end is not there.
	public function test_a_cut_line_asks_for_the_name_of_the_variable(): void {
		$text = 'SetEnvIfNoCase User-Agent "' . str_repeat( 'sqlmap|', 60 ) . 'chatgpt" bad_bot';
		$rule = $this->screen_rule( $this->find( "$text\nDeny from env=bad_bot\n" )[0] );
		$this->assertStringEndsWith( '...', $rule['text'] );
		$this->assertSame( array( 'SetEnvIfNoCase User-Agent "ChatGPT-User" !NAME' ), $this->added( $rule ) );
		$this->assertStringContainsString( 'in place of NAME', implode( "\n", FixSteps::rule_steps( $rule ) ) );
	}

	public function test_no_step_says_to_remove_a_line(): void {
		foreach ( array( 'RewriteCond %{HTTP_USER_AGENT} bot', 'SetEnvIf User-Agent bot bad' ) as $rule ) {
			$this->assertDoesNotMatchRegularExpression( '/remove|take out only/i', implode( "\n", FixSteps::rule_steps( $this->screen_rule( array( 'text' => $rule ) ) ) ) );
		}
	}

	public function test_a_line_of_a_plugin_is_changed_in_the_plugin(): void {
		$text = implode( "\n", FixSteps::rule_steps( $this->screen_rule( array( 'by' => 'Kadence Security' ) ) ) );
		$this->assertStringContainsString( 'Default Ban List', $text );
		$text = implode( "\n", FixSteps::rule_steps( $this->screen_rule( array( 'by' => 'Some Plugin' ) ) ) );
		$this->assertStringContainsString( 'Some Plugin', explode( "\n", $text )[0] );
		$this->assertLessThan( strpos( $text, 'Make a copy' ), strpos( $text, 'writes the file again' ) );
	}

	// AIOS writes its old name in .htaccess, but the list of plugins has the new one.
	public function test_the_old_name_in_the_marker_becomes_the_name_in_the_list_of_plugins(): void {
		$first = FixSteps::rule_steps( $this->screen_rule( array( 'by' => 'All In One WP Security' ) ) )[0];
		$this->assertStringContainsString( 'Look for All-In-One Security (AIOS) in your list of plugins', $first );
		$this->assertSame( 'Some Plugin', FixSteps::plugin_name( 'Some Plugin' ) );
	}

	// A rule sees only the name, so a false bot passes too.
	public function test_the_added_lines_come_with_a_word_about_false_bots(): void {
		foreach ( array( 'RewriteCond %{HTTP_USER_AGENT} bot', 'SetEnvIf User-Agent bot bad' ) as $text ) {
			$with = array_values( preg_grep( '/\n/', FixSteps::rule_steps( $this->screen_rule( array( 'text' => $text ) ) ) ) );
			$this->assertCount( 1, $with );
			$this->assertStringEndsWith( 'Anyone who uses the name of such a bot then passes this rule too.', explode( "\n", $with[0] )[0] );
		}
	}
}
