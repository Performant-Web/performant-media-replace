<?php
/**
 * Covers Lifecycle: activation, deactivation, the multisite schedule and attachment clean-up.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Lifecycle;
use Performant\MediaReplace\Sizes\OldNames;
use Performant\MediaReplace\Versions\Store;
use WP_UnitTestCase;

/**
 * Lifecycle events.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		wp_clear_scheduled_hook( Lifecycle::DAILY_HOOK );
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function attachment( string $file ): int {
		return self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_mime_type' => 'image/jpeg',
			)
		);
	}

	private function record( int $id, string $folder, string $file ): void {
		Store::save(
			$id,
			array(
				'folder'        => basename( $folder ),
				'attached_file' => $file,
			)
		);
	}

	private function event_count(): int {
		$count = 0;
		foreach ( (array) _get_cron_array() as $events ) {
			$count += isset( $events[ Lifecycle::DAILY_HOOK ] ) ? count( $events[ Lifecycle::DAILY_HOOK ] ) : 0;
		}
		return $count;
	}

	public function test_activation_sets_up_folder_option_and_one_event() {
		Lifecycle::activate();
		Lifecycle::activate();

		$this->assertFileExists( Store::base_dir() . '/index.php' );
		$this->assertFileExists( Store::base_dir() . '/.htaccess' );
		$this->assertSame( PERFREPLACE_VERSION, get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertArrayNotHasKey( Lifecycle::VERSION_OPTION, wp_load_alloptions( true ) );
		$this->assertSame( 1, $this->event_count() );
	}

	public function test_deactivation_unschedules_and_keeps_everything() {
		Lifecycle::activate();
		$id     = $this->attachment( 'x.jpg' );
		$folder = Store::create_folder( $id );
		$this->record( $id, $folder, 'x.jpg' );

		Lifecycle::deactivate();

		$this->assertSame( 0, $this->event_count() );
		$this->assertDirectoryExists( $folder );
		$this->assertNotEmpty( get_post_meta( $id, Store::META_KEY, true ) );
		$this->assertSame( PERFREPLACE_VERSION, get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_deleting_an_attachment_removes_only_its_previous_files() {
		$dir = wp_upload_dir()['basedir'] . '/2026/01';
		wp_mkdir_p( $dir );
		$other = $this->attachment( '2026/01/other.jpg' );
		$id    = $this->attachment( '2026/01/a.jpg' );
		$mine  = Store::create_folder( $id );
		$keep  = Store::create_folder( $other );
		file_put_contents( $mine . '/old.jpg', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Fixture.
		$this->record( $id, $mine, '2026/01/a.jpg' );
		$this->record( $other, $keep, '2026/01/other.jpg' );
		file_put_contents( $dir . '/a-300x200.jpg', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Fixture.
		update_post_meta( $id, OldNames::META_KEY, array( '2026/01/a-300x200.jpg' ) );

		wp_delete_attachment( $id, true );

		$this->assertDirectoryDoesNotExist( $mine );
		$this->assertFileDoesNotExist( $dir . '/a-300x200.jpg' );
		$this->assertDirectoryExists( $keep );
	}

	/**
	 * A site with no event gets one from its own admin_init, and no other site does.
	 */
	public function test_admin_init_schedules_the_event_for_the_current_site_only() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		$this->assertSame( 0, $this->event_count() );
		$this->assertNotFalse( has_action( 'admin_init', array( Lifecycle::class, 'ensure_scheduled' ) ) );
		Lifecycle::ensure_scheduled();
		$this->assertSame( 1, $this->event_count() );
		restore_current_blog();
		$this->assertSame( 0, $this->event_count() );
	}
}
