<?php
/**
 * Tests for the sizes regenerator.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Sizes\Regenerator;
use WP_UnitTestCase;

/**
 * Covers Sizes\Regenerator.
 */
class SizesTest extends WP_UnitTestCase {

	private function jpeg( int $w, int $h ): string {
		$path = get_temp_dir() . 'photo-' . wp_generate_password( 6, false ) . '.jpg';
		$im   = imagecreatetruecolor( $w, $h );
		imagejpeg( $im, $path );
		return $path;
	}

	private function attachment( int $w, int $h ): int {
		$id = self::factory()->attachment->create_upload_object( $this->jpeg( $w, $h ) );
		$this->assertIsInt( $id );
		return $id;
	}

	private function uploads_file( string $relative ): string {
		return wp_upload_dir()['basedir'] . '/' . $relative;
	}

	public function test_generated_files_lists_sizes_and_not_the_original(): void {
		add_filter( 'big_image_size_threshold', '__return_false' );
		$id    = $this->attachment( 3000, 2000 );
		$files = Regenerator::generated_files( $id );
		$meta  = wp_get_attachment_metadata( $id );
		$dir   = dirname( $meta['file'] );

		$this->assertNotEmpty( $files );
		$this->assertNotContains( get_post_meta( $id, '_wp_attached_file', true ), $files );
		foreach ( $meta['sizes'] as $size ) {
			$this->assertContains( $dir . '/' . $size['file'], $files );
		}
	}

	public function test_scaled_copy_is_listed_and_original_path_is_the_original(): void {
		add_filter(
			'big_image_size_threshold',
			static function () {
				return 1000;
			}
		);
		$id    = $this->attachment( 3000, 2000 );
		$meta  = wp_get_attachment_metadata( $id );
		$files = Regenerator::generated_files( $id );

		$this->assertNotEmpty( $meta['original_image'] );
		$this->assertContains( $meta['file'], $files );
		$this->assertStringContainsString( '-scaled', $meta['file'] );
		$this->assertNotContains( dirname( $meta['file'] ) . '/' . $meta['original_image'], $files );
		$this->assertSame( basename( Regenerator::original_path( $id ) ), $meta['original_image'] );
	}

	public function test_generate_makes_and_saves_metadata(): void {
		$id   = $this->attachment( 800, 600 );
		$path = get_attached_file( $id );
		copy( $this->jpeg( 1200, 800 ), $path );

		$meta = Regenerator::generate( $id, $path );

		$this->assertIsArray( $meta );
		$this->assertSame( 1200, $meta['width'] );
		$this->assertArrayHasKey( 'thumbnail', $meta['sizes'] );
		$this->assertSame( 1200, wp_get_attachment_metadata( $id )['width'] );
	}

	public function test_generate_errors_on_an_unreadable_image(): void {
		$id   = $this->attachment( 800, 600 );
		$path = get_attached_file( $id );
		file_put_contents( $path, 'not an image' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$result = Regenerator::generate( $id, $path );

		$this->assertWPError( $result );
		$this->assertSame( 'perfreplace_metadata', $result->get_error_code() );
	}

	public function test_pdf_generate_is_not_an_error(): void {
		$path = wp_upload_dir()['path'] . '/doc-' . wp_generate_password( 6, false ) . '.pdf';
		file_put_contents( $path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$id = self::factory()->attachment->create_upload_object( $path );

		$result = Regenerator::generate( $id, $path );

		$this->assertNotWPError( $result );
		if ( ! extension_loaded( 'imagick' ) ) {
			$this->markTestSkipped( 'Imagick is missing: the previews-made assertion needs it.' );
		}
		$this->assertIsArray( $result );
	}

	public function test_backup_sizes_are_listed(): void {
		$id   = $this->attachment( 800, 600 );
		$meta = wp_get_attachment_metadata( $id );
		update_post_meta(
			$id,
			'_wp_attachment_backup_sizes',
			array( 'full-orig' => array( 'file' => 'before-edit.jpg' ) )
		);

		$this->assertContains( dirname( $meta['file'] ) . '/before-edit.jpg', Regenerator::generated_files( $id ) );
	}
}
