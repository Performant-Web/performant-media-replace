<?php
/**
 * Requirement checks: PHP 8.0+ and WordPress 6.8+ (DECISIONS.md row 29).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

use Performant\MediaReplace\Requirements;
use WP_UnitTestCase;

/**
 * Covers Requirements::unmet().
 */
class RequirementsTest extends WP_UnitTestCase {

	public function test_minimums_match_the_spec() {
		$this->assertSame( '8.0', Requirements::MIN_PHP );
		$this->assertSame( '6.8', Requirements::MIN_WP );
	}

	public function test_supported_versions_have_no_unmet_requirements() {
		$this->assertSame( array(), Requirements::unmet( '8.0.0', '6.8' ) );
		$this->assertSame( array(), Requirements::unmet( '8.5.1', '7.2-alpha-61000' ) );
	}

	public function test_old_php_is_reported() {
		$unmet = Requirements::unmet( '7.4.33', '6.8' );
		$this->assertCount( 1, $unmet );
		$this->assertStringContainsString( '8.0', $unmet[0] );
	}

	public function test_old_wordpress_is_reported() {
		$unmet = Requirements::unmet( '8.3.0', '6.7.2' );
		$this->assertCount( 1, $unmet );
		$this->assertStringContainsString( '6.8', $unmet[0] );
	}

	public function test_both_old_are_both_reported() {
		$this->assertCount( 2, Requirements::unmet( '7.4.0', '6.5' ) );
	}

	public function test_are_met_agrees_with_unmet() {
		$this->assertTrue( Requirements::are_met( '8.0.0', '6.8-RC1' ) );
		$this->assertFalse( Requirements::are_met( '7.4.33', '6.8' ) );
		$this->assertFalse( Requirements::are_met( '8.3.0', '6.7.2' ) );
	}

	public function test_notice_shows_on_the_plugins_screen_when_a_floor_is_unmet() {
		$html = Requirements::notice_html( 'plugins', '7.4.33', '6.8' );
		$this->assertStringContainsString( 'data-perfreplace-notice', $html );
		$this->assertStringContainsString( 'needs PHP 8.0', $html );
	}

	public function test_notice_is_silent_on_other_admin_screens() {
		foreach ( array( 'dashboard', 'upload', 'attachment' ) as $screen_id ) {
			$this->assertSame( '', Requirements::notice_html( $screen_id, '7.4.33', '6.5' ), $screen_id );
		}
	}

	public function test_notice_is_silent_when_every_floor_is_met() {
		$this->assertSame( '', Requirements::notice_html( 'plugins', '8.3.0', '6.8' ) );
	}

	public function test_plugin_header_matches_the_minimums() {
		$data = get_plugin_data( PERFREPLACE_FILE, false, false );
		$this->assertSame( Requirements::MIN_PHP, $data['RequiresPHP'] );
		$this->assertSame( Requirements::MIN_WP, $data['RequiresWP'] );
	}
}
