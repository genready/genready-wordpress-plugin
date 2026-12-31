<?php
namespace GenReady\Tests\Unit\Bots;

require_once __DIR__ . '/ReportTestCase.php';

/** Joins worked out by hand: what the recorder and the two logs hold, and the lines that must come out. */
class ReportJoinTest extends ReportTestCase {
	/** Each case: the counts, the Wordfence log or null, the All In One Security log or null, is it early, and key => refused, total, from_log. */
	public function joins(): array {
		$aios   = self::AIOS;
		$pages  = array( 'visits', 'Googlebot', 20 );
		$search = array( 'visits', 'Claude-SearchBot', 20 );
		return array(
			'Wordfence, recorder only'           => array( array( $pages, array( 'refusals', 'Googlebot', 5, 'wordfence' ) ), array(), null, false, array( 'Googlebot' => array( 5, 25, 0 ) ) ),
			'Wordfence, log only'                => array( array( $pages ), array( array( 'Googlebot', 9, 403 ) ), null, false, array( 'Googlebot' => array( 9, 29, 9 ) ) ),
			'Wordfence, recorder has more'       => array( array( $pages, array( 'refusals', 'Googlebot', 7, 'wordfence' ) ), array( array( 'Googlebot', 4, 403 ) ), null, false, array( 'Googlebot' => array( 7, 27, 0 ) ) ),
			'Wordfence, log has more'            => array( array( $pages, array( 'refusals', 'Googlebot', 4, 'wordfence' ) ), array( array( 'Googlebot', 9, 403 ) ), null, false, array( 'Googlebot' => array( 9, 29, 5 ) ) ),
			'Wordfence, 403 and 503'             => array( array( $pages, array( 'refusals', 'Googlebot', 2, 'wordfence' ), array( 'later', 'Googlebot', 3, 'wordfence' ) ), array( array( 'Googlebot', 5, 403 ), array( 'Googlebot', 3, 503 ) ), null, false, array( 'Googlebot' => array( 5, 28, 3 ), 'Googlebot:later' => array( 3, 28, 0 ) ) ),
			'a nameless 403 in the log'          => array( array( $pages, array( 'refusals', 'Googlebot', 4, '' ) ), array( array( 'Googlebot', 9, 403 ) ), null, false, array( 'Googlebot' => array( 9, 29, 5 ) ) ),
			'a nameless 503 in the log'          => array( array( $pages, array( 'later', 'Googlebot', 4, '' ) ), array( array( 'Googlebot', 9, 503 ) ), null, false, array( 'Googlebot:later' => array( 9, 29, 5 ) ) ),
			'a nameless 429 is no 403 of a log'  => array( array( array( 'refusals', 'Googlebot', 6, '', array( 'status' => 429 ) ) ), array( array( 'Googlebot', 6, 403 ) ), null, false, array( 'Googlebot' => array( 12, 12, 6 ) ) ),
			'a second plugin'                    => array( array( $pages, array( 'refusals', 'Googlebot', 3, 'alpha' ), array( 'refusals', 'Googlebot', 2, 'wordfence' ) ), array( array( 'Googlebot', 5, 403 ) ), null, false, array( 'Googlebot' => array( 8, 28, 3 ) ) ),
			'a second plugin and nameless ones'  => array( array( $pages, array( 'refusals', 'Googlebot', 3, 'alpha' ), array( 'refusals', 'Googlebot', 2, '' ), array( 'later', 'Googlebot', 4, '' ), array( 'later', 'Googlebot', 1, 'wordfence' ) ), array( array( 'Googlebot', 5, 403 ), array( 'Googlebot', 8, 503 ) ), null, false, array( 'Googlebot' => array( 8, 36, 3 ), 'Googlebot:later' => array( 8, 36, 3 ) ) ),
			'early AIOS'                         => array( array( $pages ), null, array( array( 'googlebot', 8 ) ), true, array( 'Googlebot' => array( 8, 28, 8 ) ) ),
			'early AIOS, normal mode before'     => array( array( $pages, array( 'refusals', 'Googlebot', 5, $aios ) ), null, array( array( 'googlebot', 8 ) ), true, array( 'Googlebot' => array( 8, 28, 3 ) ) ),
			'AIOS in its normal mode'            => array( array( $pages, array( 'refusals', 'Googlebot', 5, $aios ) ), null, array( array( 'googlebot', 5 ) ), false, array( 'Googlebot' => array( 5, 25, 0 ) ) ),
			'early AIOS and its maintenance'     => array( array( $pages, array( 'later', 'Googlebot', 8, $aios ) ), null, array( array( 'googlebot', 8 ) ), true, array( 'Googlebot' => array( 8, 36, 8 ), 'Googlebot:later' => array( 8, 36, 0 ) ) ),
			'early AIOS, maintenance, company'   => array( array( $search, array( 'later', 'Claude-User', 8, $aios ) ), null, array( array( 'anthropic', 8 ) ), true, array( 'Claude-User:later' => array( 8, 8, 0 ), 'list:anthropic' => array( 8, null, 8 ) ) ),
			'early AIOS and its login (401)'     => array( array( $pages, array( 'refusals', 'Googlebot', 6, $aios, array( 'status' => 401 ) ) ), null, array( array( 'googlebot', 8 ) ), true, array( 'Googlebot' => array( 14, 34, 8 ) ) ),
			'early AIOS, log younger than a 403' => array( array( $search, array( 'refusals', 'Claude-User', 5, $aios, array( 'day' => '2026-12-22', 'last_at' => self::NOW - 5 * 86400 ) ) ), null, array( array( 'anthropic', 5 ) ), true, array( 'Claude-User' => array( 5, 5, 0 ), 'list:anthropic' => array( 5, null, 5 ) ), array( 'oldest' => self::NOW - 86400 ) ),
			'both early'                         => array( array( $pages ), array( array( 'Googlebot', 5, 403 ) ), array( array( 'googlebot', 4 ) ), true, array( 'Googlebot' => array( 9, 29, 9 ) ) ),
			'early Wordfence, normal AIOS'       => array( array( $pages, array( 'refusals', 'Googlebot', 3, $aios ) ), array( array( 'Googlebot', 5, 403 ) ), array( array( 'googlebot', 3 ) ), false, array( 'Googlebot' => array( 8, 28, 5 ) ) ),
			'shared, log only'                   => array( array( $search ), null, array( array( 'oai-searchbot+gptbot', 12 ) ), true, array( 'list:oai-searchbot+gptbot' => array( 12, null, 12 ) ) ),
			'shared, both bots alone too'        => array( array( $search ), null, array( array( 'oai-searchbot+gptbot', 12 ), array( 'gptbot', 5 ), array( 'oai-searchbot', 2 ) ), true, array( 'GPTBot' => array( 5, 5, 5 ), 'OAI-SearchBot' => array( 2, 2, 2 ), 'list:oai-searchbot+gptbot' => array( 12, null, 12 ) ) ),
			'shared, normal mode before'         => array( array( $search, array( 'refusals', 'GPTBot', 5, $aios ) ), null, array( array( 'oai-searchbot+gptbot', 2 ), array( 'gptbot', 5 ) ), true, array( 'GPTBot' => array( 5, 5, 0 ), 'list:oai-searchbot+gptbot' => array( 2, null, 2 ) ) ),
			'shared, counted before'             => array( array( $search, array( 'refusals', 'GPTBot', 5, $aios ) ), null, array( array( 'oai-searchbot+gptbot', 2 ), array( 'gptbot', 3 ) ), true, array( 'GPTBot' => array( 5, 5, 0 ) ) ),
			'shared, AIOS in its normal mode'    => array( array( $search, array( 'refusals', 'GPTBot', 5, $aios ) ), null, array( array( 'oai-searchbot+gptbot', 5 ) ), false, array( 'GPTBot' => array( 5, 5, 0 ) ) ),
			'shared by two companies'            => array( array( $search ), null, array( array( 'perplexitybot+gptbot', 4 ) ), true, array( 'list:perplexitybot+gptbot' => array( 4, null, 4 ) ) ),
			'three lists'                        => array( array( array( 'visits', 'Claude-User', 3 ), array( 'refusals', 'Claude-User', 2, 'alpha' ) ), null, array( array( 'anthropic', 6 ), array( 'ccbot', 4 ), array( 'googlebot', 1 ) ), true, array( 'CCBot' => array( 4, 4, 4 ), 'Claude-User' => array( 2, 5, 0 ), 'Googlebot' => array( 1, 1, 1 ), 'list:anthropic' => array( 6, null, 6 ) ) ),
		);
	}

