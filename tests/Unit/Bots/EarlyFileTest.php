<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use GenReady\Bots\Check;
use GenReady\Bots\EarlyFile;
use GenReady\Tests\Unit\TempFilesystem;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/early-file-doubles.php';

class EarlyFileTest extends TestCase {
	use EarlyFileSite;

	/** The text of the file for a plugin in the folder "genready". */
	const TEXT = <<<'PHP'
<?php
/**
 * Plugin Name: GenReady AI bot check
 * Description: Counts the visits of known AI bots and the answer they got. The GenReady plugin adds and removes this file. See Settings, GenReady, AI bots.
 * Version:     1
 * Author:      GenReady
 * Author URI:  https://genready.ai/wordpress
 *
 * genready-bots-file 1
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'GENREADY_BOTS_STARTED' )
	&& ! is_multisite()
	&& '1' === ( wp_load_alloptions()['genready_bots_on'] ?? '' )
	&& in_array( 'genready/genready.php', (array) get_option( 'active_plugins', array() ), true )
	&& is_readable( WP_PLUGIN_DIR . '/genready/src/Bots/start.php' )
) {
	$genready_bots_mode = 'early';
	try {
		include WP_PLUGIN_DIR . '/genready/src/Bots/start.php';
	} catch ( \Throwable $genready_bots_error ) {
		// The plugin is broken, for example after half an update. The site works, only the counts stop.
		unset( $genready_bots_error );
	}
	unset( $genready_bots_mode );
}

PHP;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->make_site();
	}

	protected function tearDown(): void {
		$this->remove_site();
		Monkey\tearDown();
		parent::tearDown();
	}

	// Writing.

	public function test_write_makes_the_folder_and_the_file(): void {
		$this->assertSame( 'missing', $this->early()->state() );
		$this->assertTrue( $this->early()->write() );
		$this->assertSame( 'current', $this->early()->state() );
		$this->assertSame( self::TEXT, file_get_contents( $this->mu_file() ) );
		$this->assertSame( array( EarlyFile::NAME ), $this->names() );
	}

	public function test_nobody_sees_half_a_file(): void {
		$this->early()->write();
		$this->assertCount( 1, $this->fs->paths );
		$this->assertSame( $this->mu_dir(), dirname( $this->fs->paths[0] ) );
		// WordPress loads each file of this folder that ends in .php.
		$this->assertStringEndsNotWith( '.php', $this->fs->paths[0] );
		$this->assertSame( array(), $this->fs->moves ); // WP_Filesystem::move() deletes the target first.
		$this->assertSame( array( defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 ), $this->fs->modes );
		$this->assertSame( array( array( $this->mu_file(), true ) ), $this->invalidated );
	}

	public function test_a_current_file_is_not_written_again(): void {
		$this->early()->write();
		$this->assertTrue( $this->early()->write() );
		$this->assertCount( 1, $this->fs->paths );
	}

	public function test_an_old_file_is_replaced(): void {
		foreach ( array( str_replace( 'genready-bots-file 1', 'genready-bots-file 0', self::TEXT ), str_replace( 'genready/', 'other/', self::TEXT ), str_replace( "\n", "\r\n", self::TEXT ) ) as $old ) {
			$this->put( $old );
			$this->assertSame( 'old', $this->early()->state() );
			$this->assertTrue( $this->early()->write() );
			$this->assertSame( self::TEXT, file_get_contents( $this->mu_file() ) );
		}
	}

	/** @dataProvider failed_writes */
	public function test_a_failed_write_leaves_the_old_file_and_no_temporary_file( TempFilesystem $fs ): void {
		$old = str_replace( 'genready-bots-file 1', 'genready-bots-file 0', self::TEXT );
		$this->put( $old );
		$this->fs = $fs;
		$this->assertFalse( $this->early()->write() );
		$this->assertSame( $old, file_get_contents( $this->mu_file() ) );
		$this->assertSame( array( EarlyFile::NAME ), $this->names() );
	}

	public function failed_writes(): array {
		$full             = new TempFilesystem();
		$full->fail_put   = true;
		$broken           = new TempFilesystem();
		$broken->corrupt  = true;
		return array(
			'disk full'   => array( $full ),
			'wrong bytes' => array( $broken ),
		);
	}

	public function test_a_failed_rename_leaves_no_temporary_file(): void {
		// Somebody makes a folder with the name of the file while we write.
		$this->fs = new class( $this->mu_file() ) extends TempFilesystem {
			private $target;

			public function __construct( string $target ) {
				$this->target = $target;
			}

			public function put_contents( $path, $content, $mode = false ) {
				mkdir( $this->target );
				return parent::put_contents( $path, $content, $mode );
			}
		};
		$this->assertFalse( $this->early()->write() );
		$this->assertSame( array( EarlyFile::NAME ), $this->names() );
		$this->assertSame( 'foreign', $this->early()->state() );
	}

	public function test_no_write_when_file_changes_are_forbidden(): void {
		$this->may_change_files = false;
		$this->assertFalse( $this->early()->write() );
		$this->assertDirectoryDoesNotExist( $this->mu_dir() );
	}

