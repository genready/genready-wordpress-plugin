<?php
namespace GenReady\Tests\Unit;

use GenReady\Bots\Catalog;
use GenReady\Bots\VisitStore;
use PHPUnit\Framework\TestCase;

/** The promises of readme.txt, and the limits of wordpress.org. */
class ReadmeTest extends TestCase {
	const FILE_BYTES = 10000;

	private function readme(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
	}

	/** Name => text of each section. */
	private function sections(): array {
		$parts = preg_split( '/^== (.+?) ==$/m', $this->readme(), -1, PREG_SPLIT_DELIM_CAPTURE );
		$found = array();
		for ( $i = 1; $i < count( $parts ); $i += 2 ) {
			$found[ $parts[ $i ] ] = $parts[ $i + 1 ];
		}
		return $found;
	}

	/** The text below one "= heading =". */
	private function part( string $heading ): string {
		$this->assertSame( 1, preg_match( '/^= ' . preg_quote( $heading, '/' ) . ' =$(.*?)(?=^=|\z)/ms', $this->readme(), $found ), $heading );
		return $found[1];
	}

	private function assertSays( array $words, string $text ): void {
		foreach ( $words as $word ) {
			$this->assertStringContainsString( $word, $text );
		}
	}

	public function test_the_header_names_this_version_and_the_tested_wordpress(): void {
		$this->assertMatchesRegularExpression( '/^Stable tag: ' . preg_quote( GENREADY_VERSION, '/' ) . '$/m', $this->readme() );
		$this->assertMatchesRegularExpression( '/^Tested up to: 7\.2$/m', $this->readme() );
		$this->assertStringContainsString( '= ' . GENREADY_VERSION . ' =', $this->sections()['Changelog'] );
	}

	public function test_the_listing_leads_with_scan_and_fix(): void {
		$name  = 'GenReady – Get Cited by ChatGPT & AI Search: Scan and Optimize Your Site';
		$short = 'Scan your pages for AI readiness, see what keeps ChatGPT and Perplexity from citing them, and fix it in WordPress. Free scan, no account needed.';
		$this->assertStringStartsWith( "=== $name ===\n", $this->readme() );
		$this->assertStringContainsString( "\n\n$short\n\n== Description ==", $this->readme() );
		$this->assertLessThanOrEqual( 150, strlen( $short ) );
		$this->assertStringContainsString( "\nTags: ai seo, ai search, aeo, generative engine optimization, llms.txt\n", $this->readme() );

		$header = (string) file_get_contents( dirname( __DIR__, 2 ) . '/genready.php' );
		$this->assertStringContainsString( " * Plugin Name:       $name\n", $header );
		$this->assertStringContainsString( " * Description:       $short\n", $header );

		$description = $this->sections()['Description'];
		$this->assertSays( array( '**Scan.**', '**See what is wrong.**', '**Fix it.**', '(paid plan)', 'No tool can promise a citation.' ), $description );
		$order = array();
		foreach ( array( '**Scan.**', '= What the scan checks =', '= Free =', '= Fixes with GenReady Pro and Agency =', '= Also included: see which AI bots visit =' ) as $part ) {
			$order[] = strpos( $description, $part );
		}
		$this->assertNotContains( false, $order );
		$sorted = $order;
		sort( $sorted );
		$this->assertSame( $sorted, $order );
	}

	public function test_the_screenshots_start_with_the_score_and_each_has_a_text(): void {
		preg_match_all( '/^(\d+)\. (.+)$/m', $this->sections()['Screenshots'], $found );
		$this->assertStringStartsWith( 'The AI readiness score', $found[2][0] );
		$this->assertStringStartsWith( 'The "Site issues" tab', $found[2][2] );
		$this->assertStringStartsWith( 'The "AI bots" tab: which AI bots visited your site', $found[2][5] );
		$this->assertStringStartsWith( 'The "AI bots" tab: which AI bot your site refuses', $found[2][6] );
		$files = glob( dirname( __DIR__, 2 ) . '/.wordpress-org/screenshot-*.png' );
		$this->assertSame( range( 1, count( $files ) ), array_map( 'intval', $found[1] ) );
	}

