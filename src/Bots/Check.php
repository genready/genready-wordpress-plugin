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
	/** '1' while the check is on. It does not exist while the check is off. Autoloaded. */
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
	 * Turn the check on. The table comes first: without it nothing else is made.
	 *
	 * @return array array( 'ok' => true ) or array( 'error' => string ).
	 */
	public function turn_on(): array {
		if ( ! self::available() ) {
			return array( 'error' => __( 'This check does not work on a multisite network yet.', 'genready' ) );
		}
		if ( ! $this->store->install() ) {
			return array( 'error' => __( 'GenReady could not create its table in your database, so the check is not on. Often the database user has no right to create tables. Ask your host to allow this, then try again.', 'genready' ) );
		}
		// The answer of update_option() is false too when the value was there before.
		update_option( self::OPTION, '1', true );
		if ( ! $this->is_on() ) {
			$this->turn_off();
			return array( 'error' => __( 'WordPress could not save the setting, so the check is not on. Try again. If it fails again, ask your host to check the database.', 'genready' ) );
		}
		$this->file->write(); // Without the file the check works too, in late mode.
		$this->plan_event();
		return array( 'ok' => true );
	}

	/**
	 * Turn the check off and delete the counts. The choices of the owner and the lists stay.
	 * The option goes first, so that no other request brings the rest back.
	 */
	public function turn_off(): void {
		delete_option( self::OPTION );
		$this->deactivate();
		$this->store->drop();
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
	 */
	public function maintain(): void {
		// admin-ajax.php runs admin_init for every visitor. A page of the admin area does the work.
		if ( wp_doing_ajax() || ! self::available() || ! $this->is_on() || $this->is_planned() ) {
			return;
		}
		$this->repair();
	}

	/**
	 * Runs on the weekly event: repair what is missing and download the newest address lists.
	 * A failed download is no error, the lists that exist stay.
	 */
	public function run_weekly(): void {
		if ( ! self::available() || ! $this->is_on() ) {
			return;
		}
		$this->repair();
		$this->lists->refresh();
	}

	/**
	 * Make the table, the file and the event right. Each part that is right stays as it is.
	 */
	private function repair(): void {
		$this->store->install();
		$this->file->write();
		$this->plan_event();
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
	 * Whether the weekly event of this version of the plugin is planned.
	 */
	private function is_planned(): bool {
		return false !== wp_next_scheduled( self::EVENT, array( GENREADY_VERSION ) );
	}
}
