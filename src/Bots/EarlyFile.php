<?php
/**
 * The small must-use file that starts the recorder before all other plugins.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Writes, checks and removes that one file. A bad file there breaks the site, and the owner
 * cannot turn it off in the list of plugins. So:
 * - The file holds one condition and one include. It does nothing when the check is off, the
 *   plugin is not active, its folder is gone, or the site is a network. So a file that we could
 *   not delete does no harm.
 * - It catches each error of the include, a parse error too. The recovery mode of WordPress
 *   cannot help here: it starts after the must-use files.
 * - It reads the option (Check::OPTION) from the autoloaded ones. They are in memory, and
 *   get_option() makes a query on each visit when the option does not exist.
 * - It gets its name only after its content was checked, so no visitor loads half a file.
 * - A file without our mark, and a symbolic link, belong to somebody else ("foreign").
 *   They are never changed and never deleted.
 */
class EarlyFile {
	/** WordPress loads must-use files by name. This one comes before those of the known firewalls. */
	const NAME = '0-genready-bots.php';
	/** The line " * genready-bots-file <version>" tells that a file is ours. */
	const MARK = 'genready-bots-file';
	/** Raise it when the text of the file changes. */
	const VERSION = 1;

	/** The text. {plugin} and {start} become PHP strings, quotes included. */
	const TEMPLATE = <<<'PHP'
<?php
/**
 * Plugin Name: GenReady AI bot check
 * Description: Counts the visits of known AI bots and the answer they got. The GenReady plugin adds and removes this file. See Settings, GenReady, AI bots.
 * Version:     {version}
 * Author:      GenReady
 * Author URI:  https://genready.ai/wordpress
 *
 * {mark} {version}
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'GENREADY_BOTS_STARTED' )
	&& ! is_multisite()
	&& '1' === ( wp_load_alloptions()['genready_bots_on'] ?? '' )
	&& in_array( {plugin}, (array) get_option( 'active_plugins', array() ), true )
	&& is_readable( WP_PLUGIN_DIR . {start} )
) {
	$genready_bots_mode = 'early';
	try {
		include WP_PLUGIN_DIR . {start};
	} catch ( \Throwable $genready_bots_error ) {
		// The plugin is broken, for example after half an update. The site works, only the counts stop.
		unset( $genready_bots_error );
	}
	unset( $genready_bots_mode );
}

PHP;

	/**
	 * The must-use folder, without a slash at the end.
	 *
	 * @var string
	 */
	private $dir;
	/**
	 * The plugin as WordPress names it in active_plugins, for example genready/genready.php.
	 *
	 * @var string
	 */
	private $plugin_file;

	/**
	 * Set the paths. Nothing is read here.
	 *
	 * @param string $mu_dir      WPMU_PLUGIN_DIR.
	 * @param string $plugin_file plugin_basename( GENREADY_FILE ).
	 */
	public function __construct( string $mu_dir, string $plugin_file ) {
		$this->dir         = rtrim( $mu_dir, '/\\' );
		$this->plugin_file = $plugin_file;
	}

	/**
	 * The file of this site.
	 */
	public static function create(): EarlyFile {
		return new self( WPMU_PLUGIN_DIR, plugin_basename( GENREADY_FILE ) );
	}

	/**
	 * What is there now.
	 *
	 * @return string 'missing', 'current' (exactly our text), 'old' (our mark, other text) or
	 *                'foreign' (no mark, a link, a folder, or a file that we cannot read).
	 */
	public function state(): string {
		$path = $this->path();
		clearstatcache( true, $path );
		if ( is_link( $path ) ) {
			return 'foreign';
		}
		if ( ! file_exists( $path ) ) {
			return 'missing';
		}
		$text = $this->read( $path );
		if ( $this->contents() === $text ) {
			return 'current';
		}
		return 1 === preg_match( '/^ \* ' . self::MARK . ' \d+\s*$/m', $text ) ? 'old' : 'foreign';
	}

	/**
	 * Write the file when it is missing or old.
	 *
	 * @return bool True when the current file is in place. False when the file is foreign, files may
	 *              not change, WordPress cannot write there directly, or the write failed.
	 */
	public function write(): bool {
		$state = $this->state();
		if ( 'current' === $state ) {
			return true;
		}
		if ( 'foreign' === $state || ! wp_is_file_mod_allowed( 'genready_bots_file' ) ) {
			return false;
		}
		if ( ! wp_mkdir_p( $this->dir ) || ! wp_is_writable( $this->dir ) ) {
			return false;
		}
		$filesystem = $this->filesystem();
		if ( null === $filesystem || ! $this->replace( $filesystem ) ) {
			return false;
		}
		if ( function_exists( 'wp_opcache_invalidate' ) ) {
			wp_opcache_invalidate( $this->path(), true );
		}
		return 'current' === $this->state();
	}

	/**
	 * Delete the file when it carries our mark. This works also when the site forbids file
	 * changes: the file is ours, and it has no use after "Turn off".
	 *
	 * @return bool True when no file is there after it.
	 */
	public function remove(): bool {
		$state = $this->state();
		if ( 'current' === $state || 'old' === $state ) {
			wp_delete_file( $this->path() );
			$state = $this->state();
		}
		return 'missing' === $state;
	}

	/**
	 * Write a temporary file in the same folder, check it, and rename it over the file. The rename
	 * is atomic. The temporary name does not end in .php, so WordPress never loads it.
	 *
	 * @param object $filesystem WP_Filesystem_Direct.
	 */
	private function replace( $filesystem ): bool {
		$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
		$temp = $this->dir . '/.genready-tmp-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- atomic replace; WP_Filesystem::move deletes the target first. A failure returns false.
		if ( $filesystem->put_contents( $temp, $this->contents(), $mode ) && $this->contents() === $this->read( $temp ) && @rename( $temp, $this->path() ) ) {
			return true;
		}
		$filesystem->delete( $temp );
		return false;
	}

	/**
	 * The text of the file. The path of the plugin goes in through var_export(), because the name
	 * of a folder can hold a quote.
	 */
	private function contents(): string {
		// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- makes a PHP string for a PHP file, no debug output.
		return strtr(
			self::TEMPLATE,
			array(
				'{version}' => (string) self::VERSION,
				'{mark}'    => self::MARK,
				'{plugin}'  => var_export( $this->plugin_file, true ),
				'{start}'   => var_export( '/' . dirname( $this->plugin_file ) . '/src/Bots/start.php', true ),
			)
		);
		// phpcs:enable
	}

	/**
	 * Read a file. A file that cannot be read gives ''.
	 *
	 * @param string $path Full path.
	 */
	private function read( string $path ): string {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	/**
	 * Full path of the file.
	 */
	private function path(): string {
		return $this->dir . '/' . self::NAME;
	}

	/**
	 * The filesystem object, only when WordPress can write in the folder without a password.
	 *
	 * @return object|null WP_Filesystem_Direct, or null.
	 */
	private function filesystem() {
		if ( ! function_exists( 'get_filesystem_method' ) || ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( 'direct' !== get_filesystem_method( array(), $this->dir ) || ! WP_Filesystem( false, $this->dir ) ) {
			return null;
		}
		global $wp_filesystem;
		return is_object( $wp_filesystem ) ? $wp_filesystem : null;
	}
}
