<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Admin\Issues;
use GenReady\Admin\Page;
use GenReady\Admin\Reports;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/fixtures/fix-plan.php';
require_once dirname( __DIR__ ) . '/fixtures/rest-doubles.php';

class ViewsTest extends TestCase {
	const XSS = '<script>alert(1)</script>';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Monkey\Functions\when( 'wp_kses' )->returnArg( 1 );
		$escape = function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); };
		foreach ( array( 'esc_html', 'esc_attr', 'esc_textarea' ) as $fn ) {
			Monkey\Functions\when( $fn )->alias( $escape );
		}
		foreach ( array( 'esc_html__', 'esc_attr__' ) as $fn ) {
			Monkey\Functions\when( $fn )->alias( $escape );
		}
		Monkey\Functions\when( 'esc_html_e' )->alias( function ( $s ) use ( $escape ) { echo $escape( $s ); } );
		Monkey\Functions\when( 'esc_attr_e' )->alias( function ( $s ) use ( $escape ) { echo $escape( $s ); } );
		Monkey\Functions\when( 'esc_url' )->alias( function ( $u ) { return 1 === preg_match( '#^https?://#', (string) $u ) ? htmlspecialchars( (string) $u, ENT_QUOTES ) : ''; } );
		Monkey\Functions\when( 'esc_url_raw' )->returnArg( 1 );
		Monkey\Functions\when( '__' )->returnArg( 1 );
		Monkey\Functions\when( '_n' )->alias( function ( $one, $many, $n ) { return 1 === $n ? $one : $many; } );
		Monkey\Functions\when( 'admin_url' )->alias( function ( $p ) { return 'https://example.com/wp-admin/' . $p; } );
		Monkey\Functions\when( 'wp_date' )->alias(
			function ( $format, $time ) {
				$date = new \DateTime( '@' . $time );
				$date->setTimezone( new \DateTimeZone( 'Europe/Sofia' ) ); // The site's time zone.
				return $date->format( $format );
			}
		);
		Monkey\Functions\when( 'get_option' )->justReturn( 'Y-m-d' );
		Monkey\Functions\when( 'number_format_i18n' )->alias( 'number_format' );
		Monkey\Functions\when( 'checked' )->alias( function ( $a, $b = true, $echo = true ) { $out = $a === $b ? ' checked="checked"' : ''; if ( $echo ) { echo $out; } return $out; } );
		Monkey\Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Monkey\Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Monkey\Functions\when( 'home_url' )->alias( function ( $p = '' ) { return 'https://example.com' . $p; } );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function assert_safe( string $html ): void {
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'onclick', strtolower( $html ) );
	}

	public function test_overview_escapes_report_text(): void {
		$report = Reports::summarize( report_fixture() );
		$html   = Page::view(
			'overview',
			array(
				'connected' => true,
				'state'     => array(
					'state'  => 'complete',
					'report' => $report,
				),
			)
		);
		$this->assert_safe( $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html, 'markdown and reasons are shown as text' );
		$this->assertStringContainsString( 'aria-label="AI Readiness: 72 of 100"', $html );
		$this->assertStringContainsString( 'Agents 2/8 +3', $html );
		$this->assertStringContainsString( 'AI crawlers that do not run JavaScript miss 42% of this page.', $html );
		$this->assertStringContainsString( 'width="1280" height="800"', $html );
		$this->assertStringContainsString( '#genready-jsonld', $html );
		$this->assertStringContainsString( '#genready-llms', $html );
		$this->assertStringContainsString( 'https://genready.ai/report/11111111-2222-3333-4444-555555555555', $html );
	}

	private function overview( array $report ): string {
		return Page::view( 'overview', array( 'connected' => true, 'state' => array( 'state' => 'complete', 'report' => $report ) ) );
	}

	public function test_the_comparison_escapes_the_names_and_its_lists_are_closed(): void {
		$view = array( 'connected' => true, 'state' => array( 'state' => 'complete', 'report' => Reports::summarize( report_fixture() ) ) );
		$this->assertStringNotContainsString( 'genready-progress', Page::view( 'overview', $view ) );
		$html = Page::view( 'overview', $view + array( 'progress' => array( 'text' => 'Higher', 'tone' => 'up', 'note' => 'A note', 'lists' => array( array( 'label' => '1 problem solved', 'names' => array( '<script>alert(1)</script>' ) ) ) ) ) );
		$this->assert_safe( $html );
		$this->assertStringContainsString( '<li>&lt;script&gt;alert(1)&lt;/script&gt;</li>', $html );
		$this->assertStringContainsString( '<details class="genready-progress__list"><summary>1 problem solved</summary>', $html );
		$this->assertStringContainsString( 'genready-progress__text--up', $html );
		$this->assertStringContainsString( 'A note', $html );
	}

	public function test_a_problem_says_how_to_fix_it(): void {
		$fixture                           = report_fixture();
		$fixture['fixChecklist'][0]['fix'] = "Add one <h1>.\nThen scan again.";
		$html                              = $this->overview( Reports::summarize( $fixture ) );
		$this->assert_safe( $html );
		$this->assertSame( 1, substr_count( $html, '<details class="genready-how">' ), 'one line, for the one problem with a fix text' );
		$this->assertStringContainsString( '<summary>How to fix</summary>', $html );
		$this->assertStringContainsString( "Add one &lt;h1&gt;.\nThen scan again.", $html );
	}

	public function test_a_passed_check_and_a_check_without_a_fix_text_have_no_line(): void {
		$fixture                 = report_fixture();
		$fixture['fixChecklist'] = array(
			array( 'metric' => 'Facts & Details', 'problem' => 'P', 'fix' => 'F' ), // This check passes.
			array( 'metric' => 'Schema Markup', 'problem' => 'P', 'fix' => '' ),
		);
		$this->assertStringNotContainsString( 'genready-how', $this->overview( Reports::summarize( $fixture ) ) );
	}

	public function test_the_fix_text_belongs_to_the_shown_problem_and_has_a_limit(): void {
		$fixture                 = report_fixture();
		$fixture['fixChecklist'] = array(
			array( 'metric' => 'Schema Markup', 'problem' => 'First', 'fix' => str_repeat( 'a', 1200 ) ),
			array( 'metric' => 'Schema Markup', 'problem' => 'Second', 'fix' => 'Second fix' ),
		);
		$checks = array_column( Reports::summarize( $fixture )['sections']['content'], null, 'name' );
		$this->assertSame( 'First', $checks['Schema Markup']['reason'] );
		$this->assertSame( str_repeat( 'a', 1000 ), $checks['Schema Markup']['how'] );
	}

	/** server/config/metricRegistry.ts names these checks differently from shared/fixChecklist.ts. */
	public function test_a_check_finds_its_fix_when_the_checklist_has_another_name(): void {
		$fixture                      = report_fixture();
		$fixture['scores']['details'] = array(
			'https'              => array( 'name' => 'HTTPS Security', 'verdict' => 'fail', 'description' => 'D' ),
			'ai_meta_directives' => array( 'name' => 'Meta Tags', 'verdict' => 'fail', 'description' => 'D' ),
			'paywall'            => array( 'name' => 'Paywall Block', 'verdict' => 'fail', 'description' => 'D' ),
			'xml_sitemap'        => array( 'name' => 'Site Map', 'verdict' => 'fail', 'description' => 'D' ),
		);
		$fixture['fixChecklist']      = array();
		foreach ( array( 'HTTPS', 'Meta Tag Restrictions', 'Paywall', 'Site Map' ) as $metric ) {
			$fixture['fixChecklist'][] = array( 'metric' => $metric, 'problem' => "Problem of $metric", 'fix' => "Fix of $metric" );
		}
		$checks = Reports::summarize( $fixture )['sections']['crawlability'];
		$this->assertSame( array( 'HTTPS Security', 'Meta Tags', 'Paywall Block', 'Site Map' ), array_column( $checks, 'name' ) );
		$this->assertSame( array( 'Fix of HTTPS', 'Fix of Meta Tag Restrictions', 'Fix of Paywall', 'Fix of Site Map' ), array_column( $checks, 'how' ) );
		$this->assertSame( 'Problem of HTTPS', $checks[0]['reason'] );
	}

	public function test_a_fix_text_of_the_wrong_type_gives_no_line(): void {
		$this->assertSame( array( '', '', 'A' ), array( Reports::how( null ), Reports::how( array( 'x' ) ), Reports::how( " A\n" ) ) );
	}

	public function test_a_report_that_an_older_version_cached_still_shows(): void {
		$report = Reports::summarize( report_fixture() );
		foreach ( $report['sections'] as $name => $checks ) {
			foreach ( array_keys( $checks ) as $i ) {
				unset( $report['sections'][ $name ][ $i ]['how'] );
			}
		}
		$html = $this->overview( $report );
		$this->assertStringContainsString( 'genready-check__reason', $html );
		$this->assertStringNotContainsString( 'genready-how', $html );
	}

	public function test_overview_drops_a_screenshot_url_that_is_not_http(): void {
		$fixture                            = report_fixture();
		$fixture['aiView']['screenshotUrl'] = 'javascript:alert(1)';
		$report                             = Reports::summarize( $fixture );
		$this->assertNull( $report['ai_view']['screenshot'] );
		$html = Page::view(
			'overview',
			array(
				'connected' => true,
				'state'     => array(
					'state'  => 'complete',
					'report' => $report,
				),
			)
		);
		$this->assertStringNotContainsString( 'javascript:', $html );
	}

	private function overview_for( array $report ): string {
		return Page::view(
			'overview',
			array(
				'connected' => true,
				'state'     => array(
					'state'  => 'complete',
					'report' => $report,
				),
			)
		);
	}

	public function test_ai_text_is_formatted_with_the_raw_text_behind_a_toggle(): void {
		$html = $this->overview_for( Reports::summarize( report_fixture() ) );
		$this->assertStringContainsString( 'data-genready-text="formatted"', $html );
		$this->assertStringContainsString( '<h3>Home</h3>', $html );
		$this->assertMatchesRegularExpression( '#<pre class="genready-ai-text" data-genready-text="raw" tabindex="0" hidden>\# Home#', $html );
		$this->assertStringContainsString( 'data-genready-toggle="raw-text"', $html );
		$this->assertStringContainsString( 'Show the raw text', $html );
	}

	public function test_a_new_report_without_screenshot_shows_the_wait_line_first(): void {
		$fixture                            = report_fixture( array( 'completedAt' => gmdate( 'Y-m-d\TH:i:s.000\Z', time() - 10 ) ) );
		$fixture['aiView']['screenshotUrl'] = null;
		$html                               = $this->overview_for( Reports::summarize( $fixture ) );
		$this->assertStringContainsString( 'data-genready-screenshot-wait', $html );
		$this->assertStringContainsString( 'Making the screenshot…', $html );
		$this->assertStringNotContainsString( 'This scan has no screenshot.', $html );
		$this->assertMatchesRegularExpression( '#<div class="genready-shot-frame">\s*<p class="genready-wait" data-genready-screenshot-wait#', $html );
	}

	public function test_the_score_and_the_screenshot_share_one_card_and_the_text_has_its_own(): void {
		$html  = $this->overview_for( Reports::summarize( report_fixture() ) );
		$hero  = strpos( $html, 'class="genready-card genready-hero"' );
		$score = strpos( $html, 'id="genready-score-title"' );
		$shot  = strpos( $html, 'id="genready-shot-title"' );
		$text  = strpos( $html, 'class="genready-card genready-aiview"' );
		$this->assertNotFalse( $hero );
		$this->assertTrue( $hero < $score && $score < $shot && $shot < $text, 'score, then screenshot, then the AI text card' );
		$this->assertStringContainsString( 'Homepage screenshot', $html );
		$this->assertStringNotContainsString( 'data-genready-view', $html, 'no Screenshot / What AI reads toggle' );
		$this->assertStringNotContainsString( 'data-genready-panel', $html );
	}

	public function test_the_overview_lists_failures_first_in_each_section(): void {
		$html = $this->overview_for( Reports::summarize( report_fixture() ) );
		$this->assertLessThan( strpos( $html, 'Facts &amp; Details' ), strpos( $html, '<strong>Schema Markup</strong>' ) );
		$this->assertLessThan( strpos( $html, '<strong>AI Access Rules</strong>' ), strpos( $html, '<strong>LLM File</strong>' ) );
	}

	public function test_an_old_report_without_screenshot_says_so(): void {
		$fixture                            = report_fixture();
		$fixture['aiView']['screenshotUrl'] = null;
		$html                               = $this->overview_for( Reports::summarize( $fixture ) );
		$this->assertStringNotContainsString( 'data-genready-screenshot-wait', $html );
		$this->assertStringContainsString( 'This scan has no screenshot.', $html );
	}

	public function test_overview_states_without_a_report(): void {
		foreach ( array( array( 'state' => 'none' ), array( 'state' => 'pending' ), array( 'state' => 'failed', 'message' => self::XSS ), array( 'state' => 'error', 'message' => self::XSS ) ) as $state ) {
			$html = Page::view(
				'overview',
				array(
					'connected' => true,
					'state'     => $state,
				)
			);
			$this->assert_safe( $html );
		}
	}

	// Spec delta 11: "Scan again" can scan any page, so the connected text names no page.
	public function test_a_running_scan_has_the_same_text_with_and_without_a_connection(): void {
		foreach ( array( true, false ) as $connected ) {
			$html = Page::view( 'overview', array( 'connected' => $connected, 'state' => array( 'state' => 'pending' ) ) );
			$this->assertStringContainsString( 'Analyzing the page…</p>', $html );
			// The account card names the home page for the verification tag. That text is not the scan text.
			$scan_text = preg_replace( '#<section class="genready-card genready-account".*?</section>#s', '', $html );
			$this->assertStringNotContainsString( 'home page', $scan_text );
		}
	}

	// PHP L1: wp_date() shows the date in the site's time zone; date_i18n() showed the UTC date.
	public function test_the_scan_date_is_in_the_site_time_zone(): void {
		$report = Reports::summarize( report_fixture( array( 'completedAt' => '2026-10-08T22:30:00.000Z' ) ) );
		$html   = Page::view( 'overview', array( 'connected' => true, 'state' => array( 'state' => 'complete', 'report' => $report ) ) );
		$this->assertStringContainsString( 'Scanned on 2026-10-09', $html, '01:30 in Sofia' );
	}

	public function test_fixes_view_escapes_card_text(): void {
		$card = array(
			'kind'       => 'robots',
			'title'      => 'robots.txt',
			'state'      => 'applied',
			'state_text' => 'Applied',
			'message'    => self::XSS,
			'blocked'    => false,
			'applied'    => true,
			'versions'   => array( self::XSS ),
			'live'       => array(
				'state'   => 'different',
				'message' => self::XSS,
			),
			'live_check' => true,
			'mode'       => 'virtual',
			'tagline'    => '',
		);
		$llms               = $card;
		$llms['kind']       = 'llms';
		$llms['title']      = 'llms.txt';
		$llms['tagline']    = self::XSS;
		$jsonld             = $card;
		$jsonld['kind']     = 'jsonld';
		$jsonld['title']    = 'JSON-LD';
		$jsonld['live']     = null;
		$jsonld['live_check'] = false;
		$html               = Page::view(
			'fixes',
			array(
				'connected' => true,
				'cards'     => array( $card, $llms, $jsonld ),
			)
		);
		$this->assert_safe( $html );
		$this->assertStringContainsString( 'id="genready-robots"', $html );
		$this->assertStringContainsString( 'id="genready-llms"', $html );
		$this->assertStringContainsString( 'id="genready-jsonld"', $html );
		$this->assertStringContainsString( 'role="status"', $html );
		$this->assertSame( 2, substr_count( $html, 'data-genready-action="download">' ), 'robots and llms offer the download when WordPress cannot write; JSON-LD has none' );
	}

	public function test_connection_view_escapes_account_text(): void {
		$html = Page::view(
			'connection',
			array(
				'connected' => true,
				'account'   => array(
					'method'    => 'oauth',
					'plan'      => self::XSS,
					'site_name' => self::XSS,
					'hostname'  => 'example.com',
					'verified'  => false,
				),
				'tag_on'    => true,
			)
		);
		$this->assert_safe( $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );

		$html = Page::view(
			'connection',
			array(
				'connected' => false,
				'account'   => null,
				'tag_on'    => false,
			)
		);
		$this->assert_safe( $html );
		$this->assertStringContainsString( 'https://genready.ai/terms', $html );
		$this->assertStringContainsString( 'https://genready.ai/privacy', $html );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="genready-send-email"[^>]*>/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<input type="checkbox" id="genready-send-email"[^>]*checked/', $html, 'the email box is off by default' );
	}

	public function test_the_account_tab_can_remove_the_tag_and_add_it_back(): void {
		foreach ( array( true, false ) as $tag_on ) {
			$html = Page::view(
				'connection',
				array(
					'connected' => true,
					'account'   => array(
						'method'    => 'oauth',
						'plan'      => 'free',
						'site_name' => '',
						'hostname'  => 'example.com',
						'verified'  => true,
					),
					'tag_on'    => $tag_on,
				)
			);
			// Both states are on the page, so the script can switch them without a reload.
			$this->assertStringContainsString( '<div data-genready-field="tag-on"' . ( $tag_on ? '>' : ' hidden>' ), $html );
			$this->assertStringContainsString( '<div data-genready-field="tag-off"' . ( $tag_on ? ' hidden>' : '>' ), $html );
			$this->assertStringContainsString( 'Your home page has the GenReady verification tag. The tag proves that you own this site. It stays after you disconnect.', $html );
			$this->assertStringContainsString( 'GenReady checks the tag about once a week. Without the tag, the site loses its verified status.', $html, 'the admin reads the result before the click' );
			$this->assertStringContainsString( 'data-genready-action="remove-tag">Remove the verification tag</button>', $html );
			$this->assertStringContainsString( 'Your home page does not have the verification tag. GenReady needs the tag to keep the site verified.', $html );
			$this->assertStringContainsString( 'data-genready-action="add-tag">Add the verification tag</button>', $html );
			$this->assertStringNotContainsString( 'Verify now', $html, 'a verified site has no Verify now button' );
		}
	}

	// Kris 2026-11-12: say how many scans a connection gives, and remind of them at Disconnect.
	public function test_the_account_tab_shows_the_scans_of_the_plan_and_names_them_at_disconnect(): void {
		$account = array(
			'method'    => 'oauth',
			'plan'      => 'free',
			'credits'   => array( 'limit' => 25, 'remaining' => 22 ),
			'site_name' => '',
			'hostname'  => 'example.com',
			'verified'  => true,
		);
		$html    = Page::view( 'connection', array( 'connected' => true, 'account' => $account, 'tag_on' => true ) );
		$this->assertStringContainsString( '<th scope="row">Scans this month</th>', $html );
		$this->assertStringContainsString( '<td data-genready-field="credits">22 of 25 left</td>', $html );
		$this->assertStringContainsString( 'data-genready-confirm="Disconnect GenReady? Without a connection, the plugin cannot use the 25 scans a month of your plan. Applied fixes stay. Your recent scans come back when you connect this account again."', $html );
		$this->assertStringContainsString( '<p class="description">Without a connection, the plugin cannot use the 25 scans a month of your plan.', $html );

		$account['credits'] = array( 'limit' => null, 'remaining' => null );
		$html               = Page::view( 'connection', array( 'connected' => true, 'account' => $account, 'tag_on' => true ) );
		$this->assertStringContainsString( '<td data-genready-field="credits">No monthly limit</td>', $html );
		$this->assertStringContainsString( 'the plugin cannot use the scans of your GenReady plan.', $html );

		$account['credits'] = null;
		$html               = Page::view( 'connection', array( 'connected' => true, 'account' => $account, 'tag_on' => true ) );
		$this->assertStringNotContainsString( 'Scans this month', $html, 'no row when GenReady did not say' );
	}

	public function test_the_connect_texts_name_the_scans_of_a_free_account(): void {
		$html = Page::view( 'connection', array( 'connected' => false, 'account' => null, 'tag_on' => false ) );
		$this->assertStringContainsString( 'A free GenReady account includes 100 scans a month for any page on this site.', $html );
		$html = Page::view( 'banner', array( 'email' => '' ) );
		$this->assertStringContainsString( 'A free account includes 100 scans a month for any page on this site.', $html );
	}

	public function test_fixes_view_hides_the_file_action_when_the_site_may_not_write(): void {
		$llms = array(
			'kind'       => 'llms',
			'title'      => 'llms.txt',
			'state'      => 'applied',
			'state_text' => 'Applied',
			'message'    => '',
			'blocked'    => false,
			'applied'    => true,
			'versions'   => array(),
			'live'       => array(
				'state'   => 'no_route',
				'message' => 'Your server does not pass /llms.txt to WordPress.',
			),
			'live_check' => true,
			'mode'       => 'virtual',
			'tagline'    => '',
			'can_write'  => true,
			'as_file'    => false,
		);
		$html = Page::view( 'fixes', array( 'connected' => true, 'cards' => array( $llms ) ) );
		$this->assertStringContainsString( 'data-genready-action="as-file" hidden>', $html );
		$llms['as_file'] = true;
		$html            = Page::view( 'fixes', array( 'connected' => true, 'cards' => array( $llms ) ) );
		$this->assertStringContainsString( 'data-genready-action="as-file">', $html );
	}

	public function test_apply_is_the_primary_action_and_undo_shows_only_when_applied(): void {
		$card = array( 'kind' => 'robots', 'title' => 'robots.txt', 'state' => 'not_applied', 'state_text' => 'Not applied', 'message' => '', 'blocked' => false, 'applied' => false, 'versions' => array(), 'live' => null, 'live_check' => false, 'can_write' => true );
		$html = Page::view( 'fixes', array( 'connected' => true, 'cards' => array( $card ) ) );
		$this->assertMatchesRegularExpression( '#<button type="button" class="button button-primary" data-genready-action="apply">Apply</button>\s*<button type="button" class="button" data-genready-action="preview">Preview</button>#', $html );
		$this->assertStringContainsString( 'data-genready-action="undo" hidden>', $html );
		$card['applied'] = true;
		$html            = Page::view( 'fixes', array( 'connected' => true, 'cards' => array( $card ) ) );
		$this->assertStringContainsString( 'data-genready-action="undo">Undo</button>', $html );
	}

	// Fix round A, G5 L3: the screenshot comes only from GenReady's own host.

	/**
	 * @dataProvider screenshot_urls
	 */
	public function test_screenshot_url_must_come_from_the_api_host( string $url, string $base, ?string $expected ): void {
		$this->assertSame( $expected, Reports::screenshot_url( $url, $base ) );
	}

	public function screenshot_urls(): array {
		return array(
			'same host, https'          => array( 'https://genready.ai/screenshots/a.png', 'https://genready.ai', 'https://genready.ai/screenshots/a.png' ),
			'host case'                 => array( 'https://GenReady.ai/a.png', 'https://genready.ai', 'https://GenReady.ai/a.png' ),
			'other host'                => array( 'https://evil.example/a.png', 'https://genready.ai', null ),
			'look-alike host'           => array( 'https://genready.ai.evil.example/a.png', 'https://genready.ai', null ),
			'http on an https base'     => array( 'http://genready.ai/a.png', 'https://genready.ai', null ),
			'http on an http base'      => array( 'http://127.0.0.1:5002/a.png', 'http://127.0.0.1:5002', 'http://127.0.0.1:5002/a.png' ),
			'https on an http base'     => array( 'https://127.0.0.1/a.png', 'http://127.0.0.1:5002', 'https://127.0.0.1/a.png' ),
			'javascript'                => array( 'javascript:alert(1)', 'https://genready.ai', null ),
			'no host'                   => array( '/a.png', 'https://genready.ai', null ),
		);
	}

	public function test_report_drops_a_screenshot_from_another_host(): void {
		$fixture                            = report_fixture();
		$fixture['aiView']['screenshotUrl'] = 'https://evil.example/a.png';
		$this->assertNull( Reports::summarize( $fixture )['ai_view']['screenshot'] );
		$this->assertSame( 'https://genready.ai/screenshots/a.png', Reports::summarize( report_fixture() )['ai_view']['screenshot'] );
	}

	public function test_overview_names_a_page_that_is_not_the_home_page(): void {
		$report = Reports::summarize( report_fixture( array( 'url' => 'https://example.com/pricing/' ) ) );
		$html   = Page::view( 'overview', array( 'connected' => true, 'state' => array( 'state' => 'complete', 'report' => $report ) ) );
		$this->assertStringContainsString( 'How AI sees this page', $html );
		$this->assertStringNotContainsString( 'How AI sees your homepage', $html );
		$this->assertStringContainsString( '<p class="genready-aiview__url">https://example.com/pricing/</p>', $html );
		$this->assertStringContainsString( 'alt="Screenshot of this page"', $html );
		$this->assertStringContainsString( 'Page screenshot', $html );
		$this->assertStringContainsString( 'data-genready-url="https://example.com/pricing/"', $html );
	}

	public function test_overview_of_the_home_page_keeps_the_homepage_texts(): void {
		$report = Reports::summarize( report_fixture() );
		$html   = Page::view( 'overview', array( 'connected' => true, 'state' => array( 'state' => 'complete', 'report' => $report ) ) );
		$this->assertStringContainsString( 'How AI sees your homepage', $html );
		$this->assertStringContainsString( 'alt="Screenshot of your homepage"', $html );
		$this->assertStringNotContainsString( 'genready-aiview__url', $html );
	}

	public function test_fix_cards_without_an_account_link_to_the_banner(): void {
		$card = array( 'kind' => 'robots', 'title' => 'robots.txt', 'state' => 'not_applied', 'state_text' => 'Not applied', 'message' => 'Fixes come with GenReady Pro and Agency. Create a free account first, then upgrade when you are ready.', 'account_link' => true, 'blocked' => false, 'applied' => false, 'versions' => array(), 'live' => null, 'live_check' => false, 'can_write' => true );
		$html = Page::view( 'fixes', array( 'connected' => false, 'cards' => array( $card ) ) );
		$this->assertStringContainsString( 'Fixes come with GenReady Pro and Agency.', $html );
		$this->assertStringContainsString( '<a class="button button-primary" href="#genready-account">Create my free account</a>', $html );
		$this->assertMatchesRegularExpression( '/data-genready-action="preview" disabled/', $html );
		$this->assertMatchesRegularExpression( '/data-genready-action="apply" disabled/', $html );
		$this->assertStringNotContainsString( 'Your scan found:', $html, 'no list without problems' );
	}

	public function test_each_card_lists_the_problems_it_solves_escaped(): void {
		$card  = array( 'kind' => 'llms', 'title' => 'llms.txt', 'state' => 'not_applied', 'state_text' => 'Not applied', 'message' => '', 'blocked' => false, 'applied' => false, 'versions' => array(), 'live' => null, 'live_check' => false, 'can_write' => true );
		$found = array(
			'llms'   => array( array( 'name' => 'LLM File', 'reason' => self::XSS ) ),
			'robots' => array( array( 'name' => 'AI Access Rules', 'reason' => 'x' ) ),
		);
		$html  = Page::view( 'fixes', array( 'connected' => true, 'cards' => array( $card ), 'found' => $found ) );
		$this->assert_safe( $html );
		$this->assertStringContainsString( 'Your scan found:', $html );
		$this->assertStringContainsString( 'LLM File', $html );
		$this->assertStringContainsString( 'llms.txt is a short guide to your site for AI tools.', $html );
		$this->assertStringNotContainsString( 'AI Access Rules', $html, 'only the problems of this card' );
		$this->assertStringNotContainsString( 'Create my free account', $html );
	}

	public function test_the_overview_shows_the_fixes_after_the_results_with_same_page_links(): void {
		$card = array( 'kind' => 'jsonld', 'title' => 'JSON-LD', 'state' => 'not_applied', 'state_text' => 'Not applied', 'message' => '', 'blocked' => false, 'applied' => false, 'versions' => array(), 'live' => null );
		$html = Page::view(
			'overview',
			array(
				'connected' => true,
				'cards'     => array( $card ),
				'state'     => array(
					'state'  => 'complete',
					'report' => Reports::summarize( report_fixture() ),
				),
			)
		);
		$this->assertStringContainsString( '<a class="button genready-check__fix" href="#genready-jsonld">Fix with one click</a>', $html );
		$this->assertStringNotContainsString( 'tab=fixes', $html );
		$this->assertLessThan( strpos( $html, 'id="genready-fixes"' ), strpos( $html, 'genready-footer' ), 'results first' );
		$this->assertStringContainsString( 'Schema Markup', substr( $html, (int) strpos( $html, 'id="genready-fixes"' ) ), 'the JSON-LD card lists the schema problem' );
	}

	public function test_the_scan_form_escapes_the_suggestions(): void {
		$html = Page::view( 'scan-form', array( 'home' => 'https://example.com/', 'suggestions' => array( 'https://example.com/a"><script>alert(1)</script>' ), 'notice' => self::XSS ) );
		$this->assert_safe( $html );
		$this->assertStringContainsString( 'list="genready-pages"', $html );
		$this->assertStringContainsString( 'novalidate', $html );
	}

	private function issues_view( array $data ): string {
		$html = Page::view( 'issues', array( 'data' => $data + array( 'domain_id' => 'd1' ) ) );
		$this->assert_safe( $html );
		$this->assertStringContainsString( 'id="genready-issues"', $html );
		return $html;
	}

	private function issues_list( array $extra = array() ): string {
		return $this->issues_view( array( 'state' => 'list', 'list' => Issues::summarize( fix_plan_fixture( $extra ) ) ) );
	}

	public function test_the_site_issues_are_safe_and_complete(): void {
		$html = $this->issues_list();
		$text = preg_replace( '/\s+/', ' ', strip_tags( $html ) );
		foreach ( array( 'Site scan of 2026-12-28.', '42 pages scanned.', 'GenReady could not scan 1 page.', 'Critical', 'High', 'Medium', 'About 12 pages', '3 pages', 'Whole site', 'Use one &lt;h1&gt;', 'Start a new site scan on genready.ai' ) as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
		$this->assertSame( 3, substr_count( $html, '<summary>How to fix</summary>' ) );
		$this->assertStringContainsString( 'href="https://example.com/wp-admin/options-general.php?page=genready#genready-robots"', $html );
		$this->assertStringContainsString( 'href="https://example.com/wp-admin/options-general.php?page=genready#genready-llms"', $html );
		$this->assertStringContainsString( 'href="https://genready.ai/dashboard/domains/d1"', $html );
		$this->assertStringContainsString( 'data-genready-issues="refresh"', $html );
		$this->assertStringNotContainsString( 'genready-gap', $html, 'no warning' );
		// The blocked bots have a number but no addresses, and llms.txt is about the whole site.
		$this->assertSame( 1, substr_count( $html, 'data-genready-issue=' ) );
		$this->assertStringContainsString( 'data-genready-issue="issue-heading-structure"', $html );
		$this->assertStringContainsString( '<div data-genready-field="pages" role="status"></div>', $html, 'a screen reader hears "Loading…"' );
	}

	public function test_an_empty_site_scan_says_what_it_could_not_check(): void {
		$html = $this->issues_list( array( 'actions' => array(), 'analyzedAt' => null ) );
		$this->assertStringContainsString( 'The last site scan found no problems.', $html );
		$this->assertStringNotContainsString( 'Site scan of', $html, 'no date' );
		$this->assertStringNotContainsString( 'robots.txt', $html );
		$html = $this->issues_list( array( 'actions' => array(), 'accessUnverified' => true ) );
		$this->assertStringContainsString( 'The last site scan found no problems.', $html );
		$this->assertStringContainsString( 'GenReady could not check if your robots.txt lets AI bots in.', $html );
	}

	public function test_a_blocked_newest_site_scan_shows_the_one_before_it(): void {
		$html = $this->issues_list( array( 'blockedRun' => array( 'error' => 'This site does not allow us. ' . self::XSS ) ) );
		$this->assertStringContainsString( 'The newest site scan did not work, so you see the one before it.', $html );
		$this->assertStringContainsString( 'This site does not allow us.', $html );
		$this->assertStringContainsString( 'Heading Structure', $html );
	}

	/** @dataProvider issue_states */
	public function test_each_state_without_a_list_has_its_text_and_link( array $data, string $text, string $link, string $href ): void {
		$html = $this->issues_view( $data );
		$this->assertStringContainsString( $text, $html );
		$this->assertMatchesRegularExpression( '#<a class="button[^"]*" href="' . preg_quote( $href, '#' ) . '"[^>]*>' . preg_quote( $link, '#' ) . '</a>#', $html );
		$this->assertStringNotContainsString( 'data-genready-issues="refresh"', $html );
	}

	public static function issue_states(): array {
		$site = 'https://genready.ai/dashboard/domains/d1';
		$page = 'https://example.com/wp-admin/options-general.php?page=genready';
		return array(
			'disconnected' => array( array( 'state' => 'disconnected' ), 'Site scans are part of the paid plans. Connect your GenReady account to see the results here.', 'Go to the Overview', $page ),
			'upgrade'      => array( array( 'state' => 'upgrade' ), 'It is part of the paid plans.', 'See the plans', 'https://genready.ai/pricing' ),
			'none'         => array( array( 'state' => 'none' ), 'No site scan yet. Start one on genready.ai, and its results show here.', 'Start a site scan on genready.ai', $site ),
			'waiting'      => array( array( 'state' => 'waiting' ), 'The site scan waits for you. Choose the pages to scan on genready.ai.', 'Choose the pages on genready.ai', $site ),
			'paused'       => array( array( 'state' => 'paused' ), 'The site scan is paused. Continue it on genready.ai.', 'Open this site on genready.ai', $site ),
			'running'      => array( array( 'state' => 'running' ), 'The site scan is not finished yet.', 'Open this site on genready.ai', $site ),
			'failed'       => array( array( 'state' => 'failed' ), 'The last site scan did not finish.', 'Start a site scan on genready.ai', $site ),
			'refused'      => array( array( 'state' => 'refused', 'message' => 'Not allowed ' . self::XSS ), 'Not allowed &lt;script&gt;', 'Open this site on genready.ai', $site ),
			'error'        => array( array( 'state' => 'error', 'message' => 'GenReady did not answer. Try again.' ), 'GenReady did not answer. Try again.', 'Try again', $page . '&amp;tab=issues' ),
		);
	}

	public function test_the_free_plan_gets_no_link_to_a_new_site_scan(): void {
		$data = array( 'state' => 'list', 'list' => Issues::summarize( fix_plan_fixture() ) );
		$this->assertStringNotContainsString( 'Start a new site scan', $this->issues_view( $data + array( 'can_start' => false ) ) );
		$this->assertStringContainsString( 'Start a new site scan', $this->issues_view( $data + array( 'can_start' => true ) ) );
	}

	public function test_the_count_says_when_it_is_an_estimate(): void {
		$issue = array( 'count' => 1, 'exact' => true );
		$this->assertSame( '1 page', Issues::count_text( $issue ) );
		$this->assertSame( 'About 1 page', Issues::count_text( array( 'exact' => false ) + $issue ) );
		$this->assertSame( '1,200 pages', Issues::count_text( array( 'count' => 1200 ) + $issue ) );
		$this->assertSame( 'Whole site', Issues::count_text( array( 'count' => 0 ) + $issue ) );
	}
}
