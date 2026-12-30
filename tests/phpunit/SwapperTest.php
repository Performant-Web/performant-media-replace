<?php
/**
 * Tests for the swapper.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Journal;
use Performant\MediaReplace\Replace\Swapper;
use Performant\MediaReplace\Versions\Store;

require_once __DIR__ . '/SwapperTestCase.php';

/**
 * Covers Replace\Swapper.
 */
class SwapperTest extends SwapperTestCase {

	public function test_replace_keeps_address_and_moves_the_old_files_away(): void {
		$id      = $this->attachment();
		$old     = wp_get_attachment_metadata( $id );
		$url     = wp_get_attachment_url( $id );
		$file    = get_attached_file( $id );
		$oldhash = md5_file( $file );
		$thumb   = dirname( $file ) . '/' . $old['sizes']['thumbnail']['file'];
		$thumbh  = md5_file( $thumb );

		$result = Swapper::replace( $id, $this->staged( 1000, 750 ), false );

		$this->assertIsArray( $result );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertNotSame( $oldhash, md5_file( $file ) );
		$new = wp_get_attachment_metadata( $id );
		$this->assertSame( 1000, $new['width'] );
		$this->assertSame( 750, $new['height'] );
		$this->assertSame( 1000, $result['new']['width'] );
		$this->assertSame( 800, $result['old']['width'] );
		$this->assertFalse( Journal::exists( $id ) );

		$folder = Store::folder_path( $id );
		$this->assertNotNull( $folder );
		$this->assertSame( $oldhash, md5_file( $folder . '/' . basename( $file ) ) );
		$this->assertSame( $thumbh, md5_file( $folder . '/' . $old['sizes']['thumbnail']['file'] ) );
	}

	public function test_replace_sets_the_modified_date_and_keeps_the_upload_date(): void {
		$id = $this->attachment();
		$this->backdate( $id );

		$before = time();
		$result = Swapper::replace( $id, $this->staged( 1000, 750 ), false );

		$this->assertIsArray( $result );
		$dates = $this->post_dates( $id );
		$this->assertGreaterThanOrEqual( $before - 5, strtotime( $dates['post_modified_gmt'] . ' UTC' ) );
		$this->assertLessThanOrEqual( time() + 5, strtotime( $dates['post_modified_gmt'] . ' UTC' ) );
		$this->assertSame( '2020-01-01 00:00:00', $dates['post_date'] );
		$this->assertSame( '2020-01-01 00:00:00', $dates['post_date_gmt'] );
	}

	public function test_scaled_over_the_threshold_keeps_the_scaled_address(): void {
		add_filter( 'big_image_size_threshold', static fn() => 1700 );
		$id     = $this->attachment( 2000, 1500 );
		$scaled = get_attached_file( $id );
		$this->assertStringContainsString( '-scaled', $scaled );
		$url = wp_get_attachment_url( $id );

		$result = Swapper::replace( $id, $this->staged( 2400, 1800 ), false );

		$this->assertIsArray( $result );
		$this->assertSame( $scaled, get_attached_file( $id ) );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( 1700, getimagesize( $scaled )[0] );
	}

	public function test_scaled_under_the_threshold_writes_a_copy_at_the_old_address(): void {
		add_filter( 'big_image_size_threshold', static fn() => 1700 );
		$id     = $this->attachment( 2000, 1500 );
		$scaled = get_attached_file( $id );

		$result = Swapper::replace( $id, $this->staged( 1600, 1200 ), false );

		$this->assertIsArray( $result );
		$this->assertFileExists( $scaled );
		$this->assertSame( 1600, getimagesize( $scaled )[0] );
		$this->assertNotEmpty( get_post_meta( $id, '_perfreplace_old_names', true ) );
	}

	public function test_a_smaller_image_over_a_larger_one_still_writes_the_old_size_name(): void {
		add_filter( 'big_image_size_threshold', '__return_false' );
		$id    = $this->attachment( 1600, 1067 );
		$old   = wp_get_attachment_metadata( $id );
		$large = $old['sizes']['large'];
		$this->assertSame( 1024, $large['width'] );
		$relative = dirname( $old['file'] ) . '/' . $large['file'];
		wp_delete_file( $this->path( $relative ) );

		$result = Swapper::replace( $id, $this->staged( 800, 600 ), false );

		$this->assertIsArray( $result );
		$this->assertFileExists( $this->path( $relative ) );
		$this->assertSame( array( 1024, 683 ), array_slice( getimagesize( $this->path( $relative ) ), 0, 2 ) );
		$this->assertContains( $relative, get_post_meta( $id, '_perfreplace_old_names', true ) );
	}