	/** wordpress.org: "having a file larger than 10k may result in errors". */
	public function test_the_file_is_below_10_kb_and_the_old_changelog_has_its_own_file(): void {
		$this->assertLessThan( self::FILE_BYTES, strlen( $this->readme() ) );
		$this->assertSame( 1, preg_match_all( '/^= \d+\.\d+\.\d+ =$/m', $this->sections()['Changelog'] ) );
		$this->assertStringContainsString( 'https://plugins.svn.wordpress.org/genready/trunk/changelog.txt', $this->sections()['Changelog'] );
		$old = (string) file_get_contents( dirname( __DIR__, 2 ) . '/changelog.txt' );
		$this->assertSays( array( '= ' . GENREADY_VERSION . ' =', '= 1.4.2 =', '= 1.4.1 =', '= 1.4.0 =', '= 1.3.1 =', '= 1.3.0 =', '= 1.2.3 =' ), $old );
	}

	public function test_the_old_promise_about_contact_is_gone(): void {
		$this->assertStringNotContainsString( 'it contacts GenReady only when an administrator opens or uses the GenReady page, or deletes the plugin.', $this->readme() );
	}

	public function test_the_listing_names_the_fix_texts_and_the_site_issues(): void {
		$this->assertStringContainsString( '* With a free account: ' . \GenReady\Admin\Page::FREE_SCANS . ' scans a month', file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' ) );
		$this->assertSays( array( 'Most content and crawlability problems also say how to fix them.' ), $this->sections()['Description'] );
		$paid = $this->part( 'Fixes with GenReady Pro and Agency' );
		$this->assertSays( array( 'you can scan your whole site once a week, on genready.ai', '"Site issues" tab' ), $paid );
		$this->assertStringNotContainsString( 'also scan your whole site', $paid );
		$this->assertSays( array( '**The "Site issues" tab**', 'asks GenReady for the last site scan', 'It sends no page content.' ), $this->sections()['External services'] );
	}

	public function test_external_services_describes_the_bot_check(): void {
		$this->assertStringContainsString( 'once a week', $this->sections()['External services'] );
		$this->assertSays(
			array(
				'off until an administrator turns it on',
				'does not store the IP address',
				'older than ' . VisitStore::KEEP_DAYS . ' days',
				'mu-plugins',
				'soon after "Turn on"',
				'after an activation while the check is on',
				'after an update of the plugin',
				'once a week',
				'the IP address of your server and the plugin version',
				'does not receive your site address',
				'Wordfence and All-In-One Security (AIOS)',
			),
			$this->part( 'The "AI bots" check' )
		);
	}

	public function test_the_description_names_the_limits_of_the_bot_check(): void {
		$this->assertSays( array( 'last ' . VisitStore::KEEP_DAYS . ' days', count( Catalog::BOTS ) . ' known', 'off until an administrator turns it on', 'multisite', 'a page cache, your host or Cloudflare', 'the numbers can be too low', 'Google and Bing have no list of pages', 'Meta and ByteDance' ), $this->part( 'Also included: see which AI bots visit' ) );
	}

	public function test_the_answers_say_what_happens_to_the_bot_check(): void {
		$this->assertSays( array( '"AI bots" check stop', 'counts', 'mu-plugins', 'table' ), $this->part( 'What happens if I deactivate or delete the plugin?' ) );
		$this->assertStringNotContainsString( 'Nothing is deleted.', $this->readme() );
	}

	public function test_only_tested_security_plugins_are_named(): void {
		$this->assertSays( array( 'Wordfence', 'All-In-One Security (AIOS)', 'Kadence Security' ), $this->part( 'Which security plugins does the "AI bots" check know?' ) );
		$this->assertDoesNotMatchRegularExpression( '/ninjafirewall|jetpack|really simple|sucuri|malcare|cerber|shield|patchstack/i', $this->readme() );
	}

	public function test_six_sections_and_no_em_dash(): void {
		$this->assertCount( 6, $this->sections() );
		$this->assertStringNotContainsString( "\u{2014}", $this->readme() );
	}
}
