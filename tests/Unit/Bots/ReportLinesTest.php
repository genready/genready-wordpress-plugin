<?php
namespace GenReady\Tests\Unit\Bots;

use GenReady\Bots\Check;

require_once __DIR__ . '/ReportTestCase.php';

/** The lines: counts of the recorder joined with the two logs. */
class ReportLinesTest extends ReportTestCase {
	public function test_every_bot_with_one_confirmed_refusal_gets_a_line(): void {
		$this->visits( 'Googlebot', 499 );
		$this->refusals( 'Googlebot', 1, 'alpha' );
		$data = $this->data();
		$this->assertSame(
			array(
				array(
					'key'      => 'Googlebot',
					'label'    => 'Googlebot',
					'names'    => array( 'Googlebot' ),
					'could_be' => array(),
					'shared'   => false,
					'refused'  => 1,
					'from_log' => 0,
					'total'    => 500,
					'read'     => 499,
					'status'   => 403,
					'later'    => false,
					'by'       => array( array( 'slug' => 'alpha', 'name' => 'Alpha Shield', 'rule' => '' ) ),
					'last_at'  => self::NOW - 500,
					'undo'     => false,
					'chosen'   => array(),
					'pages'    => array(),
				),
			),
			$data['refused']
		);
		$this->assertSame( 500, $data['visits'] );
		$this->assertSame( array(), $data['clear'] );
	}

	public function test_an_unconfirmed_refusal_is_no_line(): void {
		$this->refusals( 'Googlebot', 30, 'alpha', array( 'confirmed' => 0 ) );
		$data = $this->data();
		$this->assertSame( array(), $data['refused'] );
		$this->assertSame( 30, $data['unconfirmed'] );
		$this->assertSame( 0, $data['visits'] );
	}

	public function test_lines_are_sorted_by_refusals_and_show_the_total(): void {
		$this->refusals( 'bingbot', 3 );
		$this->refusals( 'Googlebot', 40 );
		$this->refusals( 'ChatGPT-User', 7 );
		$this->visits( 'ChatGPT-User', 3 );
		$this->visits( 'ChatGPT-User', 2, array( 'outcome' => 'not_found', 'status' => 404 ) );
		$data = $this->data();
		$this->assertSame( array( 'Googlebot', 'ChatGPT-User', 'bingbot' ), $this->keys( $data['refused'] ) );
		$this->assertSame( array( 40, 12, 3 ), array_column( $data['refused'], 'total' ) );
		$this->assertSame( array( 0, 3, 0 ), array_column( $data['refused'], 'read' ), 'No page for Googlebot and Bingbot.' );
	}

	public function test_training_bots_go_to_the_grey_line(): void {
		$this->refusals( 'CCBot', 14, 'wordfence' );
		$this->refusals( 'GPTBot', 2, 'wordfence' );
		$data = $this->data();
		$this->assertSame( array(), $data['refused'] );
		$this->assertSame( array( 'CCBot', 'GPTBot' ), $this->keys( $data['training'] ) );
	}

	public function test_google_and_bing_get_a_warning(): void {
		$this->refusals( 'Googlebot', 2 );
		$this->refusals( 'bingbot', 1 );
		$this->assertSame( array( 'Googlebot', 'bingbot' ), $this->keys( $this->data()['refused'] ) );
	}

	public function test_on_purpose_moves_the_line(): void {
		$this->refusals( 'Googlebot', 2 );
		$this->refusals( 'bingbot', 1 );
		$this->later( 'bingbot', 4, 'alpha' );
		$this->options[ Check::PURPOSE ] = array( 'bingbot' );
		$data                            = $this->data();
		$this->assertSame( array( 'bingbot' ), $this->keys( $data['on_purpose'] ) );
		$this->assertSame( array( 'bingbot:later', 'Googlebot' ), $this->keys( $data['refused'] ) );
	}

	/** @dataProvider broken_choices */
	public function test_a_broken_or_old_choice_does_nothing( $stored ): void {
		$this->refusals( 'Googlebot', 2 );
		$this->options[ Check::PURPOSE ] = $stored;
		$data                            = $this->data();
		$this->assertSame( array( 'Googlebot' ), $this->keys( $data['refused'] ) );
		$this->assertSame( array(), $data['on_purpose'] );
		$this->assertSame( array(), $data['failed'] );
	}

