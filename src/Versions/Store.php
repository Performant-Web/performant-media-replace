<?php
/**
 * The previous-file folder and record (SPEC §9 component 6).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Versions;

use WP_Error;

/**
 * Owns uploads/performant-media-replace/<attachment ID>-<random>/ and the _perfreplace_previous meta.
 * Moving files in is the Swapper's job; callers check permissions through the Validator.
 */
final class Store {

	const META_KEY = '_perfreplace_previous';

	/**
	 * Absolute path of the base folder (per site on multisite: core's own uploads folder).
	 */
	public static function base_dir(): string {
		$uploads = wp_upload_dir( null, false );
		return $uploads['basedir'] . '/performant-media-replace';
	}

	/**
	 * Create the base folder with its index.php and .htaccess. Existing files are left alone.
	 *
	 * @return true|WP_Error
	 */
	public static function ensure_base() {
		$base = self::base_dir();
		if ( ! wp_mkdir_p( $base ) || ! is_writable( $base ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Plain check of our own folder.
			return self::not_writable();
		}
		$htaccess = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
		if ( ! self::write_if_missing( $base . '/index.php', "<?php\n// Silence is golden.\n" )
			|| ! self::write_if_missing( $base . '/.htaccess', $htaccess ) ) {
			return self::not_writable();
		}
		return true;
	}

	/**
	 * Make one previous-file folder for a replace and return its absolute path.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|WP_Error
	 */
	public static function create_folder( int $attachment_id ) {
		$ready = self::ensure_base();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$path = self::base_dir() . '/' . $attachment_id . '-' . strtolower( wp_generate_password( 16, false ) );
		if ( ! wp_mkdir_p( $path ) || ! self::write_if_missing( $path . '/index.php', "<?php\n// Silence is golden.\n" ) ) {
			return self::not_writable();
		}
		return $path;
	}

	/**
	 * Save the previous-file record. `bytes` is measured from the folder, never taken from the caller.
	 *
	 * @param int                 $attachment_id Attachment ID.
	 * @param array<string,mixed> $record        Record without `bytes`.
	 */
	public static function save( int $attachment_id, array $record ): void {
		$path            = self::safe_path( (string) ( $record['folder'] ?? '' ) );
		$record['bytes'] = null === $path ? 0 : self::folder_bytes( $path );
		update_post_meta( $attachment_id, self::META_KEY, $record );
	}

	/**
	 * The previous-file record, or null.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $attachment_id ): ?array {
		$record = get_post_meta( $attachment_id, self::META_KEY, true );
		return is_array( $record ) && ! empty( $record ) ? $record : null;
	}

	/**
	 * Whether the attachment has a previous-file record.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function exists( int $attachment_id ): bool {
		return null !== self::get( $attachment_id );
	}

	/**
	 * Absolute path of the record's folder; null with no record, or when the folder is gone or outside the base.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function folder_path( int $attachment_id ): ?string {
		$record = self::get( $attachment_id );
		return null === $record ? null : self::safe_path( (string) ( $record['folder'] ?? '' ) );
	}

	/**
	 * Discard the previous file after a confirmation that names it (SPEC §7, F4).
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $confirm       Must equal the previous file's name exactly.
	 * @return true|WP_Error
	 */
	public static function discard( int $attachment_id, string $confirm ) {
		$record = self::get( $attachment_id );
		if ( null === $record ) {
			return new WP_Error( 'perfreplace_no_previous', __( 'There is no previous file to discard.', 'performant-media-replace' ), array( 'status' => 404 ) );
		}
		if ( wp_basename( (string) ( $record['attached_file'] ?? '' ) ) !== $confirm ) {
			return new WP_Error( 'perfreplace_confirm', __( 'Type the file name to confirm.', 'performant-media-replace' ), array( 'status' => 400 ) );
		}
		$path = self::folder_path( $attachment_id );
		if ( null !== $path && ! self::remove_tree( $path ) ) {
			// Keep the record so the owner can try again; re-saving makes `bytes` count what is left.
			self::save( $attachment_id, $record );
			return new WP_Error( 'perfreplace_discard_failed', __( 'The previous file could not be deleted. Check that the uploads folder is writable, then try again.', 'performant-media-replace' ), array( 'status' => 500 ) );
		}
		self::forget( $attachment_id );
		return true;
	}

	/**
	 * Remove the folder and record when the attachment is deleted (deleting it is the confirmation).
	 * The record goes even when a file stayed behind; the return value says whether the folder is gone.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool True when there was no folder or it was removed fully.
	 */
	public static function delete_for_attachment( int $attachment_id ): bool {
		$path    = self::folder_path( $attachment_id );
		$removed = null === $path || self::remove_tree( $path );
		self::forget( $attachment_id );
		return $removed;
	}

	/**
	 * Uninstall: delete the whole base folder (every previous file and staged file). A symlinked base
	 * is left: what it points to is not ours.
	 *
	 * @return bool True when the folder is gone (or was never there).
	 */
	public static function delete_base(): bool {
		$base = self::base_dir();
		if ( is_link( $base ) ) {
			return false;
		}
		return ! is_dir( $base ) || self::remove_tree( $base );
	}

	/**
	 * Drop the attachment's previous-file record.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function forget( int $attachment_id ): void {
		if ( $attachment_id > 0 ) {
			delete_post_meta( $attachment_id, self::META_KEY );
		}
	}

	/**
	 * Number of previous files and their total size, from one query.
	 *
	 * @return array{count:int,bytes:int}
	 */
	public static function totals(): array {
		global $wpdb;
		$values = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One read for diagnostics.
		$bytes  = 0;
		foreach ( $values as $value ) {
			$record = maybe_unserialize( $value );
			$bytes += is_array( $record ) ? (int) ( $record['bytes'] ?? 0 ) : 0;
		}
		return array(
			'count' => count( $values ),
			'bytes' => $bytes,
		);
	}

	/**
	 * Resolve a record's folder name to a real path inside the base folder, or null.
	 *
	 * @param string $folder Folder name from the record.
	 */
	private static function safe_path( string $folder ): ?string {
		if ( '' === $folder ) {
			return null;
		}
		$base = realpath( self::base_dir() );
		$path = realpath( self::base_dir() . '/' . $folder );
		if ( false === $base || false === $path || ! str_starts_with( $path, $base . DIRECTORY_SEPARATOR ) || ! is_dir( $path ) ) {
			return null;
		}
		return $path;
	}

	/**
	 * Sum the sizes of the files under a folder.
	 *
	 * @param string $path Absolute folder path.
	 */
	private static function folder_bytes( string $path ): int {
		$bytes = 0;
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $item ) {
			$bytes += $item->isFile() ? (int) $item->getSize() : 0;
		}
		return $bytes;
	}

