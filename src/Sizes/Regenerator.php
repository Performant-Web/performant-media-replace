<?php
/**
 * Lists the files core generated for an attachment and makes new metadata (SPEC §9 component 9).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Sizes;

use WP_Error;

/**
 * Sizes come from core, so its filters (image_editor_output_format and so on) are respected.
 * Moving files is the Swapper's job and old names are OldNames'; this class does neither.
 */
final class Regenerator {

	/**
	 * Paths, relative to uploads, of the files the stored metadata names as generated.
	 *
	 * @param int $id Attachment ID.
	 * @return string[]
	 */
	public static function generated_files( int $id ): array {
		$meta     = wp_get_attachment_metadata( $id );
		$attached = get_post_meta( $id, '_wp_attached_file', true );
		if ( ! is_array( $meta ) || ! is_string( $attached ) || '' === $attached ) {
			return array();
		}
		$dir   = ltrim( dirname( $attached ), '.' );
		$dir   = '' === $dir ? '' : trailingslashit( $dir );
		$names = array();

		if ( ! empty( $meta['original_image'] ) ) {
			// The attached file is the -scaled copy that core made.
			$names[] = $attached;
		}
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			self::collect_size( $size, $dir, $names );
		}
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		foreach ( is_array( $backups ) ? $backups : array() as $size ) {
			if ( is_array( $size ) && ! empty( $size['file'] ) ) {
				$names[] = $dir . $size['file'];
			}
		}

		$original = ! empty( $meta['original_image'] ) ? $dir . $meta['original_image'] : $attached;
		$names    = array_filter(
			$names,
			static function ( $name ) use ( $original ) {
				return $name !== $original;
			}
		);
		return array_values( array_unique( $names ) );
	}

	/**
	 * Paths, relative to uploads, of the files core is expected to make for the file at $original, before it makes them.
	 *
	 * Follows core's own size logic so only names core would use are ever listed. Output-format filters, sizes added by plugins
	 * and a PDF preview's own sizes (they depend on the page) are not predicted; the Swapper logs those after the fact.
	 *
	 * @param int    $id       Attachment ID.
	 * @param string $original Absolute path of the new original.
	 * @return string[]
	 */
	public static function expected_files( int $id, string $original ): array {
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$mime = (string) get_post_mime_type( $id );
		$dir  = ltrim( dirname( (string) get_post_meta( $id, '_wp_attached_file', true ) ), '.' );
		$dir  = '' === $dir ? '' : trailingslashit( $dir );
		$name = pathinfo( $original, PATHINFO_FILENAME );
		$ext  = pathinfo( $original, PATHINFO_EXTENSION );
		$out  = array();

		if ( 'application/pdf' === $mime ) {
			$out[] = $dir . $name . '-pdf.jpg';
			return array_values( array_unique( $out ) );
		}
		$dims = 0 === strpos( $mime, 'image/' ) ? wp_getimagesize( $original ) : false;
		if ( ! is_array( $dims ) || empty( $dims[0] ) || empty( $dims[1] ) ) {
			return array();
		}
		list( $w, $h ) = array_map( 'intval', $dims );

		$threshold = (int) apply_filters( 'big_image_size_threshold', 2560, array( $w, $h ), $original, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		if ( $threshold > 0 && ( $w > $threshold || $h > $threshold ) ) {
			$out[] = $dir . $name . '-scaled.' . $ext; // Core makes the sizes from the original, not from this copy.
		}
		foreach ( wp_get_registered_image_subsizes() as $size ) {
			$made = image_resize_dimensions( $w, $h, (int) $size['width'], (int) $size['height'], (bool) $size['crop'] );
			if ( $made ) {
				$out[] = $dir . $name . '-' . $made[4] . 'x' . $made[5] . '.' . $ext;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Absolute path of the file to regenerate from: the original when a -scaled copy exists, else the attached file.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function original_path( int $id ): string {
		$original = wp_get_original_image_path( $id );
		if ( $original && file_exists( $original ) ) {
			return $original;
		}
		return (string) get_attached_file( $id, true );
	}

	/**
	 * Make and save new metadata for the file at $original_path.
	 *
	 * @param int    $id            Attachment ID.
	 * @param string $original_path Absolute path of the new original.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function generate( int $id, string $original_path ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$metadata = wp_generate_attachment_metadata( $id, $original_path );
		$mime     = (string) get_post_mime_type( $id );

		if ( 0 === strpos( $mime, 'image/' ) && ( empty( $metadata['width'] ) ) ) {
			return new WP_Error(
				'perfreplace_metadata',
				sprintf(
					/* translators: %s: the reason */
					__( "The new image's sizes could not be made: %s.", 'performant-media-replace' ),
					self::reason( $original_path )
				),
				array( 'status' => 500 )
			);
		}
		wp_update_attachment_metadata( $id, $metadata );
		return $metadata;
	}

	/**
	 * Collect the files of one size entry, including any sources core stored.
	 *
	 * @param mixed    $size  One metadata sizes entry.
	 * @param string   $dir   Folder of the attached file, with a trailing slash or empty.
	 * @param string[] $names Collected names, added to.
	 */
	private static function collect_size( $size, string $dir, array &$names ): void {
		if ( ! is_array( $size ) ) {
			return;
		}
		if ( ! empty( $size['file'] ) ) {
			$names[] = $dir . $size['file'];
		}
		foreach ( (array) ( $size['sources'] ?? array() ) as $source ) {
			if ( is_array( $source ) && ! empty( $source['file'] ) ) {
				$names[] = $dir . $source['file'];
			}
		}
	}

	/**
	 * The editor's own error for a file, else a plain reason.
	 *
	 * @param string $path Absolute path.
	 */
	private static function reason( string $path ): string {
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return rtrim( $editor->get_error_message(), '.' );
		}
		return __( 'the image could not be read', 'performant-media-replace' );
	}
}
