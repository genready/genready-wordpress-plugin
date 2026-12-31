<?php
/**
 * Turns the check "Which AI bots does my site refuse?" on and off.
 *
 * @package GenReady
 */

namespace GenReady\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * The check is off until an administrator turns it on. It has four parts: the table of the
 * counts, one option, one weekly event and the must-use file. Without the file the recorder
 * starts from genready.php ("late"), and can miss refusals by plugins that load earlier.
 *
 * The planned event carries the version of the plugin that planned it. So one look at the planned
 * events (WordPress has them in memory) tells maintain() that nothing changed since the last
 * repair, and an update of the plugin causes one repair.
 */
class Check {
	/** '1' while the check is on. It does not exist while the check is off. Autoloaded: both starts read only that list. */
	const OPTION = 'genready_bots_on';
	/** The refusals that the owner wants. Not autoloaded. */
	const PURPOSE = 'genready_bots_on_purpose';
	const EVENT   = 'genready_bot_lists_weekly';

	/**
	 * The must-use file.
	 *
	 * @var EarlyFile
	 */
	private $file;
	/**
	 * Table of the counts.
	 *
	 * @var VisitStore
	 */
	private $store;
	/**
	 * Address lists.
	 *
	 * @var Lists
	 */
	private $lists;

	/**
	 * Set the parts. Nothing is read here.
	 *
	 * @param EarlyFile  $file  The must-use file.
	 * @param VisitStore $store Table of the counts.
	 * @param Lists      $lists Address lists.
	 */
	public function __construct( EarlyFile $file, VisitStore $store, Lists $lists ) {
		$this->file  = $file;
		$this->store = $store;
		$this->lists = $lists;
	}

	/**
	 * The check of this site.
	 */
	public static function create(): Check {
		return new self( EarlyFile::create(), new VisitStore(), new Lists() );
	}

	/**
	 * Whether this site can use the check. All sites of a network share the must-use folder, and
	 * one site must not turn it on for the others.
	 */
	public static function available(): bool {
		return ! is_multisite();
	}

	/**
	 * Whether the owner turned the check on.
	 */
	public function is_on(): bool {
		return '1' === get_option( self::OPTION );
	}

	/**
	 * How the recorder starts on the next visit.
	 *
	 * @return string 'early' (before the other plugins) or 'late' (with them).
	 */
	public function mode(): string {
		return 'current' === $this->file->state() ? 'early' : 'late';
	}

	/**
	 * Why a check that is on does not count. Only for the screen: it makes a query.
	 *
	 * @return string '' when all is right or the check is off, 'no_table', or 'not_started' when the
	 *                option is not in the autoloaded ones, where both starts of the recorder look.
	 */
	public function problem(): string {
		if ( ! self::available() || ! $this->is_on() ) {
			return '';
		}
		if ( ! $this->store->exists() ) {
			return 'no_table';
		}
		return self::is_autoloaded() ? '' : 'not_started';
	}

	/**
	 * Turn the check on. The table comes first: without it nothing else is made, and a check that
	 * was on is turned off, because it cannot count.
	 *
	 * @return array array( 'ok' => true ) or array( 'error' => string ).
	 */
	public function turn_on(): array {
		if ( ! self::available() ) {
			return array( 'error' => __( 'This check does not work on a multisite network yet.', 'genready' ) );
		}
		if ( ! $this->store->install() ) {
			$this->turn_off();
			return array( 'error' => __( 'GenReady could not create its table in your database, so the check is not on. The usual reason is a database user without the right to create tables. Ask your host to allow it, then try again.', 'genready' ) );
		}
		// The answer of update_option() is false too when the value was there before.
		update_option( self::OPTION, '1', true );
		if ( ! $this->is_on() ) {
			$this->turn_off();
			return array( 'error' => __( 'WordPress could not save the setting, so the check is not on. Try again. If that does not help, ask your host to check the database.', 'genready' ) );
		}
		$this->autoload();
		$this->file->write(); // Without the file the check works too, in late mode.
		$this->plan_event();
		return array( 'ok' => true );
	}

	/**
	 * Turn the check off and delete the counts. The choices of the owner and the lists stay.
	 * The option goes first, so that no other request brings the rest back. When it cannot be
	 * deleted, the check is still on, so the counts stay. When it is gone from the table, an object cache can still
	 * hold an old list with it. delete_option() leaves that list alone when it finds no row, so we clear it.
	 */
	public function turn_off(): void {
		delete_option( self::OPTION );
		$this->deactivate();
		if ( '' === $this->stored_option() ) {
			wp_cache_delete( 'alloptions', 'options' );
			$this->store->drop();
		}
	}

