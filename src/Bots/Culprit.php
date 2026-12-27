<?php
/**
 * Which plugin ended a request.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Reads at shutdown which hook was running, and who owns the callbacks there. A site owner
 * acts on the name, so a plugin gets it only when it is the single owner. Each doubt gives ''.
 *
 * It uses wp_normalize_path(), which wp-settings.php loads (functions.php) before the
 * must-use plugins. It never calls a callback and never starts an autoloader.
 *
 * Limits: WordPress does not say which callback ran. These cases can still give a wrong name:
 * - A plugin sets the status and continues, and another one ends the request.
 * - A callback removes itself from its hook and then ends the request. The others at its
 *   priority get the blame, or those at the next priority when it was alone.
 * - A hook stays on the stack after an exception that somebody caught.
 * - A shortcode refuses: the plugin on the hook around it gets the blame.
 * - Jetpack and Jetpack Protect are both active: they share code, which loads from one of them.
 */
final class Culprit {
	/** Must-use files of known plugins. The name counts only when that plugin folder exists. */
	const MU_FILES = array(
		'aios-firewall-loader.php'      => 'all-in-one-wp-security-and-firewall',
		'0-malcare-mu-plugin.php'       => 'malcare-security',
		'_patchstack.php'               => 'patchstack',
		'0-ninjafirewall.php'           => 'ninjafirewall',
		'000-solid-security-loader.php' => 'better-wp-security',
		'aaa-wp-cerber.php'             => 'wp-cerber',
		'a-shield-mu.php'               => 'wp-simple-firewall',
	);

	/** The callbacks of WordPress that can refuse a page visit. */
	const CORE_REFUSERS = array( '_show_post_preview' );

	/** An owner that we cannot name: a theme, an unknown must-use file, code from an unknown place. */
	const UNNAMED = '';

	/**
	 * The folder of the plugins, as WordPress writes it.
	 *
	 * @var string
	 */
	private $plugins_dir;

	/**
	 * The folder of the must-use plugins, as WordPress writes it.
	 *
	 * @var string
	 */
	private $mu_dir;

	/**
	 * Real path and owner of each entry in the two folders. Null until the first question.
	 *
	 * @var array[]|null
	 */
	private $entries = null;

	/**
	 * Set the folders. Nothing is read here.
	 *
	 * @param string $plugins_dir WP_PLUGIN_DIR.
	 * @param string $mu_dir      WPMU_PLUGIN_DIR.
	 */
	public function __construct( string $plugins_dir, string $mu_dir ) {
		$this->plugins_dir = $plugins_dir;
		$this->mu_dir      = $mu_dir;
	}

	/**
	 * The plugin that ended the request. Never throws and never prints.
	 *
	 * @param string[] $stack   $wp_current_filter.
	 * @param array    $filters $wp_filter.
	 * @param string   $loading File that WordPress loads now, or ''.
	 * @param bool     $preview The request has preview_id and preview_nonce. Only then CORE_REFUSERS count as an owner.
	 * @return string Plugin folder (or the file name of a plugin without a folder), or ''.
	 */
	public function find( array $stack, array $filters, string $loading, bool $preview = false ): string {
		// A folder that PHP may not read (open_basedir) gives a warning. The visitor must not see it.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- only for this call, restored below.
		set_error_handler(
			static function () {
				return true;
			}
		);
		try {
			// The request had already ended when shutdown started, so that hook and all inside it are not the reason.
			$shutdown = array_search( 'shutdown', $stack, true );
			$stack    = false === $shutdown ? $stack : array_slice( $stack, 0, $shutdown );
			return $stack ? $this->from_hooks( $stack, $filters, $preview ) : $this->from_loading( $loading );
		} catch ( \Throwable $e ) {
			return '';
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * The single owner of the innermost hook that has one.
	 *
	 * @param string[] $stack   Hooks that run, the innermost last.
	 * @param array    $filters All hooks.
	 * @param bool     $preview Whether CORE_REFUSERS count.
	 */
	private function from_hooks( array $stack, array $filters, bool $preview ): string {
		foreach ( array_reverse( $stack ) as $hook ) {
			// A hook that runs but is gone: its last callback removed itself, or a callback of the hook
			// "all" runs. A hook that runs inside itself: current_priority() tells the outer priority.
			// The plugin around it is not the one that refused, so do not look further.
			if ( ! isset( $filters[ $hook ] ) || count( array_keys( $stack, $hook, true ) ) > 1 ) {
				return '';
			}
			if ( ! $filters[ $hook ] instanceof \WP_Hook ) {
				continue; // WordPress cannot run it.
			}
			$priority = $filters[ $hook ]->current_priority();
			if ( false === $priority || empty( $filters[ $hook ]->callbacks[ $priority ] ) ) {
				return ''; // The same: who ran is no longer in the list.
			}
			$owners = $this->owners( $filters[ $hook ]->callbacks[ $priority ], $preview );
			if ( $owners ) {
				return 1 === count( $owners ) ? $owners[0] : '';
			}
		}
		return '';
	}

	/**
	 * The plugin that WordPress loads now. WordPress always writes WP_PLUGIN_DIR or WPMU_PLUGIN_DIR
	 * in front of the file. Other text is not from WordPress: wp-admin/plugins.php fills the same
	 * global from the request. It gives '' before the disk is touched, and the answer is
	 * always a name that exists on the disk.
	 *
	 * @param string $loading Path, or ''.
	 */
	private function from_loading( string $loading ): string {
		$path = wp_normalize_path( $loading );
		foreach ( array( $this->plugins_dir, $this->mu_dir ) as $dir ) {
			if ( '' !== $dir && self::is_inside( $path, rtrim( wp_normalize_path( $dir ), '/' ) ) ) {
				return (string) $this->owner( $path );
			}
		}
		return '';
	}

	/**
	 * The different owners of callbacks. WordPress, PHP and our own plugin are no owners.
	 *
	 * @param array[] $callbacks Callbacks of one priority.
	 * @param bool    $preview   Whether CORE_REFUSERS count.
	 * @return string[] Plugins. UNNAMED stands for an owner without a name.
	 */
	private function owners( array $callbacks, bool $preview ): array {
		$owners = array();
		foreach ( $callbacks as $callback ) {
			$function = $callback['function'] ?? null;
			if ( $preview && in_array( $function, self::CORE_REFUSERS, true ) ) {
				$owners[] = self::UNNAMED;
				continue;
			}
			foreach ( self::files( $function ) as $file ) {
				$owners[] = $this->owner( $file );
			}
		}
		$owners = array_filter( $owners, 'is_string' ); // Null is no owner.
		return array_values( array_unique( $owners ) );
	}

	/**
	 * The files that a callback belongs to. For a method these are two: the file that declares
	 * the method and the file of the object's class. A class of one plugin can inherit a method
	 * from another plugin, and then either of them can be the reason: two owners, no name. When
	 * the method comes from WordPress, the plugin of the class is the only owner.
	 *
	 * @param mixed $callback Callback as add_filter() got it.
	 * @return string[] Paths. Empty for a function of PHP itself, '' for a callback that nobody can read.
	 */
	private static function files( $callback ): array {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			} elseif ( is_object( $callback ) && ! $callback instanceof \Closure ) {
				$callback = array( $callback, '__invoke' );
			} elseif ( is_array( $callback ) && $callback[0] instanceof \Closure ) {
				$callback = $callback[0];
			}

			if ( is_array( $callback ) ) {
				list( $owner, $method ) = $callback;
				// Reflection would start an autoloader for a class that is not loaded.
				if ( ! is_object( $owner ) && ! class_exists( $owner, false ) ) {
					return array( '' );
				}
				$code = new \ReflectionMethod( $owner, $method );
			} else {
				$code  = new \ReflectionFunction( $callback );
				$owner = $code->getClosureThis();
			}

			$files = array( $code->getFileName() );
			if ( null !== $owner ) {
				$files[] = ( new \ReflectionClass( $owner ) )->getFileName();
			}
			return array_filter( $files, 'is_string' ); // False is code of PHP itself.
		} catch ( \Throwable $e ) {
			return array( '' );
		}
	}

