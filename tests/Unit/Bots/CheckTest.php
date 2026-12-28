<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use GenReady\Bots\Check;
use GenReady\Bots\EarlyFile;
use GenReady\Bots\Lists;
use GenReady\Bots\VisitStore;
use GenReady\Tests\Fixtures\RecordingWpdb;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/RecordingWpdb.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/early-file-doubles.php';

class CheckTest extends TestCase {
	use EarlyFileSite;

	/** @var array Options of the site. */
	private $options = array();
	/** @var array Autoload value of each option that was written. */
	private $autoload = array();
	/** @var bool False: update_option() fails. */
	private $options_writable = true;
	/** @var array[] Planned events: array( time, recurrence, hook, args ). */
	private $events = array();
	/** @var bool */
	private $multisite = false;
	/** @var bool */
	private $ajax = false;
	/** @var RecordingWpdb */
	private $db;
	/** @var string[] What happened, in order. */
	private $log = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->make_site();
		$this->db = new RecordingWpdb();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test double for $wpdb.
		$GLOBALS['wpdb'] = $this->db;
		Monkey\Functions\when( '__' )->returnArg( 1 );
		Monkey\Functions\when( 'is_multisite' )->alias( function () { return $this->multisite; } );
		Monkey\Functions\when( 'wp_doing_ajax' )->alias( function () { return $this->ajax; } );
		Monkey\Functions\when( 'dbDelta' )->alias( function () { $this->log[] = 'table'; return array(); } );
		Monkey\Functions\when( 'get_option' )->alias( function ( $name, $default = false ) { return $this->options[ $name ] ?? $default; } );
		Monkey\Functions\when( 'update_option' )->alias(
			function ( $name, $value, $autoload = null ) {
				if ( ! $this->options_writable || ( $this->options[ $name ] ?? null ) === $value ) {
					return false;
				}
				$this->log[]             = 'option';
				$this->options[ $name ]  = $value;
				$this->autoload[ $name ] = $autoload;
				return true;
			}
		);
		Monkey\Functions\when( 'delete_option' )->alias( function ( $name ) { unset( $this->options[ $name ] ); return true; } );
		Monkey\Functions\when( 'wp_schedule_event' )->alias(
			function ( $time, $recurrence, $hook, $args = array() ) {
				$this->log[]    = 'event';
				$this->events[] = array( $time, $recurrence, $hook, $args );
				return true;
			}
		);
		Monkey\Functions\when( 'wp_next_scheduled' )->alias(
			function ( $hook, $args = array() ) {
				foreach ( $this->events as $event ) {
					if ( array( $hook, $args ) === array( $event[2], $event[3] ) ) {
						return $event[0];
					}
				}
				return false;
			}
		);
		Monkey\Functions\when( 'wp_unschedule_hook' )->alias(
			function ( $hook ) {
				$this->events = array_values( array_filter( $this->events, function ( $event ) use ( $hook ) { return $hook !== $event[2]; } ) );
				return 1;
			}
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$this->remove_site();
		Monkey\tearDown();
		parent::tearDown();
	}

	private function check(): Check {
		$lists = new class( $this->log ) extends Lists {
			private $log;

			public function __construct( array &$log ) {
				$this->log = &$log;
			}

			public function refresh(): bool {
				$this->log[] = 'download';
				return false; // The server does not answer.
			}
		};
		return new Check( $this->early(), new VisitStore(), $lists );
	}

	/** Turn the check on, then forget the log. */
	private function turned_on(): Check {
		$check = $this->check();
		$this->assertSame( array( 'ok' => true ), $check->turn_on() );
		$this->log            = array();
		$this->db->statements = array();
		return $check;
	}

	/** An old must-use file with our mark. */
	private function put_old_file(): void {
		$this->put( "<?php\n/**\n * genready-bots-file 0\n */\n" );
	}

	private function assertNothingIsOn(): void {
		$this->assertSame( array(), $this->options );
		$this->assertSame( array(), $this->events );
		$this->assertSame( 'missing', $this->early()->state() );
	}

