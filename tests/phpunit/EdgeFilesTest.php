<?php
/**
 * File and environment edge cases for replace and restore (SPEC §12).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Swapper;
use Performant\MediaReplace\Versions\Restorer;
use Performant\MediaReplace\Versions\Store;

require_once __DIR__ . '/SwapperTestCase.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';

/**
 * PDF, audio, WebP and a missing previous folder.
 */
final class EdgeFilesTest extends SwapperTestCase {

	public function tear_down(): void {
		remove_all_filters( 'wp_image_editors' );
		parent::tear_down();
	}

	/**
	 * Class name of a GD editor that cannot edit WebP.
	 */
	private function no_webp_editor(): string {
		$editor = new class( '' ) extends \WP_Image_Editor_GD {
			/**
			 * Everything but WebP.
			 *
			 * @param string $mime_type Mime type.
			 */
			public static function supports_mime_type( $mime_type ) {
				return 'image/webp' !== $mime_type && parent::supports_mime_type( $mime_type );
			}
		};
		return get_class( $editor );
	}

	private function pdf( string $text ): string {
		$path = get_temp_dir() . 'doc-' . wp_generate_password( 6, false ) . '.pdf';
		file_put_contents( $path, "%PDF-1.1\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\n%" . $text . "\ntrailer<</Root 1 0 R>>\n%%EOF\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	private function wav( int $rate ): string {
		$data = str_repeat( "\x80", $rate );
		$path = get_temp_dir() . 'sound-' . wp_generate_password( 6, false ) . '.wav';
		$head = 'RIFF' . pack( 'V', 36 + strlen( $data ) ) . 'WAVEfmt ' . pack( 'VvvVVvv', 16, 1, 1, $rate, $rate, 1, 8 ) . 'data' . pack( 'V', strlen( $data ) );
		file_put_contents( $path, $head . $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	private function webp( int $w, int $h, int $colour ): string {
		if ( ! function_exists( 'imagewebp' ) ) {
			$this->markTestSkipped( 'GD has no WebP support.' );
		}
		$path = get_temp_dir() . 'pic-' . wp_generate_password( 6, false ) . '.webp';
		$im   = imagecreatetruecolor( $w, $h );
		imagefill( $im, 0, 0, $colour );
		imagewebp( $im, $path );
		return $path;
	}

	private function stage_copy( string $source, string $ext ): string {
		$dir = Store::base_dir() . '/staging';
		wp_mkdir_p( $dir );
		$path = $dir . '/' . wp_generate_password( 8, false ) . '.' . $ext;
		copy( $source, $path );
		return $path;
	}

	private function upload( string $path, string $mime ): int {
		$id = self::factory()->attachment->create_upload_object( $path );
		$this->assertIsInt( $id );
		$this->assertSame( $mime, get_post_mime_type( $id ) );
		return $id;
	}

	public function test_a_pdf_is_replaced_by_a_pdf_with_only_gd(): void {
		add_filter( 'wp_image_editors', static fn() => array( 'WP_Image_Editor_GD' ) );
		$id  = $this->upload( $this->pdf( 'one' ), 'application/pdf' );
		$url = wp_get_attachment_url( $id );

		$new = $this->pdf( 'two' );
		$this->assertIsArray( Swapper::replace( $id, $this->stage_copy( $new, 'pdf' ), false ) );

		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( md5_file( $new ), md5_file( get_attached_file( $id ) ) );
	}

	public function test_a_wav_is_replaced_by_a_wav_and_its_metadata_regenerated(): void {
		$id  = $this->upload( $this->wav( 8000 ), 'audio/wav' );
		$url = wp_get_attachment_url( $id );

		$new = $this->wav( 4000 );
		$this->assertIsArray( Swapper::replace( $id, $this->stage_copy( $new, 'wav' ), false ) );

		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( md5_file( $new ), md5_file( get_attached_file( $id ) ) );
		$this->assertArrayHasKey( 'length', wp_get_attachment_metadata( $id ) );
	}

	public function test_a_webp_uploaded_without_an_editor_has_no_sizes_and_still_replaces(): void {
		$editor = $this->no_webp_editor();
		add_filter( 'wp_image_editors', static fn() => array( $editor ) );
		$id = $this->upload( $this->webp( 800, 600, 0xFF0000 ), 'image/webp' );
		$this->assertEmpty( wp_get_attachment_metadata( $id )['sizes'] ?? array() );
		$url = wp_get_attachment_url( $id );

		$new = $this->webp( 400, 300, 0x0000FF );
		$this->assertIsArray( Swapper::replace( $id, $this->stage_copy( $new, 'webp' ), false ) );

		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( md5_file( $new ), md5_file( get_attached_file( $id ) ) );
		$this->assertEmpty( wp_get_attachment_metadata( $id )['sizes'] ?? array() );
	}

	public function test_a_webp_with_sizes_is_refused_when_webp_cannot_be_edited_and_nothing_changes(): void {
		$id   = $this->upload( $this->webp( 800, 600, 0xFF0000 ), 'image/webp' );
		$file = get_attached_file( $id );
		$this->assertNotEmpty( wp_get_attachment_metadata( $id )['sizes'] );
		$hash = md5_file( $file );
		$meta = wp_get_attachment_metadata( $id );
		$url  = wp_get_attachment_url( $id );

		$editor = $this->no_webp_editor();
		add_filter( 'wp_image_editors', static fn() => array( $editor ) );
		$result = Swapper::replace( $id, $this->stage_copy( $this->webp( 400, 300, 0x0000FF ), 'webp' ), false );

		$this->assertWPError( $result );
		$this->assertSame( 'perfreplace_step', $result->get_error_code() );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( $hash, md5_file( $file ) );
		$this->assertSame( $meta, wp_get_attachment_metadata( $id ) );
	}

	public function test_a_previous_folder_deleted_by_hand_blocks_restore_and_can_still_be_discarded(): void {
		$id = $this->attachment( 800, 600 );
		$this->assertIsArray( Swapper::replace( $id, $this->staged( 1000, 750 ), false ) );
		$record = Store::get( $id );
		$file   = get_attached_file( $id );
		$hash   = md5_file( $file );
		$meta   = wp_get_attachment_metadata( $id );

		$this->remove_dir( (string) Store::folder_path( $id ) );

		$result = Restorer::restore( $id );
		$this->assertWPError( $result );
		$this->assertSame( $hash, md5_file( $file ) );
		$this->assertSame( $meta, wp_get_attachment_metadata( $id ) );

		$this->assertTrue( Store::discard( $id, wp_basename( $record['attached_file'] ) ) );
		$this->assertNull( Store::get( $id ) );
	}

	private function remove_dir( string $dir ): void {
		$this->assertDirectoryExists( $dir );
		foreach ( (array) glob( $dir . '/{,.}*', GLOB_BRACE ) as $item ) {
			if ( in_array( basename( $item ), array( '.', '..' ), true ) ) {
				continue;
			}
			if ( is_dir( $item ) ) {
				$this->remove_dir( $item );
			} else {
				unlink( $item ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rmdir_rmdir, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
