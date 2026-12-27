<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use Brain\Monkey\Functions;
use GenReady\Bots\Catalog;
use GenReady\Bots\Culprit;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/hook-double.php';

class CulpritTest extends TestCase {
	/** @var string A wp-content folder outside our plugin: our own files never count. */
	private static $content;
	/** @var string[] Files and folders of this test in ABSPATH. */
	private static $core = array();

	public static function setUpBeforeClass(): void {
		$fixtures      = dirname( __DIR__, 2 ) . '/fixtures/culprit';
		class_exists( Catalog::class ); // Culprit never loads a class.
		self::$content = sys_get_temp_dir() . '/genready-culprit-' . uniqid( '', true );
		self::copy( $fixtures, self::$content );
		if ( ! is_dir( ABSPATH . 'wp-includes' ) ) {
			mkdir( ABSPATH . 'wp-includes' );
			self::$core[] = ABSPATH . 'wp-includes';
		}
		copy( $fixtures . '/wp-includes/culprit-core.php', ABSPATH . 'wp-includes/culprit-core.php' );
		array_unshift( self::$core, ABSPATH . 'wp-includes/culprit-core.php' );

		require_once ABSPATH . 'wp-includes/culprit-core.php';
		foreach ( array( '/plugins/alpha/main.php', '/plugins/beta/main.php', '/plugins/hello.php', '/mu-plugins/aios-firewall-loader.php', '/mu-plugins/host-tools.php', '/mu-plugins/000-solid-security-loader.php', '/themes/shop/functions.php', '/advanced-cache.php' ) as $file ) {
			require_once self::$content . $file;
		}
	}

	public static function tearDownAfterClass(): void {
		self::remove( self::$content );
		foreach ( self::$core as $path ) {
			is_dir( $path ) ? rmdir( $path ) : unlink( $path );
		}
	}

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// As WordPress does it: one kind of slash, no double slashes, an uppercase drive letter.
		Functions\when( 'wp_normalize_path' )->alias(
			function ( $path ) {
				$path = preg_replace( '|(?<=.)/+|', '/', str_replace( '\\', '/', $path ) );
				return ':' === substr( $path, 1, 1 ) ? ucfirst( $path ) : $path;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private static function copy( string $from, string $to ): void {
		mkdir( $to );
		foreach ( array_diff( scandir( $from ), array( '.', '..' ) ) as $name ) {
			is_dir( "$from/$name" ) ? self::copy( "$from/$name", "$to/$name" ) : copy( "$from/$name", "$to/$name" );
		}
	}

	private static function remove( string $path ): void {
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) {
				self::remove( "$path/$name" );
			}
			rmdir( $path );
		} else {
			unlink( $path );
		}
	}

	private function culprit(): Culprit {
		return new Culprit( self::$content . '/plugins', self::$content . '/mu-plugins' );
	}

	/** The answer when these callbacks run on init 10. */
	private function on_init( array $callbacks, bool $preview = false ): string {
		return $this->culprit()->find( array( 'init' ), array( 'init' => new \WP_Hook( array( 10 => $callbacks ), 10 ) ), '', $preview );
	}

	/** The answer when no hook runs and WordPress loads this file. */
	private function loading( string $file ): string {
		return $this->culprit()->find( array(), array(), $file );
	}

	/**
	 * @dataProvider callbacks_of_alpha
	 */
	public function test_names_the_plugin_of_a_function_a_method_a_static_method_and_a_closure( callable $make ): void {
		$this->assertSame( 'alpha', $this->on_init( array( $make() ) ) );
	}

	public function callbacks_of_alpha(): array {
		// Functions, because the classes load after the data providers run.
		return array(
			'function'                      => array( function () { return 'culprit_alpha_check'; } ),
			'method'                        => array( function () { return array( new \Culprit_Alpha(), 'check' ); } ),
			'static method as an array'     => array( function () { return array( 'Culprit_Alpha', 'check_static' ); } ),
			'static method as text'         => array( function () { return 'Culprit_Alpha::check_static'; } ),
			'closure'                       => array( function () { return culprit_alpha_closure(); } ),
			'closure of an object'          => array( function () { return ( new \Culprit_Alpha() )->closure(); } ),
			'closure, called by its method' => array( function () { return array( culprit_alpha_closure(), '__invoke' ); } ),
			'object with __invoke'          => array( function () { return new \Culprit_Alpha(); } ),
			'function of a bundled library' => array( function () { return 'culprit_library_check'; } ),
			'method inherited from WordPress' => array( function () { return array( new \Culprit_Alpha_Core_Child(), 'check_core' ); } ),
			'closure of an inherited method'  => array( function () { return \Closure::fromCallable( array( new \Culprit_Alpha_Core_Child(), 'check_core' ) ); } ),
		);
	}