	public function test_a_pdf_replaced_by_a_pdf_keeps_its_url_and_takes_the_new_bytes(): void {
		$path = wp_upload_dir()['path'] . '/doc-' . wp_generate_password( 6, false ) . '.pdf';
		file_put_contents( $path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%% first\n%%EOF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$id  = self::factory()->attachment->create_upload_object( $path );
		$url = wp_get_attachment_url( $id );

		wp_mkdir_p( Store::base_dir() . '/staging' );
		$staged = Store::base_dir() . '/staging/' . wp_generate_password( 8, false ) . '.pdf';
		file_put_contents( $staged, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%% second\n%%EOF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$newhash = md5_file( $staged );

		$result = Swapper::replace( $id, $staged, false );

		$this->assertIsArray( $result );
		$this->assertSame( $url, wp_get_attachment_url( $id ) );
		$this->assertSame( $newhash, md5_file( get_attached_file( $id ) ) );
	}

	public function test_core_editor_backups_are_moved_away(): void {
		$id    = $this->attachment();
		$dir   = dirname( get_attached_file( $id ) );
		$extra = $dir . '/photo-e12345.jpg';
		copy( get_attached_file( $id ), $extra );
		update_post_meta( $id, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => 'photo-e12345.jpg' ) ) );

		$this->assertIsArray( Swapper::replace( $id, $this->staged( 1000, 750 ), false ) );

		$this->assertSame( '', get_post_meta( $id, '_wp_attachment_backup_sizes', true ) );
		$this->assertFileDoesNotExist( $extra );
		$this->assertFileExists( Store::folder_path( $id ) . '/photo-e12345.jpg' );
	}

	public function test_second_replace_needs_confirmation_and_discarding_removes_the_older_folder(): void {
		$id = $this->attachment();
		$this->assertIsArray( Swapper::replace( $id, $this->staged( 1000, 750 ), false ) );
		$first  = Store::folder_path( $id );
		$staged = $this->staged( 900, 700 );

		$refused = Swapper::replace( $id, $staged, false );
		$this->assertWPError( $refused );
		$this->assertSame( 'perfreplace_confirm_older', $refused->get_error_code() );
		$data = $refused->get_error_data();
		$this->assertSame( basename( get_attached_file( $id ) ), $data['name'] );
		$this->assertGreaterThan( 0, $data['bytes'] );
		$this->assertFileExists( $staged );
		$this->assertDirectoryExists( $first );

		$this->assertIsArray( Swapper::replace( $id, $staged, true ) );
		$this->assertDirectoryDoesNotExist( $first );
		$this->assertDirectoryExists( Store::folder_path( $id ) );
	}

	public function test_a_running_replace_refuses_a_second(): void {
		$id = $this->attachment();
		Journal::begin( $id, array() );
		$result = Swapper::replace( $id, $this->staged( 1000, 750 ), false );
		$this->assertWPError( $result );
		$this->assertSame( 'perfreplace_running', $result->get_error_code() );
		$this->assertTrue( Journal::exists( $id ) );
	}

	public function test_replace_returns_caches_and_fires_action_once(): void {
		$id    = $this->attachment();
		$fired = 0;
		add_action(
			'perfreplace_replaced',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		add_filter( 'perfreplace_page_caches', '__return_empty_array' );
		$result = Swapper::replace( $id, $this->staged( 1000, 750 ), false );
		remove_all_filters( 'perfreplace_page_caches' );
		remove_all_actions( 'perfreplace_replaced' );
		$this->assertIsArray( $result );
		$this->assertSame( array(), $result['caches'] );
		$this->assertSame( 1, $fired );
	}

	public function test_query_budget(): void {
		global $wpdb;
		$id     = $this->attachment();
		$staged = $this->staged( 1000, 750 );
		$start  = 0;
		$inside = 0;
		add_action(
			'perfreplace_swap_step',
			static function ( $step ) use ( &$start, $wpdb ) {
				if ( 4 === $step ) {
					$start = $wpdb->num_queries; // Generation runs next.
				}
			}
		);
		add_filter(
			'wp_generate_attachment_metadata',
			static function ( $meta ) use ( &$start, &$inside, $wpdb ) {
				$inside = $wpdb->num_queries - $start;
				return $meta;
			}
		);
		$before = $wpdb->num_queries;
		$this->assertIsArray( Swapper::replace( $id, $staged, false ) );
		$own = $wpdb->num_queries - $before - $inside;
		$this->assertLessThanOrEqual( 30, $own, "The replace made $own queries beyond the generation's own." );
	}
}
