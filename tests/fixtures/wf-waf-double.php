<?php
// phpcs:ignoreFile -- A stand-in for a class of another plugin, with its global name.

/**
 * The firewall object of Wordfence, as far as GenReady reads it. A test sets the static
 * values. The class cannot be removed once it is defined, so a test that needs the
 * missing class runs in its own process.
 */
class wfWAF {
	/** @var mixed What getInstance() returns: an object, or null (no firewall started). */
	public static $instance = null;
	/** @var mixed What isInLearningMode() returns. */
	public static $mode = false;
	/** @var bool Does isInLearningMode() throw. */
	public static $throws = false;

	public static function getInstance() {
		return self::$instance;
	}

	public function isInLearningMode() {
		if ( self::$throws ) {
			throw new \RuntimeException( 'storage broken' );
		}
		return self::$mode;
	}
}
