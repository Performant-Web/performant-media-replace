<?php
/**
 * Activation, deactivation, the daily event and attachment clean-up.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace;

use Performant\MediaReplace\Cache\Notifier;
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
	const KEEP_OPTION    = 'perfreplace_keep_data';

	/** Our meta keys; uninstall deletes them (SPEC §9 data table). */
	const META_KEYS = array( Store::META_KEY, OldNames::META_KEY, Journal::META_KEY, Journal::RECOVERED_KEY );

	/**
	 * Hook the events that are not activation or deactivation. Called from Plugin::boot().
	 */
	public static function register(): void {
		add_action( self::DAILY_HOOK, array( self::class, 'daily' ) );
		add_action( 'delete_attachment', array( self::class, 'on_delete_attachment' ) );
		add_action( 'admin_post_' . self::KEEP_OPTION, array( self::class, 'save_keep_data' ) );
		// Network activation and new sites: each site schedules its own event (no loop at activation).
		add_action( 'admin_init', array( self::class, 'ensure_scheduled' ) );
	}

	/**
	 * Hook Site Health → Info. Called from Plugin::boot() on admin requests only.
	 */
	public static function register_admin(): void {
		add_filter( 'debug_information', array( self::class, 'debug_information' ) );
	}

	/**
	 * The diagnostics block: label to value. No file name, path, user or URL (SPEC F7, §13).
	 *
	 * @return array<string,string>
	 */
	public static function diagnostics(): array {
		global $wp_version;
		$editor    = (string) _wp_image_editor_choose();
		$editors   = array(
			'WP_Image_Editor_GD'      => 'GD',
			'WP_Image_Editor_Imagick' => 'Imagick',
		);
		$threshold = apply_filters( 'big_image_size_threshold', 2560, array( 0, 0 ), '', 0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, read to report it.
		$caches    = Notifier::active_caches();
		$totals    = Store::totals();
		return array(
			__( 'Plugin version', 'performant-media-replace' )       => PERFREPLACE_VERSION,
			__( 'WordPress version', 'performant-media-replace' )    => (string) $wp_version,
			__( 'PHP version', 'performant-media-replace' )          => PHP_VERSION,
			__( 'Image editor', 'performant-media-replace' )         => '' === $editor ? __( 'None', 'performant-media-replace' ) : ( $editors[ $editor ] ?? $editor ),
			__( 'Big-image threshold', 'performant-media-replace' )  => false === $threshold ? __( 'Off', 'performant-media-replace' ) : (string) (int) $threshold . ' px',
			__( 'Page caches found', 'performant-media-replace' )    => array() === $caches ? __( 'None', 'performant-media-replace' ) : implode( ', ', $caches ),
			__( 'Previous files', 'performant-media-replace' )       => sprintf( '%1$d (%2$s)', $totals['count'], (string) size_format( $totals['bytes'] ) ),
		);
	}

	/**
	 * Add our section to Site Health → Info.
	 *
	 * @param array<string,mixed> $info Core's sections.
	 * @return array<string,mixed>
	 */
	public static function debug_information( $info ) {
		$info   = (array) $info;
		$fields = array();
		foreach ( self::diagnostics() as $label => $value ) {
			$fields[] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$info['performant-media-replace'] = array(
			'label'  => __( 'Performant Media Replace', 'performant-media-replace' ),
			'fields' => $fields,
		);
		return $info;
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

	/**
	 * Whether this site keeps our data when the plugin is deleted (SPEC §14).
	 */
	public static function keeps_data(): bool {
		return '1' === get_option( self::KEEP_OPTION );
	}

	/**
	 * The "Keep data" form on our screen (SPEC §15 item 4): nonce, then `delete_plugins`, then save and go back.
	 */
	public static function save_keep_data(): void {
		check_admin_referer( self::KEEP_OPTION );
		if ( ! current_user_can( 'delete_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-media-replace' ), '', array( 'response' => 403 ) );
		}
		$keep = isset( $_POST['perfreplace_keep_data'] ) ? '1' : '0';
		update_option( self::KEEP_OPTION, $keep, false );
		$back = wp_get_referer();
		wp_safe_redirect( add_query_arg( 'perfreplace_saved', '1', false === $back ? admin_url( 'upload.php' ) : $back ) );
		exit;
	}

	/**
	 * Uninstall, for the current site (SPEC §14). Puts back every interrupted swap first; if one cannot be
	 * put back, the site keeps everything, since its original is still in our folder (Must never 1).
	 * The current file, its sizes and the old-name files are core's and the pages' and stay.
	 */
	public static function uninstall_site(): void {
		if ( self::keeps_data() || Journal::recover_all() > 0 ) {
			return;
		}
		Store::delete_base(); // A folder that cannot be fully deleted is left as it is.
		foreach ( self::META_KEYS as $key ) {
			delete_post_meta_by_key( $key );
		}
		delete_option( self::VERSION_OPTION );
		delete_option( self::KEEP_OPTION );
		wp_clear_scheduled_hook( self::DAILY_HOOK );
	}
}
