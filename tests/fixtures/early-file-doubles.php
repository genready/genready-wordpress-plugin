<?php
namespace GenReady\Tests\Unit\Bots;

use Brain\Monkey;
use GenReady\Bots\EarlyFile;
use GenReady\Tests\Unit\TempFilesystem;

require_once __DIR__ . '/fix-doubles.php';

/** A temporary wp-content with the functions of WordPress that EarlyFile calls. */
trait EarlyFileSite {
	/** @var string Temporary folder that stands for wp-content. */
	private $content;
	/** @var TempFilesystem */
	private $fs;
	/** @var string Answer of get_filesystem_method(). */
	private $method = 'direct';
	/** @var bool Answer of wp_is_file_mod_allowed(). */
	private $may_change_files = true;
	/** @var array[] Calls of wp_opcache_invalidate(). */
	private $invalidated = array();

	private function make_site(): void {
		$this->content = sys_get_temp_dir() . '/genready-early-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->content );
		$this->fs = new TempFilesystem();
		Monkey\Functions\when( 'wp_is_file_mod_allowed' )->alias( function () { return $this->may_change_files; } );
		Monkey\Functions\when( 'wp_mkdir_p' )->alias( function ( $dir ) { return is_dir( $dir ) || @mkdir( $dir, 0755, true ); } );
		Monkey\Functions\when( 'wp_is_writable' )->alias( 'is_writable' );
		Monkey\Functions\when( 'wp_delete_file' )->alias( function ( $file ) { @unlink( $file ); } );
		Monkey\Functions\when( 'get_filesystem_method' )->alias( function () { return $this->method; } );
		Monkey\Functions\when( 'WP_Filesystem' )->alias( function () { $GLOBALS['wp_filesystem'] = $this->fs; return true; } );
		Monkey\Functions\when( 'wp_opcache_invalidate' )->alias( function ( ...$args ) { $this->invalidated[] = $args; return true; } );
	}

	private function remove_site(): void {
		unset( $GLOBALS['wp_filesystem'] );
		self::remove_tree( $this->content );
	}

	private static function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		chmod( $path, 0755 );
		foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) {
			self::remove_tree( $path . '/' . $name );
		}
		rmdir( $path );
	}

	private function mu_dir(): string {
		return $this->content . '/mu-plugins';
	}

	/** Full path of the must-use file. */
	private function mu_file(): string {
		return $this->mu_dir() . '/' . EarlyFile::NAME;
	}

	private function early( string $plugin_file = 'genready/genready.php' ): EarlyFile {
		return new EarlyFile( $this->mu_dir(), $plugin_file );
	}

	/** Put a file in place of the must-use file. */
	private function put( string $text ): void {
		if ( ! is_dir( $this->mu_dir() ) ) {
			mkdir( $this->mu_dir() );
		}
		file_put_contents( $this->mu_file(), $text );
	}

	/** Names in the must-use folder. */
	private function names(): array {
		return array_values( array_diff( scandir( $this->mu_dir() ), array( '.', '..' ) ) );
	}
}
