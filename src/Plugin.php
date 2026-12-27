<?php
/**
 * Plugin entry point.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// REST requests are not admin requests; the routes are only built when REST boots (SPEC §10).
		Api::register();
		Lifecycle::register();

		// Admin screens only: nothing of ours is hooked on the front end (SPEC §10).
		if ( is_admin() ) {
			Lifecycle::register_admin();
			Admin\Links::register();
			Admin\ReplaceScreen::register();
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfreplace_loaded' );
	}
}
