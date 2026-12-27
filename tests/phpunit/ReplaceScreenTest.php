<?php
/**
 * Covers Admin\ReplaceScreen (SPEC §9 #2, F1, F2, F5, §10).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Exception;
use Performant\MediaReplace\Admin\ReplaceScreen;
use Performant\MediaReplace\Replace\Journal;
use Performant\MediaReplace\Versions\Store;
use WP_UnitTestCase;

/**
 * The hidden screen: who may open it and the states that need no upload.
 */
class ReplaceScreenTest extends WP_UnitTestCase {

	/**
	 * Files made by a test.
	 *
	 * @var string[]
	 */
	private $files = array();

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		$_GET = array();
		wp_dequeue_script( 'perfreplace-screen' );
		wp_dequeue_script( 'perfreplace-previous' );
		wp_dequeue_style( 'perfreplace-screen' );
		parent::tear_down();
	}

	private function attachment( int $author, bool $with_file = true ): int {
		$uploads = wp_upload_dir( null, false );
		$name    = 'perfreplace-screen-' . wp_generate_password( 6, false ) . '.jpg';
		$id      = self::factory()->attachment->create_object(
			$name,
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_author'    => $author,
			)
		);
		$path    = $uploads['basedir'] . '/' . $name;
		if ( $with_file ) {
			file_put_contents( $path, 'jpeg bytes' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$this->files[] = $path;
		}
		return $id;
	}

	/**
	 * Open the screen as the request would. Returns the status a wp_die() would send, or the page HTML.
	 *
	 * @param int|string $id    The attachment parameter.
	 * @param bool       $nonce Whether to send a valid nonce.
	 * @return array{status:int,html:string}
	 */
	private function open( $id, bool $nonce = true ): array {
		$_GET['attachment']   = (string) $id;
		$_REQUEST['_wpnonce'] = $nonce ? wp_create_nonce( 'perfreplace_screen_' . $id ) : 'bad';
		$status               = 200;
		add_filter(
			'wp_die_handler',
			static function () use ( &$status ) {
				return static function ( $message, $title, $args ) use ( &$status ) {
					$status = (int) ( $args['response'] ?? 500 );
					throw new Exception( wp_strip_all_tags( is_string( $message ) ? $message : '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				};
			}
		);
		ob_start();
		try {
			ReplaceScreen::load();
			ReplaceScreen::render();
			$html = (string) ob_get_clean();
		} catch ( Exception $e ) {
			ob_end_clean();
			$html = $e->getMessage();
		}
		return array(
			'status' => $status,
			'html'   => $html,
		);
	}

	public function test_an_author_cannot_open_another_users_attachment() {
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$id    = $this->attachment( $owner );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$page = $this->open( $id );

		$this->assertSame( 403, $page['status'] );
		$this->assertStringContainsString( "You can't replace this file", html_entity_decode( $page['html'], ENT_QUOTES ) );
	}

	public function test_the_keep_data_section_shows_for_users_who_can_delete_plugins() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		wp_set_current_user( $user );
		update_option( 'perfreplace_keep_data', '1', false );
		$id                        = $this->attachment( $user );
		$_GET['perfreplace_saved'] = '1';

		$html = $this->open( $id )['html'];

		$this->assertStringContainsString( 'Plugin data', $html );
		$this->assertStringContainsString( 'Keep previous files and records when the plugin is deleted', $html );
		$this->assertStringContainsString( 'name="action" value="perfreplace_keep_data"', $html );
		$this->assertMatchesRegularExpression( '/name="perfreplace_keep_data" value="1"\s+checked/', $html );
		$this->assertStringContainsString( '<div class="notice notice-success inline"><p>Saved.</p></div>', $html );
	}

	public function test_the_keep_data_section_is_hidden_from_editors() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$id = $this->attachment( get_current_user_id() );

		$page = $this->open( $id );

		$this->assertSame( 200, $page['status'] );
		$this->assertStringNotContainsString( 'Plugin data', $page['html'] );
	}

	public function test_a_bad_nonce_gets_403() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->attachment( get_current_user_id() );

		$this->assertSame( 403, $this->open( $id, false )['status'] );
	}

	public function test_a_deleted_attachment_gets_404() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->attachment( get_current_user_id() );
		wp_delete_attachment( $id, true );

		$page = $this->open( $id );

		$this->assertSame( 404, $page['status'] );
		$this->assertStringContainsString( 'This file no longer exists.', $page['html'] );
	}

	public function test_a_missing_local_file_is_refused_without_an_upload_control() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->attachment( get_current_user_id(), false );

		$page = $this->open( $id );

		$this->assertSame( 200, $page['status'] );
		$this->assertStringContainsString( 'This file is not stored on this server. Replace it where it is stored.', $page['html'] );
		$this->assertStringNotContainsString( 'type="file"', $page['html'] );
	}

	public function test_an_interrupted_replace_is_recovered_and_reported_once() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->attachment( get_current_user_id() );
		Journal::begin( $id, array() );
		$journal            = get_post_meta( $id, Journal::META_KEY, true );
		$journal['updated'] = time() - 11 * MINUTE_IN_SECONDS;
		update_post_meta( $id, Journal::META_KEY, $journal );

		$first  = $this->open( $id );
		$second = $this->open( $id );

		$this->assertStringContainsString( 'The last replace did not finish. The original was put back.', $first['html'] );
		$this->assertStringNotContainsString( 'The last replace did not finish.', $second['html'] );
	}

	public function test_a_running_replace_is_reported() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->attachment( get_current_user_id() );
		Journal::begin( $id, array() );

		$page = $this->open( $id );

		$this->assertStringContainsString( 'A replace of this file is already running.', $page['html'] );
		$this->assertStringNotContainsString( 'type="file"', $page['html'] );
	}

	public function test_the_page_body_stays_within_ten_queries_and_loads_no_assets_on_the_list() {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->attachment( get_current_user_id() );

		$before = $wpdb->num_queries;
		$page   = $this->open( $id );
		$used   = $wpdb->num_queries - $before;

		$this->assertStringContainsString( 'type="file"', $page['html'] );
		$this->assertLessThanOrEqual( 10, $used );
		foreach ( array_merge( wp_scripts()->queue, wp_styles()->queue ) as $handle ) {
			$this->assertStringStartsNotWith( 'perfreplace', $handle );
		}
	}

	public function test_the_screen_enqueues_its_script_with_the_inline_data() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->attachment( get_current_user_id() );
		$this->open( $id );

		ReplaceScreen::enqueue( 'media_page_performant-media-replace' );

		$this->assertTrue( wp_script_is( 'perfreplace-screen', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'perfreplace-previous', 'enqueued' ) );
		$this->assertContains( 'perfreplace-screen', wp_scripts()->registered['perfreplace-previous']->deps );
		$this->assertSame( array_search( 'perfreplace-screen', wp_scripts()->queue, true ) + 1, array_search( 'perfreplace-previous', wp_scripts()->queue, true ) );
		$inline = implode( '', (array) wp_scripts()->get_data( 'perfreplace-screen', 'before' ) );
		$this->assertStringContainsString( '"route":"\/performant-media-replace\/v1\/attachments\/' . $id . '"', $inline );
		$this->assertStringContainsString( '"accept":"image\/jpeg"', $inline );
		$this->assertStringContainsString( '"nonce":"', $inline );
		$this->assertStringContainsString( '"previous":null', $inline );
	}

	public function test_has_previous_is_true_when_a_previous_file_exists() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->attachment( get_current_user_id() );
		update_post_meta(
			$id,
			Store::META_KEY,
			array(
				'attached_file' => 'old.jpg',
				'bytes'         => 10,
				'replaced'      => time(),
			)
		);
		$this->open( $id );

		ReplaceScreen::enqueue( 'media_page_performant-media-replace' );

		$this->assertStringContainsString( '"previous":{"name":"old.jpg","bytes":10}', implode( '', (array) wp_scripts()->get_data( 'perfreplace-screen', 'before' ) ) );
	}

	public function test_the_buttons_are_printed_only_when_there_is_a_previous_file() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->attachment( get_current_user_id() );

		$without = $this->open( $id );
		update_post_meta(
			$id,
			Store::META_KEY,
			array(
				'attached_file' => 'old.jpg',
				'bytes'         => 10,
				'replaced'      => time(),
			)
		);
		$with = $this->open( $id );

		$this->assertStringNotContainsString( 'Restore previous file', $without['html'] );
		$this->assertStringNotContainsString( 'Discard previous file', $without['html'] );
		$this->assertStringContainsString( 'Restore previous file', $with['html'] );
		$this->assertStringContainsString( 'Discard previous file', $with['html'] );
	}

	public function test_other_screens_enqueue_nothing() {
		ReplaceScreen::enqueue( 'upload.php' );

		$this->assertFalse( wp_script_is( 'perfreplace-screen', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'perfreplace-previous', 'enqueued' ) );
		$this->assertFalse( wp_style_is( 'perfreplace-screen', 'enqueued' ) );
	}
}