	/**
	 * The plugin was activated: bring the file and the event back when the check was on.
	 */
	public function activate(): void {
		if ( self::available() && $this->is_on() ) {
			$this->repair();
		}
	}

	/**
	 * The plugin was deactivated: the file and the event go, the counts and the option stay.
	 */
	public function deactivate(): void {
		$this->file->remove();
		wp_unschedule_hook( self::EVENT );
	}

	/**
	 * Runs on admin_init. An update of the plugin does not run the activation hook, so this
	 * repairs the table, the file and the event after one. See the comment of the class: when the
	 * event of this version is planned, it reads no file and makes no query.
	 *
	 * It does not look for the file. An owner who deleted it by hand does not get it back on the
	 * next page: only the weekly event, an update or an activation writes it again.
	 *
	 * admin_init also runs in admin-ajax.php and admin-post.php, and a visitor without a login can open both. So
	 * only a page that an administrator opens does the work. On a site without one, the weekly event does it.
	 */
	public function maintain(): void {
		if ( wp_doing_ajax() || ! self::available() || ! $this->is_on() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! self::is_autoloaded() ) {
			$this->autoload();
		}
		if ( ! $this->is_planned() ) {
			$this->repair();
		}
	}

	/**
	 * Runs on the weekly event: repair what is missing and download the newest address lists.
	 * A failed download is no error, the lists that exist stay.
	 *
	 * A process of wp-cron can run for minutes with the options that it read at its start. So this
	 * reads the option from the table, before and after the repair. When the owner turned the check
	 * off meanwhile, everything goes again. When the database does not answer, nothing changes.
	 * The download can take seconds, so it reads the option once more before it writes. The removal of
	 * the plugin deletes the option first (see Uninstaller), so no list is left behind.
	 */
	public function run_weekly(): void {
		if ( ! self::available() ) {
			return;
		}
		$can_count = '1' === $this->stored_option() && $this->repair();
		$stored    = $this->stored_option();
		if ( '' === $stored ) {
			$this->deactivate();
			$this->store->drop();
		} elseif ( $can_count && '1' === $stored ) {
			$this->lists->refresh(
				function (): bool {
					return '1' === $this->stored_option();
				}
			);
		}
	}

	/**
	 * Make the table, the option, the file and the event right. Each part that is right stays as it
	 * is. The event is planned without a table too: the next try is then next week, and not on
	 * each admin page.
	 *
	 * @return bool False when the table is missing, so nothing can be counted.
	 */
	private function repair(): bool {
		$has_table = $this->store->install();
		$this->autoload();
		$this->file->write();
		$this->plan_event();
		return $has_table;
	}

	/**
	 * Put the option back into the autoloaded ones. A plugin that cleans options can take it out,
	 * and update_option() does not change that when the value is the same.
	 */
	private function autoload(): void {
		wp_set_option_autoload( self::OPTION, true );
		if ( '1' !== ( wp_load_alloptions( true )[ self::OPTION ] ?? '' ) ) {
			wp_cache_delete( 'alloptions', 'options' ); // The table is right, but the object cache holds an old list.
		}
	}

	/**
	 * The option as the table holds it now, not as this process has it in memory.
	 *
	 * @return string|null '' when it does not exist. Null when the database gives an error.
	 */
	private function stored_option(): ?string {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the answer must be fresh.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		$wpdb->suppress_errors( $suppressed );
		return '' === $wpdb->last_error ? (string) $value : null;
	}

	/**
	 * Plan the weekly event of this version, the first run now. An event of an older version goes.
	 */
	private function plan_event(): void {
		if ( $this->is_planned() ) {
			return;
		}
		wp_unschedule_hook( self::EVENT );
		wp_schedule_event( time(), 'weekly', self::EVENT, array( GENREADY_VERSION ) );
	}

	/**
	 * Whether the option is in the list of autoloaded options. The list is in memory: no query.
	 */
	private static function is_autoloaded(): bool {
		return '1' === ( wp_load_alloptions()[ self::OPTION ] ?? '' );
	}

	/**
	 * Whether the weekly event of this version of the plugin is planned.
	 */
	private function is_planned(): bool {
		return false !== wp_next_scheduled( self::EVENT, array( GENREADY_VERSION ) );
	}
}
