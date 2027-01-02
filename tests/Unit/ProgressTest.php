<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Editor\Progress;
use PHPUnit\Framework\TestCase;

class ProgressTest extends TestCase {
	const DAY = 86400;
	const NOW = 1798452000; // 2026-12-28 10:00 UTC.

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Monkey\Functions\stubTranslationFunctions();
		Monkey\Functions\when( '_n' )->alias( function ( $one, $many, $n ) { return 1 === $n ? $one : $many; } );
		Monkey\Functions\when( 'get_option' )->justReturn( 'F j, Y' );
		Monkey\Functions\when( 'wp_date' )->alias( function ( $format, $time ) { return gmdate( $format, $time ); } );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function text( int $score, int $was, array $before = array(), int $age = 60 ): array {
		return Progress::text( $score, self::NOW, $before + array( 'score' => $was, 'at' => self::NOW - $age, 'solved' => array(), 'new' => array(), 'same' => false ) );
	}

	public static function scores(): array {
		return array(
			'higher'           => array( 85, 72, 2 * self::DAY, '13 points higher than on December 26, 2026 (72)', 'up' ),
			'lower'            => array( 72, 76, 2 * self::DAY, '4 points lower than on December 26, 2026 (76)', 'down' ),
			'same'             => array( 72, 72, 2 * self::DAY, 'The same score as on December 26, 2026', 'same' ),
			'higher, same day' => array( 85, 72, 60, '13 points higher than in the scan before (72)', 'up' ),
			'lower, same day'  => array( 72, 76, 60, '4 points lower than in the scan before (76)', 'down' ),
			'same, same day'   => array( 72, 72, 60, 'The same score as in the scan before', 'same' ),
			'one point up'     => array( 73, 72, 60, '1 point higher than in the scan before (72)', 'up' ),
			'one point down'   => array( 71, 72, 2 * self::DAY, '1 point lower than on December 26, 2026 (72)', 'down' ),
		);
	}

	/** @dataProvider scores */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'scores' )]
	public function test_the_text_says_how_the_score_moved( int $score, int $was, int $age, string $text, string $tone ): void {
		$result = $this->text( $score, $was, array(), $age );
		$this->assertSame( array( $text, $tone ), array( $result['text'], $result['tone'] ) );
	}

	public function test_no_scan_before_has_no_text(): void {
		$this->assertNull( Progress::text( 72, self::NOW, null ) );
	}

	public function test_the_lists_name_the_solved_and_the_new_problems(): void {
		$this->assertSame( array( array( 'label' => '1 problem solved', 'names' => array( 'Heading Structure' ) ) ), $this->text( 85, 72, array( 'solved' => array( 'Heading Structure' ) ) )['lists'] );
		$this->assertSame(
			array( array( 'label' => '2 problems solved', 'names' => array( 'A', 'B' ) ), array( 'label' => '1 new problem', 'names' => array( 'C' ) ) ),
			$this->text( 85, 72, array( 'solved' => array( 'A', 'B' ), 'new' => array( 'C' ) ) )['lists']
		);
		$this->assertSame( '2 new problems', $this->text( 60, 72, array( 'new' => array( 'C', 'D' ) ) )['lists'][0]['label'] );
	}

	// Review Focus 3: not "0 problems solved".
	public function test_a_scan_of_1_6_has_no_lists(): void {
		$text = $this->text( 85, 72, array( 'solved' => null, 'new' => null ) );
		$this->assertSame( array( array(), '' ), array( $text['lists'], $text['note'] ) );
	}

	public function test_the_note_explains_a_move_without_a_changed_check(): void {
		$this->assertSame( 'No check changed its result. Small changes are normal, for example when your server answers slower.', $this->text( 74, 72, array( 'same' => true ) )['note'] );
		$this->assertSame( '', $this->text( 77, 72, array( 'same' => true ) )['note'], '5 points are not a small change' );
		$this->assertSame( '', $this->text( 72, 72, array( 'same' => true ) )['note'] );
		$this->assertSame( '', $this->text( 74, 72 )['note'] );
	}
}
