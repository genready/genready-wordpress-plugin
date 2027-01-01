<?php
namespace GenReady\Tests\Fixtures;

use GenReady\Bots\Check;
use GenReady\Bots\EarlyFile;
use GenReady\Bots\EarlyFirewall;
use GenReady\Bots\Lists;
use GenReady\Bots\Logs\AllInOneSecurity;
use GenReady\Bots\Logs\Wordfence;
use GenReady\Bots\ServerRules;
use GenReady\Bots\VisitStore;
use GenReady\Compat\Caches;

require_once __DIR__ . '/RecordingWpdb.php';

/**
 * A $wpdb with visits. It reads the first day and the bot out of the statements of VisitStore, so a test
 * sees which rows the window of the screen lets in. The real MySQL job proves the statements.
 */
class ReportDb extends RecordingWpdb {
	/** @var string Statements with this text fail as in the real wpdb: an empty result and last_error. */
	public $fail_on = '';
	/** @var array[] Rows: day, bot, confirmed, outcome, status, blocked_by, path, visits, last_at. */
	public $visits = array();

	public function get_results( $sql, $output = 'OBJECT' ) {
		parent::get_results( $sql, $output );
		if ( $this->fails( $sql ) ) {
			return array();
		}
		preg_match( "/day >= '([^']*)'/", $sql, $since );
		$rows = array_filter(
			$this->visits,
			function ( $row ) use ( $since ) {
				return $row['day'] >= $since[1];
			}
		);
		if ( 0 === strpos( $sql, 'SELECT path' ) ) {
			return $this->pages( $sql, $rows );
		}
		$columns = 0 === strpos( $sql, 'SELECT day, bot' ) ? array( 'day', 'bot', 'confirmed' ) : array( 'bot', 'confirmed', 'outcome', 'status', 'blocked_by' );
		return $this->sums( $rows, $columns );
	}

	public function get_var( $sql ) {
		$answer = parent::get_var( $sql );
		if ( $this->fails( $sql ) ) {
			return null;
		}
		if ( 0 === strpos( $sql, 'SELECT MIN(day)' ) ) {
			return $this->visits ? min( array_column( $this->visits, 'day' ) ) : null;
		}
		return $answer;
	}

	private function fails( string $sql ): bool {
		$fails            = '' !== $this->fail_on && false !== strpos( $sql, $this->fail_on );
		$this->last_error = $fails ? 'Table is marked as crashed' : '';
		return $fails;
	}

	private function sums( array $rows, array $columns ): array {
		$sums = array();
		foreach ( $rows as $row ) {
			$key = '';
			foreach ( $columns as $column ) {
				$key .= $row[ $column ] . '|';
			}
			if ( ! isset( $sums[ $key ] ) ) {
				$sums[ $key ] = array_merge( $row, array( 'visits' => 0, 'last_at' => 0 ) );
			}
			$sums[ $key ]['visits'] += $row['visits'];
			$sums[ $key ]['last_at'] = max( $sums[ $key ]['last_at'], $row['last_at'] );
		}
		return array_map(
			function ( $row ) {
				return array_map( 'strval', $row );
			},
			array_values( $sums )
		);
	}

	private function pages( string $sql, array $rows ): array {
		preg_match( "/bot = '([^']*)'.* LIMIT (\\d+)$/", $sql, $found );
		$pages = array();
		foreach ( $rows as $row ) {
			if ( $found[1] === $row['bot'] && 1 === $row['confirmed'] && 'refused' === $row['outcome'] && '' !== $row['path'] ) {
				$pages[ $row['path'] ] = ( $pages[ $row['path'] ] ?? 0 ) + $row['visits'];
			}
		}
		arsort( $pages );
		$list = array();
		foreach ( array_slice( $pages, 0, (int) $found[2], true ) as $path => $visits ) {
			$list[] = array( 'path' => $path, 'visits' => (string) $visits );
		}
		return $list;
	}
}

class FakeCheck extends Check {
	/** @var bool */
	public $on = true;
	/** @var string */
	public $mode = 'early';
	/** @var string */
	public $problem = '';

	public function __construct() {
		parent::__construct( new EarlyFile( '', '' ), new VisitStore(), new Lists() );
	}

	public function is_on(): bool {
		return $this->on;
	}

	public function mode(): string {
		return $this->mode;
	}

	public function problem(): string {
		return $this->problem;
	}
}

/** The two log readers get their answer from the test. */
trait FakeLog {
	/** @var array|null|\Throwable Answer of read(). */
	public $answer = null;
	/** @var int[] Each $since that read() got. */
	public $reads = array();

	public function read( int $since ): ?array {
		$this->reads[] = $since;
		if ( $this->answer instanceof \Throwable ) {
			throw $this->answer;
		}
		return $this->answer;
	}
}

class FakeWordfence extends Wordfence {
	use FakeLog;

	/** @var bool */
	public $learning = false;

	public function learning(): bool {
		return $this->learning;
	}
}

class FakeAllInOneSecurity extends AllInOneSecurity {
	use FakeLog;
}

class FakeFirewall extends EarlyFirewall {
	/** @var array[] */
	public $tools = array();
	/** @var bool */
	public $throws = false;

	public function find( array $included, string $abspath, string $plugins_dir ): array {
		if ( $this->throws ) {
			throw new \RuntimeException( 'early' );
		}
		return $this->tools;
	}
}

class BrokenRules extends ServerRules {
	public function files(): array {
		throw new \RuntimeException( 'rules' );
	}
}

class FakeCaches extends Caches {
	/** @var bool */
	public $throws = false;

	public function detected(): array {
		if ( $this->throws ) {
			throw new \RuntimeException( 'caches' );
		}
		return array( 'WP Rocket' );
	}
}