	/** @dataProvider joins */
	public function test_a_join( array $counts, ?array $wordfence, ?array $aios, bool $early, array $want, array $log = array() ): void {
		$this->counted_long_ago();
		foreach ( $counts as $step ) {
			$method = array_shift( $step );
			$this->$method( ...$step );
		}
		if ( null !== $wordfence ) {
			$this->wordfence_log( array_map( function ( $row ) { return $this->wordfence_row( ...$row ); }, $wordfence ) );
		}
		if ( $early ) {
			$this->early( self::AIOS, 'aios-bootstrap.php' );
		}
		if ( null !== $aios ) {
			$this->aios_log( array_map( function ( $row ) { return $this->aios_row( ...$row ); }, $aios ), $log );
		}
		$data = $this->data();
		$got  = array();
		foreach ( array_merge( $data['refused'], $data['training'] ) as $line ) {
			$got[ $line['key'] ] = array( $line['refused'], $line['total'], $line['from_log'] );
		}
		ksort( $got );
		ksort( $want );
		$this->assertSame( $want, $got );
		$this->assertSame( array(), $data['failed'] );
		$this->assert_every_bot_has_a_place( $data );
	}

	/** Each of the 17 bots is in a line of its own or in one group, never in two groups and never missing. */
	private function assert_every_bot_has_a_place( array $data ): void {
		$places = array();
		foreach ( array( 'clear', 'unread', 'none', 'no_list', 'unsure' ) as $group ) {
			$places = array_merge( $places, $data[ $group ] );
		}
		foreach ( array_merge( $data['refused'], $data['training'], $data['on_purpose'] ) as $line ) {
			if ( ! $line['could_be'] ) {
				$places[] = $line['label'];
			}
		}
		foreach ( \GenReady\Bots\Catalog::BOTS as $id => $bot ) {
			$found = array_intersect( array_unique( $places ), array( $bot['label'], $bot['label'] . " ($id)" ) );
			$this->assertCount( 1, $found, $id );
		}
	}

