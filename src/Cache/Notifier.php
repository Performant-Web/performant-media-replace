<?php
/**
 * After a swap: core caches, supported page caches and the replaced action (SPEC §9 component 11, F6).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Cache;

use Throwable;

/**
 * Local function calls only; nothing leaves the site (SPEC §13).
 */
final class Notifier {

	/**
	 * Clear caches and announce the change.
	 *
	 * @param int                 $id                Attachment ID.
	 * @param array<string,mixed> $old_meta          Attachment metadata before.
	 * @param array<string,mixed> $new_meta          Attachment metadata after.
	 * @param string              $context           'replace' or 'restore'.
	 * @param bool                $clear_page_caches  Whether to purge the supported page caches.
	 * @return string[] Names of the page caches purged, in list order.
	 */
	public static function notify( int $id, array $old_meta, array $new_meta, string $context, bool $clear_page_caches ): array {
		clean_attachment_cache( $id );
		clean_post_cache( $id );

		$purged = array();
		if ( $clear_page_caches ) {
			foreach ( self::caches() as $cache ) {
				if ( ! is_callable( $cache['callback'] ) ) {
					continue;
				}
				try {
					call_user_func( $cache['callback'] );
					$purged[] = $cache['name'];
				} catch ( Throwable $e ) { // The file is already swapped; a failing purge must not undo that.
					continue;
				}
			}
		}

		do_action( 'perfreplace_replaced', $id, $old_meta, $new_meta, $context );
		return $purged;
	}

	/**
	 * The page caches we know, after the filter. Entries without a name and a callback are dropped.
	 *
	 * @return array<int,array{name:string,callback:mixed}>
	 */
	public static function caches(): array {
		$list  = apply_filters( 'perfreplace_page_caches', self::built_in() );
		$clean = array();
		foreach ( is_array( $list ) ? $list : array() as $entry ) {
			if ( is_array( $entry ) && isset( $entry['name'], $entry['callback'] ) && is_string( $entry['name'] ) ) {
				$clean[] = array(
					'name'     => $entry['name'],
					'callback' => $entry['callback'],
				);
			}
		}
		return $clean;
	}

	/**
	 * Names of the page caches that are present, for Copy diagnostics.
	 *
	 * @return string[]
	 */
	public static function active_caches(): array {
		$names = array();
		foreach ( self::caches() as $cache ) {
			if ( is_callable( $cache['callback'] ) ) {
				$names[] = $cache['name'];
			}
		}
		return $names;
	}

	/**
	 * Each entry is the plugin's own documented purge-everything function, listed only when it exists.
	 * Sources (the plugin's own code, checked from wordpress.org SVN or GitHub trunk):
	 * - WP Super Cache: wp_cache_clear_cache() in wp-cache.php.
	 * - W3 Total Cache: w3tc_flush_all() in w3-total-cache-api.php.
	 * - LiteSpeed Cache: the action litespeed_purge_all, added in src/api.cls.php.
	 * - WP Rocket: rocket_clean_domain() in inc/functions/files.php (wp-media/wp-rocket).
	 * - WP Fastest Cache: wpfc_clear_all_cache() in wpFastestCache.php.
	 *
	 * @return array<int,array{name:string,callback:mixed}>
	 */
	private static function built_in(): array {
		$found = array();
		foreach ( array(
			'WP Super Cache'   => 'wp_cache_clear_cache',
			'W3 Total Cache'   => 'w3tc_flush_all',
			'WP Rocket'        => 'rocket_clean_domain',
			'WP Fastest Cache' => 'wpfc_clear_all_cache',
		) as $name => $function ) {
			if ( function_exists( $function ) ) {
				$found[] = array(
					'name'     => $name,
					'callback' => $function,
				);
			}
		}
		if ( has_action( 'litespeed_purge_all' ) ) {
			$found[] = array(
				'name'     => 'LiteSpeed Cache',
				'callback' => static function (): void {
					do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's documented hook.
				},
			);
		}
		return $found;
	}
}
