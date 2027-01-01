<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use GenReady\Bots\Texts;
use GenReady\Tests\Fixtures\BotsScreen;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/bots-screen.php';

class TextsTest extends TestCase {
	use BotsScreen;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->stub_texts();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_status_has_words_first_and_the_code_in_brackets(): void {
		$this->assertSame( 'refused (error 403: access forbidden)', Texts::status( 403, false ) );
		$this->assertSame( 'refused (error 401: login required)', Texts::status( 401, false ) );
		$this->assertSame( 'told to slow down (error 429: too many requests)', Texts::status( 429, false ) );
		$this->assertSame( 'refused (error 451: unavailable for legal reasons)', Texts::status( 451, false ) );
		$this->assertSame( 'told to come back later (error 503: service unavailable)', Texts::status( 503, true ) );
		$this->assertSame( 'refused', Texts::status( null, false ) );
		$this->assertSame( 'refused (error 418)', Texts::status( 418, false ) );
	}

	public function test_refusals_come_with_the_total_when_we_know_it(): void {
		$this->assertSame( '230 of 2,130 visits: refused (error 403: access forbidden)', Texts::refusals( $this->screen_line() ) );
		$this->assertSame( '1 of 1 visit: refused (error 403: access forbidden)', Texts::refusals( $this->screen_line( array( 'refused' => 1, 'total' => 1 ) ) ) );
		$this->assertSame( '1,230 times: refused', Texts::refusals( $this->screen_line( array( 'refused' => 1230, 'total' => null, 'status' => null ) ) ) );
		$this->assertSame( '1 time: refused', Texts::refusals( $this->screen_line( array( 'refused' => 1, 'total' => null, 'status' => null ) ) ) );
	}

	public function test_a_cause_names_the_plugin_and_its_rule(): void {
		$this->assertSame( 'Alpha Shield', Texts::cause( $this->screen_cause( 'alpha', 'Alpha Shield' ) ) );
		$this->assertSame( 'AIOS, rule "Block fake Googlebots"', Texts::cause( $this->screen_cause( 'all-in-one-wp-security-and-firewall', 'AIOS', 'Block fake Googlebots' ) ) );
		$this->assertSame( 'Wordfence, reason "Blocked by country"', Texts::cause( $this->screen_cause( 'wordfence', 'Wordfence', 'Blocked by country' ) ) );
		$this->assertSame( 'WordPress, your theme or a plugin that we could not name', Texts::cause( $this->screen_cause( '', '' ) ) );
	}

	public function test_a_number_from_a_log_says_where_it_comes_from(): void {
		$early = array( $this->screen_tool( array( 'log_since' => $this->now - 2 * 86400 ) ) );
		$by    = array( $this->screen_cause( 'alpha', 'Alpha Shield' ), $this->screen_cause( 'wordfence', 'Wordfence Security' ) );
		$this->assertSame( '', Texts::from_log( $this->screen_line(), $early ) );
		$all = Texts::from_log( $this->screen_line( array( 'by' => $by, 'from_log' => 230 ) ), $early );
		$this->assertStringContainsString( 'This number comes from the log of Wordfence Security', $all );
		$this->assertStringContainsString( 'login page', $all );
		$this->assertStringContainsString( 'The log starts on 25 December.', $all );
		$part = Texts::from_log( $this->screen_line( array( 'by' => $by, 'from_log' => 30 ) ), array( $this->screen_tool() ) );
		$this->assertStringContainsString( '30 of these come from the log of Wordfence Security', $part );
		$this->assertStringNotContainsString( 'starts on', $part );
		$this->assertStringContainsString( 'The log covers the last 7 days.', $part );
	}

	public function test_only_a_plugin_whose_log_was_read_is_named_as_the_source(): void {
		$by   = array( $this->screen_cause( 'wordfence', 'Wordfence Security' ), $this->screen_cause( 'all-in-one-wp-security-and-firewall', 'AIOS' ) );
		$text = Texts::from_log( $this->screen_line( array( 'by' => $by, 'from_log' => 5 ) ), array( $this->screen_tool() ) );
		$this->assertStringContainsString( 'the log of Wordfence Security.', $text );
		$this->assertStringNotContainsString( 'AIOS', $text );
	}

