<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\MediaReplace
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfreplace_like  = '%' . $wpdb->esc_like( 'perfreplace' ) . '%';
$perfreplace_found = array();
$perfreplace_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfreplace_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfreplace_found[] = $where . ':' . $name;
	}
};

$perfreplace_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfreplace_sites as $perfreplace_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfreplace_site );
	}
	$perfreplace_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfreplace_like ) );
	$perfreplace_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfreplace_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfreplace_hooks ) {
		foreach ( array_keys( (array) $perfreplace_hooks ) as $perfreplace_hook ) {
			if ( false !== strpos( (string) $perfreplace_hook, 'perfreplace' ) ) {
				$perfreplace_found[] = 'cron:' . $perfreplace_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfreplace_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfreplace' ) . '%' ) );
	$perfreplace_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfreplace_groups ) ) ) ) {
		$perfreplace_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfreplace_groups} WHERE slug LIKE %s", $perfreplace_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfreplace_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfreplace_like ) );
}
$perfreplace_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfreplace_like ) );
// Our folder is named after the plugin slug, which does not carry the prefix.
$perfreplace_uploads = wp_upload_dir( null, false )['basedir'];
foreach ( array_merge( (array) glob( $perfreplace_uploads . '/*perfreplace*' ), (array) glob( $perfreplace_uploads . '/performant-media-replace' ) ) as $perfreplace_path ) {
	$perfreplace_found[] = 'uploads:' . basename( (string) $perfreplace_path );
}

$perfreplace_found = array_values( array_unique( $perfreplace_found ) );
sort( $perfreplace_found );
echo wp_json_encode( $perfreplace_found );
