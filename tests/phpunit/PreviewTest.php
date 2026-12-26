<?php
/**
 * Covers Replace\Preview.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Preview;
use WP_UnitTestCase;

/**
 * Old and new dimensions and sizes, the aspect warning and other copies of the file.
 */
class PreviewTest extends WP_UnitTestCase {

	/**
	 * Files this test made, removed in tear_down.
	 *
	 * @var string[]
	 */
	private array $tmp = array();

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		foreach ( $this->tmp as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
		parent::tear_down();
	}

	/**
	 * A name no other test uses, so its derived names cannot collide with another test's files.
	 *
	 * @param string $suffix File extension, with its dot.
	 */
	private function unique_name( string $suffix = '.jpg' ): string {
		return 'photo' . strtolower( wp_generate_password( 6, false, false ) ) . $suffix;
	}

	/**
	 * Write a JPEG of the given size in the temp folder and remember it for removal.
	 *
	 * @param string $name   File name.
	 * @param int    $width  Stored width.
	 * @param int    $height Stored height.
	 */
	private function image_file( string $name, int $width, int $height ): string {
		$path = $this->keep( get_temp_dir() . $name );
		$img  = imagecreatetruecolor( $width, $height );
		imagejpeg( $img, $path );
		imagedestroy( $img );
		return $path;
	}

	private function attachment( int $width, int $height ): int {
		$id = self::factory()->attachment->create_upload_object( $this->image_file( $this->unique_name(), $width, $height ) );
		$this->keep( get_attached_file( $id, true ) );
		return $id;
	}

	private function keep( string $path ): string {
		$this->tmp[] = $path;
		return $path;
	}