	// Only the name of its rule comes from the log then: WordPress counts the refusals itself.
	public function test_the_log_of_a_plugin_that_does_not_run_early_hides_no_refusal(): void {
		$late  = $this->screen_data( array( 'failed' => array( 'aios_log' ) ) );
		$early = $this->screen_data( array( 'failed' => array( 'aios_log' ), 'early' => array( $this->screen_tool( array( 'slug' => 'all-in-one-wp-security-and-firewall', 'log_read' => true ) ) ) ) );
		$blind = $this->screen_data( array( 'failed' => array( 'early', 'aios_log' ) ) );
		$this->assertSame( array(), Texts::gaps( $late ) );
		$this->assertStringContainsString( 'the name of its rule is missing', implode( ' ', Texts::limits( $late ) ) );
		$this->assertSame( array( Texts::failed( 'aios_log' ) ), Texts::gaps( $early ) );
		$this->assertCount( 2, Texts::gaps( $blind ), 'We do not know if it runs early.' );
		foreach ( array( $early, $blind ) as $data ) {
			$this->assertStringNotContainsString( 'name of its rule', implode( ' ', Texts::limits( $data ) ) );
		}
	}

	public function test_a_log_without_a_confirmed_refusal_says_what_it_cannot_show(): void {
		$tool = array( 'early' => array( $this->screen_tool() ) );
		$none = 'We found no confirmed refusal of an AI bot in it. We cannot confirm every bot, so a refusal can be missing.';
		$this->assertStringContainsString( $none, Texts::logs( $this->screen_data( $tool ) )[0] );
		$cause = array( $this->screen_cause( 'wordfence', 'Wordfence Security' ) );
		$other = array(
			array( 'early' => array( $this->screen_tool( array( 'log_empty' => true ) ) ) ),
			array( 'refused' => array( $this->screen_line( array( 'by' => $cause ) ) ) ),
			array( 'training' => array( $this->screen_line( array( 'by' => $cause ) ) ) ),
			array( 'on_purpose' => array( $this->screen_line( array( 'by' => $cause ) ) ) ),
			array( 'proxy' => array( $this->screen_proxy( array( 'slug' => 'wordfence' ) ) ) ),
			array( 'failed' => array( 'lines' ) ),
			array( 'failed' => array( 'wordfence_log' ) ),
		);
		foreach ( $other as $changes ) {
			$this->assertStringNotContainsString( $none, Texts::logs( $this->screen_data( array_merge( $tool, $changes ) ) )[0], (string) json_encode( $changes ) );
		}
	}

	public function test_each_part_that_failed_has_words(): void {
		$parts = array( 'check', 'counts', 'early', 'wordfence_log', 'aios_log', 'lines', 'rules', 'caches', 'new_part' );
		$texts = array_map( array( Texts::class, 'failed' ), $parts );
		$this->assertCount( count( $parts ), array_unique( $texts ) );
		foreach ( $texts as $i => $text ) {
			$this->assertStringStartsWith( 'We could not check ', $text );
			$this->assertStringNotContainsString( '_', $text );
		}
	}

	public function test_an_early_firewall_without_a_log_is_a_gap(): void {
		$gap = Texts::gaps( $this->screen_data( array( 'early' => array( $this->screen_tool( array( 'log_read' => false ) ) ) ) ) );
		$this->assertCount( 1, $gap );
		$this->assertStringContainsString( 'Wordfence Security runs before WordPress', $gap[0] );
		$this->assertSame( array(), Texts::gaps( $this->screen_data( array( 'early' => array( $this->screen_tool() ) ) ) ) );
	}

	public function test_an_unknown_early_tool_shows_its_file_name(): void {
		$gap = Texts::gaps( $this->screen_data( array( 'early' => array( $this->screen_tool( array( 'slug' => '', 'name' => '', 'file' => '.tools/guard.php', 'log_read' => false ) ) ) ) ) );
		$this->assertStringContainsString( 'A firewall or another tool runs before WordPress (file .tools/guard.php)', $gap[0] );
	}

	public function test_early_jetpack_is_no_gap(): void {
		foreach ( array( 'jetpack', 'jetpack-protect' ) as $slug ) {
			$data = $this->screen_data( array( 'early' => array( $this->screen_tool( array( 'slug' => $slug, 'log_read' => false ) ) ) ) );
			$this->assertSame( array(), Texts::gaps( $data ) );
			$this->assertStringNotContainsString( 'log', implode( ' ', Texts::limits( $data ) ) );
		}
	}

