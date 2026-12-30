<?php
/**
 * Restorer tests.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Swapper;
use Performant\MediaReplace\Versions\Restorer;
use Performant\MediaReplace\Versions\Store;

/**
 * Restore swaps the previous file back and can be undone.
 */
final class RestorerTest extends SwapperTestCase {

	private function replaced(): array {
		$id   = $this->attachment( 800, 600 );
		$path = get_attached_file( $id );
		$a    = md5_file( $path );
		$r    = Swapper::replace( $id, $this->staged( 1000, 750 ), false );
		$this->assertIsArray( $r );
		return array( $id, $path, $a, md5_file( $path ) );
	}

	private function folders( int $id ): array {
		$found = glob( Store::base_dir() . '/' . $id . '-*' );
		return false === $found ? array() : $found;
	}

	public function test_restore_sets_the_modified_date_and_keeps_the_upload_date(): void {
		list( $id ) = $this->replaced();
		$this->backdate( $id );

		$result = Restorer::restore( $id, false );

		$this->assertIsArray( $result );
		$dates = $this->post_dates( $id );
		$this->assertGreaterThanOrEqual( time() - 5, strtotime( $dates['post_modified_gmt'] . ' UTC' ) );
		$this->assertSame( '2020-01-01 00:00:00', $dates['post_date_gmt'] );
	}

	public function test_restore_brings_back_and_can_be_undone(): void {
		list( $id, $path, $a, $b ) = $this->replaced();
		$fired                     = 0;
		$count                     = static function ( $i, $o, $n, $ctx ) use ( &$fired ): void {
			if ( 'restore' === $ctx ) {
				++$fired;
			}
		};
		add_action( 'perfreplace_replaced', $count, 10, 4 );
		$before = count( $this->folders( $id ) );
		$r      = Restorer::restore( $id );
		$this->assertIsArray( $r );
		$this->assertSame( 1, $fired );
		$this->assertSame( $a, md5_file( $path ) );
		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( 800, $meta['width'] );
		foreach ( $meta['sizes'] as $size ) {
			$this->assertFileExists( dirname( $path ) . '/' . $size['file'] );
		}
		$this->assertCount( $before, $this->folders( $id ) );
		$this->assertSame( $b, md5_file( Store::folder_path( $id ) . '/' . wp_basename( $path ) ) );

		$this->assertIsArray( Restorer::restore( $id ) );
		$this->assertSame( $b, md5_file( $path ) );
		$this->assertCount( $before, $this->folders( $id ) );
	}

	public function test_refusals(): void {
		$id  = $this->attachment();
		$err = Restorer::restore( $id );
		$this->assertSame( 'perfreplace_no_previous', $err->get_error_code() );
		$this->assertSame( 404, $err->get_error_data()['status'] );

		list( $id, $path, , $b ) = $this->replaced();
		$record                  = Store::get( $id );
		Store::delete_for_attachment( $id );
		update_post_meta( $id, Store::META_KEY, $record );
		$err = Restorer::restore( $id );
		$this->assertSame( 'perfreplace_previous_missing', $err->get_error_code() );
		$this->assertSame( 410, $err->get_error_data()['status'] );
		$this->assertSame( $b, md5_file( $path ) );
	}

	public function test_author_cannot_restore_others(): void {
		list( $id ) = $this->replaced();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$err = Restorer::restore( $id );
		$this->assertSame( 403, $err->get_error_data()['status'] );
	}

	public function test_failed_step_changes_nothing(): void {
		list( $id, $path, , $b ) = $this->replaced();
		$record                  = Store::get( $id );
		$fail                    = static function ( $step ): void {
			if ( 4 === $step ) {
				throw new \RuntimeException( 'boom' );
			}
		};
		add_action( 'perfreplace_swap_step', $fail );
		$err = Restorer::restore( $id );
		$this->assertSame( 'perfreplace_step', $err->get_error_code() );
		$this->assertSame( $b, md5_file( $path ) );
		$this->assertSame( $record['folder'], Store::get( $id )['folder'] );
		$this->assertFileExists( Store::folder_path( $id ) . '/' . wp_basename( $path ) );
	}
}
