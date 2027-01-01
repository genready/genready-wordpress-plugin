<?php
namespace GenReady\Tests\Unit;

use GenReady\Bots\Catalog;
use GenReady\Bots\VisitStore;
use PHPUnit\Framework\TestCase;

/** The promises of readme.txt, and the limits of wordpress.org. */
class ReadmeTest extends TestCase {
	/** Most bytes of one section. The directory cuts a section after 2,500 words (5,000 for the answers and the changelog). */
	const SECTION_BYTES = 10000;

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

	public function test_the_listing_leads_with_the_ai_bots(): void {
		$name  = 'GenReady – AI Bot Tracker & AI Search Readiness';
		$short = 'See which AI bots visit your site, which ones your security plugin blocks, and what AI crawlers can read. Free, no account needed.';
		$this->assertStringStartsWith( "=== $name ===\n", $this->readme() );
		$this->assertStringContainsString( "\n\n$short\n\n== Description ==", $this->readme() );
		$this->assertLessThanOrEqual( 150, strlen( $short ) );
		$this->assertStringContainsString( "\nTags: ai bots, ai crawlers, ai search, ai visibility, llms.txt\n", $this->readme() );

		$header = (string) file_get_contents( dirname( __DIR__, 2 ) . '/genready.php' );
		$this->assertStringContainsString( " * Plugin Name:       $name\n", $header );
		$this->assertStringContainsString( " * Description:       $short\n", $header );

		$description = $this->sections()['Description'];
		$this->assertSays( array( '**Who visited.**', '**Who was blocked.**', '**What they can read.**', 'The bot check stays off until you turn it on.' ), $description );
		$this->assertLessThan( strpos( $description, '= Free, no account needed =' ), strpos( $description, '= Which AI bots visit your site' ) );
	}

	public function test_the_screenshots_start_with_the_ai_bots_and_each_has_a_text(): void {
		preg_match_all( '/^(\d+)\. (.+)$/m', $this->sections()['Screenshots'], $found );
		$this->assertStringStartsWith( 'The "AI bots" tab: which AI bots visited your site', $found[2][0] );
		$this->assertStringStartsWith( 'The "AI bots" tab: which AI bot your site refuses', $found[2][1] );
		$files = glob( dirname( __DIR__, 2 ) . '/.wordpress-org/screenshot-*.png' );
		$this->assertSame( range( 1, count( $files ) ), array_map( 'intval', $found[1] ) );
	}

	public function test_the_old_promise_about_contact_is_gone(): void {
		$this->assertStringNotContainsString( 'it contacts GenReady only when an administrator opens or uses the GenReady page, or deletes the plugin.', $this->readme() );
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
		$this->assertSays( array( 'last ' . VisitStore::KEEP_DAYS . ' days', count( Catalog::BOTS ) . ' known', 'off until an administrator turns it on', 'multisite', 'The numbers can be too low on a site with a page cache.', 'your host or by Cloudflare', 'Google and Bing have no list of pages', 'Meta and ByteDance' ), $this->part( 'Which AI bots visit your site, and which ones does it refuse?' ) );
	}

	public function test_the_answers_say_what_happens_to_the_bot_check(): void {
		$this->assertSays( array( 'mu-plugins', 'weekly download', 'counts' ), $this->part( 'What happens if I deactivate the plugin?' ) );
		$this->assertSays( array( 'mu-plugins', 'table' ), $this->part( 'What happens if I delete the plugin?' ) );
		$this->assertStringNotContainsString( 'Nothing is deleted.', $this->readme() );
	}

	public function test_only_tested_security_plugins_are_named(): void {
		$this->assertSays( array( 'Wordfence', 'All-In-One Security (AIOS)', 'Kadence Security' ), $this->part( 'Which security plugins does the "AI bots" check know?' ) );
		$this->assertDoesNotMatchRegularExpression( '/ninjafirewall|jetpack|really simple|sucuri|malcare|cerber|shield|patchstack/i', $this->readme() );
	}

	public function test_no_section_is_too_long_and_no_em_dash(): void {
		$sections = $this->sections();
		$this->assertCount( 6, $sections );
		foreach ( $sections as $name => $text ) {
			$this->assertLessThan( self::SECTION_BYTES, strlen( $text ), $name );
		}
		$this->assertStringNotContainsString( "\u{2014}", $this->readme() );
	}
}
