<?php
/**
 * Compares the attached file with the staged one for the replace screen (SPEC §9 component 5).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Replace;

use WP_Error;

/**
 * Reads names, sizes and dimensions only. No file is opened for writing or changed.
 */
final class Preview {

	/**
	 * Shape change above this fraction of the old ratio triggers the warning (SPEC F2: 1%).
	 */
	const ASPECT_TOLERANCE = 0.01;

	/**
	 * Most other copies listed; the list has to stay short on screen.
	 */
	const MAX_OTHER_COPIES = 50;

	/**
	 * Old and new facts for the replace screen.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $staged_path   Path of the staged file, from Staging::find().
	 * @return array<string,mixed>|WP_Error
	 */
	public static function compare( int $attachment_id, string $staged_path ) {
		if ( ! is_file( $staged_path ) ) {
			return new WP_Error( 'perfreplace_staged_missing', __( 'The uploaded file is gone. Choose the file again.', 'performant-media-replace' ), array( 'status' => 410 ) );
		}

		$attached = (string) get_attached_file( $attachment_id, true );
		$old      = self::old_facts( $attachment_id, $attached );
		$new      = self::new_facts( $staged_path );

		return array(
			'old'            => $old,
			'new'            => $new,
			'aspect_warning' => self::shape_changed( $old['width'], $old['height'], $new['width'], $new['height'] ),
			'other_copies'   => self::other_copies( $attachment_id, $attached ),
		);
	}

	/**
	 * The attached file's name, address, size and type.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $attached      Absolute path of the attached file.
	 * @return array{name:string,url:string,width:?int,height:?int,bytes:int,mime:string}
	 */
	private static function old_facts( int $attachment_id, string $attached ): array {
		$mime = (string) get_post_mime_type( $attachment_id );
		$size = self::is_image( $mime ) ? self::old_dimensions( $attachment_id ) : array( null, null );

		return array(
			'name'   => basename( $attached ),
			'url'    => (string) wp_get_attachment_url( $attachment_id ),
			'width'  => $size[0],
			'height' => $size[1],
			'bytes'  => self::bytes( $attached ),
			'mime'   => $mime,
		);
	}

	/**
	 * The original's size when core kept one (the attached file is then a scaled copy), else the metadata's.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{0:?int,1:?int}
	 */
	private static function old_dimensions( int $attachment_id ): array {
		$original = wp_get_original_image_path( $attachment_id );
		if ( is_string( $original ) && file_exists( $original ) ) {
			$size = wp_getimagesize( $original );
			if ( is_array( $size ) ) {
				return array( (int) $size[0], (int) $size[1] );
			}
		}

		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( is_array( $meta ) && isset( $meta['width'], $meta['height'] ) ) {
			return array( (int) $meta['width'], (int) $meta['height'] );
		}
		return array( null, null );
	}

	/**
	 * The staged file's dimensions, size and type.
	 *
	 * @param string $staged_path Path of the staged file.
	 * @return array{width:?int,height:?int,bytes:int,mime:string}
	 */
	private static function new_facts( string $staged_path ): array {
		$size = wp_getimagesize( $staged_path );
		if ( is_array( $size ) ) {
			$mime = (string) $size['mime'];
			$dims = self::oriented_dimensions( $staged_path, (int) $size[0], (int) $size[1] );
		} else {
			$mime = (string) wp_check_filetype( $staged_path )['type'];
			$dims = array( null, null );
		}

		return array(
			'width'  => $dims[0],
			'height' => $dims[1],
			'bytes'  => self::bytes( $staged_path ),
			'mime'   => $mime,
		);
	}

	/**
	 * Core rotates on generation, so a sideways EXIF orientation (5 to 8) shows the swapped size.
	 *
	 * @param string $path   Image path.
	 * @param int    $width  Stored width.
	 * @param int    $height Stored height.
	 * @return array{0:int,1:int}
	 */
	private static function oriented_dimensions( string $path, int $width, int $height ): array {
		require_once ABSPATH . 'wp-admin/includes/image.php'; // Not loaded on REST requests.
		$meta        = wp_read_image_metadata( $path );
		$orientation = is_array( $meta ) ? (int) ( $meta['orientation'] ?? 1 ) : 1;
		return ( $orientation >= 5 && $orientation <= 8 ) ? array( $height, $width ) : array( $width, $height );
	}