	public function test_a_plugin_without_a_folder_gives_its_file_name(): void {
		$this->assertSame( 'hello.php', $this->on_init( array( 'culprit_hello_check' ) ) );
		$this->assertSame( 'hello.php', $this->loading( self::$content . '/plugins/hello.php' ) );
	}

	public function test_two_callbacks_of_one_plugin_are_one_owner(): void {
		$this->assertSame( 'alpha', $this->on_init( array( 'culprit_alpha_check', 'culprit_library_check' ) ) );
	}

	public function test_two_plugins_on_the_same_hook_and_priority_give_no_name(): void {
		$this->assertSame( '', $this->on_init( array( 'culprit_alpha_check', 'culprit_beta_check' ) ) );
	}

	public function test_another_priority_of_the_hook_does_not_count(): void {
		$hook = new \WP_Hook( array( 5 => array( 'culprit_beta_check' ), 10 => array( 'culprit_alpha_check' ) ), 10 );
		$this->assertSame( 'alpha', $this->culprit()->find( array( 'init' ), array( 'init' => $hook ), '' ) );
	}

	/**
	 * @dataProvider owners_without_a_name
	 */
	public function test_an_owner_without_a_name_gives_no_name( $callback ): void {
		$this->assertSame( '', $this->on_init( array( $callback ) ), 'alone' );
		$this->assertSame( '', $this->on_init( array( $callback, 'culprit_alpha_check' ) ), 'beside alpha' );
	}

	public function owners_without_a_name(): array {
		return array(
			'theme'                 => array( 'culprit_theme_check' ),
			'file in wp-content'    => array( 'culprit_dropin_check' ),
			'unknown must-use file' => array( 'culprit_unknown_mu_check' ),
			'must-use file of a plugin that is not installed' => array( 'culprit_solid_check' ),
			'eval'                  => array( 'culprit_alpha_eval' ),
		);
	}

	public function test_a_plugin_and_a_theme_on_the_same_hook_and_priority_give_no_name(): void {
		$this->assertSame( '', $this->on_init( array( 'culprit_theme_check', 'culprit_alpha_check' ) ) );
	}

	public function test_a_known_must_use_file_gives_its_plugin(): void {
		$this->assertSame( 'all-in-one-wp-security-and-firewall', $this->on_init( array( 'culprit_aios_check' ) ) );
	}

	public function test_a_known_must_use_file_gives_its_plugin_only_when_that_folder_exists(): void {
		$loader = self::$content . '/mu-plugins/000-solid-security-loader.php';
		$folder = self::$content . '/plugins/better-wp-security';
		$this->assertSame( '', $this->loading( $loader ) );
		$this->assertSame( '', $this->on_init( array( 'culprit_solid_check' ) ) );

		// A file with that name is no plugin folder.
		touch( $folder );
		$this->assertSame( '', $this->loading( $loader ) );
		unlink( $folder );

		mkdir( $folder );
		$this->assertSame( 'better-wp-security', $this->loading( $loader ) );
		$this->assertSame( 'better-wp-security', $this->on_init( array( 'culprit_solid_check' ) ) );
		rmdir( $folder );
	}

	public function test_code_of_one_plugin_in_an_object_of_another_gives_no_name(): void {
		$child = new \Culprit_Beta_Child();
		$this->assertSame( '', $this->on_init( array( array( $child, 'check' ) ) ) );
		$this->assertSame( '', $this->on_init( array( 'Culprit_Beta_Child::check_static' ) ) );
		$this->assertSame( '', $this->on_init( array( $child ) ) );
		$this->assertSame( '', $this->on_init( array( \Closure::fromCallable( array( $child, 'check' ) ) ) ) );
	}

	public function test_a_nested_hook_names_the_inner_plugin(): void {
		$filters = array(
			'init'        => new \WP_Hook( array( 10 => array( 'culprit_beta_check' ) ), 10 ),
			'alpha_check' => new \WP_Hook( array( 10 => array( 'culprit_alpha_check' ) ), 10 ),
		);
		$this->assertSame( 'alpha', $this->culprit()->find( array( 'init', 'alpha_check' ), $filters, '' ) );
	}

