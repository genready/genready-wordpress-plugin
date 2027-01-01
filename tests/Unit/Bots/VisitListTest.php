<?php
namespace GenReady\Tests\Unit\Bots;

use GenReady\Bots\Catalog;
use GenReady\Bots\VisitList;
use PHPUnit\Framework\TestCase;

/** The list "AI bots that visited your site", without a database and without words. */
class VisitListTest extends TestCase {
	/** 2026-12-27 12:00:00 UTC. The window starts on 2026-11-28. */
	const NOW = 1798372800;

	private function row( string $day, string $bot, int $visits, int $last_at = 1798250000, bool $confirmed = true ): array {
		return array( 'day' => $day, 'bot' => $bot, 'confirmed' => $confirmed, 'visits' => $visits, 'last_at' => $last_at );
	}

	private function build( array $rows, string $first_day = '2026-11-01', array $logged = array(), array $maybe = array() ): array {
		return VisitList::build( $rows, $first_day, self::NOW, $logged, $maybe );
	}

	public function test_a_bot_gets_its_visits_its_last_visit_and_30_days(): void {
		$list = $this->build(
			array(
				$this->row( '2026-12-26', 'GPTBot', 3, 1798250000 ),
				$this->row( '2026-12-27', 'GPTBot', 4, 1798365600 ),
			)
		);
		$row  = $list['groups']['training'][0];
		$this->assertSame( array( 'GPTBot', 'GPTBot', 7, 1798365600, true ), array( $row['bot'], $row['label'], $row['visits'], $row['last_at'], $row['has_pages'] ) );
		$this->assertCount( 30, $row['days'] );
		$this->assertSame( array( 0, 3, 4 ), array_slice( $row['days'], 27 ) );
		$this->assertSame( 0, $list['since'] );
	}

	public function test_days_before_the_first_count_are_null(): void {
		$list = $this->build( array( $this->row( '2026-12-27', 'GPTBot', 4 ) ), '2026-12-26' );
		$this->assertSame( array( null, 0, 4 ), array_slice( $list['groups']['training'][0]['days'], 27 ) );
		$this->assertSame( 1798243200, $list['since'] );
	}

	// VisitStore deletes older days. So after a month the first count is on the first day of the window, and the title
	// must say "Last 30 days" then.
	public function test_the_start_is_named_only_when_a_day_of_the_window_is_missing(): void {
		$rows = array( $this->row( '2026-12-27', 'GPTBot', 1 ) );
		$this->assertSame( 1798372800 - 43200 - 28 * 86400, $this->build( $rows, '2026-11-29' )['since'] );
		$this->assertSame( 0, $this->build( $rows, '2026-11-28' )['since'] );
		$this->assertSame( 0, $this->build( $rows, '2026-11-27' )['since'] );
	}

	public function test_a_day_outside_the_window_is_ignored(): void {
		$list = $this->build(
			array(
				$this->row( '2026-11-27', 'GPTBot', 5 ),
				$this->row( '2026-11-28', 'CCBot', 2 ),
				$this->row( '2026-12-28', 'GPTBot', 5 ),
				$this->row( '2026-12-28', 'meta-externalagent', 5, 1798250000, false ),
			)
		);
		$this->assertSame( array( 'CCBot' ), array_column( $list['groups']['training'], 'bot' ) );
		$this->assertSame( 2, $list['groups']['training'][0]['days'][0] );
		$this->assertSame( array( 0, 0 ), array_column( $list['not_confirmed'], 'visits' ) );
	}

	public function test_groups_have_a_fixed_order_and_the_newest_visit_first(): void {
		$list = $this->build(
			array(
				$this->row( '2026-12-26', 'Googlebot', 1 ),
				$this->row( '2026-12-26', 'CCBot', 90, 1798250000 ),
				$this->row( '2026-12-26', 'GPTBot', 1, 1798250001 ),
				$this->row( '2026-12-26', 'Claude-User', 1 ),
			)
		);
		$this->assertSame( array( 'answers', 'training', 'engines' ), array_keys( $list['groups'] ) );
		$this->assertSame( array( 'GPTBot', 'CCBot' ), array_column( $list['groups']['training'], 'bot' ) );
	}