	public function test_learning_mode_is_a_gap_and_never_a_zero(): void {
		$gap = Texts::gaps( $this->screen_data( array( 'early' => array( $this->screen_tool( array( 'log_read' => false, 'learning' => true ) ) ) ) ) );
		$this->assertCount( 1, $gap );
		$this->assertStringContainsString( 'learning mode', $gap[0] );
		$this->assertDoesNotMatchRegularExpression( '/\b0\b|refused nobody/', $gap[0] );
	}

	public function test_what_hides_a_refusal_is_a_gap(): void {
		foreach ( array( 'early', 'wordfence_log' ) as $part ) {
			$this->assertSame( array( Texts::failed( $part ) ), Texts::gaps( $this->screen_data( array( 'failed' => array( $part ) ) ) ) );
		}
		$this->assertCount( 1, Texts::gaps( $this->screen_data( array( 'mode' => 'late' ) ) ) );
		$this->assertCount( 1, Texts::gaps( $this->screen_data( array( 'low_memory' => true ) ) ) );
		$this->assertSame( array(), Texts::gaps( $this->screen_data( array( 'on' => false, 'mode' => 'late', 'low_memory' => true ) ) ), 'They say something about counts only.' );
	}

	private function proxy_text( array $changes ): string {
		return implode( ' ', Texts::proxy( $this->screen_proxy( $changes ) ) );
	}

	public function test_refusals_with_the_address_of_cloudflare(): void {
		$text = $this->proxy_text( array( 'count' => 1040, 'name' => 'AIOS', 'rules' => array( 'A', 'B', 'C' ) ) );
		$this->assertStringContainsString( 'AIOS refused 1,040 visits, but it saw the address of Cloudflare and not of the visitors.', $text );
		$this->assertStringContainsString( 'We cannot tell if they were AI bots.', $text );
		$this->assertStringContainsString( 'The rules, most refusals first: "A", "B", and "C".', $text );
		$this->assertStringContainsString( 'The last such entry in its log: 27 December, 13:00:00, time zone Europe/Sofia.', $text );
		$this->assertStringContainsString( 'entries from before stay here for 7 days', $text );
		$this->assertStringNotContainsString( 'Googlebot', $text );
	}

	public function test_the_fake_googlebots_rule_can_refuse_the_real_one(): void {
		$text = $this->proxy_text( array( 'rules' => array( 'Block fake Googlebots' ), 'googlebots' => 9 ) );
		$this->assertStringContainsString( 'The rule was "Block fake Googlebots". It tests each visitor that calls itself Googlebot.', $text );
		$this->assertStringContainsString( 'The rule "Block fake Googlebots" tests each visitor that calls itself Googlebot. It refused 9 visits.', $this->proxy_text( array( 'rules' => array( 'Block fake Googlebots', 'B' ), 'googlebots' => 9 ) ) );
		$this->assertStringContainsString( 'As long as All-In-One Security (AIOS) sees the address of Cloudflare, this rule can refuse the real Googlebot too.', $text );
		$this->assertStringNotContainsString( 'every visit', $text );
	}

	public function test_another_proxy_is_not_called_cloudflare(): void {
		$text = $this->proxy_text( array( 'kind' => 'server', 'rules' => array() ) );
		$this->assertStringContainsString( 'the address of a server in front of your site', $text );
		$this->assertStringNotContainsString( 'Cloudflare', $text );
		$this->assertStringNotContainsString( 'rule', $text );
	}

	// Wordfence logs the user agent, so these visits did use the name of a bot.
	public function test_wordfence_behind_a_proxy(): void {
		$text = $this->proxy_text( array( 'slug' => 'wordfence', 'name' => 'Wordfence', 'count' => 2, 'rules' => array( 'Blocked by a rule' ) ) );
		$this->assertStringContainsString( 'Wordfence refused 2 visits that used the name of an AI bot', $text );
		$this->assertStringContainsString( 'We cannot tell if they were the real bots.', $text );
		$this->assertStringContainsString( 'The reason was "Blocked by a rule".', $text );
	}

	public function test_a_program_in_front_on_the_same_server_has_no_number(): void {
		$text = $this->proxy_text( array( 'kind' => 'loopback', 'count' => 0, 'last_at' => 0, 'rules' => array() ) );
		$this->assertStringContainsString( 'With its setting REMOTE_ADDR', $text );
		$this->assertDoesNotMatchRegularExpression( '/\b0\b|1970/', $text );
	}

