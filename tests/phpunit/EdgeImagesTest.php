<?php
/**
 * Image edge cases for replace and restore (SPEC §12).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Swapper;
use Performant\MediaReplace\Versions\Restorer;
use Performant\MediaReplace\Versions\Store;

require_once __DIR__ . '/SwapperTestCase.php';

/**
 * Odd images still replace cleanly, with the address unchanged.
 */
final class EdgeImagesTest extends SwapperTestCase {

	public function test_an_attachment_with_no_metadata_is_replaced(): void {
		$id = $this->attachment( 800, 600 );
		delete_post_meta( $id, '_wp_attachment_metadata' );
		$url     = wp_get_attachment_url( $id );
		$file    = get_attached_file( $id );
		$oldhash = md5_file( $file );

		$this->assertIsArray( Swapper::replace( $id, $this->staged( 1000, 750 ), false ) );

		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( $oldhash, md5_file( Store::folder_path( $id ) . '/' . basename( $file ) ) );
		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( 1000, $meta['width'] );
		$this->assertSame( 750, $meta['height'] );
	}

	public function test_a_one_pixel_image_is_replaced_by_one_pixel_and_by_a_large_image(): void {
		$id      = $this->attachment( 1, 1 );
		$url     = wp_get_attachment_url( $id );
		$file    = get_attached_file( $id );
		$oldhash = md5_file( $file );

		$this->assertIsArray( Swapper::replace( $id, $this->staged( 1, 1 ), false ) );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( $oldhash, md5_file( Store::folder_path( $id ) . '/' . basename( $file ) ) );
		$this->assertSame( 1, wp_get_attachment_metadata( $id )['width'] );

		$file    = get_attached_file( $id );
		$oldhash = md5_file( $file );
		$this->assertIsArray( Swapper::replace( $id, $this->staged( 1200, 800 ), true ) );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( $oldhash, md5_file( Store::folder_path( $id ) . '/' . basename( $file ) ) );
		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( 1200, $meta['width'] );
		$this->assertSame( 800, $meta['height'] );
	}

	/**
	 * Core scales from 1002 px, not 1001: it cannot resize by a single pixel.
	 */
	public function test_over_the_threshold_to_under_it_puts_the_new_image_at_the_scaled_address(): void {
		add_filter( 'big_image_size_threshold', static fn() => 1000 );
		$id     = $this->attachment( 1002, 700 );
		$scaled = get_attached_file( $id );
		$this->assertStringContainsString( '-scaled', $scaled );
		$url     = wp_get_attachment_url( $id );
		$oldhash = md5_file( $scaled );

		$this->assertIsArray( Swapper::replace( $id, $this->staged( 999, 700 ), false ) );

		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( $scaled, get_attached_file( $id ) );
		$this->assertSame( 999, getimagesize( $scaled )[0] );
		$this->assertSame( $oldhash, md5_file( Store::folder_path( $id ) . '/' . basename( $scaled ) ) );
		$this->assertSame( 999, wp_get_attachment_metadata( $id )['width'] );
	}

	public function test_under_the_threshold_to_over_it_keeps_the_file_and_records_the_original(): void {
		add_filter( 'big_image_size_threshold', static fn() => 1000 );
		$id      = $this->attachment( 999, 700 );
		$file    = get_attached_file( $id );
		$url     = wp_get_attachment_url( $id );
		$oldhash = md5_file( $file );

		$this->assertIsArray( Swapper::replace( $id, $this->staged( 1002, 700 ), false ) );

		$this->assertSame( $file, get_attached_file( $id ) );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertNotSame( $oldhash, md5_file( $file ) );
		$this->assertSame( $oldhash, md5_file( Store::folder_path( $id ) . '/' . basename( $file ) ) );
		$this->assertArrayHasKey( 'original_image', wp_get_attachment_metadata( $id ) );
	}

	public function test_an_exif_rotated_jpeg_ends_upright(): void {
		if ( ! function_exists( 'exif_read_data' ) ) {
			$this->markTestSkipped( 'The exif extension is not available.' );
		}
		$id  = $this->attachment( 200, 400 );
		$url = wp_get_attachment_url( $id );

		$staged = $this->staged( 400, 200 );
		$this->set_orientation( $staged, 6 );
		// Without this, a malformed segment would leave the image unrotated and the test would pass for nothing.
		$this->assertSame( 6, exif_read_data( $staged )['Orientation'] ?? null );

		$this->assertIsArray( Swapper::replace( $id, $staged, false ) );

		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( 200, $meta['width'] );
		$this->assertSame( 400, $meta['height'] );
	}

	public function test_a_non_latin_file_name_is_replaced_and_restored(): void {
		$name = 'Café menü 2026.jpg';
		$src  = get_temp_dir() . $name;
		copy( $this->jpeg( 800, 600 ), $src );
		$id = self::factory()->attachment->create_upload_object( $src );
		wp_delete_file( $src ); // The upload is a copy; don't leave a fixed-name file in the temp dir.
		$this->assertIsInt( $id );
		$url     = wp_get_attachment_url( $id );
		$file    = get_attached_file( $id );
		$oldhash = md5_file( $file );

		$this->assertIsArray( Swapper::replace( $id, $this->staged( 1000, 750 ), false ) );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( $oldhash, md5_file( Store::folder_path( $id ) . '/' . basename( $file ) ) );
		$this->assertSame( 1000, wp_get_attachment_metadata( $id )['width'] );

		$this->assertIsArray( Restorer::restore( $id ) );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( 800, wp_get_attachment_metadata( $id )['width'] );
	}

	/**
	 * Insert a minimal EXIF APP1 segment with the given orientation after SOI.
	 *
	 * @param string $path        JPEG file.
	 * @param int    $orientation EXIF orientation value.
	 */
	private function set_orientation( string $path, int $orientation ): void {
		$tiff    = "II*\0" . pack( 'V', 8 ) . pack( 'v', 1 ) . pack( 'vvVvv', 0x0112, 3, 1, $orientation, 0 ) . pack( 'V', 0 );
		$payload = "Exif\0\0" . $tiff;
		$segment = "\xFF\xE1" . pack( 'n', strlen( $payload ) + 2 ) . $payload;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data = (string) file_get_contents( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $path, substr( $data, 0, 2 ) . $segment . substr( $data, 2 ) );
	}
}
