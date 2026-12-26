<?php
/**
 * Shared helpers for the swapper tests.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Versions\Store;
use WP_UnitTestCase;

/**
 * Builds attachments and staged files.
 */
abstract class SwapperTestCase extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_all_filters( 'big_image_size_threshold' );
		remove_all_actions( 'perfreplace_swap_step' );
		parent::tear_down();
	}

	protected function jpeg( int $w, int $h, int $colour = 0xFF0000 ): string {
		$path = get_temp_dir() . 'photo-' . wp_generate_password( 6, false ) . '.jpg';
		$im   = imagecreatetruecolor( $w, $h );
		imagefill( $im, 0, 0, $colour );
		imagejpeg( $im, $path );
		return $path;
	}

	protected function attachment( int $w = 800, int $h = 600 ): int {
		$id = self::factory()->attachment->create_upload_object( $this->jpeg( $w, $h ) );
		$this->assertIsInt( $id );
		return $id;
	}

	protected function staged( int $w, int $h, int $colour = 0x0000FF ): string {
		$dir = Store::base_dir() . '/staging';
		wp_mkdir_p( $dir );
		$path = $dir . '/' . wp_generate_password( 8, false ) . '.jpg';
		copy( $this->jpeg( $w, $h, $colour ), $path );
		return $path;
	}

	protected function path( string $relative ): string {
		return wp_upload_dir()['basedir'] . '/' . $relative;
	}
}
