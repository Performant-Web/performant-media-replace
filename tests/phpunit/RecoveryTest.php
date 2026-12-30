<?php
/**
 * Interrupted swaps (SPEC F5): a throw after each step leaves the original as it was.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Replace\Journal;
use Performant\MediaReplace\Replace\Swapper;

require_once __DIR__ . '/SwapperTestCase.php';

/**
 * Covers the rollback and the recovery of Replace\Swapper.
 */
class RecoveryTest extends SwapperTestCase {

	/**
	 * Step numbers 1 to 7.
	 *
	 * @return array<string,array{int}>
	 */
	public static function steps(): array {
		$steps = array();
		for ( $k = 1; $k <= 7; $k++ ) {
			$steps[ "after step $k" ] = array( $k );
		}
		return $steps;
	}

	private function throw_after( int $k ): void {
		add_action(
			'perfreplace_swap_step',
			static function ( $step ) use ( $k ) {
				if ( $step === $k ) {
					throw new \RuntimeException( 'interrupted' );
				}
			}
		);
	}

	private function snapshot( int $id ): array {
		clean_post_cache( $id );
		return array(
			'hash'   => md5_file( get_attached_file( $id ) ),
			'meta'   => wp_get_attachment_metadata( $id ),
			'file'   => get_post_meta( $id, '_wp_attached_file', true ),
			'backup' => get_post_meta( $id, '_wp_attachment_backup_sizes', true ),
			'thumb'  => md5_file( dirname( get_attached_file( $id ) ) . '/' . wp_get_attachment_metadata( $id )['sizes']['thumbnail']['file'] ),
			'dates'  => $this->post_dates( $id ),
		);
	}

	/**
	 * One interrupted swap.
	 *
	 * @dataProvider steps
	 * @param int $k The step after which it is interrupted.
	 */
	public function test_replace_rolls_back_when_a_step_throws( int $k ): void {
		$id     = $this->attachment();
		$before = $this->snapshot( $id );
		$staged = $this->staged( 1000, 750 );
		$this->throw_after( $k );

		$result = Swapper::replace( $id, $staged, false );

		$this->assertWPError( $result );
		$this->assertSame( 'perfreplace_step', $result->get_error_code() );
		$this->assertSame( $before, $this->snapshot( $id ) );
		$this->assertFalse( Journal::exists( $id ) );
		$this->assertFileExists( $staged );
	}

	/**
	 * One interrupted swap.
	 *
	 * @dataProvider steps
	 * @param int $k The step after which it is interrupted.
	 */
	public function test_an_interrupted_swap_is_recovered( int $k ): void {
		$id     = $this->attachment();
		$before = $this->snapshot( $id );
		$this->throw_after( $k );

		try {
			Swapper::run_steps( $id, $this->staged( 1000, 750 ), false );
			$this->fail( 'The seam did not throw.' );
		} catch ( \RuntimeException $e ) {
			$this->assertTrue( Journal::exists( $id ) );
		}
		$journal            = get_post_meta( $id, Journal::META_KEY, true );
		$journal['updated'] = time() - 3600;
		update_post_meta( $id, Journal::META_KEY, $journal );

		$this->assertTrue( Journal::recover_if_interrupted( $id ) );
		$this->assertSame( $before, $this->snapshot( $id ) );
		$this->assertFalse( Journal::exists( $id ) );
	}

	public function test_an_interruption_inside_step_5_leaves_no_new_size_file(): void {
		$id     = $this->attachment();
		$before = $this->snapshot( $id );
		$folder = dirname( get_attached_file( $id ) );
		$files  = scandir( $folder );
		add_filter(
			'wp_generate_attachment_metadata',
			static function () {
				throw new \RuntimeException( 'killed in step 5' );
			}
		);
		// Core writes size files before the filter runs, as a process killed late in generation would leave them.

		try {
			Swapper::run_steps( $id, $this->staged( 1000, 750 ), false );
			$this->fail( 'The filter did not throw.' );
		} catch ( \RuntimeException $e ) {
			$this->assertTrue( Journal::exists( $id ) );
		}
		$journal            = get_post_meta( $id, Journal::META_KEY, true );
		$journal['updated'] = time() - 3600;
		update_post_meta( $id, Journal::META_KEY, $journal );

		$this->assertTrue( Journal::recover_if_interrupted( $id ) );
		$this->assertSame( $before, $this->snapshot( $id ) );
		$left = array_diff( scandir( $folder ), $files );
		$this->assertSame( array(), array_values( array_filter( $left, static fn( $f ) => ! is_dir( "$folder/$f" ) ) ) );
	}
}
