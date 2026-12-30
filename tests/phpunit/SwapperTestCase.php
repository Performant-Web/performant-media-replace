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

	/**
	 * Set all four post dates to a fixed old time, bypassing hooks, so a swap's changes are visible.
	 *
	 * @param int $id Attachment ID.
	 */
	protected function backdate( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes the dates without running save hooks.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_date'         => '2020-01-01 00:00:00',
				'post_date_gmt'     => '2020-01-01 00:00:00',
				'post_modified'     => '2020-01-01 00:00:00',
				'post_modified_gmt' => '2020-01-01 00:00:00',
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
	}

	/**
	 * The four post dates as the database has them now.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,string>
	 */
	protected function post_dates( int $id ): array {
		global $wpdb;
		clean_post_cache( $id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reads the raw dates, which get_post() can cache; the table name is core's.
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT post_date, post_date_gmt, post_modified, post_modified_gmt FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A );
	}
}
