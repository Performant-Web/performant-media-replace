<?php
/**
 * Uninstall: on every site that did not tick "Keep data", remove our folder, meta, options and event
 * (SPEC §14, §11). Lifecycle::uninstall_site() does the work.
 *
 * @package Performant\MediaReplace
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// Our classes need PHP 8: on a host below the requirements, nothing is run and nothing is removed.
if ( ! Performant\MediaReplace\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\MediaReplace\Autoloader::register( __DIR__ . '/src' );

if ( is_multisite() ) {
	$perfreplace_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $perfreplace_sites as $perfreplace_site ) {
		switch_to_blog( (int) $perfreplace_site );
		Performant\MediaReplace\Lifecycle::uninstall_site();
		restore_current_blog();
	}
} else {
	Performant\MediaReplace\Lifecycle::uninstall_site();
}
