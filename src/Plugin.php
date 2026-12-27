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
		// WooCommerce fires this on every request, so it is not limited to admin (SPEC §11).
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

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

	/**
	 * Declares HPOS and block checkout compatible. Orders are not read, so this is a declaration only (SPEC §11).
	 */
	public static function declare_woocommerce_compatibility(): void {
		// Named by string so this file loads, and PHPStan stays quiet, without WooCommerce installed.
		$features = '\Automattic\WooCommerce\Utilities\FeaturesUtil';
		if ( ! class_exists( $features ) ) {
			return;
		}
		$features::declare_compatibility( 'custom_order_tables', PERFREPLACE_FILE, true );
		$features::declare_compatibility( 'cart_checkout_blocks', PERFREPLACE_FILE, true );
	}
}