	/**
	 * Delete a folder and everything in it. The caller has checked the path. Keeps going after a
	 * failure so that as much as possible is removed, and reports whether the folder is gone.
	 *
	 * @param string $path Absolute folder path.
	 * @return bool True when nothing is left on disk.
	 */
	private static function remove_tree( string $path ): bool {
		$items   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		$removed = true;
		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				$removed = self::remove_dir( $item->getPathname() ) && $removed;
			} else {
				wp_delete_file( $item->getPathname() );
				$removed = $removed && ! file_exists( $item->getPathname() );
			}
		}
		return self::remove_dir( $path ) && $removed;
	}

	/**
	 * Remove one folder if it is empty. Checking first keeps a folder that still holds a file from
	 * raising a PHP warning; the caller reports the failure instead.
	 *
	 * @param string $path Absolute folder path.
	 */
	private static function remove_dir( string $path ): bool {
		$entries = scandir( $path );
		if ( false === $entries || count( $entries ) > 2 ) {
			return false;
		}
		return rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Our own folder.
	}

	/**
	 * Write a file unless it already exists.
	 *
	 * @param string $file    Absolute path.
	 * @param string $content File content.
	 */
	private static function write_if_missing( string $file, string $content ): bool {
		if ( file_exists( $file ) ) {
			return true;
		}
		return false !== file_put_contents( $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Our own folder.
	}

	/**
	 * The error for a folder we cannot write to (same message as the Validator).
	 */
	private static function not_writable(): WP_Error {
		return new WP_Error( 'perfreplace_not_writable', __( 'The uploads folder is not writable.', 'performant-media-replace' ), array( 'status' => 500 ) );
	}
}
