<?php
namespace GenReady\Tests\Fixtures;

require_once __DIR__ . '/FakeWpdb.php';

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * A $wpdb that records every statement and answers from values the test sets.
 * It runs no SQL: the real MySQL job proves the statements. It keeps what a
 * test needs to see: the text of each statement, and whether errors were
 * suppressed while it ran.
 */
class RecordingWpdb extends FakeWpdb {
	/** @var string */
	public $prefix = 'wp_';
	/** @var string[] Every statement, in order. */
	public $statements = array();
	/** @var bool[] For each statement: were database errors suppressed while it ran. */
	public $suppressed_during = array();
	/** @var bool[] Every value that suppress_errors() received. */
	public $suppress_calls = array();
	/** @var bool */
	public $suppressing = false;
	/** @var int What SELECT COUNT(*) returns: the rows of the day. */
	public $day_rows = 0;
	/** @var bool Does SHOW TABLES find the table. */
	public $table_exists = true;
	/** @var string Statements that contain this text throw. */
	public $throw_on = '';
	/** @var string What get_charset_collate() returns. */
	public $charset_collate = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
	/** @var string The error of the last statement, as in the real wpdb. */
	public $last_error = '';
	/** @var array Rows that get_results() returns. */
	public $results = array();

	public function suppress_errors( $suppress = true ) {
		$old                    = $this->suppressing;
		$this->suppressing      = (bool) $suppress;
		$this->suppress_calls[] = (bool) $suppress;
		return $old;
	}

	public function get_charset_collate() {
		return $this->charset_collate;
	}

	/**
	 * Same result as FakeWpdb::prepare(), but with no PCRE call: a test can then break PCRE
	 * and see only the effect on the code under test.
	 */
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$parts = explode( '%', $query );
		$sql   = array_shift( $parts );
		foreach ( $parts as $i => $part ) {
			$value = $args[ $i ];
			$sql  .= ( 'd' === $part[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'" ) . substr( $part, 1 );
		}
		return $sql;
	}

	/** The statements that start with this text. */
	public function starting( string $start ): array {
		return array_values(
			array_filter(
				$this->statements,
				function ( $sql ) use ( $start ) {
					return 0 === strpos( $sql, $start );
				}
			)
		);
	}

	private function record( string $sql ): void {
		$this->statements[]        = $sql;
		$this->suppressed_during[] = $this->suppressing;
		if ( '' !== $this->throw_on && false !== strpos( $sql, $this->throw_on ) ) {
			throw new \RuntimeException( 'database failure' );
		}
	}

	public function query( $sql ) {
		$this->record( $sql );
		return 1;
	}

	public function get_var( $sql ) {
		$this->record( $sql );
		if ( 0 === strpos( $sql, 'SHOW TABLES' ) ) {
			return $this->table_exists ? $this->prefix . 'genready_bot_visits' : null;
		}
		return (string) $this->day_rows;
	}

	public function get_results( $sql, $output = 'OBJECT' ) {
		$this->record( $sql );
		return $this->results;
	}
}
