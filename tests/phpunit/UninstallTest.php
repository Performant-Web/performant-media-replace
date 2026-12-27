<?php
/**
 * Covers uninstall.php and the "Keep data" choice (SPEC §14, §15 item 4, §11, Must never 1).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Exception;
use Performant\MediaReplace\Lifecycle;
use Performant\MediaReplace\Replace\Journal;
use Performant\MediaReplace\Replace\Swapper;
use Performant\MediaReplace\Sizes\OldNames;
use Performant\MediaReplace\Versions\Store;

require_once __DIR__ . '/SwapperTestCase.php';

/**
 * Uninstall cleanup and the keep-data handler.
 */
class UninstallTest extends SwapperTestCase {

	const META_KEYS = array( '_perfreplace_previous', '_perfreplace_old_names', '_perfreplace_journal', '_perfreplace_recovered' );

	public function tear_down(): void {
		unset( $_POST['perfreplace_keep_data'], $_REQUEST['_wpnonce'] );
		remove_all_filters( 'wp_die_handler' );
		remove_all_filters( 'wp_redirect' );
		parent::tear_down();
	}

	private function run_uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'performant-media-replace/performant-media-replace.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's name, as WordPress defines it before uninstall.php.
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	/**
	 * An attachment with a previous file, an old-name file, a staged file, the other two meta keys,
	 * both options and the event, as a site that used the plugin has them.
	 *
	 * @return array{id:int,current:string,sizes:string[],old_name:string,folder:string,staged:string}
	 */
	private function used_site(): array {
		Lifecycle::activate();
		$id     = $this->attachment();
		$folder = Store::create_folder( $id );
		$this->assertIsString( $folder );
		file_put_contents( $folder . '/old.jpg', 'previous' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		Store::save(
			$id,
			array(
				'folder'        => basename( $folder ),
				'attached_file' => 'old.jpg',
			)
		);
		$current  = get_attached_file( $id );
		$old_name = dirname( $current ) . '/old-name-150x150.jpg';
		copy( $current, $old_name );
		update_post_meta( $id, OldNames::META_KEY, array( _wp_relative_upload_path( $old_name ) ) );
		update_post_meta( $id, Journal::RECOVERED_KEY, time() );
		// A journal with no steps yet, as a swap that stopped right after taking the lock leaves.
		Journal::begin(
			$id,
			array(
				'metadata'      => wp_get_attachment_metadata( $id ),
				'attached_file' => get_post_meta( $id, '_wp_attached_file', true ),
				'mime_type'     => get_post_mime_type( $id ),
			)
		);
		update_option( Lifecycle::KEEP_OPTION, '0', false );
		$sizes = array();
		foreach ( wp_get_attachment_metadata( $id )['sizes'] as $size ) {
			$sizes[] = dirname( $current ) . '/' . $size['file'];
		}
		return array(
			'id'       => $id,
			'current'  => $current,
			'sizes'    => $sizes,
			'old_name' => $old_name,
			'folder'   => $folder,
			'staged'   => $this->staged( 100, 100 ),
		);
	}

	private function has_event(): bool {
		return false !== wp_next_scheduled( Lifecycle::DAILY_HOOK );
	}

	public function test_uninstall_removes_our_data_and_leaves_the_files_pages_use(): void {
		$site = $this->used_site();
		$this->assertTrue( $this->has_event() );
		$this->assertNotEmpty( $site['sizes'] );

		$this->run_uninstall();

		$this->assertDirectoryDoesNotExist( Store::base_dir() );
		$this->assertFileDoesNotExist( $site['staged'] );
		foreach ( self::META_KEYS as $key ) {
			$this->assertSame( '', get_post_meta( $site['id'], $key, true ), $key );
		}
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertFalse( get_option( Lifecycle::KEEP_OPTION ) );
		$this->assertFalse( $this->has_event() );
		$this->assertFileExists( $site['current'] );
		foreach ( $site['sizes'] as $size ) {
			$this->assertFileExists( $size );
		}
		$this->assertFileExists( $site['old_name'] );
	}

	public function test_keep_data_leaves_everything(): void {
		$site = $this->used_site();
		update_option( Lifecycle::KEEP_OPTION, '1', false );
		$before = array();
		foreach ( self::META_KEYS as $key ) {
			$before[ $key ] = get_post_meta( $site['id'], $key, true );
		}

		$this->run_uninstall();

		$this->assertDirectoryExists( $site['folder'] );
		$this->assertFileExists( $site['staged'] );
		foreach ( self::META_KEYS as $key ) {
			$this->assertSame( $before[ $key ], get_post_meta( $site['id'], $key, true ), $key );
		}
		$this->assertSame( PERFREPLACE_VERSION, get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertSame( '1', get_option( Lifecycle::KEEP_OPTION ) );
		$this->assertTrue( $this->has_event() );
	}

	public function test_an_interrupted_swap_is_put_back_before_the_folder_goes(): void {
		$id   = $this->attachment();
		$hash = md5_file( get_attached_file( $id ) );
		$meta = wp_get_attachment_metadata( $id );
		add_action(
			'perfreplace_swap_step',
			static function ( $step ) {
				if ( 4 === $step ) {
					throw new \RuntimeException( 'interrupted' );
				}
			}
		);
		try {
			Swapper::run_steps( $id, $this->staged( 1000, 750, 0x00FF00 ), false );
			$this->fail( 'The seam did not throw.' );
		} catch ( \RuntimeException $e ) {
			$this->assertTrue( Journal::exists( $id ) );
		}
		$this->assertNotSame( $hash, md5_file( get_attached_file( $id ) ), 'the new file is in place mid-swap' );

		$this->run_uninstall();

		clean_post_cache( $id );
		$this->assertSame( $hash, md5_file( get_attached_file( $id ) ) );
		$this->assertSame( $meta, wp_get_attachment_metadata( $id ) );
		$this->assertDirectoryDoesNotExist( Store::base_dir() );
		$this->assertSame( '', get_post_meta( $id, Journal::META_KEY, true ) );
	}

	public function test_multisite_cleans_only_the_sites_that_do_not_keep_data(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$main = $this->used_site();
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		$other = $this->used_site();
		update_option( Lifecycle::KEEP_OPTION, '1', false );
		restore_current_blog();

		$this->run_uninstall();

		$this->assertDirectoryDoesNotExist( Store::base_dir() );
		$this->assertSame( '', get_post_meta( $main['id'], Store::META_KEY, true ) );
		switch_to_blog( $blog );
		$this->assertDirectoryExists( $other['folder'] );
		$this->assertNotSame( '', get_post_meta( $other['id'], Store::META_KEY, true ) );
		$this->assertSame( '1', get_option( Lifecycle::KEEP_OPTION ) );
		restore_current_blog();
	}

	/**
	 * Post the keep-data form and report the status and where it went.
	 *
	 * @param bool $nonce Whether to send a valid nonce.
	 * @return array{status:int,location:string}
	 */
	private function post_keep_data( bool $nonce ): array {
		$_POST['perfreplace_keep_data'] = '1';
		$_REQUEST['_wpnonce']           = $nonce ? wp_create_nonce( Lifecycle::KEEP_OPTION ) : '';
		$result                         = array(
			'status'   => 0,
			'location' => '',
		);
		add_filter(
			'wp_die_handler',
			static function () use ( &$result ) {
				return static function ( $message, $title, $args ) use ( &$result ) {
					$result['status'] = (int) ( $args['response'] ?? 500 );
					throw new Exception( 'died' );
				};
			}
		);
		add_filter(
			'wp_redirect',
			static function ( $location ) use ( &$result ) {
				$result['status']   = 302;
				$result['location'] = (string) $location;
				throw new Exception( 'redirected' );
			}
		);
		try {
			do_action( 'admin_post_perfreplace_keep_data' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's admin-post hook for our action.
		} catch ( Exception $e ) {
			unset( $e );
		}
		return $result;
	}

	private function administrator(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		wp_set_current_user( $user );
	}

	public function test_an_administrator_saves_keep_data_with_autoload_off(): void {
		$this->administrator();

		$result = $this->post_keep_data( true );

		$this->assertSame( 302, $result['status'] );
		$this->assertStringContainsString( 'perfreplace_saved=1', $result['location'] );
		$this->assertSame( '1', get_option( Lifecycle::KEEP_OPTION ) );
		$this->assertArrayNotHasKey( Lifecycle::KEEP_OPTION, wp_load_alloptions( true ) );
	}

	public function test_an_editor_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$result = $this->post_keep_data( true );

		$this->assertSame( 403, $result['status'] );
		$this->assertFalse( get_option( Lifecycle::KEEP_OPTION ) );
	}

	public function test_a_missing_nonce_is_refused(): void {
		$this->administrator();

		$result = $this->post_keep_data( false );

		$this->assertSame( 403, $result['status'] );
		$this->assertFalse( get_option( Lifecycle::KEEP_OPTION ) );
	}
}