	// An address that two bots share.

	/** The log has 12 refusals from an address of both OpenAI bots. */
	private function shared( array $purpose = array(), string $lists = 'oai-searchbot+gptbot' ): array {
		$this->options[ \GenReady\Bots\Check::PURPOSE ] = $purpose;
		$this->counted_long_ago();
		$this->visits( 'GPTBot', 3 );
		$this->visits( 'OAI-SearchBot', 3 );
		$this->visits( 'Googlebot', 3 );
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( $lists, 12, 'Blocked user agents' ) ) );
		return $this->data();
	}

	public function test_a_shared_address_names_both_bots_and_none_is_clear(): void {
		$data = $this->shared();
		$line = $data['refused'][0];
		$this->assertSame( 'OpenAI (OAI-SearchBot or GPTBot)', $line['label'] );
		$this->assertSame( array( 'OAI-SearchBot', 'GPTBot' ), $line['names'] );
		$this->assertSame( array( 'OpenAI', 'GPTBot' ), $line['could_be'] );
		$this->assertTrue( $line['shared'] );
		$this->assertSame( array(), $line['chosen'] );
		$this->assertSame( array( 'Googlebot' ), $data['clear'] );
		$this->assertSame( array( 'OpenAI', 'GPTBot' ), $data['unsure'] );
	}

	public function test_an_address_of_two_companies_names_no_company(): void {
		$this->assertSame( 'PerplexityBot or GPTBot', $this->shared( array(), 'perplexitybot+gptbot' )['refused'][0]['label'] );
	}

	public function test_three_bots_at_one_address(): void {
		$this->assertSame( 'PerplexityBot, GPTBot or Amazonbot', $this->shared( array(), 'perplexitybot+gptbot+amazonbot' )['refused'][0]['label'] );
	}

	public function test_only_training_bots_at_a_shared_address_are_no_warning(): void {
		$data = $this->shared( array(), 'gptbot+ccbot' );
		$this->assertSame( array( 'list:gptbot+ccbot' ), $this->keys( $data['training'] ) );
		$this->assertSame( array(), $data['refused'] );
	}

	// It can be the bot that the owner blocks, or the other one. The log does not say it, so the line stays.
	public function test_one_bot_on_purpose_stays_a_warning_that_names_it(): void {
		$line = $this->shared( array( 'GPTBot' ) )['refused'][0];
		$this->assertSame( 'list:oai-searchbot+gptbot', $line['key'] );
		$this->assertSame( array( 'GPTBot' ), $line['chosen'] );
	}

	public function test_all_its_bots_on_purpose_is_on_purpose_without_undo(): void {
		$data = $this->shared( array( 'GPTBot', 'OAI-SearchBot' ) );
		$this->assertSame( array(), $data['refused'] );
		$this->assertSame( array( false ), array_column( $data['on_purpose'], 'undo' ), 'The choice is at the two bots.' );
	}

	public function test_a_stored_choice_that_is_no_text_is_left_out(): void {
		$data = $this->shared( array( array( 'GPTBot' ), new \stdClass(), null, 7, 'GPTBot' ) );
		$this->assertSame( array(), $data['failed'] );
		$this->assertSame( array( 'GPTBot' ), $data['refused'][0]['chosen'] );
	}

	public function test_the_line_itself_on_purpose_has_undo(): void {
		$data = $this->shared( array( 'list:oai-searchbot+gptbot' ) );
		$this->assertSame( array( true ), array_column( $data['on_purpose'], 'undo' ) );
	}

	// All In One Security: refusals that its log never has.

	public function test_a_maintenance_does_not_hide_the_refusals_of_the_firewall(): void {
		$this->counted_long_ago();
		$this->visits( 'Claude-SearchBot', 20 );
		$this->later( 'Claude-User', 50, self::AIOS );
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( 'anthropic', 8, 'Blacklist' ) ) );
		$data = $this->data();
		$this->assertSame( 8, $this->line( $data, 'list:anthropic' )['refused'] );
		$this->assertSame( array( '' ), array_column( $this->line( $data, 'Claude-User:later' )['by'], 'rule' ), 'A maintenance is no rule of the firewall.' );
		$this->assertSame( array(), $data['clear'] );
		$this->assertSame( array( 'Claude (Claude-SearchBot)', 'ClaudeBot' ), $data['unsure'] );
	}

	public function test_a_403_of_the_author_check_gives_too_few_but_never_a_false_clear(): void {
		$this->counted_long_ago();
		$this->visits( 'Claude-SearchBot', 20 );
		$this->refusals( 'Claude-User', 9, self::AIOS );
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( 'anthropic', 8, 'Blacklist' ) ) );
		$data = $this->data();
		$this->assertSame( array( 'Claude-User' ), $this->keys( $data['refused'] ), 'The 8 entries can be the same refusals.' );
		$this->assertSame( '', $data['refused'][0]['by'][0]['rule'], 'The entries can also be of another bot.' );
		$this->assertSame( array(), $data['clear'] );
		$this->assertSame( array( 'Claude (Claude-SearchBot)', 'ClaudeBot' ), $data['unsure'] );
	}

	public function test_a_bot_in_the_log_of_the_normal_mode_is_not_clear_either(): void {
		$this->visits( 'bingbot', 20 );
		$this->refusals( 'Googlebot', 5, self::AIOS );
		$this->aios_log( array( $this->aios_row( 'googlebot', 5 ), $this->aios_row( 'bingbot', 3 ) ) );
		$data = $this->data();
		$this->assertSame( array(), $data['clear'] );
		$this->assertSame( array( 'Bingbot' ), $data['unsure'] );
	}

	public function test_a_rule_is_not_the_cause_of_a_401(): void {
		$this->refusals( 'Googlebot', 5, self::AIOS, array( 'status' => 401 ) );
		$this->aios_log( array( $this->aios_row( 'googlebot', 5 ) ) );
		$this->assertSame( '', $this->data()['refused'][0]['by'][0]['rule'] );
	}

	public function test_unsure_stays_while_the_check_has_a_problem(): void {
		$this->check->problem = 'not_started';
		$this->refusals( 'Claude-User', 9, self::AIOS );
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( 'anthropic', 8 ) ) );
		$this->assertSame( array( 'Claude (Claude-SearchBot)', 'ClaudeBot' ), $this->data()['unsure'] );
	}

	// Errors of the server.

	public function test_server_errors_without_a_name_are_told_beside_clear(): void {
		$this->visits( 'Googlebot', 1 );
		$this->later( 'Googlebot', 50, '' );
		$this->visits( 'Claude-User', 60, array( 'outcome' => 'server_error', 'status' => 500 ) );
		$this->visits( 'Claude-User', 2, array( 'outcome' => 'server_error', 'status' => 502 ) );
		$this->later( 'bingbot', 9, 'alpha' );
		$this->later( 'bingbot', 9, '', array( 'confirmed' => 0 ) );
		$this->visits( 'Applebot', 4, array( 'outcome' => 'not_found', 'status' => 404 ) );
		$data = $this->data();
		$this->assertSame( array( array( 'label' => 'Claude (Claude-User)', 'count' => 62 ), array( 'label' => 'Googlebot', 'count' => 50 ) ), $data['server_errors'] );
		$this->assertSame( array( 'Googlebot' ), $data['clear'] );
	}

	public function test_a_503_that_the_log_of_wordfence_explains_is_no_server_error(): void {
		$this->counted_long_ago();
		$this->later( 'Googlebot', 6, '' );
		$this->wordfence_log( array( $this->wordfence_row( 'Googlebot', 4, 503 ) ) );
		$this->assertSame( array( array( 'label' => 'Googlebot', 'count' => 2 ) ), $this->data()['server_errors'] );
	}

	// A failure leaves a sign, and no half result.

	public function test_an_exception_in_the_counts_leaves_a_sign(): void {
		$this->refusals( 'Googlebot', 30, 'alpha' );
		$this->db->throw_on = 'SUM(visits)';
		$data               = $this->data();
		$this->assertSame( array( 'counts' ), $data['failed'] );
		$this->assertSame( array(), $data['none'] );
	}

	public function test_the_start_of_wordpress_in_another_folder_leaves_a_sign(): void {
		$this->firewall         = new \GenReady\Bots\EarlyFirewall();
		$this->site['included'] = array( '/srv/wordfence-waf.php', $this->root . '/index.php', '/opt/wp/wp-settings.php' );
		$this->assertSame( array( 'early' ), $this->data()['failed'] );
	}

	public function test_a_failed_join_costs_only_the_log_of_that_plugin(): void {
		$this->visits( 'Googlebot', 1 );
		$this->wordfence_log( array( $this->wordfence_row( 'Googlebot', 230, 403 ) ) );
		$this->early( self::AIOS );
		$this->aios_log( array( $this->aios_row( 'bingbot', 4 ), array( 'list' => 'googlebot', 'count' => 2, 'rule' => null, 'last_at' => 1 ) ) );
		$data = $this->data();
		$this->assertSame( array( 'aios_log' ), $data['failed'] );
		$this->assertSame( array( 'Googlebot' ), $this->keys( $data['refused'] ), 'Nothing of the failed join stays.' );
		$this->assertSame( 230, $data['refused'][0]['refused'] );
		$this->assertNull( $data['refused'][0]['total'], 'Never "230 of 231".' );
		$this->assertSame( array( true, false ), array_column( $data['early'], 'log_read' ) );
	}

	public function test_a_failed_join_leaves_no_rule_in_a_line(): void {
		$this->refusals( 'Googlebot', 5, self::AIOS );
		$this->aios_log( array( $this->aios_row( 'googlebot', 5 ), array( 'list' => 'googlebot', 'count' => 2, 'rule' => null, 'last_at' => 1 ) ) );
		$data = $this->data();
		$this->assertSame( array( 'aios_log' ), $data['failed'] );
		$this->assertSame( array( '' ), array_column( $data['refused'][0]['by'], 'rule' ) );
	}

	public function test_an_unreadable_aios_log_in_the_normal_mode_leaves_a_sign(): void {
		$this->refusals( 'Googlebot', 5, self::AIOS );
		$data = $this->data();
		$this->assertSame( array( 'aios_log' ), $data['failed'] );
		$this->assertSame( 5, $data['refused'][0]['refused'] );
	}
}
