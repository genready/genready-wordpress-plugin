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

	/** @var array The table of the options: name => value. */
	private $options = array();
	/** @var array Autoload of an option: name => bool. An option without an entry is autoloaded. */
	private $autoload = array();
	/** @var array|null The autoloaded options that WordPress has in memory. Null: read them from the table. */
	private $loaded = null;
	/** @var bool False: update_option() and delete_option() fail. */
	private $options_writable = true;
	/** @var array[] Planned events: array( time, recurrence, hook, args ). */
	private $events = array();
	/** @var bool */
	private $multisite = false;
	/** @var bool */
	private $ajax = false;
	/** @var bool */
	private $admin = true;
	/** @var RecordingWpdb */
	private $db;
	/** @var string[] What happened, in order. */
	private $log = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->make_site();
		$this->db = $this->make_db();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test double for $wpdb.
		$GLOBALS['wpdb'] = $this->db;
		Monkey\Functions\when( '__' )->returnArg( 1 );
		Monkey\Functions\when( 'is_multisite' )->alias( function () { return $this->multisite; } );
		Monkey\Functions\when( 'current_user_can' )->alias( function ( $right ) { return 'manage_options' === $right && $this->admin; } );
		Monkey\Functions\when( 'wp_doing_ajax' )->alias( function () { return $this->ajax; } );
		Monkey\Functions\when( 'dbDelta' )->alias( function () { $this->log[] = 'table'; return array(); } );
		$this->make_options();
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

	/** The options with their autoload value, as WordPress 6.5 to 7.2 handles them. */
	private function make_options(): void {
		Monkey\Functions\when( 'wp_load_alloptions' )->alias(
			function () {
				if ( null === $this->loaded ) {
					$this->loaded = array_filter( $this->options, function ( $name ) { return $this->autoload[ $name ] ?? true; }, ARRAY_FILTER_USE_KEY );
				}
				return $this->loaded;
			}
		);
		// Finds an option without autoload too. What is in memory wins over the table.
		Monkey\Functions\when( 'get_option' )->alias( function ( $name, $default = false ) { return wp_load_alloptions()[ $name ] ?? $this->options[ $name ] ?? $default; } );
		Monkey\Functions\when( 'update_option' )->alias(
			function ( $name, $value, $autoload = null ) {
				if ( ! $this->options_writable || get_option( $name ) === $value ) {
					return false; // The same value: autoload does not change.
				}
				$this->log[]             = 'option';
				$this->options[ $name ]  = $value;
				$this->autoload[ $name ] = $autoload ?? true;
				$this->loaded            = null;
				return true;
			}
		);
		Monkey\Functions\when( 'wp_set_option_autoload' )->alias(
			function ( $name, $autoload ) {
				if ( ! isset( $this->options[ $name ] ) || ( $this->autoload[ $name ] ?? true ) === $autoload ) {
					return false; // Nothing to change: the list in memory stays, also a wrong one.
				}
				$this->autoload[ $name ] = $autoload;
				$this->loaded            = null;
				return true;
			}
		);
		Monkey\Functions\when( 'wp_cache_delete' )->alias(
			function ( $key, $group ) {
				$this->assertSame( array( 'alloptions', 'options' ), array( $key, $group ) );
				$this->loaded = null;
				return true;
			}
		);
		Monkey\Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				// WordPress removes it from memory also when the table refuses.
				unset( $this->loaded[ $name ] );
				if ( $this->options_writable ) {
					unset( $this->options[ $name ] );
				}
				return $this->options_writable;
			}
		);
	}

	/** A database that also answers a direct read of our option. */
	private function make_db(): RecordingWpdb {
		$read = function () {
			return $this->options[ Check::OPTION ] ?? null;
		};
		return new class( $read ) extends RecordingWpdb {
			/** @var string */
			public $last_error = '';
			/** @var string Error of the next reads of an option. */
			public $option_error = '';
			/** @var callable|null Runs after a read of an option. */
			public $after_read = null;
			/** @var callable */
			private $read;

			public function __construct( callable $read ) {
				$this->read = $read;
			}

			public function get_var( $sql ) {
				$this->last_error = '';
				if ( "SELECT option_value FROM wp_options WHERE option_name = '" . Check::OPTION . "'" !== $sql ) {
					return parent::get_var( $sql );
				}
				$this->statements[] = $sql;
				$this->last_error   = $this->option_error;
				$value              = '' === $this->option_error ? ( $this->read )() : null;
				if ( null !== $this->after_read ) {
					( $this->after_read )();
				}
				return $value;
			}
		};
	}

	private function check(): Check {
		$lists = new class( $this->log ) extends Lists {
			private $log;

			public function __construct( array &$log ) {
				$this->log = &$log;
			}

			public function refresh( ?callable $may_store = null ): bool {
				$this->log[] = 'download';
				$this->log[] = null === $may_store || $may_store() ? 'may store' : 'may not store';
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
		$this->assertSame( '', $check->problem() );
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
		$this->assertSame( array( 'DROP TABLE IF EXISTS wp_genready_bot_visits' ), $this->db->starting( 'DROP' ) );
	}

	// Another request wrote its old list back into the object cache. delete_option() finds no row and leaves the list alone.
	public function test_turn_off_clears_an_old_list_of_options_in_memory(): void {
		$check = $this->turned_on();
		unset( $this->options[ Check::OPTION ] );
		$this->loaded = array( Check::OPTION => '1' );
		Monkey\Functions\when( 'delete_option' )->justReturn( false );
		$this->assertTrue( $check->is_on() );
		$check->turn_off();
		$this->assertFalse( $check->is_on(), 'The counts are gone, so the check must not say that they are still there.' );
	}

	public function test_turn_off_keeps_the_counts_when_the_option_stays(): void {
		$check                  = $this->turned_on();
		$this->options_writable = false;
		$check->turn_off();
		$this->assertSame( array( Check::OPTION => '1' ), $this->options );
		$this->assertSame( array(), $this->db->starting( 'DROP' ) );
	}

	public function test_turn_off_keeps_the_counts_when_the_database_does_not_answer(): void {
		$check                  = $this->turned_on();
		$this->db->option_error = 'server has gone away';
		$check->turn_off();
		$this->assertSame( array(), $this->db->starting( 'DROP' ) );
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

	/** The option is there, but an option optimizer took it out of the autoloaded ones. */
	private function without_autoload(): Check {
		$check                             = $this->turned_on();
		$this->autoload[ Check::OPTION ] = false;
		$this->loaded                      = null;
		$this->assertTrue( $check->is_on() );
		$this->assertSame( 'not_started', $check->problem() );
		$this->db->statements = array();
		return $check;
	}

	/** @dataProvider repairs */
	public function test_an_option_without_autoload_is_repaired( string $method ): void {
		$check = $this->without_autoload();
		$check->$method();
		$this->assertTrue( $this->autoload[ Check::OPTION ] );
		$this->assertSame( '1', wp_load_alloptions()[ Check::OPTION ] ?? '' );
		$this->assertSame( '', $check->problem() );
	}

	/** @dataProvider repairs */
	public function test_a_list_of_options_in_memory_without_ours_is_repaired( string $method ): void {
		// The table is right, but an object cache kept an old list.
		$check        = $this->turned_on();
		$this->loaded = array( 'siteurl' => 'x' );
		$this->assertSame( 'not_started', $check->problem() );
		$check->$method();
		$this->assertSame( '', $check->problem() );
	}

	public function repairs(): array {
		return array( array( 'turn_on' ), array( 'maintain' ), array( 'run_weekly' ), array( 'activate' ) );
	}

	public function test_maintain_does_not_check_the_table_for_a_missing_autoload(): void {
		// A plugin can keep the option out for ever. Then this runs on each admin page.
		$this->without_autoload()->maintain();
		$this->assertSame( array( array(), array() ), array( $this->log, $this->db->statements ) );
	}

	// A lost table.

	public function test_a_lost_table_is_a_problem_and_turn_on_brings_it_back(): void {
		$check                  = $this->turned_on();
		$this->db->table_exists = false;
		$this->assertSame( 'no_table', $check->problem() );
		$this->db->table_exists = true;
		$this->assertSame( array( 'ok' => true ), $check->turn_on() );
		$this->assertSame( '', $check->problem() );
	}

	public function test_turn_on_that_fails_while_the_check_is_on_turns_it_off(): void {
		$check                  = $this->turned_on();
		$this->db->table_exists = false;
		$this->assertStringContainsString( 'so the check is not on', $check->turn_on()['error'] );
		$this->assertFalse( $check->is_on() );
		$this->assertNothingIsOn();
	}

	public function test_a_repair_without_a_table_tries_again_next_week_and_downloads_nothing(): void {
		$check                  = $this->turned_on();
		$this->events           = array();
		$this->db->table_exists = false;
		$check->maintain();
		$check->maintain();
		$this->assertSame( array( 'table', 'event' ), $this->log, 'Not on each admin page.' );
		$check->run_weekly();
		$this->assertNotContains( 'download', $this->log );
		$this->assertTrue( $check->is_on() );
	}

	public function test_a_check_that_is_off_has_no_problem(): void {
		$this->db->table_exists = false;
		$this->assertSame( '', $this->check()->problem() );
		$this->options   = array( Check::OPTION => '1' );
		$this->multisite = true;
		$this->assertSame( '', $this->check()->problem() );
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

	// admin-post.php runs admin_init for a visitor without a login too.
	public function test_maintain_does_nothing_for_a_user_who_is_no_administrator(): void {
		$check        = $this->turned_on();
		$this->events = array();
		$this->put_old_file();
		$this->admin  = false;
		$check->maintain();
		$this->assertSame( array( array(), array() ), array( $this->log, $this->events ) );
		$this->assertSame( 'old', $this->early()->state() );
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

	/** @dataProvider switches */
	public function test_the_download_reads_the_switch_again_before_it_writes( ?string $during, string $answer ): void {
		$check = $this->turned_on();
		$reads = 0;
		$this->db->after_read = function () use ( &$reads, $during ) {
			// The two reads of run_weekly(). Then the download runs, and somebody deletes the plugin.
			if ( 2 === ++$reads ) {
				$this->options            = null === $during ? array() : array( Check::OPTION => $during );
				$this->db->option_error   = 'error' === $during ? 'server has gone away' : '';
			}
		};
		$check->run_weekly();
		$this->assertContains( 'download', $this->log );
		$this->assertContains( $answer, $this->log );
	}

	public function switches(): array {
		return array(
			'still on'           => array( '1', 'may store' ),
			'off'                => array( null, 'may not store' ),
			'no answer from the database' => array( 'error', 'may not store' ),
		);
	}

	/** @dataProvider moments */
	public function test_the_weekly_event_cleans_up_when_the_owner_turned_the_check_off( bool $during_the_repair ): void {
		$check = $this->turned_on();
		wp_load_alloptions(); // The process of wp-cron read the options. Then the owner clicks "Turn off".
		$off = function () {
			$this->options = array();
		};
		if ( $during_the_repair ) {
			$this->db->after_read = $off;
		} else {
			$off();
		}
		$check->run_weekly();
		$this->assertNothingIsOn();
		$this->assertCount( 1, $this->db->starting( 'DROP' ) );
		$this->assertNotContains( 'download', $this->log );
		$this->assertSame( $during_the_repair, in_array( 'table', $this->log, true ) );
	}

	public function moments(): array {
		return array(
			'before the event'  => array( false ),
			'during the repair' => array( true ),
		);
	}

	public function test_the_weekly_event_changes_nothing_when_the_database_does_not_answer(): void {
		$check                  = $this->turned_on();
		$this->db->option_error = 'server has gone away';
		$check->run_weekly();
		$this->assertSame( array(), $this->log );
		$this->assertSame( array(), $this->db->starting( 'DROP' ) );
		$this->assertSame( 'early', $check->mode() );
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