	private function fixture( string $path, string $content = 'x' ): string {
		file_put_contents( $this->keep( $path ), $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		return $path;
	}

	/**
	 * Insert an APP1 EXIF segment with one Orientation tag right after the JPEG start marker.
	 *
	 * @param string $path        JPEG file, changed in place.
	 * @param int    $orientation EXIF orientation value, 1 to 8.
	 */
	private function set_exif_orientation( string $path, int $orientation ): void {
		$tiff = 'II*' . "\0" . pack( 'V', 8 )
			. pack( 'v', 1 ) . pack( 'v', 0x0112 ) . pack( 'v', 3 ) . pack( 'V', 1 ) . pack( 'v', $orientation ) . pack( 'v', 0 )
			. pack( 'V', 0 );
		$exif = "Exif\0\0" . $tiff;
		$app1 = "\xFF\xE1" . pack( 'n', strlen( $exif ) + 2 ) . $exif;
		$jpeg = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.
		file_put_contents( $path, substr( $jpeg, 0, 2 ) . $app1 . substr( $jpeg, 2 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
	}

	public function test_same_shape_has_no_warning_and_reports_sizes() {
		$id     = $this->attachment( 3000, 2000 );
		$staged = $this->image_file( $this->unique_name(), 1500, 1000 );

		$result = Preview::compare( $id, $staged );

		$this->assertIsArray( $result );
		$this->assertFalse( $result['aspect_warning'] );
		$this->assertSame( basename( get_attached_file( $id, true ) ), $result['old']['name'] );
		$this->assertSame( 3000, $result['old']['width'] );
		$this->assertSame( 2000, $result['old']['height'] );
		$this->assertSame( 1500, $result['new']['width'] );
		$this->assertSame( 1000, $result['new']['height'] );
		$this->assertSame( filesize( get_attached_file( $id, true ) ), $result['old']['bytes'] );
		$this->assertSame( filesize( $staged ), $result['new']['bytes'] );
		$this->assertSame( 'image/jpeg', $result['new']['mime'] );
	}

	public function test_a_shape_change_over_one_percent_warns() {
		$id = $this->attachment( 3000, 2000 );

		$this->assertTrue( Preview::compare( $id, $this->image_file( $this->unique_name(), 1500, 1100 ) )['aspect_warning'] );
	}

	public function test_a_shape_change_under_one_percent_does_not_warn() {
		$id = $this->attachment( 3000, 2000 );

		$this->assertFalse( Preview::compare( $id, $this->image_file( $this->unique_name(), 1500, 1007 ) )['aspect_warning'] );
	}

	public function test_exif_orientation_six_reports_the_rotated_size() {
		$id     = $this->attachment( 1000, 800 );
		$staged = $this->image_file( $this->unique_name(), 2000, 3000 );
		$this->set_exif_orientation( $staged, 6 );

		$result = Preview::compare( $id, $staged );

		$this->assertSame( 3000, $result['new']['width'] );
		$this->assertSame( 2000, $result['new']['height'] );
	}

	public function test_other_copies_lists_derived_files_and_not_look_alikes() {
		$id   = $this->attachment( 1000, 800 );
		$file = basename( get_attached_file( $id, true ) );
		$stem = pathinfo( $file, PATHINFO_FILENAME );
		$dir  = dirname( get_attached_file( $id, true ) );
		$this->fixture( $dir . '/' . $file . '.webp' );
		$this->fixture( $dir . '/' . $stem . '.avif' );
		$this->fixture( $dir . '/' . $stem . '-150x150.jpg' ); // A size: not another copy.
		$this->fixture( $dir . '/' . $stem . 'graph.jpg' ); // Starts with the stem but is another name.

		$result = Preview::compare( $id, $this->image_file( $this->unique_name(), 1000, 800 ) );

		$this->assertSame( array( $stem . '.avif', $file . '.webp' ), $result['other_copies'] );
	}

	public function test_filter_adds_paths_to_other_copies() {
		$id  = $this->attachment( 1000, 800 );
		$add = static function ( array $paths ): array {
			$paths[] = 'other-plugin/copy.webp';
			return $paths;
		};
		add_filter( 'perfreplace_other_copies', $add );

		$result = Preview::compare( $id, $this->image_file( $this->unique_name(), 1000, 800 ) );

		remove_filter( 'perfreplace_other_copies', $add );
		$this->assertContains( 'other-plugin/copy.webp', $result['other_copies'] );
	}

	public function test_other_copies_are_capped_at_fifty() {
		$id   = $this->attachment( 1000, 800 );
		$file = basename( get_attached_file( $id, true ) );
		$dir  = dirname( get_attached_file( $id, true ) );
		for ( $i = 0; $i < 55; $i++ ) {
			$this->fixture( sprintf( '%s/%s.%02d.webp', $dir, $file, $i ) );
		}

		$result = Preview::compare( $id, $this->image_file( $this->unique_name(), 1000, 800 ) );

		$this->assertCount( 50, $result['other_copies'] );
	}

	public function test_a_pdf_has_no_dimensions_and_no_warning() {
		$name = $this->unique_name( '.pdf' );
		$id   = self::factory()->attachment->create_upload_object( $this->fixture( get_temp_dir() . $name, "%PDF-1.4\n%%EOF\n" ) );
		$this->keep( get_attached_file( $id, true ) );
		$staged = $this->fixture( get_temp_dir() . 'new-' . $name, "%PDF-1.4\n%%EOF\n" );

		$result = Preview::compare( $id, $staged );

		$this->assertNull( $result['old']['width'] );
		$this->assertNull( $result['old']['height'] );
		$this->assertNull( $result['new']['width'] );
		$this->assertNull( $result['new']['height'] );
		$this->assertSame( 'application/pdf', $result['new']['mime'] );
		$this->assertFalse( $result['aspect_warning'] );
	}

	public function test_a_staged_file_that_is_gone_is_a_410() {
		$id     = $this->attachment( 1000, 800 );
		$result = Preview::compare( $id, get_temp_dir() . 'no-such-' . $this->unique_name() );

		$this->assertWPError( $result );
		$this->assertSame( 'perfreplace_staged_missing', $result->get_error_code() );
		$this->assertSame( 410, $result->get_error_data()['status'] );
	}
}
