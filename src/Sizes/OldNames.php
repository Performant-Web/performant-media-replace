<?php
/**
 * Keeps old thumbnail and -scaled addresses working from the new image (SPEC §9 component 10).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Sizes;

use WP_Error;

/**
 * Writes the old size names the new metadata does not reuse, records them and deletes them with the attachment.
 */
final class OldNames {

	public const META_KEY = '_perfreplace_old_names';

	/**
	 * Write the old names from the new image.
	 *
	 * @param int                 $id       Attachment ID.
	 * @param array<string,mixed> $old_meta Metadata before the replace.
	 * @param array<string,mixed> $new_meta Metadata of the new image.
	 * @return string[]|WP_Error Relative paths written.
	 */
	public static function write( int $id, array $old_meta, array $new_meta ) {
		$base = trailingslashit( wp_upload_dir()['basedir'] );
		if ( empty( $old_meta['file'] ) || empty( $new_meta['file'] ) ) {
			return array();
		}
		$dir     = self::folder( (string) $old_meta['file'] );
		$new_src = $base . $new_meta['file'];
		$written = array();

		foreach ( self::missing_sizes( $old_meta, $new_meta ) as $size ) {
			$relative = $dir . $size['file'];
			if ( file_exists( $base . $relative ) ) {
				continue;
			}
			$result = self::save_size( $new_src, $base . $relative, (int) $size['width'], (int) $size['height'] );
			if ( is_wp_error( $result ) ) {
				self::remove( $written );
				return $result;
			}
			$written[] = $relative;
		}

		$scaled = self::keep_scaled( $id, $old_meta, $new_meta );
		if ( null !== $scaled ) {
			$written[] = $scaled;
		}
		self::record( $id, $written );
		return $written;
	}