	public function broken_choices(): array {
		return array(
			'text'         => array( 'Googlebot' ),
			'number'       => array( 1 ),
			'other values' => array( array( 0, true, null, array( 'Googlebot' ), new \stdClass(), 'OldBot', 'list:gone' ) ),
		);
	}

	public function test_a_503_with_a_name_is_its_own_line_with_later_true(): void {
		$this->later( 'Googlebot', 5, 'alpha' );
		$this->refusals( 'Googlebot', 2, 'alpha' );
		$this->visits( 'Googlebot', 10 );
		$this->later( 'bingbot', 9, '' );
		$data = $this->data();
		$this->assertSame( array( 'Googlebot:later', 'Googlebot' ), $this->keys( $data['refused'] ), 'A 503 without a name is no refusal.' );
		$line = $data['refused'][0];
		$this->assertSame( array( 5, 17, 503, true ), array( $line['refused'], $line['total'], $line['status'], $line['later'] ) );
		$this->assertSame( array(), $line['pages'] );
		$this->assertFalse( $data['refused'][1]['later'] );
	}

	public function test_the_most_frequent_status_and_each_plugin_most_refusals_first(): void {
		$this->refusals( 'Googlebot', 2, 'alpha', array( 'last_at' => self::NOW - 5 ) );
		$this->refusals( 'Googlebot', 3, 'wordfence', array( 'status' => 429 ) );
		$this->refusals( 'Googlebot', 2, '', array( 'status' => 429 ) );
		$line = $this->data()['refused'][0];
		$this->assertSame( 429, $line['status'] );
		$this->assertSame( 7, $line['refused'] );
		$this->assertSame( self::NOW - 5, $line['last_at'] );
		$this->assertSame( array( 'wordfence', 'alpha', '' ), array_column( $line['by'], 'slug' ), 'A cause without a name stays visible.' );
		$this->assertSame( '', $line['by'][2]['name'] );
	}

	public function test_the_pages_of_a_warning(): void {
		foreach ( array( '/a' => 1, '/b' => 9, '/c' => 3, '/d' => 4, '/e' => 5, '/f' => 6 ) as $path => $count ) {
			$this->refusals( 'ChatGPT-User', $count, 'alpha', array( 'path' => $path ) );
		}
		$this->refusals( 'CCBot', 1, 'alpha', array( 'path' => '/a' ) );
		$this->refusals( 'Googlebot', 1, 'alpha' );
		$data = $this->data();
		$this->assertSame( array( '/b', '/f', '/e', '/d', '/c' ), $this->line( $data, 'ChatGPT-User' )['pages'] );
		$this->assertSame( array(), $this->line( $data, 'CCBot' )['pages'] );
		$this->assertCount( 1, $this->db->starting( 'SELECT path' ), 'No query for training bots, and none for Google: its pages are never stored.' );
	}

	// The log of Wordfence.

	public function test_the_wordfence_log_replaces_the_rows_that_name_wordfence(): void {
		$this->counted_long_ago();
		$this->visits( 'Googlebot', 20 );
		$this->refusals( 'Googlebot', 5, 'wordfence' );
		$this->refusals( 'Googlebot', 2, 'alpha' );
		$this->wordfence_log( array( $this->wordfence_row( 'Googlebot', 9, 403, 'Blocked by rule' ) ) );
		$data = $this->data();
		$line = $this->line( $data, 'Googlebot' );
		$this->assertSame( array( 11, 31, 20, 4 ), array( $line['refused'], $line['total'], $line['read'], $line['from_log'] ) );
		$this->assertSame(
			array(
				array( 'slug' => 'wordfence', 'name' => 'Wordfence Security', 'rule' => 'Blocked by rule' ),
				array( 'slug' => 'alpha', 'name' => 'Alpha Shield', 'rule' => '' ),
			),
			$line['by']
		);
		$this->assertSame( self::NOW - 60, $line['last_at'] );
		$this->assertSame( 27, $data['visits'], 'The visits that WordPress saw.' );
	}

