<?php
/**
 * The "Replace file" links (SPEC §9 component 1, F1).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Admin;

use WP_Post;

/**
 * Adds the link in the Media list row actions, the grid modal's details and the edit screen.
 * Built only from the post the screen already holds and a capability check: no queries, no assets (SPEC §10).
 */
final class Links {

	const SCREEN = 'performant-media-replace';

	const KEY = 'perfreplace_replace';

	/**
	 * Hook the three links. Called from Plugin::boot() on admin requests only.
	 */
	public static function register(): void {
		add_filter( 'media_row_actions', array( self::class, 'row_actions' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( self::class, 'grid_fields' ), 10, 2 );
		add_action( 'attachment_submitbox_misc_actions', array( self::class, 'submitbox' ) );
	}

	/**
	 * Media list row actions.
	 *
	 * @param array<string,string> $actions Row actions.
	 * @param WP_Post              $post    The attachment.
	 * @return array<string,string>
	 */
	public static function row_actions( array $actions, WP_Post $post ): array {
		if ( self::can_replace( $post->ID ) ) {
			$actions[ self::KEY ] = self::anchor( $post->ID );
		}
		return $actions;
	}

	/**
	 * Grid modal details panel: an HTML field, rendered by core.
	 *
	 * @param array<string,array<string,mixed>> $fields Fields.
	 * @param WP_Post                           $post   The attachment.
	 * @return array<string,array<string,mixed>>
	 */
	public static function grid_fields( array $fields, WP_Post $post ): array {
		if ( self::can_replace( $post->ID ) ) {
			$fields[ self::KEY ] = array(
				'label' => __( 'Replace file', 'performant-media-replace' ),
				'input' => 'html',
				'html'  => self::anchor( $post->ID ),
			);
		}
		return $fields;
	}

	/**
	 * Edit screen: a line in the Publish box.
	 *
	 * @param WP_Post $post The attachment.
	 */
	public static function submitbox( WP_Post $post ): void {
		if ( ! self::can_replace( $post->ID ) ) {
			return;
		}
		echo '<div class="misc-pub-section perfreplace-replace">' . self::anchor( $post->ID ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- anchor() escapes.
	}

	/**
	 * The screen's URL for one attachment, with the nonce the screen checks.
	 *
	 * @param int $id The attachment ID.
	 */
	public static function url( int $id ): string {
		return wp_nonce_url(
			admin_url( 'upload.php?page=' . self::SCREEN . '&attachment=' . $id ),
			'perfreplace_screen_' . $id
		);
	}

	/**
	 * Only users who may replace see a link (F1): upload rights and rights over this attachment.
	 *
	 * @param int $id The attachment ID.
	 */
	public static function can_replace( int $id ): bool {
		return current_user_can( 'upload_files' ) && current_user_can( 'edit_post', $id );
	}

	/**
	 * The link markup. Escaped here, so callers can put it straight into HTML.
	 *
	 * @param int $id The attachment ID.
	 */
	private static function anchor( int $id ): string {
		return '<a href="' . esc_url( self::url( $id ) ) . '">' . esc_html__( 'Replace file', 'performant-media-replace' ) . '</a>';
	}
}