	public function test_no_write_when_wordpress_needs_ftp(): void {
		$this->method = 'ftpext';
		$this->assertFalse( $this->early()->write() );
		$this->assertSame( array(), $this->names() );
	}

	/** @dataProvider read_only_folders */
	public function test_no_write_in_a_read_only_folder( bool $mu_dir_exists ): void {
		$this->skip_for_root();
		if ( $mu_dir_exists ) {
			mkdir( $this->mu_dir() );
		}
		chmod( $mu_dir_exists ? $this->mu_dir() : $this->content, 0555 );
		// PHPUnit makes a failure of each warning.
		$this->assertFalse( $this->early()->write() );
		$this->assertSame( 'missing', $this->early()->state() );
	}

	public function read_only_folders(): array {
		return array(
			'mu-plugins'                    => array( true ),
			'wp-content without mu-plugins' => array( false ),
		);
	}

	// Files of others.

	/** @dataProvider foreign_files */
	public function test_a_foreign_file_is_never_written_or_deleted( string $text ): void {
		$this->put( $text );
		$this->assertSame( 'foreign', $this->early()->state() );
		$this->assertFalse( $this->early()->write() );
		$this->assertFalse( $this->early()->remove() );
		$this->assertSame( $text, file_get_contents( $this->mu_file() ) );
	}

	public function foreign_files(): array {
		return array(
			'other code'            => array( "<?php\n// Mine.\n" ),
			'empty'                 => array( '' ),
			'talks about our mark'  => array( "<?php\n// This is no genready-bots-file 1, it is mine.\n" ),
		);
	}

	/** @dataProvider link_targets */
	public function test_a_symbolic_link_is_foreign( bool $target_exists ): void {
		$target = $this->content . '/target.php';
		if ( $target_exists ) {
			file_put_contents( $target, self::TEXT );
		}
		mkdir( $this->mu_dir() );
		symlink( $target, $this->mu_file() );
		$this->assertSame( 'foreign', $this->early()->state() );
		$this->assertFalse( $this->early()->write() );
		$this->assertFalse( $this->early()->remove() );
		$this->assertTrue( is_link( $this->mu_file() ) );
		$this->assertSame( $target_exists, file_exists( $target ) );
	}

	public function link_targets(): array {
		return array(
			'link to a copy of our file' => array( true ),
			'link to nothing'            => array( false ),
		);
	}

	public function test_a_file_that_cannot_be_read_is_foreign(): void {
		$this->skip_for_root();
		$this->put( self::TEXT );
		chmod( $this->mu_file(), 0000 );
		$this->assertSame( 'foreign', $this->early()->state() );
	}

	// Removing.

	public function test_remove_deletes_our_file_also_an_old_one(): void {
		foreach ( array( self::TEXT, str_replace( 'genready/', 'other/', self::TEXT ) ) as $text ) {
			$this->put( $text );
			$this->assertTrue( $this->early()->remove() );
			$this->assertSame( array(), $this->names() );
		}
		$this->assertTrue( $this->early()->remove(), 'No file is the wanted result too.' );
	}

	public function test_remove_works_when_file_changes_are_forbidden(): void {
		// The owner can forbid changes after "Turn on". Our file must not stay for ever.
		$this->put( self::TEXT );
		$this->may_change_files = false;
		$this->assertTrue( $this->early()->remove() );
		$this->assertSame( array(), $this->names() );
	}

	public function test_remove_says_when_the_file_stays(): void {
		$this->skip_for_root();
		$this->put( self::TEXT );
		chmod( $this->mu_dir(), 0555 );
		$this->assertFalse( $this->early()->remove() );
		$this->assertSame( 'current', $this->early()->state() );
	}

	// The file itself, in its own PHP process.

	public function test_the_file_starts_the_recorder_when_the_plugin_is_active(): void {
		$this->add_plugin( 'genready' );
		$this->assertSame( 'early', $this->visit( 'genready/genready.php', array( 'a/a.php', 'genready/genready.php' ) ) );
	}

	/** @dataProvider folder_names */
	public function test_a_renamed_plugin_folder_is_used( string $folder ): void {
		$this->add_plugin( $folder );
		$this->assertSame( 'early', $this->visit( $folder . '/genready.php', array( $folder . '/genready.php' ) ) );
		$this->assertSame( 'current', $this->early( $folder . '/genready.php' )->state() );
		$this->assertSame( 'old', $this->early()->state() );
	}

	public function folder_names(): array {
		return array(
			'copy'      => array( 'genready-1' ),
			'quote'     => array( "gen'ready" ),
			'backslash' => array( "genready\\" ),
			'code'      => array( "x', exit('hacked'), '" ),
			'comment'   => array( 'x ?> $a {$b}' ),
		);
	}

	public function test_the_file_does_nothing_without_the_plugin_folder(): void {
		mkdir( $this->content . '/plugins' );
		$this->assertNull( $this->visit( 'genready/genready.php', array( 'genready/genready.php' ) ) );
	}

