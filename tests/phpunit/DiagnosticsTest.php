<?php
/**
 * Covers Lifecycle::diagnostics() and the Site Health section (SPEC F7, §13).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Admin\ReplaceScreen;
use Performant\MediaReplace\Lifecycle;
use Performant\MediaReplace\Versions\Store;
use WP_UnitTestCase;

/**
 * The diagnostics block.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'perfreplace_page_caches' );
		remove_filter( 'debug_information', array( Lifecycle::class, 'debug_information' ) );
		wp_delete_file( $this->file );
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * The file the screen test makes.
	 *
	 * @var string
	 */
	private $file = '';

	private function attachment( string $name ): int {
		return self::factory()->attachment->create_object( $name, 0, array( 'post_mime_type' => 'image/jpeg' ) );
	}

	private function previous( string $name, int $bytes ): void {
		$record = array(
			'attached_file' => '2026/01/secret-name.jpg',
			'bytes'         => $bytes,
		);
		update_post_meta( $this->attachment( $name ), Store::META_KEY, $record );
	}

	public function test_the_seven_fields_in_order() {
		$this->assertSame(
			array( 'Plugin version', 'WordPress version', 'PHP version', 'Image editor', 'Big-image threshold', 'Page caches found', 'Previous files' ),
			array_keys( Lifecycle::diagnostics() )
		);
		$this->assertSame( PHP_VERSION, Lifecycle::diagnostics()['PHP version'] );
	}

	public function test_previous_files_count_and_size_and_a_page_cache() {
		foreach ( array( 1000, 2000 ) as $bytes ) {
			$this->previous( 'perfreplace-diag-secret-' . $bytes . '.jpg', $bytes );
		}
		add_filter(
			'perfreplace_page_caches',
			static function ( array $caches ): array {
				$caches[] = array(
					'name'     => 'Fake Cache',
					'callback' => '__return_true',
				);
				return $caches;
			}
		);
		$fields = Lifecycle::diagnostics();
		$this->assertSame( '2 (' . size_format( 3000 ) . ')', $fields['Previous files'] );
		$this->assertStringContainsString( 'Fake Cache', $fields['Page caches found'] );
	}

	public function test_no_file_name_path_or_site_url() {
		$this->previous( 'perfreplace-diag-secret.jpg', 10 );
		$text = implode( "\n", Lifecycle::diagnostics() );
		$this->assertStringNotContainsString( 'secret', $text );
		$this->assertStringNotContainsString( wp_upload_dir()['basedir'], $text );
		$this->assertStringNotContainsString( home_url(), $text );
	}

	public function test_site_health_section_has_the_same_fields() {
		Lifecycle::register_admin();
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->assertArrayHasKey( 'performant-media-replace', $info );
		$fields = array();
		foreach ( $info['performant-media-replace']['fields'] as $field ) {
			$fields[ $field['label'] ] = $field['value'];
		}
		$this->assertSame( Lifecycle::diagnostics(), $fields );
	}

	public function test_the_screen_prints_the_button_and_the_text_within_budget() {
		global $wpdb;
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$id         = $this->attachment( 'perfreplace-diag-screen.jpg' );
		$this->file = wp_upload_dir( null, false )['basedir'] . '/perfreplace-diag-screen.jpg';
		file_put_contents( $this->file, 'jpeg bytes' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$_GET['attachment']   = (string) $id;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'perfreplace_screen_' . $id );
		$before               = $wpdb->num_queries;
		ob_start();
		ReplaceScreen::load();
		ReplaceScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Copy diagnostics', $html );
		$this->assertStringContainsString( 'Plugin version: ' . PERFREPLACE_VERSION, $html );
		$this->assertStringContainsString( 'Previous files: 0 (0 B)', $html );
		$this->assertLessThanOrEqual( 10, $wpdb->num_queries - $before );
	}
}
