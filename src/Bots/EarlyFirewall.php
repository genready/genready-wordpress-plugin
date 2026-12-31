<?php
/**
 * Firewalls and other tools that run before WordPress.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Every PHP file that was loaded before wp-settings.php ran before WordPress. This finds
 * auto_prepend_file and an include in wp-config.php in the same way, and it needs no read
 * of .user.ini. The recorder cannot see a refusal of such a file.
 *
 * The files after wp-settings.php start are never looked at. This is where WordPress loads
 * advanced-cache.php, db.php, object-cache.php, sunrise.php, the must-use plugins and the
 * plugins, so none of them can show up here. A plugin in the must-use folder and our own
 * files are no early firewall for the same reason.
 *
 * Files that belong to a normal start are left out: the files of WordPress (also when it is
 * in a folder of its own, or in a project of Composer such as Bedrock), wp-config.php and
 * wp-config-*.php, and Composer itself (vendor/ and config/ of a project that has vendor/autoload.php
 * in the list). A known firewall file and a file of a plugin folder are checked first: a
 * rule to leave a file out never hides them.
 *
 * Two gaps are accepted. An unknown tool that lives inside vendor/ or config/ of a Composer
 * project, or one that is named wp-config-*.php, gives no note: a note for every file of
 * Composer or of a configuration would be false on most sites. A known firewall is still found
 * there.
 *
 * The result holds no path. For an unknown tool it holds the last folder and the file name, because
 * a file name alone helps neither the owner nor the host. A folder that can be the name of a user is
 * left out (see shown()).
 */
class EarlyFirewall {
	/** File name => plugin folder. The file can be in any folder: the name is specific. */
	const LOADERS = array(
		'wordfence-waf.php'  => 'wordfence',
		'aios-bootstrap.php' => 'all-in-one-wp-security-and-firewall',
		'secnin-waf.php'     => 'security-ninja',
		'malcare-waf.php'    => 'malcare-security',
	);

	/** Last two parts of the path => plugin folder. */
	const NESTED_LOADERS = array(
		'jetpack-waf/bootstrap.php' => 'jetpack',
		'nfwlog/ninjafirewall.php'  => 'ninjafirewall',
	);

	/**
	 * End of a folder => plugin folder. The plugin writes its own files there: the early firewall of Wordfence includes
	 * wflogs/rules.php. All In One Security only reads its settings as text, but the folder is its own too.
	 */
	const DATA_FOLDERS = array(
		'/wflogs'              => 'wordfence',
		'/aios/firewall-rules' => 'all-in-one-wp-security-and-firewall',
	);

	/** Plugin folders that we know. A file of such a folder names the plugin. */
	const FOLDERS = array(
		'wordfence',
		'all-in-one-wp-security-and-firewall',
		'ninjafirewall',
		'jetpack',
		'jetpack-protect',
		'security-ninja',
		'patchstack',
		'malcare-security',
		'really-simple-ssl',
	);

	/** Jetpack and Jetpack Protect load the same file. The plugin folder whose files were loaded gives the name. */
	const JETPACK = array( 'jetpack', 'jetpack-protect' );

	/** Files of WordPress in the WordPress folder. */
	const WORDPRESS_FILES = array( 'index.php', 'wp-blog-header.php', 'wp-load.php', 'wp-login.php' );

	/** Files that WordPress starts with, when it is in a folder of its own: they are in the folder above. */
	const FILES_ABOVE = array( 'index.php', 'wp-blog-header.php', 'wp-load.php' );

	/** The configuration of WordPress: wp-config.php, and wp-config-local.php of a site with several. */
	const CONFIG = '/^wp-config(?:-[A-Za-z0-9._-]+)?\.php$/D';

	/**
	 * Last two parts of the path of a file that runs before WordPress and refuses nobody. The hosting panel CloudPanel
	 * puts this one before each site (auto_prepend_file). It only sets the headers for the Varnish cache of the panel,
	 * see Caches::detected().
	 */
	const HARMLESS = array( '.varnish-cache/controller.php' );

	/** Folders that hold the home folders of users. Their children are names of users. */
	const HOMES = '/^(?:home\d*|users|vhosts)$/iD';

	/** How many folders above WordPress a Composer project can start (Bedrock: web/wp is two folders below). */
	const PROJECT_LEVELS = 3;

