<?php
// A plugin with each kind of callback. CulpritTest copies it to a temp folder and loads it there.
function culprit_alpha_check() {}

class Culprit_Alpha {
	public function check() {}
	public static function check_static() {}
	public function __invoke() {}
	public function closure() {
		return function () {};
	}
}

/** Has no method of its own: check_core() comes from WordPress. */
class Culprit_Alpha_Core_Child extends Culprit_Core {}

class Culprit_Alpha_Magic {
	public function __call( $name, $arguments ) {}
}

function culprit_alpha_closure() {
	return function () {};
}

eval( 'function culprit_alpha_eval() {}' );

require __DIR__ . '/lib/library.php';
