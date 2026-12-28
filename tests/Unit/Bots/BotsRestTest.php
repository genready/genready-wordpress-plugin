<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use Brain\Monkey\Functions;
use GenReady\Admin\BotsRest;
use GenReady\Admin\Rest;
use GenReady\Bots\Check;
use GenReady\Bots\EarlyFile;
use GenReady\Tests\Fixtures\FakeCheck;
use GenReady\Tests\Unit\FakeRequest;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/doubles.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/rest-doubles.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/report-doubles.php';

/** The switch without a table: it notes the calls. */
class SwitchCheck extends FakeCheck {
	/** @var array Answer of turn_on(). */
	public $answer = array( 'ok' => true );
	/** @var bool Whether turn_off() works. */
	public $can_end = true;
	/** @var string[] */
	public $calls = array();

	public function turn_on(): array {
		$this->calls[] = 'on';
		return $this->answer;
	}

	public function turn_off(): void {
		$this->calls[] = 'off';
		$this->on      = ! $this->can_end;
	}
}

class StateFile extends EarlyFile {
	/** @var string */
	public $state = 'missing';

	public function __construct() {
		parent::__construct( '/srv/secret/wp-content/mu-plugins', 'genready/genready.php' );
	}

	public function state(): string {
		return $this->state;
	}
}

