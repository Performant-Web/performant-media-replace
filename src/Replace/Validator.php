<?php
/**
 * Decides whether an attachment may be replaced and whether a file may replace it.
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Replace;

use WP_Error;

/**
 * The checks every route and the screen ask before anything is staged or moved (SPEC §9, F2, F5, F6).
 */
final class Validator {

	/**
	 * May this attachment be replaced at all?
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return true|WP_Error
	 */
	public static function check_attachment( int $attachment_id ) {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return self::error( 'perfreplace_not_found', __( 'This file no longer exists.', 'performant-media-replace' ), 404 );
		}

		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $attachment_id ) ) {
			return self::error( 'perfreplace_forbidden', __( "You can't replace this file", 'performant-media-replace' ), 403 );
		}

		$path = get_attached_file( $attachment_id, true );
		if ( ! is_string( $path ) || '' === $path || ! file_exists( $path ) ) {
			return self::error( 'perfreplace_not_local', __( 'This file is not stored on this server. Replace it where it is stored.', 'performant-media-replace' ), 409 );
		}

		$uploads = wp_upload_dir( null, false );
		if ( ! wp_is_writable( dirname( $path ) ) || ! wp_is_writable( $uploads['basedir'] ) ) {
			return self::error( 'perfreplace_not_writable', __( "The uploads folder can't be written to. Ask your host to make it writable.", 'performant-media-replace' ), 409 );
		}

		/**
		 * Lets a site veto a replacement. Anything but a WP_Error is ignored.
		 *
		 * @param bool|WP_Error $can_replace True; return a WP_Error to refuse.
		 * @param int  $attachment_id Attachment ID.
		 */
		$verdict = apply_filters( 'perfreplace_can_replace', true, $attachment_id );
		if ( $verdict instanceof WP_Error ) {
			$data = $verdict->get_error_data();
			if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
				$verdict->add_data( array( 'status' => 403 ) );
			}
			return $verdict;
		}

		return true;
	}

	/**
	 * May this uploaded file replace the attachment's file?
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $tmp_path      The upload's temporary path.
	 * @param string $file_name     The name the user's file had.
	 * @param int    $bytes         Its size.
	 * @return true|WP_Error
	 */
	public static function check_file( int $attachment_id, string $tmp_path, string $file_name, int $bytes ) {
		$max = (int) wp_max_upload_size();
		if ( $bytes > $max ) {
			return self::error(
				'perfreplace_too_large',
				/* translators: %s: the upload limit, such as "2 MB". */
				sprintf( __( 'This file is larger than the upload limit of %s.', 'performant-media-replace' ), size_format( $max ) ),
				413
			);
		}

		$check = wp_check_filetype_and_ext( $tmp_path, $file_name );
		$type  = is_string( $check['type'] ) ? $check['type'] : '';

		if ( self::is_svg( $tmp_path, $file_name, $type ) ) {
			return self::error( 'perfreplace_svg', __( "SVG files can't be used to replace.", 'performant-media-replace' ), 415 );
		}

		if ( '' === $type || get_post_mime_type( $attachment_id ) !== $type ) {
			return self::error(
				'perfreplace_type',
				/* translators: %s: the file type, such as "JPEG" or "PDF". */
				sprintf( __( 'Choose a %s file. A different file type would change the address.', 'performant-media-replace' ), self::type_label( $attachment_id ) ),
				415
			);
		}

		return true;
	}

	/**
	 * Is the upload an SVG by name or by content?
	 *
	 * @param string $tmp_path  Temporary path.
	 * @param string $file_name Original name.
	 * @param string $type      Type WordPress detected.
	 */
	private static function is_svg( string $tmp_path, string $file_name, string $type ): bool {
		if ( in_array( strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) ), array( 'svg', 'svgz' ), true ) || 'image/svg+xml' === $type ) {
			return true;
		}
		if ( function_exists( 'finfo_open' ) && is_readable( $tmp_path ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			if ( $finfo ) {
				// No finfo_close(): deprecated in PHP 8.5; the object is freed when it goes out of scope.
				$detected = finfo_file( $finfo, $tmp_path );
				return 'image/svg+xml' === $detected;
			}
		}
		return false;
	}

	/**
	 * Name the file type the user should choose.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function type_label( int $attachment_id ): string {
		if ( 'image/jpeg' === get_post_mime_type( $attachment_id ) ) {
			return 'JPEG';
		}
		$path = (string) get_attached_file( $attachment_id, true );
		return strtoupper( pathinfo( $path, PATHINFO_EXTENSION ) );
	}

	/**
	 * Build a refusal.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
