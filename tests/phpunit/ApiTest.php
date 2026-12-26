<?php
/**
 * Covers Api.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Journal;
use Performant\MediaReplace\Replace\Staging;
use Performant\MediaReplace\Replace\Swapper;
use Performant\MediaReplace\Versions\Store;
use WP_REST_Request;
use WP_REST_Server;

/**
 * The six routes, dispatched through WP_REST_Server.
 */
class ApiTest extends SwapperTestCase {

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = new WP_REST_Server(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		parent::tear_down();
	}

	private function call( string $method, string $route, int $id, array $params = array(), ?array $file = null ) {
		$request = new WP_REST_Request( $method, '/performant-media-replace/v1/attachments/' . $id . '/' . $route );
		$request->set_body_params( $params );
		if ( $file ) {
			$request->set_file_params( array( 'file' => $file ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	private function upload( string $kind = 'jpg' ): array {
		$path = get_temp_dir() . 'up-' . wp_generate_password( 6, false ) . '.' . $kind;
		$im   = imagecreatetruecolor( 800, 600 );
		'png' === $kind ? imagepng( $im, $path ) : imagejpeg( $im, $path );
		return array(
			'name'     => 'new.' . $kind,
			'tmp_name' => $path,
			'size'     => (int) filesize( $path ),
			'error'    => 0,
			'type'     => 'image/' . ( 'png' === $kind ? 'png' : 'jpeg' ),
		);
	}

	private function stage( int $id ): string {
		$response = $this->call( 'POST', 'stage', $id, array(), $this->upload() );
		$this->assertSame( 201, $response->get_status() );
		return $response->get_data()['token'];
	}

	public function test_stage_returns_token_and_preview(): void {
		$id       = $this->attachment();
		$response = $this->call( 'POST', 'stage', $id, array(), $this->upload() );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{32}$/', $data['token'] );
		$this->assertSame( basename( get_attached_file( $id ) ), $data['preview']['old']['name'] );
	}

	public function test_stage_refuses_another_type_and_stages_nothing(): void {
		$id       = $this->attachment();
		$response = $this->call( 'POST', 'stage', $id, array(), $this->upload( 'png' ) );

		$this->assertSame( 415, $response->get_status() );
		$this->assertSame( 'perfreplace_type', $response->as_error()->get_error_code() );
		$this->assertSame( array(), (array) glob( Staging::dir() . '/' . $id . '-*' ) );
	}

	public function test_stage_without_a_file(): void {
		$response = $this->call( 'POST', 'stage', $this->attachment() );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfreplace_no_file', $response->as_error()->get_error_code() );
	}

	public function test_unstage_reports_whether_something_was_deleted(): void {
		$id    = $this->attachment();
		$token = $this->stage( $id );

		$this->assertTrue( $this->call( 'DELETE', 'stage', $id, array( 'token' => $token ) )->get_data()['deleted'] );
		$this->assertFalse( $this->call( 'DELETE', 'stage', $id, array( 'token' => $token ) )->get_data()['deleted'] );
	}

	public function test_replace_then_the_same_token_is_gone(): void {
		$id    = $this->attachment();
		$url   = wp_get_attachment_url( $id );
		$token = $this->stage( $id );

		$response = $this->call( 'POST', 'replace', $id, array( 'token' => $token ) );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
		$this->assertSame( 'replaced', $data['status'] );
		$this->assertSame( $url, $data['attachment']['url'] );
		$this->assertNotEmpty( $data['previous']['name'] );

		$again = $this->call( 'POST', 'replace', $id, array( 'token' => $token ) );
		$this->assertSame( 410, $again->get_status() );
		$this->assertSame( 'perfreplace_staged_missing', $again->as_error()->get_error_code() );
	}

	public function test_second_replace_needs_confirmation_and_keeps_the_staged_file(): void {
		$id = $this->attachment();
		$this->call( 'POST', 'replace', $id, array( 'token' => $this->stage( $id ) ) );
		$token = $this->stage( $id );

		$response = $this->call( 'POST', 'replace', $id, array( 'token' => $token ) );
		$data     = $response->as_error()->get_error_data();
		$this->assertSame( 409, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'perfreplace_confirm_older', $response->as_error()->get_error_code() );
		$this->assertArrayHasKey( 'name', $data );
		$this->assertArrayHasKey( 'bytes', $data );
		$this->assertNotNull( Staging::find( $id, $token ) );
	}

	public function test_restore_and_discard(): void {
		$id = $this->attachment();
		$this->call( 'POST', 'replace', $id, array( 'token' => $this->stage( $id ) ) );

		$restored = $this->call( 'POST', 'restore', $id );
		$this->assertSame( 200, $restored->get_status(), wp_json_encode( $restored->get_data() ) );
		$this->assertSame( 'restored', $restored->get_data()['status'] );

		$name  = Store::get( $id )['attached_file'];
		$wrong = $this->call( 'POST', 'discard', $id, array( 'confirm' => 'nope.jpg' ) );
		$this->assertSame( 400, $wrong->get_status() );
		$this->assertNotNull( Store::get( $id ) );

		$right = $this->call( 'POST', 'discard', $id, array( 'confirm' => wp_basename( $name ) ) );
		$this->assertSame( 200, $right->get_status() );
		$this->assertTrue( $right->get_data()['discarded'] );
		$this->assertNull( Store::get( $id ) );
	}

	public function test_permissions(): void {
		$id    = $this->attachment();
		$token = $this->stage( $id );
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_author' => $owner,
			)
		);

		$calls = array(
			array( 'POST', 'stage', array(), $this->upload() ),
			array( 'DELETE', 'stage', array( 'token' => $token ), null ),
			array( 'POST', 'replace', array( 'token' => $token ), null ),
			array( 'POST', 'restore', array(), null ),
			array( 'POST', 'discard', array( 'confirm' => 'x.jpg' ), null ),
			array( 'GET', 'status', array(), null ),
		);

		wp_set_current_user( $other );
		foreach ( $calls as $c ) {
			$this->assertSame( 403, $this->call( $c[0], $c[1], $id, $c[2], $c[3] )->get_status(), $c[1] );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( $calls as $c ) {
			$this->assertSame( 403, $this->call( $c[0], $c[1], $id, $c[2], $c[3] )->get_status(), $c[1] );
		}

		wp_set_current_user( 0 );
		foreach ( $calls as $c ) {
			$this->assertSame( 401, $this->call( $c[0], $c[1], $id, $c[2], $c[3] )->get_status(), $c[1] );
		}
	}

	public function test_status_of_a_deleted_attachment_is_404(): void {
		$id = $this->attachment();
		wp_delete_attachment( $id, true );
		$this->assertSame( 404, $this->call( 'GET', 'status', $id )->get_status() );
	}

	public function test_status_recovers_an_interrupted_replace(): void {
		$id = $this->attachment();
		add_action(
			'perfreplace_swap_step',
			static function ( $step ) {
				if ( 3 === $step ) {
					throw new \RuntimeException( 'interrupted' );
				}
			}
		);
		try {
			Swapper::run_steps( $id, $this->staged( 1000, 750 ), false );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		$journal            = get_post_meta( $id, Journal::META_KEY, true );
		$journal['updated'] = time() - 11 * MINUTE_IN_SECONDS;
		update_post_meta( $id, Journal::META_KEY, $journal );

		$r    = $this->call( 'GET', 'status', $id );
		$data = $r->get_data();
		$this->assertSame( 200, $r->get_status(), wp_json_encode( $data ) );
		$this->assertFalse( $data['running'] );
		$this->assertTrue( $data['recovered'] );
	}

	public function test_a_path_as_token_is_rejected(): void {
		$id       = $this->attachment();
		$response = $this->call( 'POST', 'replace', $id, array( 'token' => '../../wp-config' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->as_error()->get_error_code() );
	}
}
