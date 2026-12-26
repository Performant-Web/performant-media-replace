<?php
/**
 * Covers Replace\Staging.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Staging;
use WP_UnitTestCase;

/**
 * Staging receive, find, drop and clean-up.
 */
class StagingTest extends WP_UnitTestCase {

	/**
	 * Temp files to remove.
	 *
	 * @var string[]
	 */
	private array $tmp = array();

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->clear_staging();
	}

	public function tear_down() {
		$this->clear_staging();
		foreach ( $this->tmp as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
		parent::tear_down();
	}

	private function clear_staging(): void {
		foreach ( (array) glob( Staging::dir() . '/*' ) as $file ) {
			if ( is_file( $file ) && 'index.php' !== basename( $file ) ) {
				wp_delete_file( $file );
			}
		}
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

	/**
	 * Build a $_FILES entry for a fresh image.
	 *
	 * @param string $kind jpg or png.
	 * @return array<string,mixed>
	 */
	private function upload( string $kind ): array {
		$path = $this->image( $kind );
		return array(
			'name'     => 'new.' . $kind,
			'tmp_name' => $path,
			'size'     => (int) filesize( $path ),
			'error'    => 0,
			'type'     => 'png' === $kind ? 'image/png' : 'image/jpeg',
		);
	}

	private function attachment(): int {
		return self::factory()->attachment->create_upload_object( $this->image( 'jpg' ) );
	}

	public function test_receive_stores_under_token_and_find_returns_it() {
		$id     = $this->attachment();
		$result = Staging::receive( $id, $this->upload( 'jpg' ) );

		$this->assertIsArray( $result );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{32}$/', $result['token'] );
		$this->assertSame( Staging::dir() . '/' . $id . '-' . $result['token'] . '.jpg', $result['path'] );
		$this->assertFileExists( $result['path'] );
		$this->assertSame( $result['path'], Staging::find( $id, $result['token'] ) );
	}

	public function test_second_receive_leaves_one_file() {
		$id = $this->attachment();
		Staging::receive( $id, $this->upload( 'jpg' ) );
		Staging::receive( $id, $this->upload( 'jpg' ) );

		$this->assertCount( 1, glob( Staging::dir() . '/' . $id . '-*' ) );
	}

	public function test_wrong_type_is_refused_and_nothing_is_staged() {
		$id     = $this->attachment();
		$result = Staging::receive( $id, $this->upload( 'png' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'perfreplace_type', $result->get_error_code() );
		$this->assertSame( array(), (array) glob( Staging::dir() . '/' . $id . '-*' ) );
	}

	public function test_bad_token_is_null_and_drop_removes_file() {
		$id     = $this->attachment();
		$result = Staging::receive( $id, $this->upload( 'jpg' ) );

		$this->assertNull( Staging::find( $id, '../../wp-config' ) );
		$this->assertTrue( Staging::drop( $id, $result['token'] ) );
		$this->assertFileDoesNotExist( $result['path'] );
		$this->assertFalse( Staging::drop( $id, $result['token'] ) );
	}

	public function test_delete_stale_removes_100_oldest_and_keeps_fresh_and_index() {
		$id = $this->attachment();
		Staging::receive( $id, $this->upload( 'jpg' ) ); // Creates the folder and index.php.
		$this->clear_staging();

		$dir = Staging::dir();
		for ( $i = 0; $i < 105; $i++ ) {
			$file = sprintf( '%s/stale-%03d.jpg', $dir, $i );
			touch( $file, time() - 25 * HOUR_IN_SECONDS - ( 200 - $i ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Higher $i is newer.
		}
		touch( $dir . '/fresh.jpg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Test fixture.

		$this->assertSame( 100, Staging::delete_stale() );
		$this->assertFileExists( $dir . '/fresh.jpg' );
		$this->assertFileExists( $dir . '/index.php' );
		for ( $i = 0; $i < 105; $i++ ) {
			$file = sprintf( '%s/stale-%03d.jpg', $dir, $i );
			$this->assertSame( $i >= 100, file_exists( $file ), $file );
		}
	}
}