	/**
	 * True when the new ratio differs from the old one by more than the tolerance.
	 *
	 * @param ?int $old_w Old width, null for non-images.
	 * @param ?int $old_h Old height.
	 * @param ?int $new_w New width.
	 * @param ?int $new_h New height.
	 */
	private static function shape_changed( ?int $old_w, ?int $old_h, ?int $new_w, ?int $new_h ): bool {
		if ( null === $old_w || null === $old_h || null === $new_w || null === $new_h || 0 === $old_h || 0 === $new_h ) {
			return false;
		}
		$old_ratio = $old_w / $old_h;
		return abs( ( $new_w / $new_h ) - $old_ratio ) / $old_ratio > self::ASPECT_TOLERANCE;
	}

	/**
	 * Files beside the attached one that look like derived copies, plus whatever the filter adds.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $attached      Absolute path of the attached file.
	 * @return string[] Basenames (or the filter's paths), sorted, at most MAX_OTHER_COPIES.
	 */
	private static function other_copies( int $attachment_id, string $attached ): array {
		$original = wp_get_original_image_path( $attachment_id );
		$base     = basename( is_string( $original ) && '' !== $original ? $original : $attached );
		$stem     = pathinfo( $base, PATHINFO_FILENAME );
		$own      = array_merge( array( basename( $attached ), $base ), self::size_names( $attachment_id ) );

		$found = self::derived_names( dirname( $attached ), $own, $base, $stem );

		/**
		 * Lets another plugin list its copies of the file. Paths are relative to uploads.
		 *
		 * @param string[] $paths         Copies found so far.
		 * @param int      $attachment_id Attachment ID.
		 */
		$paths = (array) apply_filters( 'perfreplace_other_copies', $found, $attachment_id );
		$paths = array_filter( array_map( 'strval', $paths ), static fn ( string $path ): bool => '' !== $path );

		$list = array_values( array_unique( $paths ) );
		sort( $list, SORT_STRING );
		return array_slice( $list, 0, self::MAX_OTHER_COPIES );
	}

	/**
	 * Files in the folder whose names look derived from the original, and that are not our own files.
	 *
	 * @param string   $dir  Folder of the attached file.
	 * @param string[] $own  Names that are ours: the attached file, the original, the sizes.
	 * @param string   $base Original's file name.
	 * @param string   $stem Original's file name without its extension.
	 * @return string[]
	 */
	private static function derived_names( string $dir, array $own, string $base, string $stem ): array {
		$found   = array();
		$entries = scandir( $dir );
		foreach ( is_array( $entries ) ? $entries : array() as $name ) {
			if ( in_array( $name, $own, true ) || ! self::is_derived_name( $name, $base, $stem ) ) {
				continue;
			}
			if ( is_file( $dir . '/' . $name ) ) {
				$found[] = $name;
			}
		}
		return $found;
	}

	/**
	 * `photo.jpg.webp` (the original's name plus more) or `photo.avif` (the stem plus more).
	 *
	 * @param string $name File name in the folder.
	 * @param string $base Original's file name.
	 * @param string $stem Original's file name without its extension.
	 */
	private static function is_derived_name( string $name, string $base, string $stem ): bool {
		return 0 === strpos( $name, $base . '.' ) || 0 === strpos( $name, $stem . '.' );
	}

	/**
	 * File names of the attachment's generated sizes, from its metadata.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string[]
	 */
	private static function size_names( int $attachment_id ): array {
		$meta  = wp_get_attachment_metadata( $attachment_id );
		$sizes = is_array( $meta ) ? ( $meta['sizes'] ?? array() ) : array();
		$names = array();
		foreach ( (array) $sizes as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$names[] = (string) $size['file'];
			}
		}
		return $names;
	}

	/**
	 * True for an image MIME type.
	 *
	 * @param string $mime MIME type.
	 */
	private static function is_image( string $mime ): bool {
		return 0 === strpos( $mime, 'image/' );
	}

	/**
	 * Size of a file in bytes, 0 when it is not there.
	 *
	 * @param string $path File path.
	 */
	private static function bytes( string $path ): int {
		return is_file( $path ) ? (int) filesize( $path ) : 0;
	}
}
