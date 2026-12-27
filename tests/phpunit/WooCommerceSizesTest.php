<?php
/**
 * Old WooCommerce size addresses after a product image changes shape (SPEC F3, §11, §15 item 3).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Swapper;
use Performant\MediaReplace\Sizes\OldNames;

require_once __DIR__ . '/SwapperTestCase.php';

/**
 * Covers Sizes\OldNames with WooCommerce's image sizes.
 */
class WooCommerceSizesTest extends SwapperTestCase {

	private const WOO_SIZES = array( 'woocommerce_thumbnail', 'woocommerce_single', 'woocommerce_gallery_thumbnail' );

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wc_get_product' ) || ! class_exists( 'WC_Product_Simple' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded (bin/dev up with WOOCOMMERCE=on).' );
		}
	}

	public function test_square_product_image_replaced_by_a_portrait_keeps_every_old_size_address(): void {
		add_filter( 'big_image_size_threshold', '__return_false' );
		$registered = wp_get_registered_image_subsizes();
		foreach ( self::WOO_SIZES as $name ) {
			$this->assertArrayHasKey( $name, $registered, "WooCommerce registers {$name}" );
		}

		$id      = $this->attachment( 1200, 1200 );
		$product = new \WC_Product_Simple();
		$product->set_name( 'Square product' );
		$product->set_image_id( $id );
		$product_id = $product->save();

		$old    = wp_get_attachment_metadata( $id );
		$url    = wp_get_attachment_url( $id );
		$dir    = dirname( $old['file'] );
		$hashes = array();
		foreach ( $old['sizes'] as $size ) {
			$hashes[ $size['file'] ] = md5_file( $this->path( $dir . '/' . $size['file'] ) );
		}
		foreach ( self::WOO_SIZES as $name ) {
			$this->assertArrayHasKey( $name, $old['sizes'], "the old metadata lists {$name}" );
		}

		$result = Swapper::replace( $id, $this->staged( 800, 1200 ), false );
		$this->assertIsArray( $result );

		$new      = wp_get_attachment_metadata( $id );
		$reused   = array_column( $new['sizes'], 'file' );
		$recorded = get_post_meta( $id, OldNames::META_KEY, true );
		$recorded = is_array( $recorded ) ? $recorded : array();
		$this->assertSame( 800, $new['width'] );
		$this->assertSame( 1200, $new['height'] );

		foreach ( $old['sizes'] as $name => $size ) {
			$relative = $dir . '/' . $size['file'];
			$file     = $this->path( $relative );
			$this->assertFileExists( $file, "old {$name} address" );
			$this->assertSame( array( (int) $size['width'], (int) $size['height'] ), array_slice( getimagesize( $file ), 0, 2 ), "old {$name} dimensions" );
			$this->assertNotSame( $hashes[ $size['file'] ], md5_file( $file ), "old {$name} shows the new picture" );
			if ( ! in_array( $size['file'], $reused, true ) ) {
				$this->assertContains( $relative, $recorded, "old {$name} is recorded as ours" );
			}
		}

		$this->assertNotEmpty( $recorded, 'the old names the new image does not reuse are written' );
		$this->assertSame( $id, (int) wc_get_product( $product_id )->get_image_id() );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
	}
}
