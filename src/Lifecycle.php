<?php
/**
 * Activation, deactivation, the daily event and attachment clean-up.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace;

use Performant\MediaReplace\Replace\Journal;
use Performant\MediaReplace\Replace\Staging;
use Performant\MediaReplace\Sizes\OldNames;
use Performant\MediaReplace\Versions\Store;

/**
 * Core events only: nothing here runs a query or loads an asset on a normal page (SPEC §10).
 */
final class Lifecycle {

	const DAILY_HOOK     = 'perfreplace_daily';
	const VERSION_OPTION = 'perfreplace_version';

	/**
	 * Hook the events that are not activation or deactivation. Called from Plugin::boot().
	 */
	public static function register(): void {
		add_action( self::DAILY_HOOK, array( self::class, 'daily' ) );
		add_action( 'delete_attachment', array( self::class, 'on_delete_attachment' ) );
		// Network activation and new sites: each site schedules its own event (no loop at activation).
		add_action( 'admin_init', array( self::class, 'ensure_scheduled' ) );
	}

	/**
	 * Activation, for the current site. A folder that can't be made is shown on our screen, never raised here.
	 */
	public static function activate(): void {
		Store::ensure_base();
		update_option( self::VERSION_OPTION, PERFREPLACE_VERSION, false );
		self::ensure_scheduled();
	}

	/**
	 * Deactivation: stop the event. Every file, record and option stays.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
	}

	/**
	 * Schedule the daily event unless it is already scheduled.
	 */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * The daily event: recover stale journals, then delete stale staged files (SPEC F7).
	 */
	public static function daily(): void {
		Journal::recover_stale( 20 );
		Staging::delete_stale( 100 );
	}

	/**
	 * Deleting an attachment is the confirmation for its previous files (SPEC F4).
	 *
	 * @param int $id Post ID.
	 */
	public static function on_delete_attachment( $id ): void {
		$id = (int) $id;
		if ( 'attachment' !== get_post_type( $id ) ) {
			return;
		}
		OldNames::delete_for_attachment( $id );
		Store::delete_for_attachment( $id );
	}
}