	/**
	 * The firewalls and tools that ran before WordPress.
	 *
	 * One line for each tool: the first file of a tool is shown. Files of a plugin folder
	 * belong to the plugin. Other files belong together when they are in the folder of an earlier
	 * file or below it (a tool with its own library). A file in a folder that many things share
	 * (the WordPress folder, wp-content, the plugin folder and the folders above them) stands
	 * alone, because its neighbours are no part of it.
	 *
	 * @param string[] $included    get_included_files().
	 * @param string   $abspath     ABSPATH.
	 * @param string   $plugins_dir The plugin folder (WP_PLUGIN_DIR).
	 * @return array[]|null array( 'slug' => string, 'file' => string ) each. An unknown tool has slug '', and its
	 *                      file is shown with the last folder.
	 *                      Null when wp-settings.php of the WordPress folder is not in the list: then we
	 *                      cannot tell which files came before it.
	 */
	public function find( array $included, string $abspath, string $plugins_dir ): ?array {
		$where   = $this->places( $abspath, $plugins_dir );
		$tools   = array();
		$roots   = array();
		$jetpack = array();
		$items   = $this->before_settings( $included, $where['root'] );
		if ( null === $items ) {
			return null;
		}
		$where = $this->with_projects( $where, array_column( $items, 0 ) );
		foreach ( $items as $item ) {
			list( $path, $file ) = $item;
			if ( $this->is_own( $path, $where ) ) {
				continue;
			}
			$slug = $this->known( $path, $where );
			if ( null === $slug ) {
				if ( ! $this->is_ignored( $path, $where ) ) {
					$this->add_unknown( $tools, $roots, $path, self::shown( $item[2], $file, $where['root'] ), $where );
				}
				continue;
			}
			$folder = self::plugin_folder( $path, $where );
			if ( in_array( $folder, self::JETPACK, true ) ) {
				$jetpack[ $folder ] = true;
			}
			$key = in_array( $slug, self::JETPACK, true ) ? 'jetpack' : $slug;
			if ( ! isset( $tools[ $key ] ) ) {
				$tools[ $key ] = array(
					'slug' => $slug,
					'file' => $file,
				);
			}
		}
		if ( isset( $tools['jetpack'] ) ) {
			$tools['jetpack']['slug'] = 1 === count( $jetpack ) ? (string) key( $jetpack ) : 'jetpack';
		}
		return array_values( $tools );
	}

	/**
	 * The files that came before wp-settings.php, as normalised path, file name and last folder.
	 *
	 * @param array    $included Files.
	 * @param string[] $roots    The spellings of the WordPress folder.
	 * @return array[]|null Null when wp-settings.php is not in the list.
	 */
	private function before_settings( array $included, array $roots ): ?array {
		$items = array();
		foreach ( $included as $file ) {
			if ( ! is_string( $file ) ) {
				continue;
			}
			$path = self::normal( $file );
			if ( 'wp-settings.php' === self::relative( $path, $roots ) ) {
				return $items;
			}
			$file    = str_replace( '\\', '/', $file );
			$items[] = array( $path, basename( $file ), dirname( $file ) );
		}
		return null;
	}

	/**
	 * Whether a file is one of our own plugin.
	 *
	 * @param string $path  Normalised path.
	 * @param array  $where The folders.
	 */
	private function is_own( string $path, array $where ): bool {
		return null !== self::relative( $path, $where['own'] );
	}

	/**
	 * Whether a file belongs to a normal start: a file of WordPress, wp-config*.php, Composer, or
	 * a file that only sets headers and refuses nobody (Really Simple Security, HARMLESS). A file in
	 * a plugin folder is never left out.
	 *
	 * @param string $path  Normalised path.
	 * @param array  $where The folders (with the projects of Composer).
	 */
	private function is_ignored( string $path, array $where ): bool {
		if ( null !== self::plugin_folder( $path, $where ) ) {
			return false;
		}
		if ( 'advanced-headers.php' === self::relative( $path, $where['content'] ) ) {
			return true;
		}
		if ( in_array( self::last_two( $path ), self::HARMLESS, true ) ) {
			return true;
		}
		$rel = self::relative( $path, $where['root'] );
		if ( null !== $rel && ( in_array( $rel, self::WORDPRESS_FILES, true ) || 0 === strpos( $rel, 'wp-admin/' ) || 0 === strpos( $rel, 'wp-includes/' ) ) ) {
			return true;
		}
		$above = self::relative( $path, $where['above'] );
		if ( null === $rel && null !== $above && false === strpos( $above, '/' ) && in_array( $above, self::FILES_ABOVE, true ) ) {
			return true;
		}
		$name = basename( $path );
		if ( 1 === preg_match( self::CONFIG, $name ) && in_array( dirname( $path ), array_merge( $where['root'], $where['above'] ), true ) ) {
			return true;
		}
		return null !== self::relative( $path, $where['composer'] );
	}

