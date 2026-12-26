<?php
/**
 * Tests for the swap journal.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Journal;
use WP_UnitTestCase;

/**
 * Covers Replace\Journal.
 */
class JournalTest extends WP_UnitTestCase {

	/**
	 * Files made by a test, removed after it.
	 *
	 * @var string[]
	 */
	private $files = array();

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		parent::tear_down();
	}

	private function base(): string {
		$uploads = wp_upload_dir( null, false );
		return $uploads['basedir'];
	}

	private function make_file( string $relative, string $content ): string {
		$path = $this->base() . '/' . $relative;
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->files[] = $path;
		return $path;
	}

	private function saved(): array {
		return array(
			'metadata'      => array(
				'file'  => '2026/12/a.jpg',
				'width' => 10,
			),
			'attached_file' => '2026/12/a.jpg',
			'mime_type'     => 'image/jpeg',
			'backup_sizes'  => array( 'full-orig' => array( 'file' => 'o.jpg' ) ),
		);
	}

	private function attachment(): int {
		$id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $id, '_wp_attachment_metadata', $this->saved()['metadata'] );
		update_post_meta( $id, '_wp_attached_file', '2026/12/a.jpg' );
		update_post_meta( $id, '_wp_attachment_backup_sizes', $this->saved()['backup_sizes'] );
		return $id;
	}

	private function age( int $id, int $seconds ): void {
		$journal            = get_post_meta( $id, Journal::META_KEY, true );
		$journal['updated'] = time() - $seconds;
		update_post_meta( $id, Journal::META_KEY, $journal );
	}

	public function test_second_begin_is_refused() {
		$id = $this->attachment();
		$this->assertTrue( Journal::begin( $id, $this->saved() ) );
		$error = Journal::begin( $id, $this->saved() );
		$this->assertWPError( $error );
		$this->assertSame( 'perfreplace_running', $error->get_error_code() );
		$this->assertSame( 'A replace of this file is already running.', $error->get_error_message() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
	}

	public function test_rollback_puts_everything_back_and_runs_twice() {
		$id   = $this->attachment();
		$a    = $this->make_file( 'jr/a.jpg', 'AAA' );
		$b    = $this->make_file( 'jr/b.jpg', 'BBB' );
		$md5a = md5_file( $a );
		$md5b = md5_file( $b );
		Journal::begin( $id, $this->saved() );

		// Swapper: move both originals aside, create the new file.
		rename( $a, $this->base() . '/jr/prev-a.jpg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		rename( $b, $this->base() . '/jr/prev-b.jpg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$this->files[] = $this->base() . '/jr/prev-a.jpg';
		$this->files[] = $this->base() . '/jr/prev-b.jpg';

		$i = Journal::log( $id, 'move', 'jr/a.jpg', 'jr/prev-a.jpg' );
		Journal::done( $id, $i );
		$i = Journal::log( $id, 'move', 'jr/b.jpg', 'jr/prev-b.jpg' );
		Journal::done( $id, $i );
		$new = $this->make_file( 'jr/new.jpg', 'NEW' );
		$i   = Journal::log( $id, 'create', null, 'jr/new.jpg' );
		Journal::done( $id, $i );

		update_post_meta( $id, '_wp_attachment_metadata', array( 'file' => 'new.jpg' ) );
		update_post_meta( $id, '_wp_attached_file', 'new.jpg' );
		delete_post_meta( $id, '_wp_attachment_backup_sizes' );
		wp_update_post(
			array(
				'ID'             => $id,
				'post_mime_type' => 'image/png',
			)
		);

		Journal::rollback( $id );

		$this->assertSame( $md5a, md5_file( $a ) );
		$this->assertSame( $md5b, md5_file( $b ) );
		$this->assertFileDoesNotExist( $new );
		$saved = $this->saved();
		$this->assertSame( $saved['metadata'], wp_get_attachment_metadata( $id ) );
		$this->assertSame( $saved['attached_file'], get_post_meta( $id, '_wp_attached_file', true ) );
		$this->assertSame( 'image/jpeg', get_post( $id )->post_mime_type );
		$this->assertSame( $saved['backup_sizes'], get_post_meta( $id, '_wp_attachment_backup_sizes', true ) );
		$this->assertSame( '', get_post_meta( $id, Journal::META_KEY, true ) );

		Journal::rollback( $id );
		$this->assertSame( $md5a, md5_file( $a ) );
	}

	public function test_interrupted_journal_is_recovered_after_ten_minutes_only() {
		$old   = $this->attachment();
		$fresh = $this->attachment();
		Journal::begin( $old, $this->saved() );
		Journal::begin( $fresh, $this->saved() );
		$this->age( $old, 11 * MINUTE_IN_SECONDS );
		$this->age( $fresh, 2 * MINUTE_IN_SECONDS );

		$this->assertTrue( Journal::recover_if_interrupted( $old ) );
		$this->assertNotEmpty( get_post_meta( $old, Journal::RECOVERED_KEY, true ) );
		$this->assertSame( '', get_post_meta( $old, Journal::META_KEY, true ) );

		$this->assertFalse( Journal::recover_if_interrupted( $fresh ) );
		$this->assertTrue( Journal::exists( $fresh ) );
		$this->assertSame( '', get_post_meta( $fresh, Journal::RECOVERED_KEY, true ) );
	}

	public function test_recover_stale_takes_twenty_lowest_ids() {
		$ids = array();
		for ( $n = 0; $n < 25; $n++ ) {
			$id = $this->attachment();
			Journal::begin( $id, $this->saved() );
			$this->age( $id, 2 * HOUR_IN_SECONDS );
			$ids[] = $id;
		}
		$this->assertSame( 20, Journal::recover_stale() );
		foreach ( $ids as $n => $id ) {
			$this->assertSame( $n >= 20, Journal::exists( $id ), "Attachment #$n" );
		}
	}

	public function test_log_all_writes_every_step_at_once_or_none() {
		$id = $this->attachment();
		Journal::begin( $id, $this->saved() );
		$this->assertSame( 0, Journal::log_all( $id, array( array( 'create', null, 'jr/a.jpg' ), array( 'move', 'jr/a.jpg', 'jr/b.jpg' ) ) ) );
		$this->assertSame( 2, Journal::log( $id, 'create', null, 'jr/c.jpg' ) );
		$this->assertSame( -1, Journal::log_all( $id, array( array( 'create', null, 'jr/d.jpg' ), array( 'create', null, '../x' ) ) ) );
		$journal = get_post_meta( $id, Journal::META_KEY, true );
		$this->assertCount( 3, $journal['steps'] );
	}

	public function test_step_outside_uploads_is_refused() {
		$id = $this->attachment();
		Journal::begin( $id, $this->saved() );
		$this->assertSame( -1, Journal::log( $id, 'create', null, '../../wp-config.php' ) );
		$this->assertSame( -1, Journal::log( $id, 'move', '../x.jpg', 'jr/y.jpg' ) );
		$this->assertSame( -1, Journal::log( $id, 'create', null, '/etc/passwd' ) );

		// A tampered journal is never acted on either.
		$outside = dirname( $this->base() ) . '/perfreplace-outside.txt';
		file_put_contents( $outside, 'keep' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->files[] = $outside;

		$journal            = get_post_meta( $id, Journal::META_KEY, true );
		$journal['steps'][] = array(
			'op'   => 'create',
			'from' => null,
			'to'   => '../perfreplace-outside.txt',
			'done' => true,
		);
		update_post_meta( $id, Journal::META_KEY, $journal );
		Journal::rollback( $id );
		$this->assertFileExists( $outside );
	}
}
