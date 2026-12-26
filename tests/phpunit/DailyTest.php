<?php
/**
 * Covers the daily event.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Journal;
use Performant\MediaReplace\Replace\Staging;
use WP_UnitTestCase;

/**
 * The daily sweep is bounded per run.
 */
class DailyTest extends WP_UnitTestCase {

	public function test_daily_deletes_100_staged_files_and_recovers_20_journals_per_run() {
		$dir = Staging::dir();
		wp_mkdir_p( $dir );
		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			if ( is_file( $file ) && 'index.php' !== basename( $file ) ) {
				wp_delete_file( $file );
			}
		}
		for ( $i = 0; $i < 105; $i++ ) {
			$file = sprintf( '%s/old-%03d.jpg', $dir, $i );
			file_put_contents( $file, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Fixture.
			touch( $file, time() - 25 * HOUR_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Fixture.
		}
		$ids = array();
		for ( $i = 0; $i < 22; $i++ ) {
			$id    = self::factory()->attachment->create_object(
				array(
					'file'           => "j$i.jpg",
					'post_mime_type' => 'image/jpeg',
				)
			);
			$ids[] = $id;
			Journal::begin( $id, array() );
			$journal            = get_post_meta( $id, Journal::META_KEY, true );
			$journal['updated'] = time() - 2 * HOUR_IN_SECONDS;
			update_post_meta( $id, Journal::META_KEY, $journal );
		}

		do_action( 'perfreplace_daily' );

		$this->assertCount( 5, array_filter( (array) glob( $dir . '/old-*' ) ) );
		$left = array_filter( $ids, static fn( $id ) => Journal::exists( $id ) );
		$this->assertSame( array_slice( $ids, 20 ), array_values( $left ) );

		do_action( 'perfreplace_daily' );

		$this->assertCount( 0, array_filter( (array) glob( $dir . '/old-*' ) ) );
		$this->assertFalse( Journal::exists( $ids[21] ) );
	}
}