	/**
	 * The owner of a file.
	 *
	 * @param string $file Path.
	 * @return string|null Plugin, UNNAMED, or null for WordPress and our own plugin.
	 */
	private function owner( string $file ): ?string {
		$real = is_file( $file ) ? self::real_path( $file ) : ''; // Code from eval() has no file.
		if ( '' === $real ) {
			return self::UNNAMED;
		}
		foreach ( array( dirname( __DIR__, 2 ), ABSPATH . 'wp-includes', ABSPATH . 'wp-admin' ) as $dir ) {
			if ( self::is_inside( $real, self::real_path( $dir ) ) ) {
				return null;
			}
		}
		$names = array();
		foreach ( $this->entries() as list( $path, $name ) ) {
			if ( $real === $path || self::is_inside( $real, $path ) ) {
				$names[] = $name;
			}
		}
		// Two symbolic links can lead to one folder. Then nobody can say which name is right.
		return 1 === count( array_unique( $names ) ) ? $names[0] : self::UNNAMED;
	}

	/**
	 * The entries of the plugin folder and the must-use folder. PHP reports the real path of a
	 * file, so the real path of each entry finds a plugin behind a symbolic link too.
	 *
	 * @return array[] Real path and owner.
	 */
	private function entries(): array {
		if ( null === $this->entries ) {
			$this->entries = array();
			foreach ( self::names_in( $this->plugins_dir ) as $name ) {
				$this->entries[] = array( self::real_path( $this->plugins_dir . '/' . $name ), $name );
			}
			foreach ( self::names_in( $this->mu_dir ) as $name ) {
				$this->entries[] = array( self::real_path( $this->mu_dir . '/' . $name ), $this->plugin_of_mu_file( $name ) );
			}
		}
		return $this->entries;
	}

	/**
	 * The plugin of a must-use file. A paid edition can use the same file with another plugin
	 * folder, so the name counts only when the folder exists.
	 *
	 * @param string $name File name.
	 * @return string Plugin folder, or UNNAMED.
	 */
	private function plugin_of_mu_file( string $name ): string {
		$plugin = self::MU_FILES[ $name ] ?? self::UNNAMED;
		return self::UNNAMED !== $plugin && is_dir( $this->plugins_dir . '/' . $plugin ) ? $plugin : self::UNNAMED;
	}

	/**
	 * The names in a folder.
	 *
	 * @param string $dir Folder.
	 * @return string[] Empty when the folder is missing or cannot be read.
	 */
	private static function names_in( string $dir ): array {
		$names = is_dir( $dir ) ? scandir( $dir ) : false;
		return false === $names ? array() : array_diff( $names, array( '.', '..' ) );
	}

	/**
	 * The real path with slashes only, or '' when it does not exist.
	 *
	 * @param string $path Path.
	 */
	private static function real_path( string $path ): string {
		$real = realpath( $path );
		return false === $real ? '' : wp_normalize_path( $real );
	}

	/**
	 * Whether a path is inside a folder.
	 *
	 * @param string $path Path.
	 * @param string $dir  Folder without a slash at the end. '' holds nothing.
	 */
	private static function is_inside( string $path, string $dir ): bool {
		return '' !== $dir && 0 === strpos( $path, $dir . '/' );
	}
}