	public function test_the_file_does_nothing_when_an_update_has_removed_the_recorder(): void {
		mkdir( $this->content . '/plugins/genready/src', 0755, true );
		$this->assertNull( $this->visit( 'genready/genready.php', array( 'genready/genready.php' ) ) );
	}

	public function test_the_file_does_nothing_when_the_recorder_cannot_be_read(): void {
		$this->skip_for_root();
		$this->add_plugin( 'genready' );
		chmod( $this->content . '/plugins/genready/src/Bots/start.php', 0000 );
		$this->assertNull( $this->visit( 'genready/genready.php', array( 'genready/genready.php' ) ) );
	}

	/**
	 * @dataProvider not_active
	 * @param mixed $active Value of the option active_plugins.
	 */
	public function test_the_file_does_nothing_when_the_plugin_is_not_active( $active ): void {
		$this->add_plugin( 'genready' );
		$this->assertNull( $this->visit( 'genready/genready.php', $active ) );
	}

	public function not_active(): array {
		return array(
			'other plugins'  => array( array( 'a/a.php', 'genready-1/genready.php' ) ),
			'no plugins'     => array( array() ),
			'a broken text'  => array( 'a:1:{i:0;s:21:"genready' ),
			'false'          => array( false ),
			'null'           => array( null ),
			'true in a list' => array( array( true, 0, array( 'genready/genready.php' ) ) ),
		);
	}

	/** @dataProvider off */
	public function test_a_file_that_stays_does_nothing_when_the_check_is_off( array $options ): void {
		// "Turn off" and the uninstall cannot always delete the file.
		$this->add_plugin( 'genready' );
		$this->assertNull( $this->visit( 'genready/genready.php', array( 'genready/genready.php' ), $options ) );
	}

	public function off(): array {
		return array(
			'no option'   => array( array() ),
			'other value' => array( array( Check::OPTION => '0' ) ),
		);
	}

	public function test_the_file_does_nothing_on_a_network(): void {
		$this->add_plugin( 'genready' );
		$this->assertNull( $this->visit( 'genready/genready.php', array( 'genready/genready.php' ), array( Check::OPTION => '1' ), true ) );
	}

	/** @dataProvider broken_starts */
	public function test_a_broken_recorder_file_costs_only_the_counts( string $code ): void {
		$this->add_plugin( 'genready' );
		file_put_contents( $this->content . '/plugins/genready/src/Bots/start.php', $code );
		$this->assertNull( $this->visit( 'genready/genready.php', array( 'genready/genready.php' ) ) );
	}

	public function broken_starts(): array {
		$real = file_get_contents( dirname( __DIR__, 3 ) . '/src/Bots/start.php' );
		return array(
			'parse error'      => array( '<?php if (' ),
			'half of the file' => array( substr( $real, 0, (int) ( strlen( $real ) / 2 ) ) ),
			'empty'            => array( '' ),
			'exception'        => array( '<?php throw new RuntimeException( "no" );' ),
			'error'            => array( '<?php genready_no_such_function();' ),
		);
	}

	public function test_a_direct_request_of_the_file_does_nothing(): void {
		$this->early()->write();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- the file must run in its own process.
		exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 ' . escapeshellarg( $this->mu_file() ) . ' 2>&1', $lines, $code );
		$this->assertSame( array( array(), 0 ), array( $lines, $code ) );
	}

	/** Put the real recorder start into a plugin folder. */
	private function add_plugin( string $folder ): void {
		$bots = $this->content . '/plugins/' . $folder . '/src/Bots';
		mkdir( $bots, 0755, true );
		copy( dirname( __DIR__, 3 ) . '/src/Bots/start.php', $bots . '/start.php' );
	}

	/**
	 * Write the file and load it in its own process. It must print nothing and end well.
	 *
	 * @param string $plugin_file Plugin that the file starts.
	 * @param mixed  $active      Value of the option active_plugins.
	 * @param array  $options     The other autoloaded options.
	 * @param bool   $multisite   Answer of is_multisite().
	 * @return string|null GENREADY_BOTS_STARTED, or null when the recorder did not start.
	 */
	private function visit( string $plugin_file, $active, array $options = array( Check::OPTION => '1' ), bool $multisite = false ): ?string {
		$this->assertTrue( $this->early( $plugin_file )->write() );
		$out      = $this->content . '/result.json';
		$scenario = compact( 'active', 'options', 'multisite' );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- the file must run in its own process.
		exec( implode( ' ', array_map( 'escapeshellarg', array( PHP_BINARY, dirname( __DIR__, 2 ) . '/fixtures/mu-file-visit.php', $this->mu_file(), $this->content . '/plugins', serialize( $scenario ), $out ) ) ) . ' 2>&1', $lines, $code );
		$this->assertSame( array( '', 0 ), array( implode( "\n", $lines ), $code ) );
		$this->assertFileExists( $out );
		$result = json_decode( file_get_contents( $out ), true );
		$this->assertSame( array( array(), 0 ), array( $result['left'], $result['queries'] ), 'No global variable stays, and no query runs.' );
		return $result['started'];
	}

	private function skip_for_root(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'File modes do not stop the root user.' );
		}
	}
}
