<?php
/**
 * The names of plugins, as the owner knows them.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

use GenReady\Support\Text;

defined( 'ABSPATH' ) || exit;

/**
 * The counts and the early firewalls know the folder of a plugin. The owner knows its name. The
 * plugin files are read once, at the first question, so a screen without a plugin to name reads none.
 */
class PluginNames {
	/** Longest name. */
	const LENGTH = 100;

	/**
	 * Folder (or file of a plugin without a folder) => name. Null until the first question.
	 *
	 * @var string[]|null
	 */
	private $names = null;

	/**
	 * The name of a plugin as plain text. The view escapes it.
	 *
	 * @param string $slug Plugin folder, or the file name of a plugin without a folder.
	 * @return string The slug itself for a plugin that is deleted, unknown or a must-use file. '' for ''.
	 */
	public function name( string $slug ): string {
		if ( '' === $slug ) {
			return '';
		}
		if ( null === $this->names ) {
			try {
				$this->names = self::read();
			} catch ( \Throwable $e ) {
				$this->names = array(); // The folder name is a good answer too.
			}
		}
		return $this->names[ $slug ] ?? $slug;
	}

	/**
	 * The names of the installed plugins. A folder can hold more than one plugin file: the active
	 * one gives the name, else the first one.
	 *
	 * @return string[]
	 */
	private static function read(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			$file = ABSPATH . 'wp-admin/includes/plugin.php';
			if ( ! is_readable( $file ) ) {
				return array();
			}
			require_once $file;
		}
		$active = (array) get_option( 'active_plugins', array() );
		$names  = array();
		$chosen = array();
		foreach ( get_plugins() as $file => $plugin ) {
			$slug = explode( '/', (string) $file, 2 )[0];
			$name = Text::clean( (string) ( $plugin['Name'] ?? '' ), self::LENGTH );
			$is   = in_array( $file, $active, true );
			if ( '' === $name || ( isset( $names[ $slug ] ) && ( $chosen[ $slug ] || ! $is ) ) ) {
				continue;
			}
			$names[ $slug ]  = $name;
			$chosen[ $slug ] = $is;
		}
		return $names;
	}
}
