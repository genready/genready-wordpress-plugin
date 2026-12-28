<?php
namespace GenReady\Tests\Unit;

use Brain\Monkey;
use GenReady\Compat\Caches;
use PHPUnit\Framework\TestCase;

class CachesTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_no_cache_plugin_means_nothing_purged(): void {
		$this->assertSame( array(), ( new Caches() )->purge_all() );
		$this->assertSame( array(), ( new Caches() )->purge_url( 'https://example.com/', 0 ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp_rocket_is_purged_when_present(): void {
		require dirname( __DIR__ ) . '/fixtures/rocket-stubs.php';
		$GLOBALS['genready_purged'] = array();
		$caches                     = new Caches();
		$this->assertSame( array( 'WP Rocket' ), $caches->purge_all() );
		$this->assertSame( array( 'rocket_clean_domain' ), $GLOBALS['genready_purged'] );
		$GLOBALS['genready_purged'] = array();
		$this->assertSame( array( 'WP Rocket' ), $caches->purge_url( 'https://example.com/', 0 ) );
		$this->assertSame( array( 'rocket_clean_files:https://example.com/' ), $GLOBALS['genready_purged'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_litespeed_is_purged_through_its_actions(): void {
		require dirname( __DIR__ ) . '/fixtures/litespeed-stubs.php';
		Monkey\Actions\expectDone( 'litespeed_purge_all' )->once();
		Monkey\Actions\expectDone( 'litespeed_purge_url' )->once()->with( 'https://example.com/' );
		$caches = new Caches();
		$this->assertSame( array( 'LiteSpeed Cache' ), $caches->purge_all() );
		$this->assertSame( array( 'LiteSpeed Cache' ), $caches->purge_url( 'https://example.com/', 0 ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_failing_cache_does_not_stop_the_others(): void {
		require dirname( __DIR__ ) . '/fixtures/litespeed-stubs.php';
		eval( 'function rocket_clean_domain() { throw new \RuntimeException( "boom" ); } function rocket_clean_files( $urls ) {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- defines a throwing stand-in.
		Monkey\Actions\expectDone( 'litespeed_purge_all' )->once();
		$this->assertSame( array( 'LiteSpeed Cache' ), ( new Caches() )->purge_all() );
	}

	public function test_no_cache_is_detected_without_a_cache_plugin(): void {
		$this->assertSame( array(), ( new Caches() )->detected() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_detected_gives_the_names_and_purges_nothing(): void {
		require dirname( __DIR__ ) . '/fixtures/rocket-stubs.php';
		require dirname( __DIR__ ) . '/fixtures/litespeed-stubs.php';
		$GLOBALS['genready_purged'] = array();
		Monkey\Actions\expectDone( 'litespeed_purge_all' )->never();
		Monkey\Actions\expectDone( 'litespeed_purge_url' )->never();
		$this->assertSame( array( 'WP Rocket', 'LiteSpeed Cache' ), ( new Caches() )->detected() );
		$this->assertSame( array(), $GLOBALS['genready_purged'] );
	}

	/** The variables that the prepended file of CloudPanel leaves behind, and whether the cache is on for sure. */
	public function cloudpanel_cases(): array {
		return array(
			'on'                => array( true, true, 604800, true ),
			'off'               => array( true, false, 604800, false ),
			'keeps nothing'     => array( true, true, 0, false ),
			'no settings file'  => array( false, null, null, false ),
			'no object'         => array( false, true, 604800, false ),
			'text, not a bool'  => array( true, '1', 604800, false ),
			'lifetime of a type we do not know' => array( true, true, array( 5 ), false ),
		);
	}

	/**
	 * @dataProvider cloudpanel_cases
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_varnish_cache_of_cloudpanel_is_named_only_when_it_is_on( bool $has_object, $enabled, $lifetime, bool $is_on ): void {
		require dirname( __DIR__ ) . '/fixtures/cloudpanel-stub.php';
		if ( $has_object ) {
			$GLOBALS['clpVarnish'] = new \ClpVarnish();
		}
		$GLOBALS['varnishEnabled']       = $enabled;
		$GLOBALS['varnishCacheLifetime'] = $lifetime;
		$this->assertSame( $is_on ? array( 'CloudPanel Varnish Cache' ) : array(), ( new Caches() )->detected() );
		$this->assertSame( array(), ( new Caches() )->purge_all(), 'We only name it.' );
		$this->assertSame( array(), ( new Caches() )->purge_url( 'https://example.com/', 5 ) );
	}

	public function test_an_object_of_another_class_is_not_the_cache_of_cloudpanel(): void {
		$GLOBALS['clpVarnish']           = new \stdClass();
		$GLOBALS['varnishEnabled']       = true;
		$GLOBALS['varnishCacheLifetime'] = 604800;
		$found                           = ( new Caches() )->detected();
		unset( $GLOBALS['clpVarnish'], $GLOBALS['varnishEnabled'], $GLOBALS['varnishCacheLifetime'] );
		$this->assertSame( array(), $found );
	}
}