	public function test_two_owners_on_the_inner_hook_do_not_fall_back_to_the_outer_plugin(): void {
		$filters = array(
			'init'  => new \WP_Hook( array( 10 => array( 'culprit_alpha_check' ) ), 10 ),
			'inner' => new \WP_Hook( array( 10 => array( 'culprit_theme_check' ) ), 10 ),
		);
		$this->assertSame( '', $this->culprit()->find( array( 'init', 'inner' ), $filters, '' ) );
	}

	public function test_a_hook_with_only_wordpress_callbacks_looks_at_the_hook_around_it(): void {
		$filters = array(
			'init'  => new \WP_Hook( array( 10 => array( 'culprit_alpha_check' ) ), 10 ),
			'inner' => new \WP_Hook( array( 10 => array( 'culprit_core_check', 'trim' ) ), 10 ),
		);
		$this->assertSame( 'alpha', $this->culprit()->find( array( 'init', 'inner' ), $filters, '' ) );
	}

	public function test_only_wordpress_callbacks_give_no_name(): void {
		$this->assertSame( '', $this->on_init( array( 'culprit_core_check', array( new \Culprit_Core(), 'check_core' ) ) ) );
	}

	public function test_a_core_refuser_counts_as_an_owner_only_with_preview(): void {
		$callbacks = array( '_show_post_preview', 'culprit_alpha_check' );
		$this->assertSame( '', $this->on_init( $callbacks, true ) );
		$this->assertSame( 'alpha', $this->on_init( $callbacks, false ) );
	}

	public function test_a_core_refuser_alone_does_not_blame_the_plugin_around_it(): void {
		$filters = array(
			'outer' => new \WP_Hook( array( 10 => array( 'culprit_alpha_check' ) ), 10 ),
			'init'  => new \WP_Hook( array( 10 => array( '_show_post_preview' ) ), 10 ),
		);
		$this->assertSame( '', $this->culprit()->find( array( 'outer', 'init' ), $filters, '', true ) );
	}

	public function test_another_core_callback_beside_a_plugin_does_not_count(): void {
		$this->assertSame( 'alpha', $this->on_init( array( 'culprit_core_check', 'culprit_alpha_check' ) ) );
		$this->assertSame( 'alpha', $this->on_init( array( 'culprit_core_check', 'culprit_alpha_check' ), true ) );
		$this->assertSame( 'alpha', $this->on_init( array( 'trim', 'culprit_alpha_check' ) ), 'a function of PHP' );
	}

	public function test_a_callback_at_php_int_min_is_found(): void {
		$hook = new \WP_Hook( array( PHP_INT_MIN => array( 'culprit_alpha_check' ), 10 => array( 'culprit_beta_check' ) ), PHP_INT_MIN );
		$this->assertSame( 'alpha', $this->culprit()->find( array( 'init' ), array( 'init' => $hook ), '' ) );
	}

	public function test_our_own_callbacks_do_not_count(): void {
		$own = array( Catalog::class, 'outcome' );
		$this->assertSame( '', $this->on_init( array( $own ) ) );
		$this->assertSame( 'alpha', $this->on_init( array( $own, 'culprit_alpha_check' ) ) );
	}

	public function test_our_own_folder_is_known_by_its_place_and_not_by_its_name(): void {
		$root = dirname( __DIR__, 3 );
		$link = self::$content . '/plugins/renamed-1';
		symlink( $root, $link );
		$this->assertSame( 'alpha', $this->on_init( array( array( Catalog::class, 'outcome' ), 'culprit_alpha_check' ) ) );
		$this->assertSame( '', $this->loading( $link . '/genready.php' ) );
		unlink( $link );

		// A plugin of someone else in a folder with our name is another plugin.
		mkdir( self::$content . '/plugins/genready' );
		$file = self::$content . '/plugins/genready/main.php';
		file_put_contents( $file, '<?php' );
		$this->assertSame( 'genready', $this->loading( $file ) );
		self::remove( self::$content . '/plugins/genready' );
	}

