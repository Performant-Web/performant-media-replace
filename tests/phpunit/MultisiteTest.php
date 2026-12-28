<?php
/**
 * Covers replace, restore, discard and the daily event on a multisite subsite (SPEC §11, §12, §14).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Journal;
use Performant\MediaReplace\Replace\Swapper;
use Performant\MediaReplace\Versions\Restorer;
use Performant\MediaReplace\Versions\Store;
use WP_REST_Request;
use WP_REST_Server;

require_once __DIR__ . '/SwapperTestCase.php';

/**
 * Each site keeps its own uploads, previous files and journals. Runs in bin/check's multisite pass.
 *
 * @group ms-required
 */
class MultisiteTest extends SwapperTestCase {

	public function tear_down(): void {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		parent::tear_down();
	}

	/**
	 * Skip on a single-site run; otherwise make a subsite the current user administers.
	 */
	private function subsite(): int {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		return self::factory()->blog->create( array( 'user_id' => get_current_user_id() ) );
	}

	/**
	 * Route tests dispatched against the current site.
	 */
	private function rest(): void {
		$GLOBALS['wp_rest_server'] = new WP_REST_Server(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
	}

	/**
	 * Attachment record shaped like the one the Swapper saves.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,mixed>
	 */
	private function saved_for( int $id ): array {
		return array(
			'metadata'      => wp_get_attachment_metadata( $id ),
			'attached_file' => get_post_meta( $id, '_wp_attached_file', true ),
			'mime_type'     => 'image/jpeg',
			'backup_sizes'  => array(),
		);
	}

	/**
	 * Age a journal so the daily sweep treats it as stale.
	 *
	 * @param int $id      Attachment ID.
	 * @param int $seconds Seconds since the journal was last written.
	 */
	private function age_journal( int $id, int $seconds ): void {
		$journal            = get_post_meta( $id, Journal::META_KEY, true );
		$journal['updated'] = time() - $seconds;
		update_post_meta( $id, Journal::META_KEY, $journal );
	}

	/**
	 * An attachment on the current site that takes the given ID. Each site numbers its own posts,
	 * so a subsite attachment only shares the main site's ID when it is asked for explicitly.
	 *
	 * @param int $id Wanted attachment ID.
	 */
	private function attachment_with_id( int $id ): int {
		$upload = wp_upload_bits( 'photo-' . wp_generate_password( 6, false ) . '.jpg', null, (string) file_get_contents( $this->jpeg( 800, 600 ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A temp file we made.
		$this->assertFalse( $upload['error'], 'Precondition: the test photo is stored.' );
		$new = wp_insert_attachment(
			array(
				'import_id'      => $id,
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'photo',
				'post_status'    => 'inherit',
			),
			$upload['file']
		);
		$this->assertIsInt( $new );
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $new, wp_generate_attachment_metadata( $new, $upload['file'] ) );
		return $new;
	}

	public function test_replace_on_a_subsite_stays_in_its_own_uploads(): void {
		$main_basedir = wp_get_upload_dir()['basedir'];
		$blog         = $this->subsite();
		switch_to_blog( $blog );
		$this->assertNotSame( $main_basedir, wp_get_upload_dir()['basedir'], 'Precondition: the sites have different uploads folders, so the checks below mean something.' );
		$id  = $this->attachment( 800, 600 );
		$url = wp_get_attachment_url( $id );

		$this->assertNotWPError( Swapper::replace( $id, $this->staged( 1000, 750 ), false ) );

		$this->assertSame( $url, wp_get_attachment_url( $id ), 'The address does not change.' );
		$this->assertStringContainsString( '/sites/' . $blog . '/', $url );
		$folder = Store::folder_path( $id );
		$this->assertNotNull( $folder );
		$this->assertStringContainsString( '/sites/' . $blog . '/performant-media-replace/', $folder );
		restore_current_blog();
	}

	public function test_status_on_a_subsite_refuses_a_main_site_attachment(): void {
		$main = $this->attachment();
		$blog = $this->subsite();
		switch_to_blog( $blog );
		$this->assertNull( get_post( $main ), 'The ID must not exist on the subsite for this check to mean anything.' );
		$this->rest();

		$request  = new WP_REST_Request( 'GET', '/performant-media-replace/v1/attachments/' . $main . '/status' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 404, $response->get_status() );
		restore_current_blog();
	}

	public function test_totals_count_only_the_current_sites_previous_files(): void {
		$main = $this->attachment();
		$this->assertNotWPError( Swapper::replace( $main, $this->staged( 1000, 750 ), false ) );
		$this->assertSame( 1, Store::totals()['count'] );

		$blog = $this->subsite();
		switch_to_blog( $blog );
		$this->assertSame( 0, Store::totals()['count'], 'The main site\'s previous file is not counted here.' );
		$sub = $this->attachment();
		$this->assertNotWPError( Swapper::replace( $sub, $this->staged( 1000, 750 ), false ) );
		$this->assertSame( 1, Store::totals()['count'] );
		restore_current_blog();

		$this->assertSame( 1, Store::totals()['count'], 'The subsite\'s previous file is not counted on the main site.' );
	}

	public function test_daily_event_on_a_subsite_recovers_only_its_own_journal(): void {
		$main = $this->attachment();
		$blog = $this->subsite();
		switch_to_blog( $blog );
		$sub = $this->attachment();
		if ( $sub === $main ) {
			$sub = $this->attachment();
		}
		$this->assertNotSame( $main, $sub, 'Precondition: the two attachments have different IDs, so the checks below can tell the sites apart.' );
		restore_current_blog();

		Journal::begin( $main, $this->saved_for( $main ) );
		$this->age_journal( $main, 2 * HOUR_IN_SECONDS );
		$this->assertTrue( Journal::exists( $main ), 'Precondition: the main site\'s stale journal exists before the daily event.' );

		switch_to_blog( $blog );
		Journal::begin( $sub, $this->saved_for( $sub ) );
		$this->age_journal( $sub, 2 * HOUR_IN_SECONDS );
		$this->assertTrue( Journal::exists( $sub ), 'Precondition: the subsite\'s stale journal exists before the daily event.' );

		do_action( 'perfreplace_daily' );

		$this->assertFalse( Journal::exists( $sub ), 'The subsite\'s stale journal is recovered.' );
		$this->assertNotEmpty( get_post_meta( $sub, Journal::RECOVERED_KEY, true ) );
		restore_current_blog();

		$this->assertTrue( Journal::exists( $main ), 'The main site\'s journal is not touched from the subsite.' );
		$this->assertSame( '', get_post_meta( $main, Journal::RECOVERED_KEY, true ) );
	}

	public function test_restore_then_discard_on_a_subsite_leave_the_main_site_alone(): void {
		$main = $this->attachment();
		$this->assertNotWPError( Swapper::replace( $main, $this->staged( 1000, 750 ), false ) );
		$main_record = Store::get( $main );
		$main_folder = Store::folder_path( $main );
		$this->assertIsArray( $main_record, 'Precondition: the main site keeps a previous record.' );
		$this->assertNotNull( $main_folder, 'Precondition: the main site keeps a previous folder.' );
		$this->assertDirectoryExists( $main_folder, 'Precondition: the main site\'s previous folder exists.' );

		$blog = $this->subsite();
		switch_to_blog( $blog );
		$sub = $this->attachment_with_id( $main );
		$this->assertSame( $main, $sub, 'Precondition: the subsite attachment has the main site\'s ID, so a leak into the main site would show.' );
		$this->assertNotWPError( Swapper::replace( $sub, $this->staged( 1000, 750 ), false ) );
		$this->assertNotWPError( Restorer::restore( $sub ) );
		$name = wp_basename( Store::get( $sub )['attached_file'] );
		$this->assertTrue( Store::discard( $sub, $name ) );
		restore_current_blog();

		$this->assertSame( $main_record, Store::get( $main ) );
		$this->assertSame( $main_folder, Store::folder_path( $main ) );
		$this->assertDirectoryExists( $main_folder );
	}
}
