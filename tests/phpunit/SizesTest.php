<?php
/**
 * Tests for the sizes regenerator.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Sizes\OldNames;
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

	private function made_files( int $id ): array {
		$meta = wp_get_attachment_metadata( $id );
		$dir  = dirname( $meta['file'] );
		$out  = array();
		foreach ( $meta['sizes'] as $size ) {
			$out[] = $dir . '/' . $size['file'];
		}
		if ( ! empty( $meta['original_image'] ) ) {
			$out[] = $meta['file'];
		}
		sort( $out );
		return $out;
	}

	public function test_expected_files_match_what_core_makes(): void {
		$id       = $this->attachment( 1200, 800 );
		$expected = Regenerator::expected_files( $id, Regenerator::original_path( $id ) );
		sort( $expected );
		$this->assertSame( $this->made_files( $id ), $expected );
	}

	public function test_expected_files_include_scaled_for_a_big_image(): void {
		$id       = $this->attachment( 3000, 2000 );
		$expected = Regenerator::expected_files( $id, Regenerator::original_path( $id ) );
		sort( $expected );
		$this->assertSame( $this->made_files( $id ), $expected );
		$this->assertNotEmpty( preg_grep( '/-scaled\.jpg$/', $expected ) );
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

	/**
	 * Replace the original's bytes and make new metadata, returning the old metadata.
	 *
	 * @param int $id Attachment ID.
	 * @param int $w  New width.
	 * @param int $h  New height.
	 * @return array{0:array,1:array} Old and new metadata.
	 */
	private function replace_bytes( int $id, int $w, int $h ): array {
		$old  = wp_get_attachment_metadata( $id );
		$path = Regenerator::original_path( $id );
		copy( $this->jpeg( $w, $h ), $path );
		$new = Regenerator::generate( $id, $path );
		$this->assertIsArray( $new );
		return array( $old, $new );
	}

	public function test_old_thumbnail_name_is_written_from_the_new_image(): void {
		add_filter( 'big_image_size_threshold', '__return_false' );
		$id   = $this->attachment( 3000, 2000 );
		$pair = $this->replace_bytes( $id, 3000, 2250 );
		$old  = $pair[0];
		$new  = $pair[1];
		$dir  = dirname( $old['file'] );
		$this->assertNotSame( $old['sizes']['medium']['file'], $new['sizes']['medium']['file'] );
		$target = $this->uploads_file( $dir . '/' . $old['sizes']['medium']['file'] );
		wp_delete_file( $target );

		$written = OldNames::write( $id, $old, $new );

		$this->assertIsArray( $written );
		$this->assertContains( $dir . '/' . $old['sizes']['medium']['file'], $written );
		$this->assertSame( array( $old['sizes']['medium']['width'], $old['sizes']['medium']['height'] ), array_slice( getimagesize( $target ), 0, 2 ) );
		$this->assertContains( $dir . '/' . $old['sizes']['medium']['file'], get_post_meta( $id, '_perfreplace_old_names', true ) );
	}

	public function test_old_scaled_name_is_kept_when_new_image_is_small(): void {
		add_filter(
			'big_image_size_threshold',
			static function () {
				return 1000;
			}
		);
		$id   = $this->attachment( 3000, 2000 );
		$url  = wp_get_attachment_url( $id );
		$pair = $this->replace_bytes( $id, 800, 600 );
		$old  = $pair[0];
		$new  = $pair[1];
		$this->assertArrayNotHasKey( 'original_image', $new );
		$scaled = $this->uploads_file( $old['file'] );
		wp_delete_file( $scaled );

		$written = OldNames::write( $id, $old, $new );

		$this->assertContains( $old['file'], $written );
		$this->assertFileEquals( $this->uploads_file( $new['file'] ), $scaled );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertContains( $old['file'], get_post_meta( $id, '_perfreplace_old_names', true ) );
	}

	public function test_old_size_name_is_written_when_the_new_image_is_smaller(): void {
		add_filter( 'big_image_size_threshold', '__return_false' );
		$id   = $this->attachment( 1600, 1067 );
		$pair = $this->replace_bytes( $id, 800, 600 );
		$old  = $pair[0];
		$new  = $pair[1];
		$this->assertSame( 1024, $old['sizes']['large']['width'] );
		$relative = dirname( $old['file'] ) . '/' . $old['sizes']['large']['file'];
		$target   = $this->uploads_file( $relative );
		wp_delete_file( $target );

		$written = OldNames::write( $id, $old, $new );

		$this->assertIsArray( $written );
		$this->assertContains( $relative, $written );
		$this->assertFileExists( $target );
		$this->assertSame( array( 1024, 683 ), array_slice( getimagesize( $target ), 0, 2 ) );
		$this->assertContains( $relative, get_post_meta( $id, '_perfreplace_old_names', true ) );
	}

	public function test_a_file_that_is_not_ours_is_not_overwritten(): void {
		add_filter( 'big_image_size_threshold', '__return_false' );
		$id       = $this->attachment( 3000, 2000 );
		$pair     = $this->replace_bytes( $id, 3000, 2250 );
		$old      = $pair[0];
		$new      = $pair[1];
		$relative = dirname( $old['file'] ) . '/' . $old['sizes']['medium']['file'];
		$target   = $this->uploads_file( $relative );
		file_put_contents( $target, 'someone else' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$before = md5_file( $target );

		$written = OldNames::write( $id, $old, $new );

		$this->assertSame( $before, md5_file( $target ) );
		$this->assertNotContains( $relative, $written );
		$this->assertNotContains( $relative, (array) get_post_meta( $id, '_perfreplace_old_names', true ) );
	}

	public function test_delete_for_attachment_removes_recorded_files_and_keeps_current_sizes(): void {
		add_filter( 'big_image_size_threshold', '__return_false' );
		$id   = $this->attachment( 3000, 2000 );
		$pair = $this->replace_bytes( $id, 3000, 2250 );
		$old  = $pair[0];
		$new  = $pair[1];
		wp_delete_file( $this->uploads_file( dirname( $old['file'] ) . '/' . $old['sizes']['medium']['file'] ) );
		$written = OldNames::write( $id, $old, $new );
		$this->assertNotEmpty( $written );

		OldNames::delete_for_attachment( $id );

		foreach ( $written as $relative ) {
			$this->assertFileDoesNotExist( $this->uploads_file( $relative ) );
		}
		$this->assertSame( '', get_post_meta( $id, '_perfreplace_old_names', true ) );
		$this->assertFileExists( $this->uploads_file( dirname( $new['file'] ) . '/' . $new['sizes']['medium']['file'] ) );
	}
}