	public function test_the_shutdown_hook_is_skipped(): void {
		$filters = array(
			'init'     => new \WP_Hook( array( 10 => array( 'culprit_alpha_check' ) ), 10 ),
			'shutdown' => new \WP_Hook( array( 10 => array( 'culprit_beta_check' ) ), 10 ),
			'late'     => new \WP_Hook( array( 10 => array( 'culprit_beta_check' ) ), 10 ),
		);
		$this->assertSame( 'alpha', $this->culprit()->find( array( 'init', 'shutdown' ), $filters, '' ) );
		$this->assertSame( 'alpha', $this->culprit()->find( array( 'init', 'shutdown', 'late' ), $filters, '' ), 'a hook inside shutdown' );
		$this->assertSame( '', $this->culprit()->find( array( 'shutdown' ), $filters, '' ) );
		$this->assertSame( 'alpha', $this->culprit()->find( array( 'shutdown' ), $filters, self::$content . '/plugins/alpha/main.php' ) );
	}

	/**
	 * @dataProvider hooks_that_cannot_be_read
	 */
	public function test_a_running_hook_that_cannot_be_read_gives_no_name( array $stack, array $inner ): void {
		$filters = array( 'init' => new \WP_Hook( array( 10 => array( 'culprit_alpha_check' ) ), 10 ) ) + $inner;
		$this->assertSame( '', $this->culprit()->find( $stack, $filters, '' ) );
	}

	public function hooks_that_cannot_be_read(): array {
		return array(
			'no priority runs'              => array( array( 'init', 'x' ), array( 'x' => new \WP_Hook( array( 10 => array( 'culprit_beta_check' ) ), false ) ) ),
			'the callback removed itself'   => array( array( 'init', 'x' ), array() ),
			'nothing left at the priority'  => array( array( 'init', 'x' ), array( 'x' => new \WP_Hook( array( 20 => array( 'culprit_beta_check' ) ), 10 ) ) ),
			'the hook runs inside itself'   => array( array( 'init', 'x', 'init' ), array( 'x' => new \WP_Hook( array( 10 => array( 'culprit_core_check' ) ), 10 ) ) ),
		);
	}

	public function test_a_filter_that_is_no_wp_hook_is_skipped(): void {
		$alpha = new \WP_Hook( array( 10 => array( 'culprit_alpha_check' ) ), 10 );
		foreach ( array( array( 10 => array() ), 'text', new \stdClass() ) as $strange ) {
			$filters = array( 'init' => $alpha, 'x' => $strange );
			$this->assertSame( '', $this->culprit()->find( array( 'x' ), $filters, '' ) );
			$this->assertSame( 'alpha', $this->culprit()->find( array( 'init', 'x' ), $filters, '' ) );
		}
	}

	public function test_while_plugins_load_the_loading_file_gives_the_name(): void {
		$this->assertSame( 'alpha', $this->loading( self::$content . '/plugins/alpha/main.php' ) );
		$this->assertSame( 'all-in-one-wp-security-and-firewall', $this->loading( self::$content . '/mu-plugins/aios-firewall-loader.php' ) );
		$this->assertSame( '', $this->loading( self::$content . '/mu-plugins/host-tools.php' ) );
	}

	public function test_a_running_hook_goes_before_the_loading_file(): void {
		$filters = array( 'x' => new \WP_Hook( array( 10 => array( 'culprit_beta_check' ) ), 10 ) );
		$this->assertSame( 'beta', $this->culprit()->find( array( 'x' ), $filters, self::$content . '/plugins/alpha/main.php' ) );
	}

	/**
	 * WordPress always writes a full path. Any other text comes from the address of the request.
	 *
	 * @dataProvider loading_texts_of_a_visitor
	 */
	public function test_a_loading_text_that_wordpress_did_not_write_gives_no_name( string $text ): void {
		$this->assertSame( '', $this->loading( str_replace( '{content}', self::$content, $text ) ) );
	}

	public function loading_texts_of_a_visitor(): array {
		return array(
			'nothing'                  => array( '' ),
			'relative, exists'         => array( 'alpha/main.php' ),
			'does not exist'           => array( '{content}/plugins/evil/main.php' ),
			'a missing file in alpha'  => array( '{content}/plugins/alpha/evil.php' ),
			'a folder'                 => array( '{content}/plugins/alpha' ),
			'the plugin folder'        => array( '{content}/plugins/' ),
			'out of the plugin folder' => array( '{content}/plugins/../themes/shop/functions.php' ),
			'another place'            => array( '{content}/themes/shop/functions.php' ),
			'a folder that starts the same' => array( '{content}/plugins-old/alpha/main.php' ),
			'a stream'                 => array( 'file://{content}/plugins/alpha/main.php' ),
			'a null byte'              => array( "{content}/plugins/alpha/main.php\0" ),
			'markup'                   => array( '<script>alert(1)</script>' ),
		);
	}

