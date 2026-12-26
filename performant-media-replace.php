<?php
/**
 * Plugin Name:       Performant Media Replace
 * Description:       Replace a file in the Media Library and keep its address. Thumbnails are rebuilt, caches are cleared, and the old file can be restored.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-media-replace
 *
 * @package Performant\MediaReplace
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFREPLACE_VERSION', '0.1.0' );
define( 'PERFREPLACE_FILE', __FILE__ );
define( 'PERFREPLACE_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\MediaReplace\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\MediaReplace\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\MediaReplace\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( 'Performant\\MediaReplace\\Lifecycle', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Performant\\MediaReplace\\Lifecycle', 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\MediaReplace\Plugin::class, 'boot' ) );