	// Turn on.

	public function test_turn_on_makes_the_table_the_file_the_option_and_the_event(): void {
		$check = $this->check();
		$this->assertFalse( $check->is_on() );
		$this->assertSame( array( 'ok' => true ), $check->turn_on() );
		$this->assertTrue( $check->is_on() );
		$this->assertSame( 'early', $check->mode() );
		$this->assertSame( array( Check::OPTION => '1' ), $this->options );
		$this->assertSame( array( Check::OPTION => true ), $this->autoload );
		$this->assertCount( 1, $this->events );
		$this->assertEqualsWithDelta( time(), $this->events[0][0], 5, 'The first run is now.' );
		$this->assertSame( array( 'weekly', Check::EVENT ), array( $this->events[0][1], $this->events[0][2] ) );
		// The table comes first. The click does not wait for a download: the event does that.
		$this->assertSame( array( 'table', 'option', 'event' ), $this->log );
	}

	public function test_turn_on_without_a_table_leaves_nothing(): void {
		$this->db->table_exists = false;
		$result                 = $this->check()->turn_on();
		$this->assertSame( array( 'error' ), array_keys( $result ) );
		$this->assertStringContainsString( 'database', $result['error'] );
		$this->assertStringContainsString( 'Ask your host', $result['error'] );
		$this->assertNothingIsOn();
	}

	public function test_turn_on_without_an_option_leaves_nothing(): void {
		$this->options_writable = false;
		$result                 = $this->check()->turn_on();
		$this->assertSame( array( 'error' ), array_keys( $result ) );
		$this->assertCount( 1, $this->db->starting( 'DROP TABLE' ) );
		$this->assertNothingIsOn();
	}

	public function test_turn_on_without_a_file_is_late(): void {
		$this->may_change_files = false;
		$check                  = $this->check();
		$this->assertSame( array( 'ok' => true ), $check->turn_on() );
		$this->assertTrue( $check->is_on() );
		$this->assertSame( 'late', $check->mode() );
		$this->assertCount( 1, $this->events );
	}

	public function test_turn_on_does_not_touch_a_foreign_file(): void {
		$this->put( "<?php\n// Mine.\n" );
		$check = $this->turned_on();
		$this->assertSame( 'late', $check->mode() );
		$check->turn_off();
		$this->assertSame( "<?php\n// Mine.\n", file_get_contents( $this->mu_file() ) );
	}

	public function test_turn_on_a_second_time_changes_nothing(): void {
		$this->turned_on();
		$events = $this->events;
		$this->assertSame( array( 'ok' => true ), $this->check()->turn_on() );
		$this->assertSame( $events, $this->events );
		$this->assertSame( array(), $this->db->starting( 'DROP TABLE' ) );
	}

	public function test_turn_on_does_nothing_on_multisite(): void {
		$this->multisite = true;
		$result          = $this->check()->turn_on();
		$this->assertStringContainsString( 'multisite', $result['error'] );
		$this->assertFalse( Check::available() );
		$this->assertSame( array(), $this->log );
		$this->assertNothingIsOn();
	}

	// Turn off, deactivate, activate.

	public function test_turn_off_removes_file_event_table_and_option_and_keeps_the_choices(): void {
		$check                            = $this->turned_on();
		$kept                             = array( Check::PURPOSE => array( 'CCBot' ), Lists::OPTION => array( 'date' => 'x' ) );
		$this->options                   += $kept;
		$check->turn_off();
		$this->assertSame( $kept, $this->options );
		$this->assertSame( array(), $this->events );
		$this->assertSame( 'missing', $this->early()->state() );
		$this->assertSame( array( 'DROP TABLE IF EXISTS wp_genready_bot_visits' ), $this->db->statements );
	}

