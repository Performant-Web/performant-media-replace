<?php
/**
 * Holds the user's new file until it is confirmed (SPEC §9 component 4).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Replace;

use Performant\MediaReplace\Versions\Store;
use WP_Error;

/**
 * Owns uploads/performant-media-replace/staging/. The token lives only in the file name:
 * `<attachment ID>-<token>.<ext>`. Callers do the nonce check at the route.
 */
final class Staging {

	const TOKEN_PATTERN = '/^[A-Za-z0-9]{32}$/';

	/**
	 * Absolute path of the staging folder.
	 */
	public static function dir(): string {
		return Store::base_dir() . '/staging';
	}

	/**
	 * Validate and keep one uploaded file for an attachment. A second upload replaces the first.
	 *
	 * @param int                 $attachment_id Attachment ID.
	 * @param array<string,mixed> $file          One $_FILES entry.
	 * @return array{token:string,path:string,bytes:int}|WP_Error
	 */
	public static function receive( int $attachment_id, array $file ) {
		$ok = Validator::check_attachment( $attachment_id );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$ok = Validator::check_file( $attachment_id, (string) ( $file['tmp_name'] ?? '' ), (string) ( $file['name'] ?? '' ), (int) ( $file['size'] ?? 0 ) );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$ready = self::ensure_dir();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		self::drop_all( $attachment_id );

		// Resolved before the filter exists: dir() asks wp_upload_dir(), which would call the filter again.
		$staging = self::dir();
		$filter  = static function ( array $dirs ) use ( $staging ): array {
			$dirs['path']   = $staging;
			$dirs['url']    = '';
			$dirs['subdir'] = '/performant-media-replace/staging';
			return $dirs;
		};
		add_filter( 'upload_dir', $filter );
		require_once ABSPATH . 'wp-admin/includes/file.php'; // Not loaded on REST requests.
		$stored = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'action'    => 'perfreplace_stage',
			)
		);
		remove_filter( 'upload_dir', $filter );

		if ( isset( $stored['error'] ) ) {
			return new WP_Error( 'perfreplace_upload', (string) $stored['error'], array( 'status' => 400 ) );
		}

		$token = wp_generate_password( 32, false );
		$ext   = strtolower( pathinfo( (string) get_attached_file( $attachment_id, true ), PATHINFO_EXTENSION ) );
		$path  = self::dir() . '/' . $attachment_id . '-' . $token . '.' . $ext;
		if ( ! rename( $stored['file'], $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Our own folder.
			wp_delete_file( $stored['file'] );
			return new WP_Error( 'perfreplace_upload', __( 'The file could not be uploaded.', 'performant-media-replace' ), array( 'status' => 400 ) );
		}

		return array(
			'token' => $token,
			'path'  => $path,
			'bytes' => (int) filesize( $path ),
		);
	}

	/**
	 * Path of the staged file for a token, or null.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $token         Staging token.
	 */
	public static function find( int $attachment_id, string $token ): ?string {
		if ( 1 !== preg_match( self::TOKEN_PATTERN, $token ) ) {
			return null;
		}
		$matches = glob( self::dir() . '/' . $attachment_id . '-' . $token . '.*' );
		return ( is_array( $matches ) && isset( $matches[0] ) ) ? $matches[0] : null;
	}

	/**
	 * Delete the staged file for a token.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $token         Staging token.
	 * @return bool True when a file was deleted.
	 */
	public static function drop( int $attachment_id, string $token ): bool {
		$path = self::find( $attachment_id, $token );
		if ( null === $path ) {
			return false;
		}
		wp_delete_file( $path );
		return ! file_exists( $path );
	}

	/**
	 * Delete staged files older than a day, oldest first.
	 *
	 * @param int $limit Most files to delete in one run.
	 * @return int How many were deleted.
	 */
	public static function delete_stale( int $limit = 100 ): int {
		$files = glob( self::dir() . '/*' );
		if ( ! is_array( $files ) ) {
			return 0;
		}
		$cutoff = time() - DAY_IN_SECONDS;
		$stale  = array();
		foreach ( $files as $file ) {
			$time = is_file( $file ) && 'index.php' !== basename( $file ) ? filemtime( $file ) : false;
			if ( false !== $time && $time < $cutoff ) {
				$stale[ $file ] = $time;
			}
		}
		asort( $stale );
		$deleted = 0;
		foreach ( array_keys( array_slice( $stale, 0, max( 0, $limit ), true ) ) as $file ) {
			wp_delete_file( $file );
			if ( ! file_exists( $file ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * Delete every staged file of one attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function drop_all( int $attachment_id ): void {
		$matches = glob( self::dir() . '/' . $attachment_id . '-*' );
		foreach ( is_array( $matches ) ? $matches : array() as $file ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Create the staging folder with an empty index.php.
	 *
	 * @return true|WP_Error
	 */
	private static function ensure_dir() {
		$ready = Store::ensure_base();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'perfreplace_not_writable', __( 'The uploads folder is not writable.', 'performant-media-replace' ), array( 'status' => 500 ) );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Our own folder.
		}
		return true;
	}
}
