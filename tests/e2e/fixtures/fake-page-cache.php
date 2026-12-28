<?php
/**
 * Test-only: one named page cache for tests/e2e/accuracy.spec.ts. The spec copies this file into the
 * tests site's mu-plugins and removes it afterwards. Purging does nothing.
 *
 * @package Performant\MediaReplace
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- a test-only fixture.

function perfreplace_fake_page_cache_purge(): void {}

add_filter(
	'perfreplace_page_caches',
	static function ( $list ) {
		$list   = is_array( $list ) ? $list : array();
		$list[] = array(
			'name'     => 'Fake Page Cache',
			'callback' => 'perfreplace_fake_page_cache_purge',
		);
		return $list;
	}
);