	public function test_deactivate_keeps_counts_and_option(): void {
		$check = $this->turned_on();
		$check->deactivate();
		$this->assertTrue( $check->is_on() );
		$this->assertSame( array(), $this->db->statements );
		$this->assertSame( array(), $this->events );
		$this->assertSame( 'missing', $this->early()->state() );
	}

	public function test_activate_brings_the_file_back_only_when_it_was_on(): void {
		$this->check()->activate();
		$this->assertSame( array(), $this->log );
		$this->assertNothingIsOn();

		$check = $this->turned_on();
		$check->deactivate();
		$check->activate();
		$this->assertSame( 'early', $check->mode() );
		$this->assertCount( 1, $this->events );
	}

	public function test_activate_does_nothing_on_multisite(): void {
		$this->options   = array( Check::OPTION => '1' );
		$this->multisite = true;
		$this->check()->activate();
		$this->assertSame( array(), $this->log );
		$this->assertSame( 'missing', $this->early()->state() );
	}

	// Repairs.

	public function test_maintain_does_no_work_when_all_is_right(): void {
		$this->turned_on();
		// A read of the file would now be seen: this object throws at each call.
		$file = new class() extends EarlyFile {
			public function __construct() {}

			public function state(): string {
				throw new \LogicException( 'file read' );
			}
		};
		( new Check( $file, new VisitStore(), new Lists() ) )->maintain();
		$this->assertSame( array( array(), array() ), array( $this->log, $this->db->statements ) );
	}

	public function test_maintain_replaces_an_old_file(): void {
		$this->turned_on();
		// The plugin was updated: the event of the version before is planned, and its file is there.
		$this->put_old_file();
		$this->events = array( array( time() + 1000, 'weekly', Check::EVENT, array( '1.0.0' ) ) );
		$check        = $this->check();
		$check->maintain();
		$this->assertSame( 'early', $check->mode() );
		$this->assertCount( 1, $this->events, 'The event of the old version is gone.' );
		$this->assertSame( array( GENREADY_VERSION ), $this->events[0][3] );
		$this->assertSame( array( 'table', 'event' ), $this->log );
	}

	public function test_maintain_plans_a_missing_event(): void {
		$check        = $this->turned_on();
		$this->events = array();
		$check->maintain();
		$this->assertCount( 1, $this->events );
	}

	public function test_maintain_does_nothing_when_off(): void {
		$this->put_old_file();
		$this->check()->maintain();
		$this->assertSame( 'old', $this->early()->state() );
		$this->assertSame( array( array(), array() ), array( $this->log, $this->events ) );
	}

	public function test_maintain_does_nothing_in_an_ajax_request(): void {
		// admin-ajax.php runs admin_init for every visitor.
		$check        = $this->turned_on();
		$this->events = array();
		$this->ajax   = true;
		$check->maintain();
		$this->assertSame( array(), $this->events );
	}

	public function test_a_file_that_the_owner_deleted_stays_away_until_the_weekly_event(): void {
		$check = $this->turned_on();
		unlink( $this->mu_file() );
		$check->maintain();
		$this->assertSame( 'late', $check->mode() );
		$check->run_weekly();
		$this->assertSame( 'early', $check->mode() );
	}

	public function test_the_weekly_event_repairs_and_downloads_the_lists(): void {
		$check = $this->turned_on();
		$this->put_old_file();
		$check->run_weekly();
		$this->assertSame( 'early', $check->mode() );
		$this->assertContains( 'download', $this->log );
		$this->assertCount( 1, $this->events );
	}

	/** @dataProvider not_on */
	public function test_the_weekly_event_calls_nobody_when_the_check_is_not_on( array $options, bool $multisite ): void {
		$this->options   = $options;
		$this->multisite = $multisite;
		$this->check()->run_weekly();
		$this->assertSame( array(), $this->log );
		$this->assertSame( 'missing', $this->early()->state() );
	}

	public function not_on(): array {
		return array(
			'off'       => array( array(), false ),
			'multisite' => array( array( Check::OPTION => '1' ), true ),
		);
	}

	// The real genready.php, in its own process.

