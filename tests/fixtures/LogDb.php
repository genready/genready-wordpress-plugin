<?php
namespace GenReady\Tests\Fixtures;

require_once __DIR__ . '/RecordingWpdb.php';

/**
 * A $wpdb for the logs of other plugins. It records the statements (RecordingWpdb),
 * knows which tables exist and in which case, and answers the three kinds of question
 * of a log reader: SHOW TABLES, the oldest time, and the rows. It runs no SQL.
 */
class LogDb extends RecordingWpdb {
	/** @var string */
	public $base_prefix = 'wp_';
	/** @var string What wpdb keeps after a failed statement. */
	public $last_error = '';
	/** @var string[] Names of the tables that exist, in the case that the server stores. */
	public $tables = array();
	/** @var bool Does SHOW TABLES LIKE ignore the case of the name. */
	public $case_insensitive = false;
	/** @var array[] The rows of the main SELECT, newest first. */
	public $log_rows = array();
	/** @var string|null Answer of SELECT MIN(...). */
	public $oldest = null;
	/** @var bool Does the table have a row (any row, whatever its time). */
	public $any_row = false;
	/** @var array Name => value of the table wfConfig. */
	public $config = array();
	/** @var string A SELECT that names this column fails (it is not in the table). */
	public $missing_column = '';

	public function get_var( $sql ) {
		parent::get_var( $sql );
		$this->last_error = '';
		if ( 0 === strpos( $sql, 'SHOW TABLES LIKE' ) ) {
			return $this->show_tables( $sql );
		}
		if ( 0 === strpos( $sql, 'SELECT MIN(' ) || 0 === strpos( $sql, 'SELECT created FROM' ) ) {
			return $this->fails() ? null : $this->oldest;
		}
		if ( 0 === strpos( $sql, 'SELECT id FROM' ) ) {
			return $this->fails() ? null : ( $this->any_row ? '1' : null );
		}
		if ( 0 === strpos( $sql, 'SELECT val FROM' ) && preg_match( "/WHERE name = '([^']*)'$/", $sql, $found ) ) {
			return $this->config[ $found[1] ] ?? null;
		}
		return null;
	}

	public function get_results( $sql, $output = 'OBJECT' ) {
		$this->results = $this->log_rows;
		parent::get_results( $sql, $output );
		$this->last_error = '';
		if ( $this->fails() ) {
			return array();
		}
		return $this->log_rows;
	}

	private function fails(): bool {
		$sql = (string) end( $this->statements );
		if ( '' !== $this->missing_column && false !== strpos( $sql, $this->missing_column ) ) {
			$this->last_error = "Unknown column '" . $this->missing_column . "' in 'field list'";
			return true;
		}
		return false;
	}

	private function show_tables( string $sql ): ?string {
		preg_match( "/LIKE '(.*)'$/s", $sql, $found );
		$name = stripslashes( stripslashes( $found[1] ?? '' ) );
		foreach ( $this->tables as $table ) {
			if ( $table === $name || ( $this->case_insensitive && 0 === strcasecmp( $table, $name ) ) ) {
				return $table;
			}
		}
		return null;
	}
}
