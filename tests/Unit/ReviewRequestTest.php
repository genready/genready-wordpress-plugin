<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Admin\ReviewRequest;
use PHPUnit\Framework\TestCase;

class ReviewRequestTest extends TestCase {
	/** @var array */
	private $options = array();
	/** @var array Autoload value by option. */
	private $autoload = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Monkey\Functions\when( 'get_option' )->alias( function ( $k, $d = false ) { return $this->options[ $k ] ?? $d; } );
		Monkey\Functions\when( 'update_option' )->alias( function ( $k, $v, $a = null ) { $this->options[ $k ] = $v; $this->autoload[ $k ] = $a; return true; } );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function before( int $score, ?array $solved = array( 'Heading Structure' ) ): array {
		return array( 'score' => $score, 'at' => 1000, 'solved' => $solved, 'new' => array(), 'same' => false );
	}

	public function test_it_shows_after_5_points_and_a_solved_problem(): void {
		$this->assertTrue( ReviewRequest::show( 77, $this->before( 72 ) ) );
		$this->assertFalse( $this->autoload[ ReviewRequest::OPTION ] );
	}

	public function test_it_does_not_show_without_a_clear_success(): void {
		$this->assertFalse( ReviewRequest::show( 76, $this->before( 72 ) ), '4 points' );
		$this->assertFalse( ReviewRequest::show( 60, $this->before( 72 ) ), 'lower' );
		$this->assertFalse( ReviewRequest::show( 85, $this->before( 72, array() ) ), 'nothing solved' );
		$this->assertFalse( ReviewRequest::show( 85, $this->before( 72, null ) ), 'not known' );
		$this->assertFalse( ReviewRequest::show( 85, null ), 'the first scan' );
		$this->assertSame( array(), $this->options, 'none of them counts as a visit' );
	}

	public function test_it_shows_on_3_visits_at_most(): void {
		$shown = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$shown[] = ReviewRequest::show( 85, $this->before( 72 ) );
		}
		$this->assertSame( array( true, true, true, false, false ), $shown );
	}

	public function test_an_answer_ends_it(): void {
		ReviewRequest::show( 85, $this->before( 72 ) );
		ReviewRequest::end();
		$this->assertFalse( ReviewRequest::show( 85, $this->before( 72 ) ) );
	}

	public function test_a_broken_option_counts_as_new(): void {
		foreach ( array( 'x', array( 'shown' => 'many' ), array() ) as $value ) {
			$this->options[ ReviewRequest::OPTION ] = $value;
			$this->assertTrue( ReviewRequest::show( 85, $this->before( 72 ) ) );
		}
	}
}
