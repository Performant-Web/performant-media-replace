<?php
/**
 * Stand-in for WooCommerce's FeaturesUtil, so the declaration can be tested without WooCommerce installed.
 *
 * @package Performant\MediaReplace
 */

namespace Automattic\WooCommerce\Utilities; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- WooCommerce's own namespace, which the stub must match.

/**
 * Records each declare_compatibility() call.
 */
class FeaturesUtil {

	/**
	 * Calls made, as [ feature_id, file, positive_compatibility ].
	 *
	 * @var array<int, array{0: string, 1: string, 2: bool}>
	 */
	public static array $calls = array();

	/**
	 * Records the call.
	 *
	 * @param string $feature_id             The feature.
	 * @param string $file                   The plugin file.
	 * @param bool   $positive_compatibility Whether the plugin is compatible.
	 */
	public static function declare_compatibility( $feature_id, $file, $positive_compatibility = true ) {
		self::$calls[] = array( $feature_id, $file, $positive_compatibility );
	}
}
