<?php
/**
 * Covers Replace\Validator.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Validator;
use WP_Error;
use WP_UnitTestCase;

/**
 * Validator checks.
 */
class ValidatorTest extends WP_UnitTestCase {

	/**
	 * Temp files to remove.
	 *
	 * @var string[]
	 */
	private array $tmp = array();

	public function tear_down() {
		foreach ( $this->tmp as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
		parent::tear_down();
	}

	private function image( string $kind ): string {
		$path = get_temp_dir() . wp_unique_filename( get_temp_dir(), 'perfreplace.' . ( 'png' === $kind ? 'png' : 'jpg' ) );
		$img  = imagecreatetruecolor( 4, 4 );
		if ( 'png' === $kind ) {
			imagepng( $img, $path );
		} else {
			imagejpeg( $img, $path );
		}
		$this->tmp[] = $path;
		return $path;
	}

	private function jpeg_attachment(): int {
		$this->set_admin();
		$id = self::factory()->attachment->create_upload_object( $this->image( 'jpg' ) );
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	private function set_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function bytes( string $path ): int {
		return (int) filesize( $path );
	}

	public function test_same_type_passes() {
		$id   = $this->jpeg_attachment();
		$path = $this->image( 'jpg' );
		$this->assertTrue( Validator::check_file( $id, $path, 'new.jpg', $this->bytes( $path ) ) );
	}

	public function test_different_type_is_refused() {
		$id   = $this->jpeg_attachment();
		$path = $this->image( 'png' );
		$res  = Validator::check_file( $id, $path, 'new.png', $this->bytes( $path ) );
		$this->assertWPError( $res );
		$this->assertSame( 'perfreplace_type', $res->get_error_code() );
		$this->assertSame( 'Choose a JPEG file. A different file type would change the address.', $res->get_error_message() );
		$this->assertSame( 415, $res->get_error_data()['status'] );
	}

	public function test_type_is_judged_by_content_not_name() {
		$id   = $this->jpeg_attachment();
		$path = $this->image( 'jpg' );
		$this->assertTrue( Validator::check_file( $id, $path, 'renamed.png', $this->bytes( $path ) ) );
	}

	public function test_svg_is_refused_even_when_allowed() {
		add_filter(
			'upload_mimes',
			static function ( $mimes ) {
				$mimes['svg'] = 'image/svg+xml';
				return $mimes;
			}
		);
		$id   = $this->jpeg_attachment();
		$path = wp_tempnam( 'perfreplace' );
		file_put_contents( $path, '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->tmp[] = $path;
		$res         = Validator::check_file( $id, $path, 'logo.svg', $this->bytes( $path ) );
		$this->assertWPError( $res );
		$this->assertSame( 'perfreplace_svg', $res->get_error_code() );
		$this->assertSame( "SVG files can't be used to replace.", $res->get_error_message() );
	}

	public function test_too_large_is_refused() {
		$id = $this->jpeg_attachment();
		add_filter(
			'upload_size_limit',
			static function () {
				return 1024;
			}
		);
		$path = $this->image( 'jpg' );
		$res  = Validator::check_file( $id, $path, 'big.jpg', 2048 );
		$this->assertWPError( $res );
		$this->assertSame( 'perfreplace_too_large', $res->get_error_code() );
		$this->assertStringContainsString( size_format( 1024 ), $res->get_error_message() );
		$this->assertSame( 413, $res->get_error_data()['status'] );
	}

	public function test_valid_attachment_passes() {
		$id = $this->jpeg_attachment();
		$this->assertTrue( Validator::check_attachment( $id ) );
	}

	public function test_not_an_attachment() {
		$this->set_admin();
		$res = Validator::check_attachment( self::factory()->post->create() );
		$this->assertSame( 'perfreplace_not_found', $res->get_error_code() );
		$this->assertSame( 404, $res->get_error_data()['status'] );
	}

	public function test_missing_local_copy() {
		$id = $this->jpeg_attachment();
		wp_delete_file( get_attached_file( $id ) );
		$res = Validator::check_attachment( $id );
		$this->assertSame( 'perfreplace_not_local', $res->get_error_code() );
		$this->assertSame( 409, $res->get_error_data()['status'] );
	}

	public function test_author_on_another_users_attachment_is_forbidden() {
		$id = $this->jpeg_attachment();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$res = Validator::check_attachment( $id );
		$this->assertSame( 'perfreplace_forbidden', $res->get_error_code() );
		$this->assertSame( 403, $res->get_error_data()['status'] );
	}

	public function test_upload_files_without_edit_post_is_forbidden() {
		$id = $this->jpeg_attachment();
		$u  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $u );
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap ) {
				return 'edit_post' === $cap ? array( 'do_not_allow' ) : $caps;
			},
			10,
			2
		);
		$res = Validator::check_attachment( $id );
		$this->assertSame( 'perfreplace_forbidden', $res->get_error_code() );
		$this->assertSame( 403, $res->get_error_data()['status'] );
	}

	public function test_veto_error_comes_back_unchanged() {
		$id    = $this->jpeg_attachment();
		$error = new WP_Error( 'x', 'Locked by policy' );
		add_filter(
			'perfreplace_can_replace',
			static function () use ( $error ) {
				return $error;
			}
		);
		$res = Validator::check_attachment( $id );
		$this->assertSame( $error, $res );
		$this->assertSame( 'Locked by policy', $res->get_error_message() );
		$this->assertSame( 403, $res->get_error_data()['status'] );
	}

	public function test_non_error_filter_results_are_ignored() {
		$id = $this->jpeg_attachment();
		add_filter( 'perfreplace_can_replace', '__return_false' );
		$this->assertTrue( Validator::check_attachment( $id ) );
	}
}
