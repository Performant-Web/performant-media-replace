<?php
/**
 * Cache\Notifier tests (SPEC §9 component 11, F6).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Cache\Notifier;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Core caches, page cache purges and the action.
 */
class NotifierTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'perfreplace_page_caches' );
		remove_all_actions( 'perfreplace_replaced' );
		remove_all_actions( 'litespeed_purge_all' );
		parent::tear_down();
	}

	private function fake( array &$calls, string $name = 'Fake' ): void {
		add_filter(
			'perfreplace_page_caches',
			static function ( array $caches ) use ( &$calls, $name ): array {
				$caches[] = array(
					'name'     => $name,
					'callback' => static function () use ( &$calls, $name ): void {
						$calls[] = $name;
					},
				);
				return $caches;
			}
		);
	}

	public function test_clears_core_caches_and_fires_action(): void {
		$id = self::factory()->attachment->create();
		get_post( $id );
		wp_cache_set( $id, 'x', 'posts' );
		$fired = array();
		add_action(
			'perfreplace_replaced',
			static function ( ...$args ) use ( &$fired ): void {
				$fired[] = $args;
			},
			10,
			4
		);
		Notifier::notify( $id, array( 'a' => 1 ), array( 'b' => 2 ), 'replace', true );
		$this->assertFalse( wp_cache_get( $id, 'posts' ) );
		$this->assertSame( array( array( $id, array( 'a' => 1 ), array( 'b' => 2 ), 'replace' ) ), $fired );
	}

	public function test_fake_cache_called_once_and_skipped_when_unticked(): void {
		$calls = array();
		$this->fake( $calls );
		$fired = 0;
		add_action(
			'perfreplace_replaced',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$this->assertSame( array( 'Fake' ), Notifier::notify( 1, array(), array(), 'replace', true ) );
		$this->assertSame( array( 'Fake' ), $calls );
		$this->assertSame( array(), Notifier::notify( 1, array(), array(), 'replace', false ) );
		$this->assertSame( array( 'Fake' ), $calls );
		$this->assertSame( 2, $fired );
	}

	public function test_malformed_entries_are_dropped(): void {
		add_filter(
			'perfreplace_page_caches',
			static fn() => array(
				array( 'name' => 'No callback' ),
				array( 'callback' => 'strlen' ),
			)
		);
		$this->assertSame( array(), Notifier::caches() );
	}

	public function test_throwing_callback_is_left_out_and_action_still_fires(): void {
		add_filter(
			'perfreplace_page_caches',
			static fn() => array(
				array(
					'name'     => 'Broken',
					'callback' => static function (): void {
						throw new RuntimeException( 'no' );
					},
				),
			)
		);
		$fired = 0;
		add_action(
			'perfreplace_replaced',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$this->assertSame( array(), Notifier::notify( 1, array(), array(), 'replace', true ) );
		$this->assertSame( 1, $fired );
	}

	public function test_litespeed_action_entry(): void {
		$this->assertNotContains( 'LiteSpeed Cache', Notifier::active_caches() );
		$n = 0;
		add_action(
			'litespeed_purge_all',
			static function () use ( &$n ): void {
				++$n;
			}
		);
		$this->assertContains( 'LiteSpeed Cache', Notifier::notify( 1, array(), array(), 'replace', true ) );
		$this->assertSame( 1, $n );
	}

	/**
	 * Check absent first, then define the stub (a function cannot be undefined).
	 *
	 * @param string $name Cache name.
	 * @param string $func Function the entry calls.
	 * @param string $stub PHP defining the stub.
	 */
	private function check_function_entry( string $name, string $func, string $stub ): void {
		$this->assertFalse( function_exists( $func ) );
		$this->assertNotContains( $name, Notifier::notify( 1, array(), array(), 'replace', true ) );
		$this->assertNotContains( $name, Notifier::active_caches() );
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Defines a stub of another plugin's function for the test.
		eval( $stub );
		$GLOBALS['perfreplace_stub_calls'][ $func ] = 0;
		$this->assertContains( $name, Notifier::notify( 1, array(), array(), 'replace', true ) );
		$this->assertSame( 1, $GLOBALS['perfreplace_stub_calls'][ $func ] );
	}

	public function test_wp_super_cache_entry(): void {
		$this->check_function_entry( 'WP Super Cache', 'wp_cache_clear_cache', 'function wp_cache_clear_cache() { ++$GLOBALS["perfreplace_stub_calls"]["wp_cache_clear_cache"]; }' );
	}

	public function test_w3_total_cache_entry(): void {
		$this->check_function_entry( 'W3 Total Cache', 'w3tc_flush_all', 'function w3tc_flush_all() { ++$GLOBALS["perfreplace_stub_calls"]["w3tc_flush_all"]; }' );
	}

	public function test_wp_rocket_entry(): void {
		$this->check_function_entry( 'WP Rocket', 'rocket_clean_domain', 'function rocket_clean_domain() { ++$GLOBALS["perfreplace_stub_calls"]["rocket_clean_domain"]; }' );
	}

	public function test_wp_fastest_cache_entry(): void {
		$this->check_function_entry( 'WP Fastest Cache', 'wpfc_clear_all_cache', 'function wpfc_clear_all_cache() { ++$GLOBALS["perfreplace_stub_calls"]["wpfc_clear_all_cache"]; }' );
	}
}