	/** @dataProvider late_starts */
	public function test_genready_starts_the_recorder_late( array $changes, ?string $mode ): void {
		$result = $this->load_plugin( $changes );
		$this->assertSame( $mode, $result['mode'] );
		$this->assertSame( 0, $result['queries'], 'An option that does not exist must not cost a query on each visit.' );
		$this->assertFalse( $result['global'] );
		$this->assertSame( array( 'plugins_loaded', 'activate genready.php', 'deactivate genready.php' ), $result['hooks'] );
	}

	public function late_starts(): array {
		$on = array( 'options' => array( Check::OPTION => '1' ) );
		return array(
			'on'                                 => array( $on, 'late' ),
			'off'                                => array( array(), null ),
			'on, the must-use file was first'    => array( $on + array( 'started' => true ), 'early' ),
			'on, but the site is a network now'  => array( $on + array( 'multisite' => true ), null ),
		);
	}

	public function test_a_late_start_without_the_recorder_file_is_no_error(): void {
		// An update can remove a file while a visit runs.
		$copy = $this->content . '/genready';
		mkdir( $copy . '/src', 0755, true );
		copy( dirname( __DIR__, 3 ) . '/genready.php', $copy . '/genready.php' );
		copy( dirname( __DIR__, 3 ) . '/src/Plugin.php', $copy . '/src/Plugin.php' );
		$result = $this->load_plugin( array( 'options' => array( Check::OPTION => '1' ), 'plugin' => $copy . '/genready.php' ) );
		$this->assertNull( $result['mode'] );
	}

	/** @dataProvider broken_starts */
	public function test_a_late_start_with_a_broken_recorder_file_is_no_error( string $code ): void {
		$copy = $this->content . '/genready';
		mkdir( $copy . '/src/Bots', 0755, true );
		copy( dirname( __DIR__, 3 ) . '/genready.php', $copy . '/genready.php' );
		copy( dirname( __DIR__, 3 ) . '/src/Plugin.php', $copy . '/src/Plugin.php' );
		file_put_contents( $copy . '/src/Bots/start.php', $code );
		$result = $this->load_plugin( array( 'options' => array( Check::OPTION => '1' ), 'plugin' => $copy . '/genready.php' ) );
		$this->assertSame( array( null, false ), array( $result['mode'], $result['global'] ) );
	}

	public function broken_starts(): array {
		return array(
			'parse error' => array( '<?php if (' ),
			'exception'   => array( '<?php throw new RuntimeException( "no" );' ),
		);
	}

	public function test_the_hooks_of_genready_bring_the_file_back_and_remove_it(): void {
		$on     = array( 'options' => array( Check::OPTION => '1' ), 'mu_dir' => $this->mu_dir() );
		$result = $this->load_plugin( $on );
		$this->assertSame( array( array( EarlyFile::NAME ), array( Check::EVENT => 'weekly' ) ), $result['after']['activate'] );
		$this->assertSame( array( array(), array() ), $result['after']['deactivate'] );
		$this->assertSame( array( array(), array() ), $this->load_plugin( array( 'options' => array() ) + $on )['after']['activate'] );
	}

	/** Load genready.php in a new process. It must print nothing. */
	private function load_plugin( array $changes ): array {
		$scenario = $changes + array(
			'options'   => array(),
			'multisite' => false,
			'started'   => false,
			'mu_dir'    => '',
			'plugin'    => dirname( __DIR__, 3 ) . '/genready.php',
		);
		$out      = $this->content . '/result.json';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- genready.php registers its hooks only outside the unit tests.
		exec( implode( ' ', array_map( 'escapeshellarg', array( PHP_BINARY, dirname( __DIR__, 2 ) . '/fixtures/genready-visit.php', json_encode( $scenario ), $out ) ) ) . ' 2>&1', $lines, $code );
		$this->assertSame( array( '', 0 ), array( implode( "\n", $lines ), $code ) );
		return json_decode( file_get_contents( $out ), true );
	}
}
