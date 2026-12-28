<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use GenReady\Bots\Catalog;
use GenReady\Bots\HtaccessReader;
use GenReady\Bots\PatternMatcher;
use GenReady\Bots\ServerRules;
use PHPUnit\Framework\TestCase;

class ServerRulesTest extends TestCase {
	/** @var string[] Temporary folders to remove. */
	private $folders = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		foreach ( $this->folders as $folder ) {
			self::remove_tree( $folder );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	private static function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		if ( is_dir( $path ) ) {
			chmod( $path, 0755 );
			foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) {
				self::remove_tree( $path . '/' . $name );
			}
			rmdir( $path );
		}
	}

	private function folder(): string {
		$path            = sys_get_temp_dir() . '/genready-htaccess-' . bin2hex( random_bytes( 6 ) );
		$this->folders[] = $path;
		mkdir( $path );
		return $path;
	}

	private function fixture( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/htaccess/' . $name . '.txt' );
	}

	private function find( string $content ): array {
		return ( new ServerRules( '/unused/' ) )->find( $content );
	}

	/** The bots (ids) that the findings name, by line. */
	private function bots_by_line( array $found ): array {
		$out = array();
		foreach ( $found as $item ) {
			$out[ $item['line'] ] = $item['bots'];
		}
		return $out;
	}

	// The conditions.

	public function test_a_rewrite_condition_that_refuses(): void {
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} (gpt|perplexity) [NC]\nRewriteRule .* - [F,L]\n" );
		$this->assertCount( 1, $found );
		$this->assertSame( 1, $found[0]['line'] );
		$this->assertSame( 'RewriteCond %{HTTP_USER_AGENT} (gpt|perplexity) [NC]', $found[0]['text'] );
		$this->assertSame( array( 'ChatGPT-User', 'Perplexity-User', 'PerplexityBot', 'GPTBot' ), $found[0]['bots'] );
		$this->assertSame( '', $found[0]['by'] );
	}

	public function test_a_broad_rule(): void {
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} bot|crawl|spider [NC]\nRewriteRule .* - [F]\n" );
		$this->assertContains( 'Googlebot', $found[0]['bots'] );
		$this->assertContains( 'GPTBot', $found[0]['bots'] );
		$this->assertContains( 'DuckAssistBot', $found[0]['bots'] );
		$this->assertNotContains( 'Claude-User', $found[0]['bots'], 'Its text has no bot, crawl or spider.' );
	}

	public function test_a_start_anchor_does_not_match(): void {
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} ^GPTBot [NC]\nRewriteRule .* - [F]\n" ) );
	}

	public function test_a_condition_with_an_exclamation_mark_does_not_name_its_own_bots(): void {
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} !gptbot [NC]\nRewriteRule ^private/ - [F]\n" ) );
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} !gptbot [NC]\nRewriteRule .* - [F]\n" );
		$this->assertNotContains( 'GPTBot', $found[0]['bots'] );
	}

	public function test_case_counts_without_nc(): void {
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} googlebot\nRewriteRule .* - [F]\n" ) );
		$this->assertSame( array( 'Googlebot' ), $this->find( "RewriteCond %{HTTP_USER_AGENT} Googlebot\nRewriteRule .* - [F]\n" )[0]['bots'] );
		$this->assertSame( array( 'Googlebot' ), $this->find( "RewriteCond %{HTTP_USER_AGENT} googlebot [nocase]\nRewriteRule .* - [F]\n" )[0]['bots'] );
	}

	public function test_conditions_joined_with_or_use_the_same_rule(): void {
		$found = $this->find(
			"RewriteCond %{HTTP_USER_AGENT} ccbot [NC,OR]\nRewriteCond %{REMOTE_ADDR} ^203\\.0\\.113\\.1\$ [OR]\nRewriteCond %{HTTP_USER_AGENT} bingbot [NC]\nRewriteRule .* - [F]\n"
		);
		$this->assertSame(
			array(
				1 => array( 'CCBot' ),
				3 => array( 'bingbot' ),
			),
			$this->bots_by_line( $found )
		);
	}

	public function test_a_condition_on_another_variable_does_not_hide_the_user_agent_one(): void {
		$found = $this->find( "RewriteCond %{REQUEST_URI} ^/private\nRewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n" );
		$this->assertSame( array( 2 => array( 'CCBot' ) ), $this->bots_by_line( $found ) );
		$this->assertSame( array(), $this->find( "RewriteCond %{REQUEST_URI} ccbot [NC]\nRewriteRule .* - [F]\n" ) );
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_REFERER} ccbot [NC]\nRewriteRule .* - [F]\n" ) );
	}

	public function test_the_header_form_of_the_variable_counts(): void {
		$this->assertCount( 1, $this->find( "RewriteCond %{HTTP:User-Agent} ccbot [NC]\nRewriteRule .* - [F]\n" ) );
	}

	public function test_a_condition_belongs_to_the_next_rule_only(): void {
		$content = "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule ^a$ /b [L]\nRewriteRule ^c$ - [F]\n";
		$this->assertSame( array(), $this->find( $content ) );
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\n" ) );
	}

	// The refusals.

	/**
	 * @dataProvider flags
	 */
	public function test_refusals( string $flags, bool $refuses ): void {
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - {$flags}\n" );
		$this->assertSame( $refuses ? 1 : 0, count( $found ), $flags );
	}

	public function flags(): array {
		return array(
			array( '[F]', true ),
			array( '[F,L]', true ),
			array( '[L,NC,F]', true ),
			array( '[forbidden]', true ),
			array( '[FORBIDDEN,L]', true ),
			array( '[G]', true ),
			array( '[gone]', true ),
			array( '[R=403]', true ),
			array( '[R=404,L]', true ),
			array( '[L,R=404]', true ),
			array( '[redirect=403]', true ),
			array( '[L]', false ),
			array( '[R=301,L]', false ),
			array( '[R=302]', false ),
			array( '[R]', false ),
			array( '[redirect]', false ),
			array( '[redirect=permanent]', false ),
			array( '[R=200]', false ),
			array( '[END]', false ),
			array( '[NC,QSA]', false ),
			array( '', false ),
		);
	}

	public function test_a_rewrite_to_a_cache_file_is_not_a_refusal(): void {
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule ^(.*) \"/wp-content/cache/\$1/index.html.gz\" [L]\n" ) );
	}

	public function test_a_rewrite_to_an_empty_page_is_not_a_refusal(): void {
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} (builtwith|ccbot) [NC]\nRewriteRule ^ /wp-content/plugins/x/router/empty.html [END]\n" ) );
	}

	// The bots that the rules let pass.

	private function refuse( string $conditions ): string {
		return $conditions . "RewriteRule .* - [F]\n";
	}

	public function test_a_negated_condition_that_is_joined_with_and_takes_its_bots_away(): void {
		$found = $this->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} !Googlebot [NC]\nRewriteCond %{HTTP_USER_AGENT} bot [NC]\n" ) );
		$this->assertCount( 1, $found );
		$this->assertSame( 2, $found[0]['line'] );
		$this->assertNotContains( 'Googlebot', $found[0]['bots'] );
		$this->assertContains( 'bingbot', $found[0]['bots'] );
		$this->assertContains( 'GPTBot', $found[0]['bots'] );
	}

	public function test_a_negated_condition_with_two_bots(): void {
		$found = $this->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} !(googlebot|bingbot) [NC]\nRewriteCond %{HTTP_USER_AGENT} bot|spider|crawl [NC]\n" ) );
		$this->assertNotContains( 'Googlebot', $found[0]['bots'] );
		$this->assertNotContains( 'bingbot', $found[0]['bots'] );
		$this->assertContains( 'GPTBot', $found[0]['bots'] );
	}

	public function test_a_negated_condition_after_the_positive_one(): void {
		$found = $this->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} bot [NC]\nRewriteCond %{HTTP_USER_AGENT} !googlebot [NC]\n" ) );
		$this->assertSame( array( 1 ), array_column( $found, 'line' ) );
		$this->assertNotContains( 'Googlebot', $found[0]['bots'] );
		$this->assertContains( 'bingbot', $found[0]['bots'] );
	}

	public function test_a_negated_condition_that_is_joined_with_or_is_skipped(): void {
		$found = $this->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} !Googlebot [NC,OR]\nRewriteCond %{HTTP_USER_AGENT} bot [NC]\n" ) );
		$this->assertContains( 'Googlebot', $found[0]['bots'] );
		$found = $this->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} bot [NC,OR]\nRewriteCond %{HTTP_USER_AGENT} !Googlebot [NC]\n" ) );
		$this->assertContains( 'Googlebot', $found[0]['bots'] );
	}

	public function test_a_finding_with_no_bot_left_goes_away(): void {
		$this->assertSame( array(), $this->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} !bot [NC]\nRewriteCond %{HTTP_USER_AGENT} bot [NC]\n" ) ) );
		$this->assertSame( array(), $this->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} !googlebot [NC]\nRewriteCond %{HTTP_USER_AGENT} googlebot [NC]\n" ) ) );
		$this->assertSame( array(), $this->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteCond %{HTTP_USER_AGENT} bingbot [NC]\n" ) ), 'Both must be true.' );
	}

	public function test_a_negated_condition_that_cannot_be_tested_takes_all_bots_away_and_says_so(): void {
		foreach ( array( '!(gpt', '!(?:.*.*.*.*.*.*.*)(?:y|z)', '!-f', '!' ) as $pattern ) {
			$rules = new ServerRules( '/unused/' );
			$found = $rules->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} {$pattern}\nRewriteCond %{HTTP_USER_AGENT} bot [NC]\n" ) );
			$this->assertSame( array(), $found, $pattern );
			$this->assertTrue( $rules->incomplete(), $pattern );
		}
	}

	public function test_a_negated_condition_on_another_variable_does_not_take_a_bot_away(): void {
		$found = $this->find( $this->refuse( "RewriteCond %{REQUEST_URI} !^/public\nRewriteCond %{HTTP_USER_AGENT} ccbot [NC]\n" ) );
		$this->assertSame( array( 2 => array( 'CCBot' ) ), $this->bots_by_line( $found ) );
	}

	public function test_an_earlier_rule_that_lets_bots_pass(): void {
		$pass = "RewriteCond %{HTTP_USER_AGENT} (googlebot|bingbot) [NC]\nRewriteRule PATTERN - [L]\n";
		foreach ( array( '.*', '^', '^.*$', '(.*)', '^(.*)$', '.?', '.', '$' ) as $pattern ) {
			foreach ( array( '[L]', '[END]', '[L,NC]' ) as $flags ) {
				$content = str_replace( '[L]', $flags, str_replace( 'PATTERN', $pattern, $pass ) ) . "RewriteCond %{HTTP_USER_AGENT} bot [NC]\nRewriteRule .* - [F]\n";
				$found   = $this->find( $content );
				$this->assertSame( array( 3 ), array_column( $found, 'line' ), $pattern . ' ' . $flags );
				$this->assertNotContains( 'Googlebot', $found[0]['bots'], $pattern . ' ' . $flags );
				$this->assertNotContains( 'bingbot', $found[0]['bots'], $pattern . ' ' . $flags );
				$this->assertContains( 'GPTBot', $found[0]['bots'], $pattern . ' ' . $flags );
			}
		}
	}

	/**
	 * @dataProvider rules_that_pass_nobody
	 */
	public function test_a_rule_that_does_not_let_the_bots_pass( string $rule ): void {
		$content = "RewriteCond %{HTTP_USER_AGENT} (googlebot|bingbot) [NC]\n{$rule}\nRewriteCond %{HTTP_USER_AGENT} bot [NC]\nRewriteRule .* - [F]\n";
		$found   = $this->find( $content );
		$this->assertContains( 'Googlebot', $found[0]['bots'], $rule );
		$this->assertContains( 'bingbot', $found[0]['bots'], $rule );
	}

	public function rules_that_pass_nobody(): array {
		return array(
			'one page' => array( 'RewriteRule ^private/$ - [L]' ),
			'empty path' => array( 'RewriteRule ^$ - [L]' ),
			'a rewrite' => array( 'RewriteRule .* /cache/index.html [L]' ),
			'no stop' => array( 'RewriteRule .* - [NC]' ),
			'a redirect' => array( 'RewriteRule .* - [R=302,L]' ),
			'a chain' => array( 'RewriteRule .* - [C,L]' ),
			'a skip' => array( 'RewriteRule .* - [S=1,L]' ),
		);
	}

	public function test_a_rule_with_a_condition_on_another_variable_does_not_let_a_bot_pass(): void {
		$content = "RewriteCond %{HTTP_USER_AGENT} googlebot [NC]\nRewriteCond %{REMOTE_ADDR} ^203\\.0\\.113\\.\n  RewriteRule .* - [L]\nRewriteCond %{HTTP_USER_AGENT} bot [NC]\nRewriteRule .* - [F]\n";
		$this->assertContains( 'Googlebot', $this->find( $content )[0]['bots'] );
		$content = "RewriteCond %{HTTP_USER_AGENT} googlebot [NC]\nRewriteRule .* - [L]\nRewriteRule .* - [L]\nRewriteCond %{HTTP_USER_AGENT} bot [NC]\nRewriteRule .* - [F]\n";
		$this->assertNotContains( 'Googlebot', $this->find( $content )[0]['bots'] );
	}

	public function test_a_rule_that_lets_bots_pass_counts_only_for_the_rules_after_it(): void {
		$content = "RewriteCond %{HTTP_USER_AGENT} bot [NC]\nRewriteRule .* - [F]\nRewriteCond %{HTTP_USER_AGENT} googlebot [NC]\nRewriteRule .* - [L]\n";
		$this->assertContains( 'Googlebot', $this->find( $content )[0]['bots'] );
	}

	public function test_a_rule_that_lets_bots_pass_does_not_touch_a_variable_of_setenvif(): void {
		$content = "RewriteCond %{HTTP_USER_AGENT} googlebot [NC]\nRewriteRule .* - [L]\nSetEnvIfNoCase User-Agent googlebot bad\nDeny from env=bad\n";
		$this->assertSame( array( 3 => array( 'Googlebot' ) ), $this->bots_by_line( $this->find( $content ) ) );
	}

	public function test_a_negated_condition_in_a_rule_that_lets_bots_pass(): void {
		// Everybody except Googlebot passes; then the rule after it can refuse Googlebot only.
		$content = "RewriteCond %{HTTP_USER_AGENT} !googlebot [NC]\nRewriteRule .* - [L]\nRewriteCond %{HTTP_USER_AGENT} bot [NC]\nRewriteRule .* - [F]\n";
		$found   = $this->find( $content );
		$this->assertSame( array( 'Googlebot' ), $found[0]['bots'] );
	}

	// A rule with only negated conditions.

	public function test_a_rule_with_only_negated_conditions_refuses_all_other_bots(): void {
		$found = $this->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} !Googlebot [NC]\n" ) );
		$this->assertCount( 1, $found );
		$this->assertSame( 1, $found[0]['line'] );
		$this->assertSame( 'RewriteCond %{HTTP_USER_AGENT} !Googlebot [NC]', $found[0]['text'] );
		$this->assertSame( array_values( array_diff( array_keys( Catalog::USER_AGENTS ), array( 'Googlebot' ) ) ), $found[0]['bots'] );
		$two = $this->find( $this->refuse( "RewriteCond %{HTTP_USER_AGENT} !googlebot [NC]\nRewriteCond %{HTTP_USER_AGENT} !bingbot [NC]\n" ) );
		$this->assertSame( array( 1 ), array_column( $two, 'line' ), 'One finding, with the line of the first condition.' );
		$this->assertNotContains( 'bingbot', $two[0]['bots'] );
		$this->assertNotContains( 'Googlebot', $two[0]['bots'] );
		$this->assertCount( 15, $two[0]['bots'] );
	}

	public function test_a_rule_with_only_negated_conditions_is_silent_when_it_is_narrower(): void {
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} !Googlebot [NC]\nRewriteRule ^private/ - [F]\n" ) );
		$this->assertSame( array(), $this->find( "RewriteCond %{REQUEST_URI} ^/private\nRewriteCond %{HTTP_USER_AGENT} !Googlebot [NC]\nRewriteRule .* - [F]\n" ) );
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} !Googlebot [NC]\nRewriteRule .* - [L]\n" ) );
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} !(gpt [NC]\nRewriteRule .* - [F]\n" ), 'A pattern that cannot be tested.' );
	}

	public function test_a_rule_with_only_negated_conditions_respects_the_bots_that_pass(): void {
		$content = "RewriteCond %{HTTP_USER_AGENT} bingbot [NC]\nRewriteRule .* - [L]\nRewriteCond %{HTTP_USER_AGENT} !Googlebot [NC]\nRewriteRule .* - [F]\n";
		$found   = $this->find( $content );
		$this->assertSame( array( 3 ), array_column( $found, 'line' ) );
		$this->assertNotContains( 'bingbot', $found[0]['bots'] );
		$this->assertNotContains( 'Googlebot', $found[0]['bots'] );
	}

	// The scope of the rewrite rules.

	public function test_rewrite_rules_after_rewriteengine_off_are_not_reported(): void {
		$rule = "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$this->assertSame( array(), $this->find( "RewriteEngine Off\n{$rule}" ) );
		$this->assertSame( array(), $this->find( "rewriteengine off\n{$rule}" ) );
		$this->assertSame( array(), $this->find( "{$rule}RewriteEngine Off\n{$rule}" ), 'The last line decides for the whole file.' );
		$this->assertSame( array( 2 => array( 'CCBot' ), 5 => array( 'CCBot' ) ), $this->bots_by_line( $this->find( "RewriteEngine Off\n{$rule}RewriteEngine On\n{$rule}" ) ) );
	}

	public function test_the_last_rewriteengine_line_decides_for_the_whole_file(): void {
		$rule = "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$this->assertSame( array(), $this->find( "{$rule}RewriteEngine Off\n" ), 'A rule before the line is kept, and the last line wins.' );
		$this->assertSame( array( 1 => array( 'CCBot' ) ), $this->bots_by_line( $this->find( "{$rule}RewriteEngine Off\nRewriteEngine On\n" ) ) );
		$this->assertSame( array( 3 => array( 'CCBot' ) ), $this->bots_by_line( $this->find( "RewriteEngine Off\nRewriteEngine On\n{$rule}" ) ) );
	}

	public function test_only_a_rewriteengine_line_outside_a_block_or_in_a_rewrite_block_counts(): void {
		$rule = "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$this->assertSame( array(), $this->find( "<IfModule mod_rewrite.c>\nRewriteEngine Off\n</IfModule>\n{$rule}" ) );
		$this->assertSame( array(), $this->find( "<IfModule rewrite_module>\nRewriteEngine Off\n</IfModule>\n{$rule}" ) );
		$this->assertCount( 1, $this->find( "<IfModule mod_headers.c>\nRewriteEngine Off\n</IfModule>\n{$rule}" ), 'Another module: it does not count.' );
		$this->assertCount( 1, $this->find( "<IfModule mod_headers.c>\n<IfModule mod_rewrite.c>\nRewriteEngine Off\n</IfModule>\n</IfModule>\n{$rule}" ) );
		$this->assertCount( 1, $this->find( "<Files x>\nRewriteEngine Off\n</Files>\n{$rule}" ) );
		$this->assertCount( 1, $this->find( "<IfModule !mod_rewrite.c>\nRewriteEngine Off\n</IfModule>\n{$rule}" ), 'A block that Apache does not run.' );
	}

	public function test_rewrite_rules_in_a_block_for_no_rewrite_module_are_not_reported(): void {
		$rule = "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$this->assertSame( array(), $this->find( "<IfModule !mod_rewrite.c>\n{$rule}</IfModule>\n" ) );
		$this->assertSame( array(), $this->find( "<ifmodule \"!mod_rewrite\">\n<Files x>\n{$rule}</Files>\n</IfModule>\n" ) );
		$this->assertSame( array( 6 => array( 'CCBot' ) ), $this->bots_by_line( $this->find( "<IfModule !mod_rewrite.c>\n</IfModule>\n<IfModule mod_rewrite.c>\nRewriteEngine On\n# x\n{$rule}</IfModule>\n" ) ) , 'The block ended.' );
	}

	// A variable that is removed.

	public function test_a_later_setenvif_that_removes_the_variable_takes_its_bots_away(): void {
		$content = "SetEnvIfNoCase User-Agent bot bad_bot\nSetEnvIfNoCase User-Agent \"Googlebot\" !bad_bot\nDeny from env=bad_bot\n";
		$found   = $this->find( $content );
		$this->assertSame( array( 1 ), array_column( $found, 'line' ) );
		$this->assertNotContains( 'Googlebot', $found[0]['bots'] );
		$this->assertContains( 'bingbot', $found[0]['bots'] );
		$before = $this->find( "SetEnvIfNoCase User-Agent \"Googlebot\" !bad_bot\nSetEnvIfNoCase User-Agent bot bad_bot\nDeny from env=bad_bot\n" );
		$this->assertContains( 'Googlebot', $before[0]['bots'], 'A removal before the set does nothing.' );
		$other = $this->find( "SetEnvIfNoCase User-Agent bot bad_bot\nBrowserMatchNoCase Googlebot !other\nDeny from env=bad_bot\n" );
		$this->assertContains( 'Googlebot', $other[0]['bots'] );
		$all = $this->find( "SetEnvIfNoCase User-Agent googlebot bad_bot\nBrowserMatchNoCase googlebot !bad_bot\nDeny from env=bad_bot\n" );
		$this->assertSame( array(), $all );
	}

	public function test_a_removal_that_cannot_be_tested_takes_all_bots_away_and_says_so(): void {
		$rules = new ServerRules( '/unused/' );
		$found = $rules->find( "SetEnvIfNoCase User-Agent bot bad_bot\nSetEnvIfNoCase User-Agent (gpt !bad_bot\nDeny from env=bad_bot\n" );
		$this->assertSame( array(), $found );
		$this->assertTrue( $rules->incomplete() );
	}

	// The environment variable.

	public function test_setenvif_with_deny_and_with_require(): void {
		$deny = $this->find( "SetEnvIfNoCase User-Agent \"GPTBot\" bad\nOrder Allow,Deny\nAllow from all\nDeny from env=bad\n" );
		$this->assertSame( array( 1 => array( 'GPTBot' ) ), $this->bots_by_line( $deny ) );
		$this->assertSame( 'SetEnvIfNoCase User-Agent "GPTBot" bad', $deny[0]['text'] );
		$req = $this->find( "BrowserMatchNoCase \"(ccbot|bytespider)\" bad_one=1\n<RequireAll>\nRequire all granted\nRequire not env bad_one\n</RequireAll>\n" );
		$this->assertSame( array( 1 => array( 'CCBot', 'Bytespider' ) ), $this->bots_by_line( $req ) );
	}

	public function test_the_refusal_can_come_before_the_variable_and_sit_in_blocks(): void {
		$content = "<IfModule mod_authz_core.c>\n<Files \"*\">\nRequire not env BAD\n</Files>\n</IfModule>\n<IfModule mod_setenvif.c>\nSetEnvIfNoCase User-Agent ccbot bad\n</IfModule>\n";
		$this->assertSame( array( 7 => array( 'CCBot' ) ), $this->bots_by_line( $this->find( $content ) ), 'The names of variables do not depend on case.' );
	}

	public function test_deny_from_env_inside_a_limit_block(): void {
		$content = "SetEnvIfNoCase User-Agent (ccbot) keep_out\n<limit GET POST PUT>\nOrder Allow,Deny\nAllow from all\nDeny from env=keep_out\n</limit>\n";
		$this->assertSame( array( 1 => array( 'CCBot' ) ), $this->bots_by_line( $this->find( $content ) ) );
	}

	public function test_setenvif_without_a_refusal_is_nothing(): void {
		$this->assertSame( array(), $this->find( "SetEnvIfNoCase User-Agent ccbot bad\n" ) );
		$this->assertSame( array(), $this->find( "SetEnvIfNoCase User-Agent ccbot bad\nDeny from env=other\n" ) );
		$this->assertSame( array(), $this->find( "SetEnvIfNoCase User-Agent ccbot bad\nAllow from env=bad\n" ), 'Allow is no refusal.' );
		$this->assertSame( array(), $this->find( "SetEnvIfNoCase User-Agent ccbot bad\nRequire env bad\n" ) );
	}

	public function test_a_variable_that_is_removed_or_a_refusal_for_its_absence_is_skipped(): void {
		$this->assertSame( array(), $this->find( "SetEnvIfNoCase User-Agent ccbot !bad\nDeny from env=bad\n" ) );
		$this->assertSame( array(), $this->find( "SetEnvIfNoCase User-Agent ccbot bad\nDeny from env=!bad\n" ) );
	}

	public function test_setenvif_on_another_attribute_is_skipped(): void {
		$this->assertSame( array(), $this->find( "SetEnvIfNoCase Request_URI ccbot bad\nDeny from env=bad\n" ) );
		$this->assertSame( array(), $this->find( "SetEnvIfNoCase Referer ccbot bad\nDeny from env=bad\n" ) );
	}

	public function test_setenvif_without_nocase_is_case_sensitive(): void {
		$this->assertSame( array(), $this->find( "SetEnvIf User-Agent ccbot bad\nDeny from env=bad\n" ) );
		$this->assertCount( 1, $this->find( "SetEnvIf User-Agent CCBot bad\nDeny from env=bad\n" ) );
		$this->assertCount( 1, $this->find( "BrowserMatch CCBot bad\nDeny from env=bad\n" ) );
	}

	public function test_a_rewrite_condition_on_a_variable_is_not_followed(): void {
		$this->assertSame( array(), $this->find( "SetEnvIfNoCase User-Agent ccbot bad\nRewriteCond %{ENV:bad} 1\nRewriteRule .* - [F]\n" ) );
	}

	// The text of the file.

	public function test_a_comment_line_is_skipped(): void {
		$this->assertSame( array(), $this->find( "# RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n" ) );
		$this->assertSame( array(), $this->find( "  # SetEnvIfNoCase User-Agent ccbot bad\nDeny from env=bad\n" ) );
	}

	public function test_the_directive_names_have_any_case_and_the_parts_any_blanks(): void {
		$found = $this->find( "rewritecond\t%{HTTP_USER_AGENT}\t\"ccbot\"   [NC]\n  REWRITERULE\t.*\t-\t[F]\n" );
		$this->assertSame( array( 1 => array( 'CCBot' ) ), $this->bots_by_line( $found ) );
		$found = $this->find( "SETENVIFNOCASE user-agent ccbot bad\ndeny FROM env=bad\n" );
		$this->assertSame( array( 1 => array( 'CCBot' ) ), $this->bots_by_line( $found ) );
	}

	public function test_a_windows_line_end_is_no_part_of_the_line(): void {
		// With a "\r" left in the flags, [NC] and [F] would not be flags, and nothing would be found.
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} COMMONCRAWL\\.ORG [NC]\r\nRewriteRule .* - [F]\r\n" );
		$this->assertSame( array( 1 => array( 'CCBot' ) ), $this->bots_by_line( $found ) );
		$this->assertSame( 'RewriteCond %{HTTP_USER_AGENT} COMMONCRAWL\\.ORG [NC]', $found[0]['text'] );
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} faq/\\)\$\r\nRewriteRule .* - [F]\r\n" );
		$this->assertSame( array( 'CCBot' ), $found[0]['bots'], 'The end of the line is no part of the pattern.' );
	}

	public function test_a_line_that_ends_in_a_backslash_goes_on(): void {
		$content = "# a comment\nRewriteCond %{HTTP_USER_AGENT} (nothing|\\\n    ccbot) [NC]\nRewriteRule .* - \\\n  [F]\n";
		$found   = $this->find( $content );
		$this->assertSame( array( 2 => array( 'CCBot' ) ), $this->bots_by_line( $found ) );
		$this->assertSame( 'RewriteCond %{HTTP_USER_AGENT} (nothing|ccbot) [NC]', $found[0]['text'] );
	}

	public function test_a_quoted_pattern_holds_blanks_and_quotes(): void {
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} \"(zzz|Gecko\\); compatible)\" [NC]\nRewriteRule .* - [F]\n" );
		$this->assertSame( array( 'ChatGPT-User', 'GPTBot' ), $found[0]['bots'] );
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} \"Gecko\\); compatible\" [NC]\nRewriteRule .* - [F]\n" );
		$this->assertSame( array( 'ChatGPT-User', 'GPTBot' ), $found[0]['bots'] );
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} \"(\\\"|Gecko\\);\\ compatible)\" [NC]\nRewriteRule .* - [F]\n" );
		$this->assertSame( array( 'ChatGPT-User', 'GPTBot' ), $found[0]['bots'] );
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} Gecko\\);\\ compatible [NC]\nRewriteRule .* - [F]\n" );
		$this->assertSame( array( 'ChatGPT-User', 'GPTBot' ), $found[0]['bots'], 'An escaped blank does not end a word.' );
		$found = $this->find( "RewriteCond %{HTTP_USER_AGENT} 'ccbot' [NC]\nRewriteRule .* - [F]\n" );
		$this->assertSame( array( 'CCBot' ), $found[0]['bots'] );
	}

	public function test_the_pattern_can_hold_any_character_that_a_delimiter_could_be(): void {
		$all = "RewriteCond %{HTTP_USER_AGENT} \"(~|#|%|!|@|;|,|`|'|/|CCBot)\" [NC]\nRewriteRule .* - [F]\n";
		$this->assertContains( 'CCBot', $this->find( $all )[0]['bots'] );
		$odd = "RewriteCond %{HTTP_USER_AGENT} (/|~|#|%|@|!)ccbot [NC]\nRewriteRule .* - [F]\n";
		$this->assertSame( array(), $this->find( $odd ), 'No bot text has a symbol before ccbot.' );
		$slash = $this->find( "RewriteCond %{HTTP_USER_AGENT} \"2\\.0 \\(https://commoncrawl\" [NC]\nRewriteRule .* - [F]\n" );
		$this->assertSame( array( 'CCBot' ), $slash[0]['bots'] );
	}

	public function test_a_test_string_that_is_no_regex(): void {
		$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} =CCBot\nRewriteRule .* - [F]\n" ), 'The whole text must be equal.' );
		$text  = Catalog::USER_AGENTS['CCBot'];
		$whole = $this->find( "RewriteCond %{HTTP_USER_AGENT} \"={$text}\"\nRewriteRule .* - [F]\n" );
		$this->assertSame( array( 'CCBot' ), $whole[0]['bots'] );
		$other = $this->find( "RewriteCond %{HTTP_USER_AGENT} \"=" . strtolower( $text ) . "\"\nRewriteRule .* - [F]\n" );
		$this->assertSame( array(), $other, 'Case counts without NC.' );
		$nc = $this->find( "RewriteCond %{HTTP_USER_AGENT} \"=" . strtolower( $text ) . "\" [NC]\nRewriteRule .* - [F]\n" );
		$this->assertSame( array( 'CCBot' ), $nc[0]['bots'] );
		foreach ( array( '<z', '>A', '-f', '-d', '-strmatch *CCBot*', '-eq 5', 'expr "%{REQUEST_URI} =~ /ccbot/"', '"expr ccbot"' ) as $skipped ) {
			$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} {$skipped}\nRewriteRule .* - [F]\n" ), $skipped );
		}
		$this->assertCount( 1, $this->find( "RewriteCond %{HTTP_USER_AGENT} -ccbot [NC,OR]\nRewriteCond %{HTTP_USER_AGENT} -bingbot|bingbot [NC]\nRewriteRule .* - [F]\n" ), 'A word that starts with a hyphen is a pattern.' );
	}

	public function test_an_empty_user_agent_pattern_refuses_nobody(): void {
		foreach ( array( '^$', '^-?$', '""', '"^$"', '^(-|)$' ) as $pattern ) {
			$this->assertSame( array(), $this->find( "RewriteCond %{HTTP_USER_AGENT} {$pattern}\nRewriteRule .* - [F]\n" ), $pattern );
			$this->assertSame( array(), $this->find( "SetEnvIfNoCase User-Agent {$pattern} bad\nDeny from env=bad\n" ), $pattern );
		}
	}

	public function test_the_plugin_name_comes_from_the_markers(): void {
		$content = "# BEGIN Some Plugin\nRewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n# END Some Plugin\n"
			. "# BEGIN WordPress\nRewriteCond %{HTTP_USER_AGENT} bingbot [NC]\nRewriteRule .* - [F]\n# END WordPress\n"
			. "RewriteCond %{HTTP_USER_AGENT} gptbot [NC]\nRewriteRule .* - [F]\n";
		$found   = $this->find( $content );
		$this->assertSame( array( 'Some Plugin', 'WordPress', '' ), array_column( $found, 'by' ) );
		$this->assertSame( array( 2, 6, 9 ), array_column( $found, 'line' ) );
	}

	public function test_a_marker_with_a_note_and_an_end_that_is_no_marker(): void {
		$content = "# BEGIN Kadence Security - Do not modify or remove this line\n# End Abuse Agent Blocking\nRewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$this->assertSame( 'Kadence Security', $this->find( $content )[0]['by'] );
	}

	public function test_after_an_inner_block_ends_the_outer_name_comes_back(): void {
		$content = "# BEGIN Outer\n# BEGIN Inner\n# END Inner\nRewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$this->assertSame( 'Outer', $this->find( $content )[0]['by'] );
		$inner = "# BEGIN Outer\n# BEGIN Inner\nRewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$this->assertSame( 'Inner', $this->find( $inner )[0]['by'] );
	}

	public function test_a_broken_or_slow_pattern_is_skipped_and_the_rest_is_found(): void {
		$content = "RewriteCond %{HTTP_USER_AGENT} (gpt\nRewriteRule .* - [F]\n"
			. "RewriteCond %{HTTP_USER_AGENT} (a+)+\$\nRewriteRule .* - [F]\n"
			. "RewriteCond %{HTTP_USER_AGENT} ^(?:.*.*.*.*.*.*.*)(?:y|z)\nRewriteRule .* - [F]\n"
			. "RewriteCond %{HTTP_USER_AGENT} [abc\nRewriteRule .* - [F]\n"
			. "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$start   = microtime( true );
		$found   = $this->find( $content );
		$this->assertLessThan( 2.0, microtime( true ) - $start );
		$this->assertSame( array( 9 => array( 'CCBot' ) ), $this->bots_by_line( $found ) );
	}

	public function test_the_pcre_settings_come_back(): void {
		$limit = ini_get( 'pcre.backtrack_limit' );
		$jit   = ini_get( 'pcre.jit' );
		$this->find( "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n" );
		$this->assertSame( $limit, ini_get( 'pcre.backtrack_limit' ) );
		$this->assertSame( $jit, ini_get( 'pcre.jit' ) );
	}

	public function test_the_pcre_settings_come_back_when_something_throws(): void {
		$limit = ini_get( 'pcre.backtrack_limit' );
		$jit   = ini_get( 'pcre.jit' );
		$rules = new class( '/unused/' ) extends ServerRules {
			public $seen = array();

			protected function scan( string $content ): array {
				$this->seen = array( ini_get( 'pcre.backtrack_limit' ), ini_get( 'pcre.jit' ) );
				throw new \RuntimeException( 'broken' );
			}
		};
		try {
			$rules->find( 'x' );
			$this->fail( 'The exception must pass.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'broken', $e->getMessage() );
		}
		$this->assertSame( array( '10000', $jit ), $rules->seen, 'The limit is set during the scan. The setting of the JIT is never touched.' );
		$this->assertSame( $limit, ini_get( 'pcre.backtrack_limit' ) );
		$this->assertSame( $jit, ini_get( 'pcre.jit' ) );
	}

	/**
	 * A server that forbids executable memory (Apache of Ubuntu 26.04) gets one warning of PHP in each process: "Allocation of
	 * JIT memory failed". PHP then stops the JIT by itself. Any ini_set() of pcre.jit starts it again, and the
	 * next pattern of anybody gives the next warning. So the pattern itself says that it runs without the JIT.
	 */
	public function test_a_pattern_runs_without_the_jit_and_the_setting_stays(): void {
		$old = ini_set( 'pcre.jit', '1' );
		try {
			$matcher = new PatternMatcher();
			$limits  = $matcher->set_limits();
			$this->assertSame( array( 'pcre.backtrack_limit' ), array_keys( $limits ) );
			$this->assertSame( '1', ini_get( 'pcre.jit' ) );
			// The JIT finds "no match" here. Without it, PCRE stops at the backtrack limit.
			$this->assertNull( $matcher->regex( '.*.*.*[yz]$', false ) );
			$this->assertSame( array( 'CCBot' ), PatternMatcher::ids( (int) $matcher->regex( '(*UTF8)^ccbot', true ) ), 'A pattern can start with its own option.' );
			$matcher->restore_limits( $limits );
		} finally {
			ini_set( 'pcre.jit', (string) $old );
		}
	}

	public function test_10000_bad_lines_end_in_a_short_time_and_say_so(): void {
		$pair    = "RewriteCond %{HTTP_USER_AGENT} ^(?:.*.*.*.*.*.*.*)(?:y|z)\nRewriteRule .* - [F]\n";
		$content = str_repeat( $pair, 10000 ) . "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$this->assertLessThan( ServerRules::MAX_BYTES, strlen( $content ) );
		$rules = new ServerRules( '/unused/' );
		$start = microtime( true );
		$found = $rules->find( $content );
		$this->assertLessThan( 4.0, microtime( true ) - $start );
		$this->assertTrue( $rules->incomplete(), 'The rest was not tested.' );
		$this->assertSame( array(), $found, 'The good rule at the end was not reached.' );
	}

	public function test_a_complete_check_is_not_marked_incomplete(): void {
		$rules = new ServerRules( '/unused/' );
		$rules->find( "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n" );
		$this->assertFalse( $rules->incomplete() );
	}

	public function test_a_file_over_1_mb_is_not_read(): void {
		$line  = "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$big   = $line . str_repeat( "# padding\n", (int) ( ServerRules::MAX_BYTES / 10 ) );
		$rules = new ServerRules( '/unused/' );
		$this->assertSame( array(), $rules->find( $big ) );
		$this->assertTrue( $rules->incomplete() );

		$dir = $this->folder();
		file_put_contents( $dir . '/.htaccess', $big );
		$this->assertSame( '', $rules->read( $dir . '/.htaccess' ), 'Too big: nothing is read.' );
		file_put_contents( $dir . '/.htaccess', $line );
		clearstatcache( true, $dir . '/.htaccess' ); // PHP 7.4 keeps the old size of a file that is written again.
		$this->assertSame( $line, $rules->read( $dir . '/.htaccess' ) );
		$this->assertSame( '', $rules->read( $dir . '/missing' ) );
	}

	public function test_a_long_text_is_cut_and_broken_utf8_comes_back_raw(): void {
		$rule  = "RewriteCond %{HTTP_USER_AGENT} (" . str_repeat( 'x|', 200 ) . "ccbot) [NC]\nRewriteRule .* - [F]\n";
		$found = $this->find( $rule );
		$this->assertLessThanOrEqual( ServerRules::MAX_TEXT + 3, strlen( $found[0]['text'] ) );
		$this->assertSame( '...', substr( $found[0]['text'], -3 ) );

		$broken = "RewriteCond %{HTTP_USER_AGENT} ccbot|\xff\xfe [NC]\nRewriteRule .* - [F]\n";
		$found  = $this->find( $broken );
		$this->assertSame( array( 'CCBot' ), $found[0]['bots'] );
		$this->assertSame( "RewriteCond %{HTTP_USER_AGENT} ccbot|\xff\xfe [NC]", $found[0]['text'] );

		$edge  = "RewriteCond %{HTTP_USER_AGENT} (" . str_repeat( "\u{00e9}", 200 ) . "|ccbot) [NC]\nRewriteRule .* - [F]\n";
		$found = $this->find( $edge );
		$this->assertSame( 1, preg_match( '//u', $found[0]['text'] ), 'The cut does not split a character.' );
	}

	public function test_a_line_that_is_too_long_is_skipped(): void {
		$long = "RewriteCond %{HTTP_USER_AGENT} ccbot|" . str_repeat( 'x', HtaccessReader::MAX_LINE ) . " [NC]\nRewriteRule .* - [F]\n";
		$this->assertSame( array(), $this->find( $long ) );
	}

	// A hostile file.

	/** Time of find() for a file, with the answer. */
	private function timed( string $content ): array {
		$rules = new ServerRules( '/unused/' );
		$start = microtime( true );
		$found = $rules->find( $content );
		return array( microtime( true ) - $start, $found, $rules->incomplete() );
	}

	/**
	 * @dataProvider hostile_files
	 */
	public function test_a_hostile_file_ends_in_a_short_time( string $unit, string $tail, bool $must_stop ): void {
		$content = str_repeat( $unit, intdiv( ServerRules::MAX_BYTES - strlen( $tail ), strlen( $unit ) ) ) . $tail;
		$this->assertLessThanOrEqual( ServerRules::MAX_BYTES, strlen( $content ) );
		list( $seconds, , $incomplete ) = $this->timed( $content );
		$this->assertLessThan( 4.0, $seconds );
		if ( $must_stop ) {
			$this->assertTrue( $incomplete, 'It stopped before the end.' );
		}
	}

	public function hostile_files(): array {
		$files = require dirname( __DIR__, 2 ) . '/fixtures/htaccess-hostile.php';
		$out   = array();
		foreach ( $files as $name => $file ) {
			$out[ $name ] = array( $file[0], $file[1], $file[2] );
		}
		return $out;
	}

	/**
	 * @dataProvider memory_files
	 */
	public function test_a_long_file_needs_little_memory( string $name ): void {
		$script = dirname( __DIR__, 2 ) . '/fixtures/htaccess-memory.php';
		$cmd    = escapeshellarg( PHP_BINARY ) . ' -d memory_limit=48M ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $name ) . ' 2>&1';
		exec( $cmd, $lines, $status ); // phpcs:ignore
		$this->assertSame( 0, $status, $name . ': ' . implode( "\n", $lines ) );
		$result = json_decode( (string) end( $lines ), true );
		$this->assertIsArray( $result, implode( "\n", $lines ) );
		$this->assertLessThanOrEqual( ServerRules::MAX_BYTES, $result['bytes'] );
		$this->assertLessThan( 16 * 1024 * 1024, $result['extra'], $name . ' needs ' . round( $result['extra'] / 1048576, 1 ) . ' MB on top of the text.' );
		$this->assertLessThan( 4.0, $result['seconds'], $name );
	}

	public function memory_files(): array {
		$out = array();
		foreach ( array_keys( require dirname( __DIR__, 2 ) . '/fixtures/htaccess-hostile.php' ) as $name ) {
			$out[ $name ] = array( $name );
		}
		return $out;
	}

	public function test_at_most_50_findings_the_first_in_the_order_of_the_lines(): void {
		$pair  = "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$rules = new ServerRules( '/unused/' );
		$found = $rules->find( str_repeat( $pair, 50 ) );
		$this->assertCount( ServerRules::MAX_FINDINGS, $found );
		$this->assertFalse( $rules->incomplete(), 'Exactly 50 is all of them.' );

		$found = $rules->find( str_repeat( $pair, 60 ) );
		$this->assertCount( 50, $found );
		$this->assertTrue( $rules->incomplete() );
		$this->assertSame( range( 1, 99, 2 ), array_column( $found, 'line' ) );
		$this->assertSame( 'RewriteCond %{HTTP_USER_AGENT} ccbot [NC]', $found[49]['text'] );

		$sets  = str_repeat( "SetEnvIfNoCase User-Agent ccbot bad\n", 55 ) . "Deny from env=bad\n" . str_repeat( $pair, 3 );
		$found = $rules->find( $sets );
		$this->assertSame( range( 1, 50 ), array_column( $found, 'line' ), 'The lines of the sets come first.' );
		$this->assertTrue( $rules->incomplete() );

		$found = $rules->find( str_repeat( $pair, 55 ) . str_repeat( "SetEnvIfNoCase User-Agent ccbot bad\n", 5 ) . "Deny from env=bad\n" );
		$this->assertSame( range( 1, 99, 2 ), array_column( $found, 'line' ) );
		$this->assertTrue( $rules->incomplete() );
	}

	public function test_findings_below_the_limit_are_not_incomplete(): void {
		$rules = new ServerRules( '/unused/' );
		$rules->find( "SetEnvIfNoCase User-Agent ccbot bad\nDeny from env=bad\n" );
		$this->assertFalse( $rules->incomplete() );
	}

	/**
	 * A ServerRules whose time ends at a chosen look at the clock of the scan loop (the first look is
	 * before the first statement of the rule pass, the next ones are before a pattern and every 256 statements).
	 */
	private function rules_that_stop_at_look( int $look ): ServerRules {
		return new class( '/unused/', $look ) extends ServerRules {
			private $look;

			public function __construct( string $abspath, int $look ) {
				$this->look = $look;
				parent::__construct( $abspath );
			}

			protected function new_matcher(): PatternMatcher {
				return new class( $this->look ) extends PatternMatcher {
					private $looks = 0;
					private $stop_at;

					public function __construct( int $stop_at ) {
						$this->stop_at = $stop_at;
						parent::__construct();
					}

					public function out_of_time(): bool {
						if ( ++$this->looks !== $this->stop_at ) {
							return false;
						}
						$this->mark_incomplete();
						return true;
					}
				};
			}
		};
	}

	public function test_a_stop_in_the_rule_pass_keeps_the_findings_before_it_when_the_engine_is_known(): void {
		$content = "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n" . str_repeat( "SetEnvIf User-Agent a b\n", 300 );
		$rules   = $this->rules_that_stop_at_look( 3 );
		$found   = $rules->find( $content );
		$this->assertSame( array( 1 => array( 'CCBot' ) ), $this->bots_by_line( $found ) );
		$this->assertTrue( $rules->incomplete() );
	}

	public function test_a_stop_before_a_rewriteengine_off_gives_no_false_alarm(): void {
		$content = "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n" . str_repeat( "SetEnvIf User-Agent a b\n", 300 ) . "RewriteEngine Off\n";
		$this->assertSame( array(), $this->rules_that_stop_at_look( 3 )->find( $content ), 'The first pass reads the whole file: the engine is off.' );
		// A real, short time: the first pass or the second stops, and the answer is the same.
		$rules = new class( '/unused/' ) extends ServerRules {
			protected function new_matcher(): PatternMatcher {
				return new PatternMatcher( 0.02 );
			}
		};
		$big = "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n" . str_repeat( "# filler\n", 40000 ) . "RewriteEngine Off\n";
		$this->assertSame( array(), $rules->find( $big ) );
	}

	public function test_a_stop_before_the_removal_of_a_variable_gives_no_variable_finding(): void {
		$content = "SetEnvIfNoCase User-Agent bot bad\n" . str_repeat( "SetEnvIf User-Agent a b\n", 300 ) . "SetEnvIfNoCase User-Agent googlebot !bad\nDeny from env=bad\n";
		$rules   = $this->rules_that_stop_at_look( 2 );
		$this->assertSame( array(), $rules->find( $content ) );
		$this->assertTrue( $rules->incomplete() );
		$complete = new ServerRules( '/unused/' );
		$found    = $complete->find( $content );
		$this->assertNotContains( 'Googlebot', $found[0]['bots'] );
		$this->assertFalse( $complete->incomplete() );
	}

	public function test_a_file_with_too_many_set_lines_gives_no_variable_finding(): void {
		$sets    = str_repeat( "SetEnvIfNoCase User-Agent bot bad\n", ServerRules::MAX_SETS + 1 );
		$content = $sets . "SetEnvIfNoCase User-Agent googlebot !bad\nDeny from env=bad\n";
		$rules   = new ServerRules( '/unused/' );
		$this->assertSame( array(), $rules->find( $content ), 'A later removal could be one of the lines that we dropped.' );
		$this->assertTrue( $rules->incomplete() );
		$ok = new ServerRules( '/unused/' );
		$found = $ok->find( str_repeat( "SetEnvIfNoCase User-Agent bot bad\n", ServerRules::MAX_SETS ) . "Deny from env=bad\n" );
		$this->assertCount( ServerRules::MAX_FINDINGS, $found, 'At the limit the lines are still read.' );
	}

	public function test_the_time_limit_covers_the_whole_find(): void {
		$rules = new class( '/unused/' ) extends ServerRules {
			protected function new_matcher(): PatternMatcher {
				return new PatternMatcher( 0.0 );
			}
		};
		$content = str_repeat( "SetEnvIf User-Agent a b\n", 1000 ) . "RewriteCond %{HTTP_USER_AGENT} ccbot [NC]\nRewriteRule .* - [F]\n";
		$this->assertSame( array(), $rules->find( $content ) );
		$this->assertTrue( $rules->incomplete() );
	}

	public function test_the_reader_stops_at_its_deadline(): void {
		$reader = new HtaccessReader();
		$text   = str_repeat( "RewriteRule .* - [F]\n", 2000 );
		$this->assertCount( 2000, iterator_to_array( $reader->statements( $text, microtime( true ) + 60 ), false ) );
		$this->assertFalse( $reader->stopped() );
		$this->assertLessThan( 2000, count( iterator_to_array( $reader->statements( $text, microtime( true ) - 1 ), false ) ) );
		$this->assertTrue( $reader->stopped() );
	}

	// The real files.

	public function test_the_real_blocks_of_step_0(): void {
		$found = $this->find( $this->fixture( 'kadence' ) );
		$this->assertSame( array( 185 => array( 'CCBot' ) ), $this->bots_by_line( $found ) );
		$this->assertSame( 'Kadence Security', $found[0]['by'] );
		$this->assertSame( 'RewriteCond %{HTTP_USER_AGENT} ^CCBot [NC]', $found[0]['text'] );
		foreach ( array( 'aios', 'hmwp', 'wphide', 'supercache', 'rsssl' ) as $name ) {
			$this->assertSame( array(), $this->find( $this->fixture( $name ) ), $name );
		}
	}

	public function test_the_fixtures_hold_no_address_except_the_documentation_range(): void {
		foreach ( glob( dirname( __DIR__, 2 ) . '/fixtures/htaccess/*.txt' ) as $file ) {
			$text = (string) file_get_contents( $file );
			preg_match_all( '/(?<![\d.])(\d{1,3})(?:\\\\?\.)(\d{1,3})(?:\\\\?\.)(\d{1,3})(?:\\\\?\.)(\d{1,3})(?![\d])/', $text, $m, PREG_SET_ORDER );
			foreach ( $m as $address ) {
				$ok = ( '203' === $address[1] && '0' === $address[2] && '113' === $address[3] ) || array( '127', '0', '0', '1' ) === array_slice( $address, 1 );
				$this->assertTrue( $ok, basename( $file ) . ' holds ' . $address[0] );
			}
			$this->assertSame( 0, preg_match( '/[\w.+-]+@[\w-]+\\\\?\.[\w.\\\\-]+/', preg_replace( '/^#.*$/m', '', $text ) ), basename( $file ) . ' holds an address like an email.' );
		}
	}

	// The files.

	private function site( string $home, string $siteurl ): void {
		Monkey\Functions\when( 'get_option' )->alias(
			function ( $name ) use ( $home, $siteurl ) {
				return 'home' === $name ? $home : ( 'siteurl' === $name ? $siteurl : false );
			}
		);
	}

	public function test_files_of_a_normal_site(): void {
		$root = $this->folder();
		$this->site( 'https://example.test', 'https://example.test' );
		$this->assertSame( array(), ( new ServerRules( $root . '/' ) )->files() );
		file_put_contents( $root . '/.htaccess', 'x' );
		$this->assertSame( array( $root . '/.htaccess' ), ( new ServerRules( $root . '/' ) )->files() );
		$this->assertSame( array( $root . '/.htaccess' ), ( new ServerRules( $root ) )->files(), 'A slash at the end is no matter.' );
	}

	public function test_files_of_a_site_in_its_own_folder(): void {
		$root = $this->folder();
		mkdir( $root . '/wp' );
		file_put_contents( $root . '/.htaccess', 'root' );
		file_put_contents( $root . '/wp/.htaccess', 'wp' );
		$this->site( 'https://example.test', 'https://example.test/wp' );
		$this->assertSame( array( $root . '/wp/.htaccess', $root . '/.htaccess' ), ( new ServerRules( $root . '/wp/' ) )->files() );
		$this->site( 'https://example.test/blog/', 'https://example.test/blog/core/' );
		mkdir( $root . '/blog/core', 0777, true );
		file_put_contents( $root . '/blog/.htaccess', 'blog' );
		file_put_contents( $root . '/blog/core/.htaccess', 'core' );
		$this->assertSame( array( $root . '/blog/core/.htaccess', $root . '/blog/.htaccess' ), ( new ServerRules( $root . '/blog/core/' ) )->files() );
	}

	public function test_files_never_leave_the_two_folders(): void {
		$root = $this->folder();
		mkdir( $root . '/wp' );
		file_put_contents( $root . '/.htaccess', 'root' );
		file_put_contents( $root . '/wp/.htaccess', 'wp' );
		// The address of the site does not fit the folder: only the folder of WordPress.
		$this->site( 'https://example.test', 'https://example.test/other' );
		$this->assertSame( array( $root . '/wp/.htaccess' ), ( new ServerRules( $root . '/wp/' ) )->files() );
		// A different site address, or one with a dot path or no value.
		foreach ( array( array( 'https://example.test', 'https://example.test/../wp' ), array( '', '' ), array( false, false ), array( 'https://example.test/a', 'https://example.test' ) ) as $pair ) {
			$this->site( $pair[0], $pair[1] );
			$this->assertSame( array( $root . '/wp/.htaccess' ), ( new ServerRules( $root . '/wp/' ) )->files(), (string) json_encode( $pair ) );
		}
		// A home address that is not above the folder: the subfolder text must end the folder path.
		$this->site( 'https://example.test', 'https://example.test/x/wp' );
		$this->assertSame( array( $root . '/wp/.htaccess' ), ( new ServerRules( $root . '/wp/' ) )->files() );
	}

	public function test_each_file_once_also_with_symbolic_links(): void {
		$root = $this->folder();
		mkdir( $root . '/wp' );
		file_put_contents( $root . '/wp/.htaccess', 'wp' );
		symlink( $root . '/wp/.htaccess', $root . '/.htaccess' );
		$this->site( 'https://example.test', 'https://example.test/wp' );
		$this->assertSame( array( $root . '/wp/.htaccess' ), ( new ServerRules( $root . '/wp/' ) )->files() );
		// The folder of WordPress is a link to the root.
		$other = $this->folder();
		file_put_contents( $other . '/.htaccess', 'one' );
		symlink( $other, $other . '/wp' );
		$this->assertSame( array( $other . '/wp/.htaccess' ), ( new ServerRules( $other . '/wp/' ) )->files() );
	}

	public function test_a_file_that_cannot_be_read_is_skipped_without_a_warning(): void {
		$root = $this->folder();
		$this->site( 'https://example.test', 'https://example.test' );
		$rules = new ServerRules( $root . '/' );

		mkdir( $root . '/.htaccess' ); // A folder with that name.
		$this->assertSame( array(), $rules->files() );
		rmdir( $root . '/.htaccess' );

		symlink( $root . '/gone', $root . '/.htaccess' ); // A broken link.
		$this->assertSame( array(), $rules->files() );
		unlink( $root . '/.htaccess' );

		file_put_contents( $root . '/.htaccess', 'x' );
		chmod( $root . '/.htaccess', 0000 );
		if ( ! is_readable( $root . '/.htaccess' ) ) { // Not as the super user.
			$this->assertSame( array(), $rules->files() );
			$this->assertSame( '', $rules->read( $root . '/.htaccess' ) );
		}
	}

	// The server.

	/**
	 * @dataProvider software
	 */
	public function test_readable_by_server( string $software, bool $expected ): void {
		$this->assertSame( $expected, ( new ServerRules( '/unused/' ) )->readable_by_server( $software ), $software );
	}

	public function software(): array {
		return array(
			array( 'nginx', false ),
			array( 'nginx/1.27.3', false ),
			array( 'NGINX', false ),
			array( 'Apache/2.4.66 (Debian)', true ),
			array( 'LiteSpeed', true ),
			array( 'OpenLiteSpeed', true ),
			array( 'Apache', true ),
			array( '', true ),
			array( 'Something/1.0', true ),
		);
	}
}