	/**
	 * Add the folders of the Composer projects: a folder at most PROJECT_LEVELS above WordPress
	 * whose vendor/autoload.php is in the list. Its vendor/ and config/ are then Composer and
	 * the configuration of the project. The list is the proof, so a vendor/ or config/ folder
	 * without it is no exception.
	 *
	 * @param array    $where The folders.
	 * @param string[] $paths Normalised paths before wp-settings.php.
	 */
	private function with_projects( array $where, array $paths ): array {
		$where['composer'] = array();
		foreach ( $this->project_folders( $where['root'] ) as $project ) {
			if ( in_array( $project . '/vendor/autoload.php', $paths, true ) ) {
				$where['composer'][] = $project . '/vendor';
				$where['composer'][] = $project . '/config';
			}
		}
		return $where;
	}

	/**
	 * WordPress folder and the folders above it, up to PROJECT_LEVELS.
	 *
	 * @param string[] $roots Spellings of the WordPress folder.
	 * @return string[]
	 */
	private function project_folders( array $roots ): array {
		$all = array();
		foreach ( $roots as $folder ) {
			for ( $level = 0; $level <= self::PROJECT_LEVELS && '' !== $folder && '.' !== $folder; $level++ ) {
				$all[]  = $folder;
				$folder = dirname( $folder );
				if ( '/' === $folder || 1 === preg_match( '#^[a-z]:$#', $folder ) ) {
					break;
				}
			}
		}
		return array_values( array_unique( $all ) );
	}

	/**
	 * The plugin that a known file or folder names.
	 *
	 * @param string $path  Normalised path.
	 * @param array  $where The folders.
	 * @return string|null Plugin folder, or null.
	 */
	private function known( string $path, array $where ): ?string {
		$folder = self::plugin_folder( $path, $where );
		if ( null !== $folder && in_array( $folder, self::FOLDERS, true ) ) {
			return $folder;
		}
		if ( 'firewall.php' === self::relative( $path, $where['content'] ) ) {
			return 'really-simple-ssl';
		}
		foreach ( self::DATA_FOLDERS as $end => $slug ) {
			if ( substr( dirname( $path ), -strlen( $end ) ) === $end ) {
				return $slug;
			}
		}
		return self::NESTED_LOADERS[ self::last_two( $path ) ] ?? self::LOADERS[ basename( $path ) ] ?? null;
	}

	/**
	 * The last folder and the file name of a path.
	 *
	 * @param string $path Normalised path.
	 */
	private static function last_two( string $path ): string {
		return implode( '/', array_slice( explode( '/', $path ), -2 ) );
	}

	/**
	 * What the tab shows for a file that we do not know: the last folder and the file name. The file name stands
	 * alone when the folder is the WordPress folder, a home folder, or has the name of any folder on the way to
	 * WordPress. That name can be the name of a user.
	 *
	 * @param string   $folder Folder of the file, with / as the separator.
	 * @param string   $file   File name.
	 * @param string[] $roots  The spellings of the WordPress folder.
	 */
	private static function shown( string $folder, string $file, array $roots ): string {
		$name  = basename( $folder );
		$names = explode( '/', strtolower( implode( '/', $roots ) ) );
		if ( in_array( $name, array( '', '.', '..', 'root' ), true ) || false !== strpos( $name, ':' ) || in_array( strtolower( $name ), $names, true ) ) {
			return $file;
		}
		return 1 === preg_match( self::HOMES, basename( dirname( $folder ) ) ) ? $file : $name . '/' . $file;
	}

