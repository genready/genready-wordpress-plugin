<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use GenReady\Bots\FixSteps;
use GenReady\Tests\Fixtures\BotsScreen;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/bots-screen.php';

class FixStepsTest extends TestCase {
	use BotsScreen;

	const AIOS       = 'all-in-one-wp-security-and-firewall';
	const AIOS_RULES = array( 'Block fake Googlebots', 'Blocked user agents', 'Blocked IPs', 'Block user-agents', 'Block request strings', 'Block query strings', 'Block referrer strings', 'Block request methods', 'Bad query strings', 'Advanced character filter', 'Proxy comment posting', 'Cookie based prevent bruteforce', '' );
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
		return $lists;
	}

	public function test_no_step_ends_the_protection(): void {
		foreach ( $this->all_steps() as $steps ) {
			$this->assertGreaterThan( 2, count( $steps ) );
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
		$this->assertStringContainsString( '"Cookie based prevent bruteforce"', self::text( self::AIOS, 'Cookie based prevent bruteforce' ) );
		$this->assertStringContainsString( 'Audit logs', self::text( self::AIOS ) );
	}

	public function test_a_reason_of_wordfence_leads_to_its_setting(): void {
		$this->assertStringContainsString( 'country', self::text( 'wordfence', 'blocked access via country blocking' ) );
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

	// Without its condition a RewriteRule with [F] refuses everybody.
	public function test_a_condition_is_never_removed_alone(): void {
		$text = implode( "\n", FixSteps::rule_steps( $this->screen_rule() ) );
		$this->assertStringContainsString( 'do not remove this line alone', $text );
		$text = implode( "\n", FixSteps::rule_steps( $this->screen_rule( array( 'text' => 'BrowserMatchNoCase gptbot bad' ) ) ) );
		$this->assertStringNotContainsString( 'alone', $text );
	}

	public function test_a_line_that_refuses_everyone_else_gets_the_name_of_the_bot(): void {
		$text = implode( "\n", FixSteps::rule_steps( $this->screen_rule( array( 'text' => 'RewriteCond %{HTTP_USER_AGENT} !googlebot [NC]' ) ) ) );
		$this->assertStringContainsString( 'Add the name of the bot', $text );
	}

	public function test_a_line_of_a_plugin_is_changed_in_the_plugin(): void {
		$text = implode( "\n", FixSteps::rule_steps( $this->screen_rule( array( 'by' => 'Kadence Security' ) ) ) );
		$this->assertStringContainsString( 'Default Ban List', $text );
		$text = implode( "\n", FixSteps::rule_steps( $this->screen_rule( array( 'by' => 'Some Plugin' ) ) ) );
		$this->assertStringContainsString( 'Some Plugin wrote this part of the file', $text );
	}
}