	public function test_a_visit_that_is_not_confirmed_is_never_a_visitor(): void {
		$list = $this->build( array( $this->row( '2026-12-26', 'ChatGPT-User', 5, 1798250000, false ) ) );
		$this->assertSame( array(), $list['groups'] );
		$this->assertContains( 'ChatGPT', $list['none'] );
		$this->assertNotContains( 'ChatGPT', array_column( $list['not_confirmed'], 'label' ) );
	}

	// We can never confirm these bots, so "No confirmed visit yet" would promise something.
	public function test_meta_and_bytedance_get_a_number_of_their_own(): void {
		$list = $this->build(
			array(
				$this->row( '2026-12-26', 'meta-externalagent', 9, 1798250000, false ),
				$this->row( '2026-12-27', 'meta-externalagent', 4, 1798250000, false ),
			)
		);
		$this->assertSame( array( array( 'label' => 'Meta', 'visits' => 13 ), array( 'label' => 'ByteDance', 'visits' => 0 ) ), $list['not_confirmed'] );
		$this->assertSame( array(), array_intersect( array( 'Meta', 'ByteDance' ), $list['none'] ) );
		$this->assertSame( array(), $list['groups'] );
	}

	public function test_a_bot_that_only_a_log_knows_has_a_place_of_its_own(): void {
		$list = $this->build( array(), '', array( 'Applebot' ), array( 'Claude-User', 'Applebot' ) );
		$this->assertSame( array( 'Apple' ), $list['logged'] );
		$this->assertSame( array( 'Claude (Claude-User)' ), $list['maybe'] );
		$this->assertNotContains( 'Apple', $list['none'] );
		$this->assertContains( 'Claude (Claude-SearchBot)', $list['none'] );
	}

	public function test_a_row_knows_that_a_log_has_refusals_that_are_not_in_its_numbers(): void {
		$rows = array( $this->row( '2026-12-26', 'Applebot', 1 ), $this->row( '2026-12-26', 'Claude-User', 1 ), $this->row( '2026-12-26', 'GPTBot', 1 ) );
		$list = $this->build( $rows, '2026-11-01', array( 'Applebot' ), array( 'Claude-User' ) );
		$this->assertTrue( $list['groups']['search'][0]['in_log'] );
		$this->assertTrue( $list['groups']['answers'][0]['in_log'] );
		$this->assertFalse( $list['groups']['training'][0]['in_log'] );
	}

	public function test_a_bot_with_a_visit_is_in_no_other_list(): void {
		$list = $this->build( array( $this->row( '2026-12-26', 'Applebot', 1 ) ), '2026-11-01', array( 'Applebot' ), array( 'Applebot' ) );
		$this->assertSame( array( 'Applebot' ), array_column( $list['groups']['search'], 'bot' ) );
		$this->assertSame( array( array(), array() ), array( $list['logged'], $list['maybe'] ) );
		$this->assertNotContains( 'Apple', $list['none'] );
	}

	// Without a bot in more than one place, and without two bots of one name in one list, the places add up.
	public function test_every_bot_has_exactly_one_place(): void {
		$list  = $this->build(
			array(
				$this->row( '2026-12-26', 'Claude-User', 1 ),
				$this->row( '2026-12-26', 'PerplexityBot', 1 ),
				$this->row( '2026-12-26', 'Bytespider', 1, 1798250000, false ),
			),
			'2026-11-01',
			array( 'Applebot' ),
			array( 'GPTBot' )
		);
		$count = count( $list['none'] ) + count( $list['logged'] ) + count( $list['maybe'] ) + count( $list['not_confirmed'] );
		foreach ( $list['groups'] as $rows ) {
			$count += count( $rows );
		}
		$this->assertSame( count( Catalog::BOTS ), $count );
	}

	public function test_google_and_bing_have_no_pages(): void {
		$list = $this->build( array( $this->row( '2026-12-26', 'Googlebot', 1 ), $this->row( '2026-12-26', 'bingbot', 1 ) ) );
		$this->assertSame( array( false, false ), array_column( $list['groups']['engines'], 'has_pages' ) );
	}

	public function test_a_bot_of_an_old_version_is_ignored(): void {
		$this->assertSame( array(), $this->build( array( $this->row( '2026-12-26', 'OldBot', 1 ) ) )['groups'] );
	}

	public function test_an_empty_table(): void {
		$list = $this->build( array(), '' );
		$this->assertSame( array( 0, array() ), array( $list['since'], $list['groups'] ) );
	}
}
