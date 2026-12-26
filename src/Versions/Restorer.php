<?php
/**
 * Restore the previous file (SPEC §9 component 12, F4).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Versions;

use Performant\MediaReplace\Replace\Swapper;
use Performant\MediaReplace\Replace\Validator;
use WP_Error;

/**
 * One restore is a journalled swap whose source is the original inside the previous folder.
 * The replaced file becomes the new previous file, so a restore can be undone.
 */
final class Restorer {

	/**
	 * Restore the previous file.
	 *
	 * @param positive-int $id                Attachment ID.
	 * @param bool         $clear_page_caches Whether to purge the supported page caches.
	 * @return array{old:array<string,mixed>,new:array<string,mixed>,caches:string[]}|WP_Error
	 */
	public static function restore( int $id, bool $clear_page_caches = true ) {
		$ok = Validator::check_attachment( $id );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$record = Store::get( $id );
		if ( null === $record ) {
			return new WP_Error( 'perfreplace_no_previous', __( 'There is no previous file to restore.', 'performant-media-replace' ), array( 'status' => 404 ) );
		}
		$source = self::source( $id, $record );
		if ( null === $source ) {
			return new WP_Error( 'perfreplace_previous_missing', __( "The previous file is missing from this server, so it can't be restored.", 'performant-media-replace' ), array( 'status' => 410 ) );
		}
		return Swapper::transact( $id, $source, true, $clear_page_caches, 'restore' );
	}

	/**
	 * Absolute path of the original inside the previous folder, or null when it is not there.
	 *
	 * @param int                 $id     Attachment ID.
	 * @param array<string,mixed> $record The previous-file record.
	 */
	private static function source( int $id, array $record ): ?string {
		$folder = Store::folder_path( $id );
		if ( null === $folder ) {
			return null;
		}
		$meta = is_array( $record['metadata'] ?? null ) ? $record['metadata'] : array();
		$name = ! empty( $meta['original_image'] ) ? (string) $meta['original_image'] : (string) ( $record['attached_file'] ?? '' );
		$path = $folder . '/' . wp_basename( $name );
		return '' !== $name && is_file( $path ) ? $path : null;
	}
}
