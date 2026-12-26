<?php
/**
 * A replace writes nothing outside the attachment's own meta (SPEC §7, Must never 4).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Swapper;

require_once __DIR__ . '/SwapperTestCase.php';

/**
 * Covers Replace\Swapper's reach.
 */
class ContentUntouchedTest extends SwapperTestCase {

	private function snapshot( int $id ): array {
		global $wpdb;
		$own = "'_wp_attachment_metadata','_wp_attached_file','_wp_attachment_backup_sizes','_perfreplace_previous','_perfreplace_old_names','_perfreplace_journal','_perfreplace_recovered'";
		return array(
			'posts'    => $wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE ID <> {$id} ORDER BY ID", ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			'postmeta' => $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} WHERE NOT (post_id = {$id} AND meta_key IN ({$own})) ORDER BY meta_id", ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			'options'  => $wpdb->get_results( "SELECT * FROM {$wpdb->options} WHERE option_name NOT LIKE '\_transient%' AND option_name NOT LIKE '\_site\_transient%' ORDER BY option_id", ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		);
	}

	public function test_a_replace_changes_nothing_outside_the_attachment(): void {
		$id = $this->attachment();
		self::factory()->post->create( array( 'post_content' => wp_get_attachment_url( $id ) ) );
		$staged = $this->staged( 1000, 750 );
		$before = $this->snapshot( $id );

		$this->assertIsArray( Swapper::replace( $id, $staged, false ) );

		$this->assertSame( $before, $this->snapshot( $id ) );
	}
}