	public function test_a_plugin_folder_that_is_a_symbolic_link_is_found(): void {
		// The real folder has another name than the plugin: PHP reports the real path.
		$real = self::$content . '/releases-42';
		$link = self::$content . '/plugins/gamma';
		mkdir( $real );
		file_put_contents( $real . '/main.php', '<?php function culprit_gamma_check() {}' );
		symlink( $real, $link );
		require_once $link . '/main.php';

		$this->assertSame( 'gamma', $this->on_init( array( 'culprit_gamma_check' ) ) );
		$this->assertSame( 'gamma', $this->loading( $link . '/main.php' ) );

		// Two names for one folder: nobody can say which one.
		symlink( $real, self::$content . '/plugins/gamma-copy' );
		$this->assertSame( '', $this->on_init( array( 'culprit_gamma_check' ) ) );

		unlink( self::$content . '/plugins/gamma-copy' );
		unlink( $link );
		self::remove( $real );
	}

	public function test_a_plugins_folder_that_is_a_symbolic_link_works(): void {
		$link = self::$content . '/linked-plugins';
		symlink( self::$content . '/plugins', $link );
		$culprit = new Culprit( $link . '/', self::$content . '/mu-plugins' );
		$filters = array( 'init' => new \WP_Hook( array( 10 => array( 'culprit_alpha_check' ) ), 10 ) );
		$this->assertSame( 'alpha', $culprit->find( array( 'init' ), $filters, '' ) );
		$this->assertSame( 'alpha', $culprit->find( array(), array(), $link . '//alpha/main.php' ) );
		unlink( $link );
	}

	public function test_missing_folders_give_no_name_and_no_warning(): void {
		$culprit = new Culprit( self::$content . '/none', '' );
		$filters = array( 'init' => new \WP_Hook( array( 10 => array( 'culprit_alpha_check' ) ), 10 ) );
		$this->assertSame( '', $culprit->find( array( 'init' ), $filters, '' ) );
		$this->assertSame( '', $culprit->find( array(), array(), self::$content . '/none/alpha/main.php' ) );
	}

	/**
	 * @dataProvider callbacks_that_reflection_cannot_read
	 */
	public function test_a_callback_that_reflection_cannot_read_gives_no_name( $callback ): void {
		$this->assertSame( '', $this->on_init( array( $callback ) ), 'alone' );
		$this->assertSame( '', $this->on_init( array( $callback, 'culprit_alpha_check' ) ), 'beside alpha' );
	}

	public function callbacks_that_reflection_cannot_read(): array {
		return array(
			'a function that does not exist' => array( 'culprit_no_such_function' ),
			'a method that does not exist'   => array( array( 'Culprit_Alpha', 'no_such_method' ) ),
			'a method of the parent'         => array( array( 'Culprit_Beta_Child', 'parent::check' ) ),
			'a class that is not loaded'     => array( array( 'Culprit_Not_Loaded', 'check' ) ),
			'the same as text'               => array( 'Culprit_Not_Loaded::check' ),
			'half an array'                  => array( array( 'Culprit_Alpha' ) ),
			'an array of numbers'            => array( array( 1, 2 ) ),
			'an object without __invoke'     => array( new \stdClass() ),
			'null'                           => array( null ),
			'empty text'                     => array( '' ),
		);
	}

	public function test_a_method_that_only_call_answers_gives_no_name(): void {
		$this->assertSame( '', $this->on_init( array( array( new \Culprit_Alpha_Magic(), 'check' ) ) ) );
	}

	public function test_no_autoloader_runs(): void {
		$asked      = array();
		$autoloader = function ( $class_name ) use ( &$asked ) {
			$asked[] = $class_name;
		};
		$this->culprit(); // Our own class loads before the watch starts.
		spl_autoload_register( $autoloader, true, true );
		$this->on_init( array( array( 'Culprit_Not_Loaded', 'check' ), 'Culprit_Not_Loaded::check', array( 'Culprit_Beta_Child', 'parent::check' ) ) );
		spl_autoload_unregister( $autoloader );
		$this->assertSame( array(), $asked );
	}
}