	public function test_a_log_with_fewer_refusals_than_the_recorder_loses_nothing(): void {
		$this->counted_long_ago();
		$this->refusals( 'Googlebot', 5, 'wordfence' );
		$this->later( 'bingbot', 6, 'wordfence' );
		$this->wordfence_log( array( $this->wordfence_row( 'Googlebot', 3, 403 ) ), array( 'oldest' => self::NOW - 86400 ) );
		$data = $this->data();
		$line = $this->line( $data, 'Googlebot' );
		$this->assertSame( array( 5, 5, 0 ), array( $line['refused'], $line['total'], $line['from_log'] ) );
		$this->assertSame( 'IP Range not allowed', $line['by'][0]['rule'] );
		$this->assertSame( 6, $this->line( $data, 'bingbot:later' )['refused'] );
		$this->assertSame( self::NOW - 86400, $data['early'][0]['log_since'] );
	}

	public function test_the_log_compares_503_and_the_other_refusals_apart(): void {
		$this->counted_long_ago();
		$this->refusals( 'Googlebot', 3, 'wordfence' );
		$this->later( 'Googlebot', 1, 'wordfence' );
		$this->wordfence_log( array( $this->wordfence_row( 'Googlebot', 8, 503 ), $this->wordfence_row( 'Googlebot', 2, 403 ) ) );
		$data = $this->data();
		$this->assertSame( 8, $this->line( $data, 'Googlebot:later' )['refused'] );
		$this->assertSame( 3, $this->line( $data, 'Googlebot' )['refused'] );
		$this->assertSame( 11, $this->line( $data, 'Googlebot' )['total'] );
	}

	public function test_a_refusal_without_a_name_can_be_the_same_one_as_in_the_log(): void {
		$this->counted_long_ago();
		$this->refusals( 'Googlebot', 6, '' );
		$this->refusals( 'bingbot', 6, '' );
		$this->wordfence_log( array( $this->wordfence_row( 'Googlebot', 10, 403 ), $this->wordfence_row( 'bingbot', 4, 403 ) ) );
		$data = $this->data();
		$line = $this->line( $data, 'Googlebot' );
		$this->assertSame( array( 10, 10, 4 ), array( $line['refused'], $line['total'], $line['from_log'] ), 'Never 16.' );
		$this->assertSame( array( 'wordfence', '' ), array_column( $line['by'], 'slug' ) );
		$this->assertSame( 6, $this->line( $data, 'bingbot' )['refused'], 'Never 10, and never 4.' );
	}

	public function test_a_503_without_a_name_can_be_the_same_one_as_in_the_log(): void {
		$this->counted_long_ago();
		$this->visits( 'Googlebot', 10 );
		$this->later( 'Googlebot', 6, '' );
		$this->wordfence_log( array( $this->wordfence_row( 'Googlebot', 8, 503 ) ) );
		$line = $this->line( $this->data(), 'Googlebot:later' );
		$this->assertSame( array( 8, 18, 2 ), array( $line['refused'], $line['total'], $line['from_log'] ), 'Never 24 visits.' );
	}

	public function test_no_total_when_the_log_is_older_than_the_counts(): void {
		$this->visits( 'Googlebot', 1 );
		$this->wordfence_log( array( $this->wordfence_row( 'Googlebot', 230, 403 ) ) );
		$line = $this->line( $this->data(), 'Googlebot' );
		$this->assertSame( 230, $line['refused'] );
		$this->assertNull( $line['total'], 'The check counts since today, the log goes back a week: 230 of 231 would be false.' );
		$this->assertNull( $line['read'] );
	}

	public function test_without_an_early_wordfence_the_log_is_not_read(): void {
		$this->refusals( 'Googlebot', 5, 'wordfence' );
		$this->wordfence->answer = array( 'rows' => array( $this->wordfence_row( 'Googlebot', 9, 403 ) ), 'proxy' => array(), 'oldest' => 1 );
		$this->assertSame( 5, $this->data()['refused'][0]['refused'] );
		$this->assertSame( array(), $this->wordfence->reads );
	}

	public function test_early_wordfence_in_learning_mode_keeps_the_recorder_rows(): void {
		$this->refusals( 'Googlebot', 5, 'wordfence' );
		$this->wordfence_log( array( $this->wordfence_row( 'Googlebot', 9, 403 ) ) );
		$this->wordfence->learning = true;
		$data                      = $this->data();
		$this->assertSame( 5, $data['refused'][0]['refused'] );
		$this->assertSame( array(), $this->wordfence->reads );
		$this->assertTrue( $data['early'][0]['learning'] );
		$this->assertFalse( $data['early'][0]['log_read'] );
	}