class BotsRestTest extends TestCase {
	/** @var SwitchCheck */
	private $check;
	/** @var StateFile */
	private $file;
	/** @var array */
	private $options = array();
	/** @var array Third argument of update_option(). */
	private $autoload = array();
	/** @var bool */
	private $multisite = false;
	/** @var bool */
	private $can_save = true;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->check = new SwitchCheck();
		$this->file  = new StateFile();
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'is_multisite' )->alias( function () { return $this->multisite; } );
		Functions\when( 'get_option' )->alias( function ( $name, $fallback = false ) { return $this->options[ $name ] ?? $fallback; } );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value, $autoload = null ) {
				$this->autoload[ $name ] = $autoload;
				if ( $this->can_save ) {
					$this->options[ $name ] = $value;
				}
				return $this->can_save;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function rest(): BotsRest {
		return new BotsRest( $this->check, $this->file );
	}

	private function purpose( $key, bool $on = true ) {
		return $this->rest()->purpose( new FakeRequest( array( 'key' => $key, 'on' => $on ) ) );
	}

	private function assert_error( $result, string $part ): void {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( $part, $result->get_error_message() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	public function test_all_routes_are_post_and_need_manage_options(): void {
		$routes = array();
		Functions\when( 'register_rest_route' )->alias( function ( $ns, $path, $route ) use ( &$routes ) { $routes[ $ns . $path ] = $route; } );
		$this->rest()->register();
		$this->assertSame( array( 'genready/v1/bots/on', 'genready/v1/bots/off', 'genready/v1/bots/purpose' ), array_keys( $routes ) );
		foreach ( $routes as $route ) {
			$this->assertSame( 'POST', $route['methods'] );
			$this->assertSame( array( Rest::class, 'permission' ), $route['permission_callback'] );
			$this->assertTrue( is_callable( $route['callback'] ) );
			foreach ( array( true, false ) as $allowed ) {
				Functions\expect( 'current_user_can' )->once()->with( 'manage_options' )->andReturn( $allowed );
				$this->assertSame( $allowed, $route['permission_callback']() );
			}
		}
		$this->assertTrue( $routes['genready/v1/bots/purpose']['args']['key']['required'] );
		$this->assertTrue( $routes['genready/v1/bots/purpose']['args']['on']['required'] );
	}

	public function test_on_turns_the_check_on(): void {
		$this->assertSame( array( 'ok' => true ), $this->rest()->on( new FakeRequest( array() ) ) );
		$this->assertSame( array( 'on' ), $this->check->calls );
	}

	public function test_the_error_of_turn_on_reaches_the_caller(): void {
		$this->check->answer = array( 'error' => 'No table.' );
		$this->assert_error( $this->rest()->on( new FakeRequest( array() ) ), 'No table.' );
	}

	public function test_off_turns_the_check_off(): void {
		$this->assertSame( array( 'ok' => true ), $this->rest()->off( new FakeRequest( array() ) ) );
		$this->assertSame( array( 'off' ), $this->check->calls );
	}

	public function test_off_says_when_the_check_is_still_on(): void {
		$this->check->can_end = false;
		$this->assert_error( $this->rest()->off( new FakeRequest( array() ) ), 'still on' );
	}

	public function test_off_names_our_file_when_it_stays(): void {
		foreach ( array( 'current', 'old' ) as $state ) {
			$this->file->state = $state;
			$result            = $this->rest()->off( new FakeRequest( array() ) );
			$this->assertTrue( $result['ok'] );
			$this->assertStringContainsString( 'wp-content/mu-plugins/0-genready-bots.php', $result['notice'] );
			$this->assertStringNotContainsString( '/srv', $result['notice'], 'No full path.' );
		}
		$this->file->state = 'foreign';
		$this->assertSame( array( 'ok' => true ), $this->rest()->off( new FakeRequest( array() ) ), 'That file is not ours.' );
	}

	public function test_a_multisite_can_do_nothing(): void {
		$this->multisite = true;
		foreach ( array( $this->rest()->on( new FakeRequest( array() ) ), $this->rest()->off( new FakeRequest( array() ) ), $this->purpose( 'Googlebot' ) ) as $result ) {
			$this->assert_error( $result, 'multisite' );
		}
		$this->assertSame( array(), $this->check->calls );
		$this->assertSame( array(), $this->options );
	}

	public function test_purpose_adds_and_takes_away_a_key(): void {
		$this->assertSame( array( 'ok' => true ), $this->purpose( 'Googlebot' ) );
		$this->purpose( 'list:anthropic' );
		$this->purpose( 'bingbot:later' );
		$this->purpose( 'Googlebot' );
		$this->assertSame( array( 'list:anthropic', 'bingbot:later', 'Googlebot' ), $this->options[ Check::PURPOSE ] );
		$this->assertFalse( $this->autoload[ Check::PURPOSE ] );
		$this->purpose( 'Googlebot', false );
		$this->purpose( 'Googlebot', false );
		$this->assertSame( array( 'list:anthropic', 'bingbot:later' ), $this->options[ Check::PURPOSE ] );
	}

	public function test_the_key_of_a_shared_address_is_known_in_the_order_of_the_catalog(): void {
		$this->purpose( 'list:oai-searchbot+gptbot' );
		$this->assertSame( array( 'list:oai-searchbot+gptbot' ), $this->options[ Check::PURPOSE ] );
	}

	public function test_an_unknown_key_changes_nothing(): void {
		foreach ( array( 'list:gptbot+oai-searchbot', 'list:gptbot+gptbot', 'list:gptbot+nobody', 'list:gptbot+', 'list:+gptbot', '', 'Nobot', 'googlebot', 'list:', 'list:nobody', 'Googlebot:later:later', 'later', '<script>', array( 'Googlebot' ), 0, null ) as $key ) {
			$this->assert_error( $this->purpose( $key ), 'does not know this bot' );
		}
		$this->assertSame( array(), $this->options );
	}

	public function test_the_option_cannot_grow_and_heals(): void {
		$this->options[ Check::PURPOSE ] = array_merge( array_fill( 0, 500, 'x' ), array( 'bingbot', 'bingbot', array( 'y' ), 7 ) );
		$this->purpose( 'Googlebot' );
		$this->assertSame( array( 'bingbot', 'Googlebot' ), $this->options[ Check::PURPOSE ] );
		$this->options[ Check::PURPOSE ] = 'broken';
		$this->purpose( 'Googlebot' );
		$this->assertSame( array( 'Googlebot' ), $this->options[ Check::PURPOSE ] );
	}

	public function test_a_choice_that_was_not_saved_is_an_error(): void {
		$this->can_save = false;
		$this->assert_error( $this->purpose( 'Googlebot' ), 'could not save' );
	}
}
