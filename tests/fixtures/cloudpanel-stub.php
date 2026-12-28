<?php
/** Stand-in for the class in the prepended file of CloudPanel. A call of any method fails the test: the plugin reads variables only. */
class ClpVarnish {
	public function __call( $name, $args ) {
		throw new \LogicException( 'Called: ' . $name );
	}
}
