<?php
/**
 * Covers Admin\Links (SPEC §9 component 1, F1, §10 budget).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Tests;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- These are core's hooks, fired to test our callbacks.

use Performant\MediaReplace\Admin\Links;
use WP_Post;
use WP_UnitTestCase;

/**
 * The "Replace file" links in the Media list, the grid modal and the edit screen.
 */
class LinksTest extends WP_UnitTestCase {

	private function user( string $role ): int {
		return self::factory()->user->create( array( 'role' => $role ) );
	}

	private function attachment( int $author ): WP_Post {
		$id = self::factory()->attachment->create_object(
			'x.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_author'    => $author,
			)
		);
		return get_post( $id );
	}

	/**
	 * Fire the edit screen's Publish box hook the way the screen does: with the global $post set.
	 *
	 * @param WP_Post $attachment The attachment being edited.
	 * @return string The markup the hook printed.
	 */
	private function submitbox( WP_Post $attachment ): string {
		global $post;
		$saved = $post;
		$post  = $attachment; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The edit screen sets this too.
		ob_start();
		do_action( 'attachment_submitbox_misc_actions', $attachment );
		$html = (string) ob_get_clean();
		$post = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore what the edit screen set.
		return $html;
	}

	/**
	 * Pull the href of the "Replace file" link out of an HTML fragment.
	 *
	 * @param string $html The HTML containing the link.
	 */
	private function href( string $html ): string {
		// Match our anchor by its text: the Publish box has other links of core's.
		$this->assertMatchesRegularExpression( '/<a href="([^"]+)"[^>]*>Replace file<\/a>/', $html );
		preg_match( '/<a href="([^"]+)"[^>]*>Replace file<\/a>/', $html, $m );
		return html_entity_decode( $m[1], ENT_QUOTES );
	}

	private function assert_link_for( string $href, int $id ): void {
		$query = array();
		parse_str( (string) wp_parse_url( $href, PHP_URL_QUERY ), $query );
		$this->assertSame( 'performant-media-replace', $query['page'] );
		$this->assertSame( (string) $id, $query['attachment'] );
		$this->assertSame( 1, wp_verify_nonce( $query['_wpnonce'], 'perfreplace_screen_' . $id ) );
		$this->assertStringContainsString( 'wp-admin/upload.php', $href );
	}

	public function test_administrator_gets_the_link_in_the_list_row_actions() {
		wp_set_current_user( $this->user( 'administrator' ) );
		$post = $this->attachment( get_current_user_id() );
		Links::register();

		$actions = apply_filters( 'media_row_actions', array(), $post, false );

		$this->assertArrayHasKey( 'perfreplace_replace', $actions );
		$this->assertStringContainsString( 'Replace file', $actions['perfreplace_replace'] );
		$this->assert_link_for( $this->href( $actions['perfreplace_replace'] ), $post->ID );
	}

	public function test_author_gets_the_link_on_their_own_attachment_only() {
		$author = $this->user( 'author' );
		$other  = $this->user( 'author' );
		wp_set_current_user( $author );
		$own   = $this->attachment( $author );
		$alien = $this->attachment( $other );
		Links::register();

		$own_actions   = apply_filters( 'media_row_actions', array(), $own, false );
		$alien_actions = apply_filters( 'media_row_actions', array(), $alien, false );

		$this->assertArrayHasKey( 'perfreplace_replace', $own_actions );
		$this->assertArrayNotHasKey( 'perfreplace_replace', $alien_actions );
	}

	public function test_subscriber_gets_none_of_the_three_links() {
		$subscriber = $this->user( 'subscriber' );
		$admin      = $this->user( 'administrator' );
		wp_set_current_user( $admin );
		$post = $this->attachment( $admin );
		wp_set_current_user( $subscriber );
		Links::register();

		$this->assertArrayNotHasKey( 'perfreplace_replace', apply_filters( 'media_row_actions', array(), $post, false ) );
		$fields = apply_filters( 'attachment_fields_to_edit', array(), $post );
		$this->assertArrayNotHasKey( 'perfreplace_replace', $fields );
		$this->assertStringNotContainsString( 'Replace file', $this->submitbox( $post ) );
	}

	public function test_grid_modal_field_carries_the_link_for_an_administrator() {
		wp_set_current_user( $this->user( 'administrator' ) );
		$post = $this->attachment( get_current_user_id() );
		Links::register();

		$fields = apply_filters( 'attachment_fields_to_edit', array(), $post );

		$this->assertArrayHasKey( 'perfreplace_replace', $fields );
		$this->assertSame( 'html', $fields['perfreplace_replace']['input'] );
		$this->assert_link_for( $this->href( $fields['perfreplace_replace']['html'] ), $post->ID );
	}

	public function test_edit_screen_submitbox_carries_the_link_for_an_administrator() {
		wp_set_current_user( $this->user( 'administrator' ) );
		$post = $this->attachment( get_current_user_id() );
		Links::register();

		$html = $this->submitbox( $post );

		$this->assertStringContainsString( 'Replace file', $html );
		$this->assert_link_for( $this->href( $html ), $post->ID );
	}

	public function test_fifty_rows_add_no_queries_and_no_assets() {
		wp_set_current_user( $this->user( 'administrator' ) );
		$ids = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$ids[] = $this->attachment( get_current_user_id() )->ID;
		}
		$posts = get_posts(
			array(
				'post_type'   => 'attachment',
				'post__in'    => $ids,
				'numberposts' => 50,
			)
		);
		$this->assertCount( 50, $posts );

		$scripts = wp_scripts()->queue;
		$styles  = wp_styles()->queue;

		// Prime caches first, so only queries our hook causes are counted.
		Links::register();
		$this->render_rows( $posts );
		$this->assertSame( 0, $this->render_rows( $posts ), 'Our hook adds zero queries on the list screen' );

		remove_filter( 'media_row_actions', array( Links::class, 'row_actions' ), 10 );
		$this->assertSame( 0, $this->render_rows( $posts ), 'Zero queries with our hooks off too' );

		$this->assertSame( $scripts, wp_scripts()->queue );
		$this->assertSame( $styles, wp_styles()->queue );
	}

	/**
	 * Run the row-action filter for each post and return the number of queries it caused.
	 *
	 * @param WP_Post[] $posts The attachments.
	 */
	private function render_rows( array $posts ): int {
		global $wpdb;
		$start = $wpdb->num_queries;
		foreach ( $posts as $post ) {
			apply_filters( 'media_row_actions', array(), $post, false );
		}
		return $wpdb->num_queries - $start;
	}
}

// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
