<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFREPLACE_VERSION' ) );
		$this->assertTrue( defined( 'PERFREPLACE_FILE' ) );
		$this->assertTrue( defined( 'PERFREPLACE_DIR' ) );
		$this->assertFileExists( PERFREPLACE_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFREPLACE_FILE, false, false );
		$this->assertSame( $data['Version'], PERFREPLACE_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFREPLACE_VERSION . "\n", (string) file_get_contents( PERFREPLACE_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfreplace_loaded' ) );
	}

	public function test_declares_woocommerce_hpos_and_blocks_compatibility() {
		if ( ! class_exists( 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil', false ) ) {
			require_once __DIR__ . '/FeaturesUtilStub.php';
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::$calls = array();

		do_action( 'before_woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook name.

		$calls = \Automattic\WooCommerce\Utilities\FeaturesUtil::$calls;
		$this->assertContains( array( 'custom_order_tables', PERFREPLACE_FILE, true ), $calls );
		$this->assertContains( array( 'cart_checkout_blocks', PERFREPLACE_FILE, true ), $calls );
	}

	/**
	 * Without WooCommerce the action must do nothing, not fail. A fresh process, so no stub is loaded.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_woocommerce_init_without_woocommerce_is_harmless() {
		$this->assertFalse( class_exists( 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil', false ) );
		do_action( 'before_woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook name.
		$this->assertTrue( true );
	}
}
