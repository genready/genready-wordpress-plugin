<?php
/**
 * The rules in .htaccess, for the screen.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * Looks at each .htaccess file of the site and says whether the look was complete. "No rule found"
 * is true only when the file was read.
 */
final class RuleList {
	/**
	 * Reads and tests the files.
	 *
	 * @var ServerRules
	 */
	private $rules;
	/**
	 * Folder of WordPress.
	 *
	 * @var string
	 */
	private $abspath;
	/**
	 * Text of SERVER_SOFTWARE.
	 *
	 * @var string
	 */
	private $software;

	/**
	 * Set the parts. Nothing is read here.
	 *
	 * @param ServerRules $rules    Reads and tests the files.
	 * @param string      $abspath  Folder of WordPress.
	 * @param string      $software Text of SERVER_SOFTWARE.
	 */
	public function __construct( ServerRules $rules, string $abspath, string $software ) {
		$this->rules    = $rules;
		$this->abspath  = $abspath;
		$this->software = $software;
	}

	/**
	 * The rules of all files.
	 *
	 * @return array rules (ServerRules::find() with labels, warn (false when only training bots match) and
	 *               file (a short name)), rules_readable (false when the server does not read .htaccess, then
	 *               there are no rules) and rules_incomplete (a rule can be missing).
	 */
	public function data(): array {
		$readable   = $this->rules->readable_by_server( $this->software );
		$rules      = array();
		$incomplete = false;
		if ( $readable ) {
			$own   = rtrim( $this->abspath, '/\\' ) . '/.htaccess';
			$files = $this->rules->files();

			// files() leaves out a file that we may not read, and the file of a folder above the site.
			$incomplete = $this->rules->is_in_folder() || ( is_file( $own ) && ! is_readable( $own ) );
			foreach ( $files as $file ) {
				$text  = $this->rules->read( $file );
				$found = $this->rules->find( $text );

				// read() gives '' for a file that is too big, as for an empty one.
				$incomplete = $incomplete || $this->rules->incomplete() || ( '' === $text && filesize( $file ) > 0 );
				foreach ( $found as $rule ) {
					$rule['labels'] = Labels::of( $rule['bots'] );
					$rule['warn']   = ! Labels::only_training( $rule['bots'] );
					$rule['file']   = self::short_name( $file, $files );
					$rules[]        = $rule;
				}
			}
		}
		return array(
			'rules'            => $rules,
			'rules_readable'   => $readable,
			'rules_incomplete' => $incomplete,
		);
	}

	/**
	 * The name of a file that is safe to show: its path below the highest folder of the files. So the
	 * file in the root of the site is '.htaccess', and the one of WordPress can be 'wp/.htaccess'.
	 *
	 * @param string   $file  Path.
	 * @param string[] $files All files. The folder of one is above the other.
	 */
	private static function short_name( string $file, array $files ): string {
		$root = min( array_map( 'strlen', array_map( 'dirname', $files ) ) );
		return ltrim( str_replace( '\\', '/', substr( $file, $root ) ), '/' );
	}
}
