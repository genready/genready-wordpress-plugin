<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Admin\Page;
use GenReady\Tests\Fixtures\BotsScreen;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/fixtures/bots-screen.php';

/** The tab "AI bots", one state for each test. */
class BotsViewTest extends TestCase {
	use BotsScreen;

	const XSS        = '<script>alert(1)</script>';
	const NOT_SEEN   = 'What this check cannot see';
	const NO_REFUSAL = 'No refusal seen';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->stub_texts();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function html( array $changes = array() ): string {
		return Page::view(
			'bots',
			array(
				'data' => $this->screen_data( $changes ),
				'now'  => $this->now,
			)
		);
	}

	/** The words on the screen, one space between them. */
	private function text( array $changes = array() ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( str_replace( '<', ' <', $this->html( $changes ) ) ), ENT_QUOTES ) ) );
	}

	/** Button names as a screen reader says them. */
	private function buttons( string $html ): array {
		preg_match_all( '#<button[^>]*>(.*?)</button>#s', $html, $found );
		return array_map(
			function ( $name ) {
				return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( $name ), ENT_QUOTES ) ) );
			},
			$found[1]
		);
	}

	// Off.

	public function test_off_says_what_the_check_does_before_the_button(): void {
		$text   = $this->text( array( 'on' => false ) );
		$button = strrpos( $text, 'Turn on' );
		$this->assertStringContainsString( 'Which AI bots visit your site, and which ones does it refuse?', $text );
		$this->assertStringContainsString( 'which pages they open', $text );
		foreach ( array( '17 known bots', 'your own database', '30 days', 'IP addresses', 'wp-content/mu-plugins', 'genready.ai', 'soon after you turn on the check', 'after an update or a new activation of the plugin', 'once a week', 'the IP address of your server and the plugin version, but not your site address', 'without a GenReady account' ) as $promise ) {
			$at = strpos( $text, $promise );
			$this->assertNotFalse( $at, $promise );
			$this->assertLessThan( $button, $at, $promise );
		}
		$this->assertStringNotContainsString( self::NOT_SEEN, $text );
		$this->assertStringNotContainsString( self::NO_REFUSAL, $text );
		$this->assertStringNotContainsString( 'No visit yet', $text );
		$this->assertSame( array( 'Turn on' ), $this->buttons( $this->html( array( 'on' => false ) ) ) );
	}

	public function test_off_shows_what_needs_no_counting(): void {
		$text = $this->text(
			array(
				'on'      => false,
				'refused' => array( $this->screen_line( array( 'total' => null, 'read' => null, 'from_log' => 230 ) ) ),
				'rules'   => array( $this->screen_rule() ),
				'early'   => array( $this->screen_tool( array( 'slug' => 'ninjafirewall', 'name' => 'NinjaFirewall', 'log_read' => false ) ) ),
				'failed'  => array( 'caches' ),
			)
		);
		$this->assertStringContainsString( 'What we can already see', $text );
		$this->assertStringContainsString( 'Your site refuses Googlebot', $text );
		$this->assertStringContainsString( 'A rule in .htaccess can refuse ChatGPT and Perplexity', $text );
		$this->assertStringContainsString( 'NinjaFirewall runs before WordPress', $text );
		$this->assertStringContainsString( 'We could not check which page cache', $text );
	}

	public function test_a_state_that_we_could_not_read_is_not_off(): void {
		$html = $this->html( array( 'on' => false, 'failed' => array( 'check' ) ) );
		$this->assertStringContainsString( 'We could not check if the counting is on.', $html );
		$this->assertStringNotContainsString( 'data-genready-bots="on"', $html );
		$this->assertStringContainsString( self::NOT_SEEN, $html );
		$this->assertStringNotContainsString( 'No visit yet', $html );
	}

	public function test_a_multisite_shows_one_sentence(): void {
		$text = $this->text( array( 'available' => false, 'on' => false ) );
		$this->assertSame( 'AI bots This check does not work on a multisite network yet.', $text );
	}

	// On.

	public function test_no_visit_yet(): void {
		$text = $this->text( array( 'none' => array( 'ChatGPT', 'Googlebot' ), 'no_list' => array( 'Meta' ) ) );
		$this->assertStringContainsString( 'No visit yet', $text );
		$this->assertStringContainsString( self::NOT_SEEN, $text );
		$this->assertStringNotContainsString( self::NO_REFUSAL, $text );
		$this->assertStringNotContainsString( 'Last 7 days', $text );
		$this->assertStringContainsString( 'Turn off', $text );
	}

	// An early firewall can refuse every bot: then WordPress sees no visit at all.
	public function test_no_visit_with_an_unread_firewall_says_what_is_missing(): void {
		$text = $this->text( array( 'early' => array( $this->screen_tool( array( 'log_read' => false ) ) ) ) );
		$this->assertStringContainsString( 'No visit yet', $text );
		$this->assertStringContainsString( 'It can refuse a bot before we see the visit.', $text );
	}

	// A hidden address of the visitor makes every visit unconfirmed, for ever. "Come back later" would be false.
	public function test_only_unconfirmed_visits_are_not_no_visit(): void {
		$text = $this->text( array( 'unconfirmed' => 21, 'none' => array( 'ChatGPT', 'Googlebot' ), 'no_list' => array( 'Meta' ) ) );
		$this->assertStringNotContainsString( 'No visit yet', $text );
		$this->assertStringNotContainsString( 'come back later', $text );
		$this->assertStringContainsString( 'No confirmed visit yet 21 visits used the name of an AI bot', $text );
		$this->assertStringContainsString( 'We then cannot tell if your site refuses real bots.', $text );
		$this->assertStringContainsString( 'ChatGPT and Googlebot', $text );
		$this->assertStringContainsString( 'We cannot confirm Meta', $text );
		$this->assertStringNotContainsString( 'They are not in these numbers', $text, 'Said once is enough.' );
		$this->assertStringContainsString( '1 visit used the name of an AI bot', $this->text( array( 'unconfirmed' => 1 ) ) );
	}

	public function test_no_refusal_names_the_bots_and_never_says_all_good(): void {
		$text = $this->text( array( 'visits' => 20, 'clear' => array( 'ChatGPT', 'Bingbot' ), 'none' => array( 'Mistral' ) ) );
		$this->assertStringContainsString( 'Last 7 days', $text );
		$this->assertStringContainsString( self::NO_REFUSAL . ' ChatGPT and Bingbot', $text );
		$this->assertStringContainsString( 'We only see visits that reach WordPress.', $text );
		$this->assertStringContainsString( self::NOT_SEEN, $text );
		$this->assertDoesNotMatchRegularExpression( '/all good|all is well|everything|no problem/i', $text );
		$this->assertStringNotContainsString( 'Refusals can be missing', $text );
	}

	public function test_a_gap_stands_beside_no_refusal_seen(): void {
		$gaps = array(
			array( 'early' => array( $this->screen_tool( array( 'log_read' => false ) ) ) ),
			array( 'early' => array( $this->screen_tool( array( 'log_read' => false, 'learning' => true ) ) ) ),
			array( 'failed' => array( 'early' ) ),
			array( 'failed' => array( 'wordfence_log' ) ),
			array( 'mode' => 'late' ),
			array( 'low_memory' => true ),
		);
		foreach ( $gaps as $gap ) {
			$text = $this->text( array_merge( array( 'visits' => 20, 'clear' => array( 'ChatGPT' ), 'server_errors' => array( array( 'label' => 'Bingbot', 'count' => 1 ) ) ), $gap ) );
			$at   = strpos( $text, 'Refusals can be missing here' );
			$this->assertNotFalse( $at, (string) json_encode( $gap ) );
			$this->assertGreaterThan( strpos( $text, self::NO_REFUSAL ), $at );
			$this->assertLessThan( strpos( $text, 'Server errors' ), $at );
			$this->assertSame( 1, substr_count( $text, 'Refusals can be missing here' ) );
		}
	}

	public function test_an_early_plugin_behind_cloudflare_is_a_gap_with_steps(): void {
		$text = $this->text( array( 'visits' => 20, 'clear' => array( 'ChatGPT' ), 'proxy' => array( $this->screen_proxy( array( 'rules' => array( 'Block fake Googlebots', 'Block request strings' ), 'googlebots' => 9 ) ) ) ) );
		$this->assertStringContainsString( 'Refusals can be missing here All-In-One Security (AIOS) refused 13 visits', $text );
		$this->assertStringContainsString( 'this rule can refuse the real Googlebot too', $text );
		$this->assertStringContainsString( 'How to fix (the address that All-In-One Security (AIOS) sees) Open AIOS, Settings', $text );
		$this->assertStringNotContainsString( 'urn off "Block', $text );
	}

	// The recorder sees every refusal of a plugin inside WordPress. Only the name of the rule is missing.
	public function test_a_plugin_inside_wordpress_behind_cloudflare_is_no_gap(): void {
		$by    = array( $this->screen_cause( 'all-in-one-wp-security-and-firewall', 'All-In-One Security (AIOS)' ) );
		$proxy = array( $this->screen_proxy( array( 'counted' => true, 'rules' => array( 'Block fake Googlebots' ), 'googlebots' => 4 ) ) );
		$text  = $this->text( array( 'visits' => 304, 'refused' => array( $this->screen_line( array( 'by' => $by ) ) ), 'proxy' => $proxy ) );
		$this->assertStringNotContainsString( 'Refusals can be missing', $text );
		$this->assertStringContainsString( 'We count the refusals of All-In-One Security (AIOS) ourselves.', $text );
		$this->assertStringContainsString( 'cannot give the rule for each bot', $text );
		$this->assertStringContainsString( 'this rule can refuse the real Googlebot too', $text );
		$this->assertStringContainsString( 'How to fix (Your site refuses Googlebot) Open AIOS, Settings', $text );
		$bing = $this->text( array( 'visits' => 304, 'refused' => array( $this->screen_line( array( 'by' => $by, 'key' => 'bingbot', 'label' => 'Bingbot', 'names' => array( 'bingbot' ) ) ) ), 'proxy' => $proxy ) );
		$this->assertStringContainsString( 'We count the refusals', $bing );
		$this->assertStringNotContainsString( 'real Googlebot', $bing );
	}

	public function test_the_address_is_no_answer_for_a_line_with_a_rule_or_another_cause(): void {
		$aios  = 'all-in-one-wp-security-and-firewall';
		$proxy = array( $this->screen_proxy( array( 'counted' => true ) ) );
		$lines = array(
			array( 'by' => array( $this->screen_cause( $aios, 'AIOS', 'Blocked IPs' ) ) ),
			array( 'by' => array( $this->screen_cause( 'alpha', 'Alpha' ) ) ),
			array( 'by' => array( $this->screen_cause( $aios, 'AIOS' ) ), 'later' => true, 'status' => 503 ),
			array( 'by' => array( $this->screen_cause( $aios, 'AIOS' ) ), 'status' => 401 ),
		);
		foreach ( $lines as $line ) {
			$this->assertStringNotContainsString( 'We count the refusals', $this->text( array( 'refused' => array( $this->screen_line( $line ) ), 'proxy' => $proxy ) ) );
		}
	}

	public function test_a_refusal_line(): void {
		$html = $this->html(
			array(
				'visits'  => 2200,
				'refused' => array(
					$this->screen_line(
						array(
							'by'    => array( $this->screen_cause( 'all-in-one-wp-security-and-firewall', 'All-In-One Security (AIOS)', 'Block fake Googlebots' ), $this->screen_cause( '', '' ) ),
							'pages' => array( '/pricing/', '/about/' ),
						)
					),
				),
			)
		);
		$this->assertStringContainsString( 'Your site refuses Googlebot', $html );
		$this->assertStringContainsString( '230 of 2,130 visits: refused (error 403: access forbidden)', $html );
		$this->assertStringContainsString( 'All-In-One Security (AIOS), rule &quot;Block fake Googlebots&quot;', $html );
		$this->assertStringContainsString( 'a plugin that we could not name', $html );
		$this->assertStringContainsString( 'Last refused: 3 days ago', $html );
		$this->assertStringContainsString( '<summary>How to fix', $html );
		$this->assertStringContainsString( 'Internet bot settings', $html );
		$this->assertStringContainsString( '/pricing/', $html );
		$this->assertContains( 'I block Googlebot on purpose', $this->buttons( $html ) );
		$this->assertStringContainsString( 'data-genready-key="Googlebot"', $html );
		$this->assertStringNotContainsString( 'We saw no visit', $html );
	}

	public function test_a_bot_without_any_page_and_a_line_from_a_log(): void {
		$text = $this->text( array( 'visits' => 1, 'refused' => array( $this->screen_line( array( 'refused' => 5, 'total' => 5, 'read' => 0 ) ) ) ) );
		$this->assertStringContainsString( 'We saw no visit where Googlebot got a page.', $text );
		$text = $this->text( array( 'early' => array( $this->screen_tool( array( 'name' => 'Wordfence' ) ) ), 'refused' => array( $this->screen_line( array( 'total' => null, 'read' => null, 'from_log' => 230, 'by' => array( $this->screen_cause( 'wordfence', 'Wordfence' ) ) ) ) ) ) );
		$this->assertStringContainsString( '230 times: refused', $text );
		$this->assertStringContainsString( 'from the log of Wordfence', $text );
		$this->assertStringNotContainsString( ' of 2,130', $text );
		$this->assertStringNotContainsString( 'We saw no visit', $text );
		$this->assertStringNotContainsString( 'No visit yet', $text, 'A line can come from a log.' );
	}

	public function test_a_company_line_does_not_guess_the_bot(): void {
		$text = $this->text(
			array(
				'refused' => array( $this->screen_line( array( 'key' => 'list:anthropic', 'label' => 'Claude', 'could_be' => array( 'Claude', 'ClaudeBot' ), 'total' => null, 'read' => null ) ) ),
				'unsure'  => array( 'Claude', 'ClaudeBot', 'OpenAI' ),
			)
		);
		$this->assertStringContainsString( 'We do not know which of its bots it was: Claude and ClaudeBot', $text );
		$this->assertMatchesRegularExpression( '/Not sure OpenAI /', $text, 'A bot that the line names is not named again.' );
	}

	// The owner looks for this entry in a log, or gives the time to the host.
	public function test_the_last_refusal_has_the_exact_time_of_the_site(): void {
		$line = array( 'refused' => array( $this->screen_line( array( 'last_at' => strtotime( '2026-12-24 22:14:05 UTC' ) ) ) ) );
		$this->assertStringContainsString( 'Last refused: 3 days ago (25 December, 00:14:05, time zone Europe/Sofia)', $this->text( $line ) );
		$this->site_zone = '-05:00';
		$this->assertStringContainsString( '(24 December, 17:14:05, time zone UTC-05:00)', $this->text( $line ) );
	}

	public function test_a_line_has_the_name_that_block_lists_use(): void {
		$text = $this->text( array( 'refused' => array( $this->screen_line( array( 'key' => 'OAI-SearchBot:later', 'label' => 'OpenAI', 'names' => array( 'OAI-SearchBot' ) ) ) ) ) );
		$this->assertStringContainsString( 'Name in block lists: OAI-SearchBot', $text );
		$text = $this->text( array( 'refused' => array( $this->screen_line( array( 'names' => array( 'Claude-User', 'Claude-SearchBot', 'ClaudeBot' ), 'could_be' => array( 'Claude', 'ClaudeBot' ) ) ) ) ) );
		$this->assertStringContainsString( 'Names in block lists: Claude-User, Claude-SearchBot, and ClaudeBot', $text );
	}

	public function test_the_name_is_not_said_twice(): void {
		$text = $this->text( array( 'refused' => array( $this->screen_line() ) ) );
		$this->assertStringContainsString( 'Your site refuses Googlebot 230 of 2,130 visits', $text );
		$this->assertStringNotContainsString( 'in block lists', $text );
	}

	public function test_a_shared_address_names_all_its_bots_and_a_block_on_purpose(): void {
		$shared = array( 'key' => 'list:oai-searchbot+gptbot', 'label' => 'OpenAI (OAI-SearchBot or GPTBot)', 'names' => array( 'OAI-SearchBot', 'GPTBot' ), 'could_be' => array( 'OpenAI', 'GPTBot' ), 'shared' => true, 'total' => null, 'read' => null );
		$text   = $this->text( array( 'refused' => array( $this->screen_line( $shared ) ), 'unsure' => array( 'OpenAI', 'GPTBot' ) ) );
		$this->assertStringContainsString( 'Your site refuses OpenAI (OAI-SearchBot or GPTBot)', $text );
		$this->assertStringContainsString( 'These bots use the same addresses, and the log does not say which one it was. If you block one of them on purpose and it was that one, nothing is wrong.', $text );
		$this->assertStringNotContainsString( 'Not sure', $text );
		$text = $this->text( array( 'refused' => array( $this->screen_line( array_merge( $shared, array( 'chosen' => array( 'GPTBot' ) ) ) ) ) ) );
		$this->assertStringContainsString( 'which one it was. You block GPTBot on purpose. If it was that one, nothing is wrong.', $text );
		$this->assertStringNotContainsString( 'If you block one of them', $text );
	}

	public function test_a_choice_at_other_lines_has_no_undo_here(): void {
		$html = $this->html( array( 'visits' => 9, 'on_purpose' => array( $this->screen_line( array( 'undo' => false ) ) ) ) );
		$this->assertStringContainsString( 'You block these on purpose', $html );
		$this->assertNotContains( 'Undo for Googlebot', $this->buttons( $html ) );
	}

	public function test_two_lines_of_a_bot_have_different_buttons(): void {
		$later   = $this->screen_line( array( 'key' => 'Googlebot:later', 'later' => true, 'status' => 503 ) );
		$html    = $this->html( array( 'refused' => array( $this->screen_line(), $later ), 'on_purpose' => array( $this->screen_line( array( 'key' => 'bingbot', 'label' => 'Bingbot', 'undo' => true ) ), $this->screen_line( array( 'key' => 'bingbot:later', 'label' => 'Bingbot', 'later' => true, 'undo' => true ) ) ) ) );
		$buttons = $this->buttons( $html );
		$this->assertSame( $buttons, array_values( array_unique( $buttons ) ) );
		$this->assertStringContainsString( 'Your site tells Googlebot to come back later', $html );
		$this->assertStringContainsString( 'maintenance mode', $html );
	}

	public function test_on_purpose_is_quiet_and_has_undo(): void {
		$html = $this->html( array( 'visits' => 9, 'on_purpose' => array( $this->screen_line( array( 'undo' => true ) ) ) ) );
		$this->assertStringContainsString( 'You block these on purpose', $html );
		$this->assertContains( 'Undo for Googlebot', $this->buttons( $html ) );
		$this->assertStringContainsString( 'data-genready-on="0"', $html );
		$this->assertStringNotContainsString( 'Your site refuses', $html );
		$this->assertStringNotContainsString( 'How to fix', $html );
	}

	public function test_training_bots_are_a_quiet_line(): void {
		$text = $this->text( array( 'visits' => 14, 'training' => array( $this->screen_line( array( 'key' => 'CCBot', 'label' => 'Common Crawl', 'refused' => 14, 'total' => 14, 'by' => array( $this->screen_cause( 'wordfence', 'Wordfence' ) ) ) ) ) ) );
		$this->assertStringContainsString( 'Refused, training bots', $text );
		$this->assertStringContainsString( 'Common Crawl, 14 of 14 visits: refused', $text );
		$this->assertStringNotContainsString( 'Your site refuses', $text );
	}

	public function test_the_other_groups_have_words(): void {
		$text = $this->text(
			$data = array(
				'visits'        => 60,
				'unread'        => array( 'Apple' ),
				'none'          => array( 'Mistral' ),
				'no_list'       => array( 'Meta', 'ByteDance' ),
				'server_errors' => array( array( 'label' => 'Googlebot', 'count' => 1050 ) ),
				'unconfirmed'   => 21,
				'proxy'         => array( $this->screen_proxy( array( 'slug' => 'wordfence', 'name' => 'Wordfence', 'count' => 40 ) ) ),
			)
		);
		$this->assertStringContainsString( 'Came, but got no page Apple It got', $text );
		$this->assertStringContainsString( 'No confirmed visit yet Mistral', $text );
		$this->assertStringContainsString( 'Meta and ByteDance', $text );
		$with_list = $this->text( $data + array( 'visitors' => $this->screen_visitors() ) );
		$this->assertSame( 1, substr_count( $with_list, 'No confirmed visit yet' ), 'Only the list of visitors names these bots.' );
		$this->assertStringNotContainsString( 'Meta and ByteDance', $with_list );
		$this->assertStringContainsString( 'Googlebot: 1,050 visits', $text );
		$this->assertStringContainsString( '21 visits used the name of a bot', $text );
		$this->assertStringContainsString( 'Wordfence refused 40 visits', $text );
	}

	// Problems.

	public function test_a_missing_table_can_be_tried_again(): void {
		$html = $this->html( array( 'problem' => 'no_table' ) );
		$this->assertStringContainsString( 'cannot save the counts', $html );
		$this->assertContains( 'Try again', $this->buttons( $html ) );
		$this->assertStringContainsString( 'data-genready-bots="on"', $html );
		$this->assertStringNotContainsString( 'No visit yet', $html );
		$this->assertStringNotContainsString( self::NO_REFUSAL, $html );
		$this->assertStringContainsString( self::NOT_SEEN, $html );
	}

	public function test_a_check_that_does_not_start_can_be_tried_again(): void {
		$html = $this->html( array( 'problem' => 'not_started', 'refused' => array( $this->screen_line() ) ) );
		$this->assertStringContainsString( 'WordPress does not start it', $html );
		$this->assertStringContainsString( 'data-genready-bots="on"', $html );
		$this->assertStringContainsString( 'Your site refuses Googlebot', $html, 'Refusals from before stay.' );
	}

	public function test_a_failed_part_stands_before_the_results_in_words(): void {
		foreach ( array( 'counts', 'lines', 'rules' ) as $part ) {
			$text = $this->text( array( 'failed' => array( $part ), 'refused' => array( $this->screen_line() ) ) );
			$at   = strpos( $text, 'We could not check' );
			$this->assertNotFalse( $at, $part );
			$this->assertLessThan( strpos( $text, 'Your site refuses' ), $at );
		}
		foreach ( array( 'counts', 'lines' ) as $part ) {
			$this->assertStringNotContainsString( 'No visit yet', $this->text( array( 'failed' => array( $part ) ) ) );
		}
		$this->assertStringNotContainsString( 'We found no rule', $this->text( array( 'failed' => array( 'rules' ) ) ) );
	}

	// Rules.

	public function test_a_rule_warns_with_its_place_and_has_no_purpose_button(): void {
		$html = $this->html( array( 'rules' => array( $this->screen_rule( array( 'file' => 'wp/.htaccess', 'by' => 'Some Plugin' ) ) ) ) );
		$this->assertStringContainsString( 'A rule in wp/.htaccess can refuse ChatGPT and Perplexity', $html );
		$this->assertStringContainsString( 'Line 41', $html );
		$this->assertStringContainsString( 'RewriteCond %{HTTP_USER_AGENT} (gpt|perplexity) [NC]', $html );
		$this->assertStringContainsString( 'Some Plugin', $html );
		$this->assertStringContainsString( 'How to fix', $html );
		$this->assertStringContainsString( '<code>RewriteCond %{HTTP_USER_AGENT} !PerplexityBot [NC]</code>', $html );
		$this->assertStringNotContainsString( 'data-genready-bots="purpose"', $html );
	}

	// The store keeps no text after the "?", so "/" in this list can be the address "/?u=https:x".
	public function test_the_refused_pages_say_what_is_left_out(): void {
		$text = $this->text( array( 'refused' => array( $this->screen_line( array( 'pages' => array( '/pricing/' ) ) ) ) ) );
		$this->assertStringContainsString( 'Refused pages Text after a "?" is not shown here.', $text );
	}

	public function test_a_rule_names_its_plugin_as_the_list_of_plugins_does(): void {
		$text = $this->text( array( 'rules' => array( $this->screen_rule( array( 'by' => 'All In One WP Security' ) ) ) ) );
		$this->assertStringContainsString( 'This part of the file belongs to All-In-One Security (AIOS).', $text );
		$this->assertStringNotContainsString( 'All In One WP Security', $text );
	}

	public function test_a_rule_for_training_bots_is_quiet(): void {
		$html = $this->html( array( 'rules' => array( $this->screen_rule( array( 'warn' => false, 'labels' => array( 'GPTBot' ) ) ) ) ) );
		$this->assertStringNotContainsString( 'can refuse GPTBot</h3>', $html );
		$this->assertStringNotContainsString( 'How to fix', $html );
		$this->assertStringContainsString( 'GPTBot', $html );
		$this->assertStringNotContainsString( 'We found no rule', $html );
	}

	public function test_many_rules_do_not_fill_the_screen(): void {
		$rules = array();
		foreach ( range( 1, 9 ) as $line ) {
			$rules[] = $this->screen_rule( array( 'line' => $line ) );
		}
		$html = $this->html( array( 'rules' => $rules ) );
		$this->assertMatchesRegularExpression( '#Line 3.*<summary>[^<]*6 more rules.*Line 4#s', $html );
	}

	public function test_no_rule_is_said_only_after_a_complete_look(): void {
		$this->assertStringContainsString( 'We found no rule', $this->text() );
		$text = $this->text( array( 'rules_incomplete' => true ) );
		$this->assertStringContainsString( 'We could not check all rules', $text );
		$this->assertStringNotContainsString( 'We found no rule', $text );
		$text = $this->text( array( 'rules_readable' => false ) );
		$this->assertStringContainsString( 'Nginx', $text );
		$this->assertStringNotContainsString( 'We found no rule', $text );
		$text = $this->text( array( 'rules_incomplete' => true, 'rules' => array( $this->screen_rule() ) ) );
		$this->assertStringContainsString( 'We could not check all rules', $text );
	}

	// Safety.

	public function test_every_text_from_outside_is_escaped(): void {
		$cause = $this->screen_cause( 'x', self::XSS, self::XSS );
		$line  = $this->screen_line( array( 'by' => array( $cause ), 'pages' => array( '/' . self::XSS ), 'from_log' => 2 ) );
		foreach ( array( true, false ) as $on ) {
			$html = $this->html(
				array(
					'on'         => $on,
					'visits'     => 5,
					'refused'    => array( $line ),
					'training'   => array( $line ),
					'on_purpose' => array( $line ),
					'rules'      => array( $this->screen_rule( array( 'text' => self::XSS, 'by' => self::XSS ) ), $this->screen_rule( array( 'text' => self::XSS, 'by' => self::XSS, 'warn' => false ) ) ),
					'early'      => array( $this->screen_tool( array( 'name' => self::XSS ) ), $this->screen_tool( array( 'slug' => '', 'file' => self::XSS, 'log_read' => false ) ) ),
					'proxy'      => array( $this->screen_proxy( array( 'name' => self::XSS, 'rules' => array( self::XSS ) ) ) ),
					'caches'     => array( self::XSS ),
				)
			);
			$this->assertStringNotContainsString( '<script', $html );
			$this->assertStringContainsString( '&lt;script&gt;', $html );
		}
	}

	public function test_the_screen_works_with_a_screen_reader(): void {
		$html = $this->html( array( 'visits' => 5, 'refused' => array( $this->screen_line() ), 'rules' => array( $this->screen_rule() ) ) );
		$this->assertStringContainsString( 'role="status"', $html );
		$this->assertStringContainsString( 'aria-expanded="false"', $html );
		$this->assertMatchesRegularExpression( '/aria-controls="genready-bots-confirm"/', $html );
		preg_match_all( '#<summary>(.*?)</summary>#s', $html, $found );
		$names = array_map( 'strip_tags', $found[1] );
		$this->assertSame( $names, array_values( array_unique( $names ) ), 'Each "How to fix" says for what.' );
		preg_match_all( '/ id="([^"]+)"/', $html, $ids );
		$this->assertSame( $ids[1], array_values( array_unique( $ids[1] ) ) );
	}

	// The list of visitors.

	const LIST_TITLE = 'AI bots that visited your site';

	private function visitors( array $changes = array(), array $data = array() ): array {
		return array_merge( array( 'visits' => 5, 'visitors' => $this->screen_visitors( $changes ) ), $data );
	}

	public function test_the_list_names_the_bot_its_last_visit_and_its_visits(): void {
		$text = $this->text( $this->visitors( array(), array( 'caches' => array( 'WP Rocket' ) ) ) );
		foreach ( array( self::LIST_TITLE . ' Last 30 days WP Rocket answers many visits from its cache.', 'Answers a user now ChatGPT ChatGPT-User', 'Last visit: 2 days ago', '115 visits seen', 'Visits on 2 of 30 days', 'Google and Bing Googlebot Last visit', 'No confirmed visit yet Mistral', 'A day without a bar does not prove that the bot stayed away.' ) as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
		$this->assertStringNotContainsString( 'Googlebot Googlebot', $text );
		$this->assertStringNotContainsString( 'Perhaps refused', $text );
	}

	/** @dataProvider places_of_the_list */
	public function test_a_problem_stands_before_the_list( array $data, bool $is_first ): void {
		$text = $this->text( $this->visitors( array(), $data ) );
		$this->assertStringContainsString( 'Refusals Last 7 days', $text );
		$this->assertSame( $is_first, strpos( $text, self::LIST_TITLE ) < strpos( $text, 'Refusals Last 7 days' ) );
	}

	public function places_of_the_list(): array {
		$this->now = 1798372800;
		return array(
			'nothing wrong'     => array( array( 'clear' => array( 'ChatGPT' ) ), true ),
			'a training rule'   => array( array( 'rules' => array( $this->screen_rule( array( 'warn' => false ) ) ) ), true ),
			'a refused bot'     => array( array( 'refused' => array( $this->screen_line() ) ), false ),
			'a rule'            => array( array( 'rules' => array( $this->screen_rule() ) ), false ),
			'a problem'         => array( array( 'problem' => 'not_started' ), false ),
			'a part that fails' => array( array( 'failed' => array( 'rules' ) ), false ),
		);
	}

	/** @dataProvider no_list */
	public function test_no_card_without_a_visitor( array $data ): void {
		$this->assertStringNotContainsString( self::LIST_TITLE, $this->text( $data ) );
	}

	public function no_list(): array {
		$empty = array( 'since' => 0, 'groups' => array(), 'none' => array( 'ChatGPT' ), 'logged' => array( 'Apple' ), 'maybe' => array(), 'not_confirmed' => array() );
		return array(
			'off'             => array( array( 'on' => false ) ),
			'no data'         => array( array() ),
			'nobody came yet' => array( array( 'visitors' => $empty ) ),
			'no Meta came'    => array( array( 'visitors' => array( 'not_confirmed' => array( array( 'label' => 'Meta', 'visits' => 0 ) ) ) + $empty ) ),
		);
	}

	public function test_a_quiet_week_does_not_say_that_no_bot_ever_came(): void {
		$text = $this->text( $this->visitors( array(), array( 'visits' => 0 ) ) );
		$this->assertStringContainsString( 'No visit in the last 7 days No AI bot reached WordPress in the last 7 days. The list on this page shows earlier visits.', $text );
		$this->assertStringNotContainsString( 'we have not seen an AI bot yet', $text );
		$this->assertStringNotContainsString( 'No visit yet', $text );
	}

	public function test_a_week_without_proof_after_earlier_visitors(): void {
		$text = $this->text( $this->visitors( array( 'none' => array() ), array( 'visits' => 0, 'unconfirmed' => 21 ) ) );
		$this->assertStringContainsString( 'No confirmed visit in the last 7 days 21 visits used the name of an AI bot', $text );
		$this->assertStringNotContainsString( 'No confirmed visit yet', $text );
	}

	public function test_only_a_bot_with_pages_can_be_opened(): void {
		$html = $this->html( $this->visitors() );
		preg_match_all( '/data-genready-pages="([^"]*)"/', $html, $found );
		$this->assertSame( array( 'ChatGPT-User' ), $found[1] );
		$this->assertStringContainsString( 'data-genready-field="pages" aria-live="polite"', $html );
		$this->assertStringContainsString( 'Pages that ChatGPT opened', $this->text( $this->visitors() ) );
	}

	public function test_an_id_that_the_name_has_already_is_not_shown_twice(): void {
		$row  = $this->screen_visitor( array( 'bot' => 'Claude-SearchBot', 'label' => 'Claude (Claude-SearchBot)' ) );
		$text = $this->text( $this->visitors( array( 'groups' => array( 'search' => array( $row ) ) ) ) );
		$this->assertStringContainsString( 'AI search Claude (Claude-SearchBot) Last visit', $text );
	}

	public function test_a_bot_with_refusals_in_a_log_says_that_its_numbers_do_not_have_them(): void {
		$note = 'The log of your firewall can have refusals of this bot that are not in these numbers.';
		$this->assertStringNotContainsString( $note, $this->text( $this->visitors() ) );
		$row = $this->screen_visitor( array( 'in_log' => true ) );
		$this->assertStringContainsString( $note, $this->text( $this->visitors( array( 'groups' => array( 'answers' => array( $row ) ) ) ) ) );
	}

	public function test_the_strip_has_a_bar_for_each_day(): void {
		$days = array_merge( array( null, 0, 1, 50, 100 ), array_fill( 0, 25, 0 ) );
		$html = $this->html( $this->visitors( array( 'groups' => array( 'answers' => array( $this->screen_visitor( array( 'days' => $days ) ) ) ) ) ) );
		$this->assertSame( 1, preg_match( '#<div class="genready-bots__days" aria-hidden="true">(.*?)</div>#s', $html, $strip ) );
		$this->assertSame( 30, substr_count( $strip[1], '<span' ) );
		$this->assertStringStartsWith( '<span class="is-unknown"></span><span></span><span style="height: 8%"></span><span style="height: 50%"></span><span style="height: 100%"></span>', trim( $strip[1] ) );
	}

	public function test_the_bots_without_a_confirmed_visit_have_reasons(): void {
		$text = $this->text( $this->visitors( array( 'groups' => array(), 'logged' => array( 'Apple' ), 'maybe' => array( 'ClaudeBot' ), 'not_confirmed' => array( array( 'label' => 'Meta', 'visits' => 1300 ), array( 'label' => 'ByteDance', 'visits' => 1 ) ) ) ) );
		$this->assertStringContainsString( 'Only refused visits Apple They are in the log of your firewall. See the refusals on this page.', $text );
		$this->assertStringContainsString( 'Perhaps refused ClaudeBot The log of your firewall does not say which bot it was.', $text );
		$this->assertStringContainsString( 'Not confirmed Meta: 1,300 visits ByteDance: 1 visit These companies do not publish the addresses of their bots', $text );
		$this->assertStringNotContainsString( 'visits seen', $text );
		$this->assertStringNotContainsString( 'A day without a bar', $text );
	}

	public function test_names_in_the_list_are_escaped(): void {
		$row  = $this->screen_visitor( array( 'bot' => self::XSS . '"', 'label' => self::XSS ) );
		$html = $this->html( $this->visitors( array( 'groups' => array( 'search' => array( $row ) ), 'none' => array( self::XSS ), 'logged' => array( self::XSS ), 'maybe' => array( self::XSS ), 'not_confirmed' => array( array( 'label' => self::XSS, 'visits' => 2 ) ) ), array( 'caches' => array( self::XSS ) ) ) );
		$this->assertStringNotContainsString( '<script', $html );
	}

	public function test_the_ids_of_the_page_are_unique_with_the_list(): void {
		preg_match_all( '/ id="([^"]+)"/', $this->html( $this->visitors() ), $ids );
		$this->assertSame( $ids[1], array_values( array_unique( $ids[1] ) ) );
	}
}