	/**
	 * Delete the recorded files that are still ours, then the record.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function delete_for_attachment( int $id ): void {
		if ( $id < 1 ) {
			return;
		}
		$recorded = get_post_meta( $id, self::META_KEY, true );
		$attached = get_post_meta( $id, '_wp_attached_file', true );
		if ( is_array( $recorded ) && is_string( $attached ) && '' !== $attached ) {
			$base    = trailingslashit( wp_upload_dir()['basedir'] );
			$dir     = self::folder( $attached );
			$current = Regenerator::generated_files( $id );
			foreach ( $recorded as $relative ) {
				$inside = is_string( $relative ) && 0 === strpos( $relative, $dir ) && false === strpos( $relative, '..' );
				if ( $inside && ! in_array( $relative, $current, true ) && $relative !== $attached ) {
					wp_delete_file( $base . $relative );
				}
			}
		}
		delete_post_meta( $id, self::META_KEY );
	}

	/**
	 * Old size entries whose file the new metadata does not use.
	 *
	 * @param array<string,mixed> $old_meta Old metadata.
	 * @param array<string,mixed> $new_meta New metadata.
	 * @return array<int,array<string,mixed>>
	 */
	private static function missing_sizes( array $old_meta, array $new_meta ): array {
		$used = array();
		foreach ( (array) ( $new_meta['sizes'] ?? array() ) as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$used[] = $size['file'];
			}
		}
		$missing = array();
		foreach ( (array) ( $old_meta['sizes'] ?? array() ) as $size ) {
			$usable = is_array( $size ) && ! empty( $size['file'] ) && ! empty( $size['width'] ) && ! empty( $size['height'] );
			if ( $usable && ! in_array( $size['file'], $used, true ) && ! in_array( $size['file'], $missing, true ) ) {
				$missing[ $size['file'] ] = $size;
			}
		}
		return array_values( $missing );
	}

	/**
	 * Crop the new image to the old aspect ratio and save it at the old size under the old name.
	 *
	 * Uses crop() rather than resize(): resize() refuses to enlarge, and the new image is often smaller.
	 *
	 * @param string $source New original, absolute.
	 * @param string $target Old file, absolute.
	 * @param int    $width  Old width.
	 * @param int    $height Old height.
	 * @return true|WP_Error
	 */
	private static function save_size( string $source, string $target, int $width, int $height ) {
		$editor = wp_get_image_editor( $source );
		$error  = is_wp_error( $editor ) ? $editor : self::crop_to_ratio( $editor, $width, $height );
		$saved  = is_wp_error( $error ) ? $error : $editor->save( $target );
		if ( is_wp_error( $saved ) ) {
			return new WP_Error(
				'perfreplace_old_names',
				sprintf(
					/* translators: %s: the reason */
					__( 'An old thumbnail name could not be written: %s.', 'performant-media-replace' ),
					rtrim( $saved->get_error_message(), '.' )
				),
				array( 'status' => 500 )
			);
		}
		return true;
	}

	/**
	 * Take the largest centred crop with the target's aspect ratio and scale it to the target size.
	 *
	 * @param \WP_Image_Editor $editor Editor on the new original.
	 * @param int              $width  Target width.
	 * @param int              $height Target height.
	 * @return true|WP_Error
	 */
	private static function crop_to_ratio( $editor, int $width, int $height ) {
		$size   = $editor->get_size();
		$ratio  = $width / $height;
		$crop_w = (int) $size['width'];
		$crop_h = (int) $size['height'];
		if ( $crop_w / $crop_h > $ratio ) {
			$crop_w = (int) round( $crop_h * $ratio );
		} else {
			$crop_h = (int) round( $crop_w / $ratio );
		}
		$x = (int) floor( ( (int) $size['width'] - $crop_w ) / 2 );
		$y = (int) floor( ( (int) $size['height'] - $crop_h ) / 2 );
		return $editor->crop( $x, $y, $crop_w, $crop_h, $width, $height );
	}

	/**
	 * Copy the new original to the old -scaled path so its address stays.
	 *
	 * @param int                 $id       Attachment ID.
	 * @param array<string,mixed> $old_meta Old metadata.
	 * @param array<string,mixed> $new_meta New metadata.
	 * @return string|null Relative path written.
	 */
	private static function keep_scaled( int $id, array $old_meta, array $new_meta ): ?string {
		$scaled = (string) $old_meta['file'];
		if ( empty( $old_meta['original_image'] ) || ! empty( $new_meta['original_image'] ) || $scaled === $new_meta['file'] ) {
			return null;
		}
		$base = trailingslashit( wp_upload_dir()['basedir'] );
		if ( file_exists( $base . $scaled ) || ! copy( $base . $new_meta['file'], $base . $scaled ) ) {
			return null;
		}
		$new_meta['original_image'] = wp_basename( $new_meta['file'] );
		$new_meta['file']           = $scaled;
		update_post_meta( $id, '_wp_attached_file', $scaled );
		wp_update_attachment_metadata( $id, $new_meta );
		return $scaled;
	}

	/**
	 * Merge new names into the record.
	 *
	 * @param int      $id    Attachment ID.
	 * @param string[] $names Relative paths.
	 */
	private static function record( int $id, array $names ): void {
		if ( ! $names ) {
			return;
		}
		$existing = get_post_meta( $id, self::META_KEY, true );
		$merged   = array_values( array_unique( array_merge( is_array( $existing ) ? $existing : array(), $names ) ) );
		update_post_meta( $id, self::META_KEY, $merged );
	}

	/**
	 * Delete files this call wrote.
	 *
	 * @param string[] $relative Relative paths.
	 */
	private static function remove( array $relative ): void {
		$base = trailingslashit( wp_upload_dir()['basedir'] );
		foreach ( $relative as $path ) {
			wp_delete_file( $base . $path );
		}
	}

	/**
	 * Folder of a relative file, with a trailing slash, or empty.
	 *
	 * @param string $relative Relative path.
	 */
	private static function folder( string $relative ): string {
		$dir = ltrim( dirname( $relative ), '.' );
		return '' === $dir ? '' : trailingslashit( $dir );
	}
}