	// The log of All In One Security.

	public function test_aios_early_rows_are_added(): void {
		$this->counted_long_ago();
		$this->visits( 'Googlebot', 60 );
		$this->refusals( 'Googlebot', 2, 'alpha' );
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( 'googlebot', 40 ), $this->aios_row( 'googlebot', 3, 'Block 6G' ) ) );
		$line = $this->data()['refused'][0];
		$this->assertSame( array( 'Googlebot', 45, 105, 60, 43 ), array( $line['key'], $line['refused'], $line['total'], $line['read'], $line['from_log'] ) );
		$this->assertNull( $line['status'], 'The log has no status, and most refusals come from it.' );
		$this->assertSame(
			array(
				array( 'slug' => self::AIOS, 'name' => 'All-In-One Security (AIOS)', 'rule' => 'Block fake Googlebots' ),
				array( 'slug' => self::AIOS, 'name' => 'All-In-One Security (AIOS)', 'rule' => 'Block 6G' ),
				array( 'slug' => 'alpha', 'name' => 'Alpha Shield', 'rule' => '' ),
			),
			$line['by']
		);
	}

	// Half of the refusals have a number, so the owner sees it.
	public function test_a_known_status_wins_a_tie_with_the_log(): void {
		$this->counted_long_ago();
		$this->refusals( 'Googlebot', 3, 'alpha' );
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( 'googlebot', 3 ) ) );
		$line = $this->data()['refused'][0];
		$this->assertSame( array( 6, 3, 403 ), array( $line['refused'], $line['from_log'], $line['status'] ) );
		$this->aios_log( array( $this->aios_row( 'googlebot', 4 ) ) );
		$this->assertNull( $this->data()['refused'][0]['status'], 'One more without a number.' );
	}

	public function test_refusals_from_before_the_early_mode_are_not_counted_twice(): void {
		$this->counted_long_ago();
		$this->refusals( 'Googlebot', 5, self::AIOS );
		$this->refusals( 'Claude-User', 4, self::AIOS );
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( 'googlebot', 40 ), $this->aios_row( 'anthropic', 10 ) ) );
		$data = $this->data();
		$this->assertSame( 40, $this->line( $data, 'Googlebot' )['refused'] );
		$this->assertSame( 4, $this->line( $data, 'Claude-User' )['refused'] );
		$this->assertSame( 6, $this->line( $data, 'list:anthropic' )['refused'] );
	}

	public function test_aios_must_use_mode_and_normal_mode_add_only_the_rule_name(): void {
		$this->visits( 'Googlebot', 1 );
		$this->refusals( 'Googlebot', 5, self::AIOS );
		$this->aios_log( array( $this->aios_row( 'googlebot', 40 ), $this->aios_row( 'bingbot', 3 ) ) );
		$data = $this->data();
		$this->assertSame( array( 'Googlebot' ), $this->keys( $data['refused'] ) );
		$line = $data['refused'][0];
		$this->assertSame( array( 5, 6, 0 ), array( $line['refused'], $line['total'], $line['from_log'] ) );
		$this->assertSame( array( 'Block fake Googlebots' ), array_column( $line['by'], 'rule' ) );
		$this->assertSame( array(), $data['early'] );
	}

	public function test_the_aios_log_is_not_read_when_nothing_names_it(): void {
		$this->refusals( 'Googlebot', 5, 'alpha' );
		$this->data();
		$this->assertSame( array(), $this->aios->reads );
	}

	public function test_a_rule_name_is_given_only_when_one_line_can_be_meant(): void {
		$this->refusals( 'Claude-User', 5, self::AIOS );
		$this->aios_log( array( $this->aios_row( 'anthropic', 5, 'Blacklist' ) ) );
		$this->assertSame( 'Blacklist', $this->data()['refused'][0]['by'][0]['rule'] );
		$this->refusals( 'Claude-SearchBot', 5, self::AIOS );
		foreach ( $this->data()['refused'] as $line ) {
			$this->assertSame( '', $line['by'][0]['rule'], 'The log does not say which of the two bots.' );
		}
	}

	public function test_a_list_with_three_bots_gives_a_company_line(): void {
		$this->counted_long_ago();
		$this->visits( 'Claude-User', 3 );
		$this->visits( 'Googlebot', 3 );
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( 'anthropic', 8, 'Blacklist' ) ) );
		$data = $this->data();
		$line = $data['refused'][0];
		$this->assertSame( 'list:anthropic', $line['key'] );
		$this->assertSame( 'Claude', $line['label'] );
		$this->assertSame( array( 'Claude', 'ClaudeBot' ), $line['could_be'] );
		$this->assertSame( array( 8, 8 ), array( $line['refused'], $line['from_log'] ) );
		$this->assertNull( $line['total'] );
		$this->assertNull( $line['read'] );
		$this->assertNull( $line['status'] );
		$this->assertSame( array( 'Googlebot' ), $data['clear'], 'Claude-User got pages, but the company line can mean it.' );
		$this->assertSame( array( 'Claude', 'ClaudeBot' ), $data['unsure'] );
		$this->assertStringNotContainsString( 'Claude', implode( ' ', $data['none'] ) );
	}

	public function test_a_company_line_can_be_on_purpose(): void {
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( 'anthropic', 8 ), $this->aios_row( 'unknown-list', 2 ) ) );
		$this->options[ Check::PURPOSE ] = array( 'list:anthropic' );
		$data                            = $this->data();
		$this->assertSame( array( 'list:anthropic' ), $this->keys( $data['on_purpose'] ) );
		$this->assertSame( array(), $data['refused'] );
	}

	// The bots without a refusal.

	public function test_two_bots_with_one_label_show_the_bot_name(): void {
		$this->refusals( 'Claude-User', 5 );
		$this->refusals( 'Claude-SearchBot', 4 );
		$this->assertSame( array( 'Claude (Claude-User)', 'Claude (Claude-SearchBot)' ), array_column( $this->data()['refused'], 'label' ) );
	}

	public function test_a_label_shows_once_or_with_the_name_when_the_bots_differ(): void {
		$this->visits( 'Claude-User', 1 );
		$this->visits( 'Claude-SearchBot', 1 );
		$this->visits( 'Perplexity-User', 1 );
		$data = $this->data();
		$this->assertSame( array( 'Claude', 'Perplexity (Perplexity-User)' ), $data['clear'] );
		$this->assertContains( 'Perplexity (PerplexityBot)', $data['none'] );
		$this->assertNotContains( 'Claude', $data['none'] );
	}

	public function test_a_bot_is_clear_only_when_it_got_a_page_and_no_refusal(): void {
		$this->visits( 'Googlebot', 1 );
		$this->visits( 'bingbot', 4 );
		$this->later( 'bingbot', 1, 'alpha' );
		$this->visits( 'Applebot', 2, array( 'outcome' => 'not_found', 'status' => 404 ) );
		$this->later( 'ChatGPT-User', 2, '' );
		$data = $this->data();
		$this->assertSame( array( 'Googlebot' ), $data['clear'] );
		$this->assertSame( array( 'ChatGPT', 'Apple' ), $data['unread'], 'They came, but got no page. This is not "no visit" and not "no refusal".' );
		$this->assertNotContains( 'Apple', $data['none'] );
	}

	public function test_a_bot_without_a_list_is_not_called_a_bot_without_a_visit(): void {
		$this->visits( 'meta-externalagent', 50, array( 'confirmed' => 0 ) );
		$data = $this->data();
		$this->assertSame( array( 'Meta', 'ByteDance' ), $data['no_list'] );
		$this->assertNotContains( 'Meta', $data['none'] );
		$this->assertSame( 50, $data['unconfirmed'] );
	}

	public function test_window(): void {
		$this->refusals( 'Googlebot', 1, '', array( 'day' => '2026-12-20' ) );
		$this->refusals( 'bingbot', 1, '', array( 'day' => '2026-12-21' ) );
		$this->early( self::AIOS );
		$this->aios_log( array() );
		$this->wordfence_log( array() );
		$this->assertSame( array( 'bingbot' ), $this->keys( $this->data()['refused'] ) );
		$this->assertSame( array( self::SINCE ), $this->aios->reads, 'The logs start at the same moment as the counts (days are UTC).' );
		$this->assertSame( array( self::SINCE ), $this->wordfence->reads );
	}
}
