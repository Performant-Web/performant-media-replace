<?php
/**
 * Tests for the previous-file store.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Versions\Store;
use WP_UnitTestCase;

/**
 * Covers Versions\Store.
 */
class StoreTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->clean_base();
	}

	public function tear_down(): void {
		remove_filter( 'wp_delete_file', array( $this, 'keep_file' ) );
		$this->clean_base();
		parent::tear_down();
	}

	private function clean_base(): void {
		$base = Store::base_dir();
		if ( ! is_dir( $base ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}
		rmdir( $base ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	public function test_ensure_base_creates_guard_files_and_keeps_existing_ones() {
		$this->assertTrue( Store::ensure_base() );
		$base = Store::base_dir();
		$this->assertFileExists( $base . '/index.php' );
		$htaccess = (string) file_get_contents( $base . '/.htaccess' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Require all denied', $htaccess );
		$this->assertStringContainsString( 'Deny from all', $htaccess );

		file_put_contents( $base . '/index.php', 'mine' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $base . '/.htaccess', 'mine' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertTrue( Store::ensure_base() );
		$this->assertSame( 'mine', file_get_contents( $base . '/index.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 'mine', file_get_contents( $base . '/.htaccess' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_create_folder_names_are_random_and_guarded() {
		$one = Store::create_folder( 12 );
		$two = Store::create_folder( 12 );
		$this->assertMatchesRegularExpression( '/12-[a-z0-9]{16}$/', $one );
		$this->assertFileExists( $one . '/index.php' );
		$this->assertNotSame( $one, $two );
	}

	public function test_save_measures_bytes_and_get_returns_the_record() {
		$id   = self::factory()->attachment->create();
		$path = $this->folder_with_file( $id, 'photo.jpg', 'abcde' );
		Store::save( $id, $this->record( $path ) );

		$record = Store::get( $id );
		$this->assertSame( basename( $path ), $record['folder'] );
		$this->assertSame( 5 + (int) filesize( $path . '/index.php' ), $record['bytes'] );
		$this->assertTrue( Store::exists( $id ) );
		$this->assertSame( realpath( $path ), Store::folder_path( $id ) );
		$this->assertNull( Store::get( self::factory()->attachment->create() ) );
	}

	public function test_discard_needs_the_file_name() {
		$id   = self::factory()->attachment->create();
		$path = $this->folder_with_file( $id, 'photo.jpg', 'x' );
		Store::save( $id, $this->record( $path ) );

		$wrong = Store::discard( $id, 'wrong.jpg' );
		$this->assertWPError( $wrong );
		$this->assertSame( 'perfreplace_confirm', $wrong->get_error_code() );
		$this->assertDirectoryExists( $path );

		$this->assertTrue( Store::discard( $id, 'photo.jpg' ) );
		$this->assertDirectoryDoesNotExist( $path );
		$this->assertNull( Store::get( $id ) );
		$this->assertSame( 'perfreplace_no_previous', Store::discard( $id, 'photo.jpg' )->get_error_code() );
	}

	public function test_discard_with_folder_deleted_by_hand_removes_the_meta() {
		$id   = self::factory()->attachment->create();
		$path = $this->folder_with_file( $id, 'photo.jpg', 'x' );
		Store::save( $id, $this->record( $path ) );
		Store::delete_for_attachment( $id );
		Store::save( $id, $this->record( $path ) );
		$this->assertNull( Store::folder_path( $id ) );
		$this->assertTrue( Store::discard( $id, 'photo.jpg' ) );
		$this->assertNull( Store::get( $id ) );
	}

	public function test_a_folder_outside_the_base_is_never_deleted() {
		$id      = self::factory()->attachment->create();
		$outside = dirname( Store::base_dir() ) . '/outside-x';
		wp_mkdir_p( $outside );
		file_put_contents( $outside . '/keep.txt', 'keep' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		Store::ensure_base();
		$record           = $this->record( Store::base_dir() . '/x' );
		$record['folder'] = '../outside-x';
		Store::save( $id, $record );

		$this->assertNull( Store::folder_path( $id ) );
		$this->assertTrue( Store::discard( $id, 'photo.jpg' ) );
		$this->assertFileExists( $outside . '/keep.txt' );
		wp_delete_file( $outside . '/keep.txt' );
		rmdir( $outside ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	public function test_delete_for_attachment_and_totals() {
		$one = self::factory()->attachment->create();
		$two = self::factory()->attachment->create();
		$p1  = $this->folder_with_file( $one, 'a.jpg', '123' );
		$p2  = $this->folder_with_file( $two, 'b.jpg', '45678' );
		Store::save( $one, $this->record( $p1 ) );
		Store::save( $two, $this->record( $p2 ) );

		$expected = Store::get( $one )['bytes'] + Store::get( $two )['bytes'];
		$this->assertSame(
			array(
				'count' => 2,
				'bytes' => $expected,
			),
			Store::totals()
		);

		Store::delete_for_attachment( $one );
		$this->assertDirectoryDoesNotExist( $p1 );
		$this->assertNull( Store::get( $one ) );
	}

	/**
	 * A file that stays on disk after removal is the failure. The wp_delete_file filter leaves
	 * keep.jpg in place, so the test does not depend on file permissions (root ignores those).
	 */
	public function test_discard_keeps_the_record_when_a_file_cannot_be_removed() {
		$id   = self::factory()->attachment->create();
		$path = $this->folder_with_stuck_file( $id );
		Store::save( $id, $this->record( $path ) );

		$result = Store::discard( $id, 'photo.jpg' );
		$this->assertWPError( $result );
		$this->assertSame( 'perfreplace_discard_failed', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertDirectoryExists( $path );

		$record = Store::get( $id );
		$this->assertNotNull( $record );
		$this->assertSame( (int) filesize( $path . '/locked/keep.jpg' ), $record['bytes'] );
	}

	public function test_delete_for_attachment_reports_false_when_a_file_stays() {
		$id   = self::factory()->attachment->create();
		$path = $this->folder_with_stuck_file( $id );
		Store::save( $id, $this->record( $path ) );

		$this->assertFalse( Store::delete_for_attachment( $id ) );
		$this->assertDirectoryExists( $path );
		$this->assertNull( Store::get( $id ) );
	}

	public function test_delete_for_attachment_reports_true_when_the_folder_is_removed() {
		$id   = self::factory()->attachment->create();
		$path = $this->folder_with_file( $id, 'photo.jpg', 'x' );
		Store::save( $id, $this->record( $path ) );

		$this->assertTrue( Store::delete_for_attachment( $id ) );
		$this->assertDirectoryDoesNotExist( $path );
		$this->assertNull( Store::get( $id ) );
	}

	/**
	 * On multisite, the base folder is under the subsite's own uploads.
	 *
	 * @group ms-required
	 */
	public function test_base_dir_is_under_the_subsites_uploads() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		$uploads = wp_upload_dir( null, false );
		$this->assertSame( $uploads['basedir'] . '/performant-media-replace', Store::base_dir() );
		$this->assertStringContainsString( '/sites/' . $blog . '/', Store::base_dir() );
		restore_current_blog();
	}

	/**
	 * Leaves keep.jpg on disk when the store asks for it to be deleted (WordPress skips the
	 * delete when the filter returns an empty value).
	 *
	 * @param string $file Absolute path the store asked to delete.
	 * @return string
	 */
	public function keep_file( $file ) {
		return 'keep.jpg' === basename( (string) $file ) ? '' : $file;
	}

	private function folder_with_file( int $id, string $name, string $content ): string {
		$path = Store::create_folder( $id );
		file_put_contents( $path . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	/**
	 * A previous-file folder with a file that the store cannot delete (see keep_file()).
	 *
	 * @param int $id Attachment ID.
	 */
	private function folder_with_stuck_file( int $id ): string {
		$path = $this->folder_with_file( $id, 'photo.jpg', 'x' );
		wp_mkdir_p( $path . '/locked' );
		file_put_contents( $path . '/locked/keep.jpg', 'abc' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		add_filter( 'wp_delete_file', array( $this, 'keep_file' ) );
		return $path;
	}

	private function record( string $path ): array {
		return array(
			'folder'        => basename( $path ),
			'metadata'      => array(),
			'attached_file' => '2026/01/photo.jpg',
			'mime_type'     => 'image/jpeg',
			'backup_sizes'  => null,
			'replaced'      => 1700000000,
		);
	}
}
