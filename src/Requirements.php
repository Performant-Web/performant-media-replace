<?php
/**
 * Minimum PHP and WordPress versions.
 *
 * Loaded before the version check, so it must parse on old PHP: no PHP 8 syntax.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace;

/**
 * Checks the running PHP and WordPress against the minimums (80% rule, factory DECISIONS.md row 29).
 */
final class Requirements {

	const MIN_PHP = '8.0';
	const MIN_WP  = '6.8';

	/**
	 * Whether the running versions meet the minimums. No translation calls, so it is safe while plugins load.
	 *
	 * @param string $php_version Running PHP version.
	 * @param string $wp_version  Running WordPress version (pre-release suffixes allowed).
	 * @return bool
	 */
	public static function are_met( $php_version, $wp_version ) {
		return version_compare( $php_version, self::MIN_PHP, '>=' )
			&& version_compare( self::release( $wp_version ), self::MIN_WP, '>=' );
	}

	/**
	 * Unmet requirements as human-readable messages; empty when all are met.
	 *
	 * @param string $php_version Running PHP version.
	 * @param string $wp_version  Running WordPress version (pre-release suffixes allowed).
	 * @return string[]
	 */
	public static function unmet( $php_version, $wp_version ) {
		$unmet = array();
		if ( version_compare( $php_version, self::MIN_PHP, '<' ) ) {
			/* translators: 1: required PHP version, 2: running PHP version. */
			$unmet[] = sprintf( __( 'Performant Media Replace needs PHP %1$s or newer; this site runs %2$s.', 'performant-media-replace' ), self::MIN_PHP, $php_version );
		}
		if ( version_compare( self::release( $wp_version ), self::MIN_WP, '<' ) ) {
			/* translators: 1: required WordPress version, 2: running WordPress version. */
			$unmet[] = sprintf( __( 'Performant Media Replace needs WordPress %1$s or newer; this site runs %2$s.', 'performant-media-replace' ), self::MIN_WP, $wp_version );
		}
		return $unmet;
	}

	/**
	 * Show the unmet requirements on the Plugins screen only.
	 *
	 * @return void
	 */
	public static function render_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$html   = self::notice_html( $screen ? $screen->id : '', PHP_VERSION, get_bloginfo( 'version' ) );
		// The markup is built from esc_html() output; nothing user-supplied reaches it unescaped.
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Markup for the unmet requirements, or an empty string when nothing is unmet or the screen is not Plugins.
	 *
	 * @param string $screen_id   Current admin screen ID.
	 * @param string $php_version Running PHP version.
	 * @param string $wp_version  Running WordPress version.
	 * @return string
	 */
	public static function notice_html( $screen_id, $php_version, $wp_version ) {
		if ( 'plugins' !== $screen_id ) {
			return '';
		}
		$html = '';
		foreach ( self::unmet( $php_version, $wp_version ) as $message ) {
			$html .= sprintf( '<div class="notice notice-error" data-perfreplace-notice><p>%s</p></div>', esc_html( $message ) );
		}
		return $html;
	}

	/**
	 * The release number without a pre-release suffix, so 6.8-RC1 counts as 6.8.
	 *
	 * @param string $wp_version WordPress version.
	 * @return string
	 */
	private static function release( $wp_version ) {
		return (string) preg_replace( '/-.*$/', '', $wp_version );
	}
}
