<?php
if ( ! class_exists( 'WP_Hook', false ) ) {
	/** The two parts of WP_Hook that a reader needs: the callbacks and the priority that runs now. */
	class WP_Hook {
		/** @var array Priority => list of array( 'function' => callable ). */
		public $callbacks;
		/** @var int|false */
		private $running;

		/**
		 * @param array     $callbacks Priority => list of callables.
		 * @param int|false $running   Priority that runs now.
		 */
		public function __construct( array $callbacks, $running ) {
			$this->running   = $running;
			$this->callbacks = array_map(
				function ( $functions ) {
					return array_map(
						function ( $callback ) {
							return array( 'function' => $callback, 'accepted_args' => 1 );
						},
						$functions
					);
				},
				$callbacks
			);
		}

		public function current_priority() {
			return $this->running;
		}
	}
}