	public function test_the_limits_name_the_log_and_the_cache(): void {
		$limits = Texts::limits(
			$this->screen_data(
				array(
					'early'  => array( $this->screen_tool( array( 'log_since' => $this->now ) ) ),
					'caches' => array( 'WP Rocket' ),
				)
			)
		);
		$text   = implode( "\n", $limits );
		$this->assertStringContainsString( 'We read its log to fill the gap. The log starts on 27 December.', $text );
		$this->assertStringContainsString( 'WP Rocket answers many visits from its cache. We see only visits that reach WordPress, so the real numbers can be higher.', $text );
		$this->assertStringContainsString( 'The log of a firewall can then show a refusal that the bot did not see.', $text );

		$this->assertStringContainsString( 'your host or by Cloudflare', $text );
		$this->assertStringContainsString( 'We count that as a page.', $text );
		$empty = Texts::limits( $this->screen_data( array( 'early' => array( $this->screen_tool( array( 'log_empty' => true ) ) ) ) ) );
		$this->assertStringContainsString( 'Its log has no entry yet.', implode( "\n", $empty ) );
	}

	public function test_the_period_is_true(): void {
		$this->assertSame( 'Last 7 days', Texts::period( $this->screen_data( array( 'visits' => 3 ) ) ) );
		$this->assertSame( 'Since 26 December', Texts::period( $this->screen_data( array( 'visits' => 3, 'counted_since' => $this->now - 86400 ) ) ) );
		$this->site_zone = 'America/New_York';
		$this->assertSame( 'Since 26 December', Texts::period( $this->screen_data( array( 'visits' => 3, 'counted_since' => strtotime( '2026-12-26 00:00:00 UTC' ) ) ) ), 'The days of the counts are days in UTC.' );
		$this->assertSame( '', Texts::period( $this->screen_data() ), 'Nothing was counted, so there is no period.' );
		$this->assertSame( '', Texts::period( $this->screen_data( array( 'on' => false, 'visits' => 3 ) ) ) );
	}

	// The list of visitors.

	public function test_the_period_of_the_list(): void {
		$this->site_zone = 'America/New_York';
		$this->assertSame( 'Last 30 days', Texts::visit_period( 0 ) );
		$this->assertSame( 'Since 26 December', Texts::visit_period( strtotime( '2026-12-26 00:00:00 UTC' ) ), 'The days of the counts are days in UTC.' );
	}

	public function test_the_cache_note_names_the_caches(): void {
		$end = ' We see only visits that reach WordPress, so the real numbers can be higher.';
		$this->assertSame( 'WP Rocket answers many visits from its cache.' . $end, Texts::cache_note( array( 'WP Rocket' ) ) );
		$this->assertSame( 'WP Rocket and WP Engine answer many visits from their caches.' . $end, Texts::cache_note( array( 'WP Rocket', 'WP Engine' ) ) );
		$this->assertSame( 'A page cache can answer a visit before WordPress starts. We do not see these visits, so the real numbers can be higher.', Texts::cache_note( array() ) );
	}

	public function test_the_numbers_of_a_visitor(): void {
		$this->assertSame( '1 visit seen', Texts::visits_seen( 1 ) );
		$this->assertSame( '3,079 visits seen', Texts::visits_seen( 3079 ) );
		$this->assertSame( 'Last visit: 2 days ago', Texts::last_visit( $this->now - 2 * 86400, $this->now ) );
	}

	public function test_the_days_for_a_screen_reader_leave_out_the_time_before_the_first_count(): void {
		$this->assertSame( 'Visits on 2 of 4 days', Texts::days_seen( array( null, null, 0, 7, 0, 1 ) ) );
		$this->assertSame( 'Visits on 1 of 1 day', Texts::days_seen( array( null, 7 ) ) );
	}

	public function test_an_answer_has_words_first_and_then_the_code(): void {
		$this->assertSame( '', Texts::answer( 'read', 200 ) );
		$this->assertSame( 'refused (error 403: access forbidden)', Texts::answer( 'refused', 403 ) );
		$this->assertSame( 'the page does not exist (error 404: not found)', Texts::answer( 'not_found', 404 ) );
		$this->assertSame( 'the page was removed (error 410: gone)', Texts::answer( 'not_found', 410 ) );
		$this->assertSame( 'told to come back later (error 503: service unavailable)', Texts::answer( 'server_error', 503 ) );
		$this->assertSame( 'your site failed to answer (error 500: server error)', Texts::answer( 'server_error', 500 ) );
	}

	public function test_a_list_that_could_not_be_read_has_words(): void {
		$this->assertSame( 'We could not check which bots visited your site.', Texts::failed( 'visitors' ) );
	}
}