	/**
	 * The name of the plugin folder that holds a file.
	 *
	 * @param string $path  Normalised path.
	 * @param array  $where The folders.
	 * @return string|null Null for a file outside the plugin folder or directly in it.
	 */
	private static function plugin_folder( string $path, array $where ): ?string {
		$rel = self::relative( $path, $where['plugins'] );
		return null !== $rel && false !== strpos( $rel, '/' ) ? explode( '/', $rel, 2 )[0] : null;
	}

	/**
	 * Add a file that we do not know, unless it belongs to a tool that is there.
	 *
	 * @param array  $tools Tools by key (by reference).
	 * @param array  $roots Folders of the tools that we do not know (by reference).
	 * @param string $path  Normalised path.
	 * @param string $file  What the tab shows for the file.
	 * @param array  $where The folders.
	 */
	private function add_unknown( array &$tools, array &$roots, string $path, string $file, array $where ): void {
		$root = $this->root( $path, $where );
		foreach ( $roots as $known ) {
			if ( '' !== $root && ( $root === $known || 0 === strpos( $root . '/', $known . '/' ) ) ) {
				return;
			}
		}
		if ( '' !== $root ) {
			$roots[] = $root;
		}
		$tools[ '' === $root ? $path : 'dir:' . $root ] = array(
			'slug' => '',
			'file' => $file,
		);
	}

	/**
	 * The folder that a file shares with the files of its tool, or '' when the file stands alone.
	 *
	 * @param string $path  Normalised path.
	 * @param array  $where The folders.
	 */
	private function root( string $path, array $where ): string {
		$rel = self::relative( $path, $where['plugins'] );
		if ( null !== $rel && false !== strpos( $rel, '/' ) ) {
			return substr( $path, 0, strlen( $path ) - strlen( $rel ) ) . explode( '/', $rel, 2 )[0];
		}
		$folder = self::normal( dirname( $path ) );
		foreach ( $where['shared'] as $shared ) {
			if ( $folder === $shared || 0 === strpos( $shared . '/', $folder . '/' ) ) {
				return '';
			}
		}
		return $folder;
	}

	/**
	 * The folders that matter, in every spelling (as given, and with symbolic links resolved).
	 *
	 * @param string $abspath     ABSPATH.
	 * @param string $plugins_dir Plugin folder.
	 * @return array root, plugins, content, own, above (lists of normalised paths) and shared.
	 */
	private function places( string $abspath, string $plugins_dir ): array {
		$root    = self::spellings( $abspath );
		$plugins = self::spellings( $plugins_dir );
		$content = array_map( 'dirname', $plugins );
		$above   = array_map( 'dirname', $root );
		return array(
			'root'    => $root,
			'plugins' => $plugins,
			'content' => $content,
			'own'     => self::spellings( dirname( __DIR__, 2 ) ),
			'above'   => $above,
			'shared'  => array_values( array_unique( array_merge( $root, $above, $content, $plugins, array( '' ) ) ) ),
		);
	}

	/**
	 * The path as given and as the file system spells it.
	 *
	 * @param string $dir Folder.
	 * @return string[] Normalised, without double.
	 */
	private static function spellings( string $dir ): array {
		$list = array( self::normal( $dir ) );
		$real = '' === $dir ? false : realpath( $dir );
		if ( false !== $real ) {
			$list[] = self::normal( $real );
		}
		return array_values( array_unique( $list ) );
	}

	/**
	 * The path with / as the separator, without double or last separator. A Windows path
	 * (drive letter) is lower case, because Windows ignores the case.
	 *
	 * @param string $path Path.
	 */
	private static function normal( string $path ): string {
		$path = rtrim( (string) preg_replace( '#/+#', '/', str_replace( '\\', '/', $path ) ), '/' );
		return 1 === preg_match( '#^[A-Za-z]:/#', $path . '/' ) ? strtolower( $path ) : $path;
	}

	/**
	 * The part of a path below one of the folders.
	 *
	 * @param string   $path    Normalised path.
	 * @param string[] $folders Normalised folders.
	 * @return string|null Null when the path is in none of them.
	 */
	private static function relative( string $path, array $folders ): ?string {
		foreach ( $folders as $folder ) {
			if ( '' !== $folder && 0 === strpos( $path, $folder . '/' ) ) {
				return substr( $path, strlen( $folder ) + 1 );
			}
		}
		return null;
	}
}
