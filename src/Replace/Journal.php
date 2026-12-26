<?php
/**
 * The swap journal: lock, step log, rollback and recovery (SPEC §9 component 7, F5, F7).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Replace;

use WP_Error;

/**
 * Knows nothing about images: the Swapper logs each step before it runs it, and this class can undo them.
 * Journal shape: started, updated, saved (metadata, attached_file, mime_type, backup_sizes), steps (op, from, to, done).
 */
final class Journal {

	const META_KEY      = '_perfreplace_journal';
	const RECOVERED_KEY = '_perfreplace_recovered';

	/** Seconds without a write after which a swap counts as interrupted on our screen and routes. */
	const INTERRUPTED_AFTER = 600;

	/** Seconds without a write after which the daily sweep recovers a journal (SPEC F7). */
	const STALE_AFTER = 3600;

	/**
	 * Take the per-attachment lock and write the journal with the state to restore.
	 *
	 * @param int                 $attachment_id Attachment ID.
	 * @param array<string,mixed> $saved         metadata, attached_file, mime_type, backup_sizes.
	 * @return true|WP_Error
	 */
	public static function begin( int $attachment_id, array $saved ) {
		$now     = time();
		$journal = array(
			'started' => $now,
			'updated' => $now,
			'saved'   => $saved,
			'steps'   => array(),
		);
		if ( false === add_post_meta( $attachment_id, self::META_KEY, $journal, true ) ) {
			return new WP_Error( 'perfreplace_running', __( 'A replace of this file is already running.', 'performant-media-replace' ), array( 'status' => 409 ) );
		}
		return true;
	}

	/**
	 * Write a step before the caller runs it.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string      $op            `move` or `create`.
	 * @param string|null $from          Relative path a move starts from.
	 * @param string      $to            Relative path the step ends at.
	 * @return int The step's index, or -1 when the step is refused (nothing is written).
	 */
	public static function log( int $attachment_id, string $op, ?string $from, string $to ): int {
		return self::log_all( $attachment_id, array( array( $op, $from, $to ) ) );
	}

	/**
	 * Write several steps in one write, before the caller runs them. All or none: one refused step refuses all.
	 *
	 * @param int                                           $attachment_id Attachment ID.
	 * @param array<int,array{0:string,1:?string,2:string}> $steps         Each `[ op, from, to ]`.
	 * @return int Index of the first step written, or -1 when refused (nothing is written).
	 */
	public static function log_all( int $attachment_id, array $steps ): int {
		$journal = self::get( $attachment_id );
		if ( null === $journal || array() === $steps ) {
			return -1;
		}
		$first = count( $journal['steps'] );
		foreach ( $steps as list( $op, $from, $to ) ) {
			$paths = array( $to );
			if ( 'move' === $op ) {
				$paths[] = (string) $from;
			} else {
				$from = null;
			}
			if ( ! in_array( $op, array( 'move', 'create' ), true ) ) {
				return -1;
			}
			foreach ( $paths as $path ) {
				if ( null === self::resolve( $path ) ) {
					return -1;
				}
			}
			$journal['steps'][] = array(
				'op'   => $op,
				'from' => $from,
				'to'   => $to,
				'done' => false,
			);
		}
		$journal['updated'] = time();
		update_post_meta( $attachment_id, self::META_KEY, $journal );
		return $first;
	}

	/**
	 * Paths the journal already holds a `create` step for.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string[]
	 */
	public static function created_paths( int $attachment_id ): array {
		$journal = self::get( $attachment_id );
		$paths   = array();
		foreach ( $journal['steps'] ?? array() as $step ) {
			if ( is_array( $step ) && 'create' === ( $step['op'] ?? '' ) ) {
				$paths[] = (string) $step['to'];
			}
		}
		return $paths;
	}

	/**
	 * Mark a logged step as done.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $index         Index returned by log().
	 */
	public static function done( int $attachment_id, int $index ): void {
		$journal = self::get( $attachment_id );
		if ( null === $journal || ! isset( $journal['steps'][ $index ] ) ) {
			return;
		}
		$journal['steps'][ $index ]['done'] = true;
		$journal['updated']                 = time();
		update_post_meta( $attachment_id, self::META_KEY, $journal );
	}

	/**
	 * Delete the journal after a successful swap.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function finish( int $attachment_id ): void {
		self::drop( $attachment_id, self::META_KEY );
	}

	/**
	 * Whether a journal exists.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function exists( int $attachment_id ): bool {
		return null !== self::get( $attachment_id );
	}

	/**
	 * Undo the logged steps in reverse, then restore the saved state and delete the journal.
	 * Safe to run twice. A step that cannot be undone keeps the journal for the next run.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function rollback( int $attachment_id ): void {
		$journal = self::get( $attachment_id );
		if ( null === $journal ) {
			return;
		}
		$complete = true;
		foreach ( array_reverse( $journal['steps'], true ) as $step ) {
			if ( ! self::undo( $step ) ) {
				$complete = false;
			}
		}
		if ( ! $complete ) {
			return;
		}
		self::restore( $attachment_id, $journal['saved'] );
		self::drop( $attachment_id, self::META_KEY );
	}

	/**
	 * Roll back one attachment when its journal has not been written for 10 minutes.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool Whether a recovery ran and finished.
	 */
	public static function recover_if_interrupted( int $attachment_id ): bool {
		return self::recover( $attachment_id, self::INTERRUPTED_AFTER );
	}

	/**
	 * Daily sweep: recover journals not written for an hour, lowest attachment IDs first.
	 *
	 * @param int $limit Most journals to try in one run.
	 * @return int How many were recovered.
	 */
	public static function recover_stale( int $limit = 20 ): int {
		$recovered = 0;
		$tried     = 0;
		foreach ( self::journal_ids() as $id ) {
			if ( $tried >= $limit ) {
				break;
			}
			wp_cache_delete( (int) $id, 'post_meta' );
			if ( ! self::is_older_than( (int) $id, self::STALE_AFTER ) ) {
				continue;
			}
			++$tried;
			if ( self::recover( (int) $id, self::STALE_AFTER ) ) {
				++$recovered;
			}
		}
		return $recovered;
	}

	/**
	 * Uninstall: roll back every journal on the site, whatever its age, lowest attachment IDs first,
	 * so an interrupted swap's original is back at its address before our folder goes (Must never 1).
	 *
	 * @return int How many journals are left because a step could not be undone (0 when all are back).
	 */
	public static function recover_all(): int {
		$left = 0;
		foreach ( self::journal_ids() as $id ) {
			wp_cache_delete( $id, 'post_meta' );
			self::rollback( $id );
			$left += self::exists( $id ) ? 1 : 0;
		}
		return $left;
	}

	/**
	 * IDs of the attachments with a journal, ascending.
	 *
	 * @return int[]
	 */
	private static function journal_ids(): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id ASC", self::META_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Daily or at uninstall, and needs every journal.
		return array_map( 'intval', $ids );
	}

	/**
	 * Roll back when the journal is older than the given age and note it for the screen.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $age           Seconds.
	 */
	private static function recover( int $attachment_id, int $age ): bool {
		if ( ! self::is_older_than( $attachment_id, $age ) ) {
			return false;
		}
		self::rollback( $attachment_id );
		if ( self::exists( $attachment_id ) ) {
			return false;
		}
		update_post_meta( $attachment_id, self::RECOVERED_KEY, time() );
		return true;
	}

	/**
	 * Whether the attachment has a journal whose last write is older than the age.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $age           Seconds.
	 */
	private static function is_older_than( int $attachment_id, int $age ): bool {
		$journal = self::get( $attachment_id );
		return null !== $journal && (int) $journal['updated'] < time() - $age;
	}

	/**
	 * The journal, normalised, or null. A journal that is not an array is dropped so it cannot lock the file for ever.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string,mixed>|null
	 */
	private static function get( int $attachment_id ): ?array {
		$journal = get_post_meta( $attachment_id, self::META_KEY, true );
		if ( '' === $journal ) {
			return null;
		}
		if ( ! is_array( $journal ) ) {
			self::drop( $attachment_id, self::META_KEY );
			return null;
		}
		$journal['updated'] = (int) ( $journal['updated'] ?? 0 );
		$journal['saved']   = is_array( $journal['saved'] ?? null ) ? $journal['saved'] : array();
		$journal['steps']   = is_array( $journal['steps'] ?? null ) ? array_values( $journal['steps'] ) : array();
		return $journal;
	}

	/**
	 * Undo one step. True when the file is back (or was never there); false when it must be tried again.
	 *
	 * @param mixed $step A logged step.
	 */
	private static function undo( $step ): bool {
		if ( ! is_array( $step ) ) {
			return true;
		}
		$to = self::resolve( (string) ( $step['to'] ?? '' ) );
		if ( null === $to ) {
			return true; // Outside uploads: never touched.
		}
		if ( 'create' === ( $step['op'] ?? '' ) ) {
			if ( file_exists( $to ) ) {
				wp_delete_file( $to );
			}
			return ! file_exists( $to );
		}
		$from = self::resolve( (string) ( $step['from'] ?? '' ) );
		if ( null === $from || ! file_exists( $to ) ) {
			return true; // Already back, or the move never happened.
		}
		if ( file_exists( $from ) ) {
			return false; // Never overwrite a file that is already in the old place.
		}
		return wp_mkdir_p( dirname( $from ) ) && rename( $to, $from ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-volume move back of our own step.
	}

	/**
	 * Put back the metadata, attached file, MIME type and backup sizes.
	 *
	 * @param int                 $attachment_id Attachment ID.
	 * @param array<string,mixed> $saved         The saved state.
	 */
	private static function restore( int $attachment_id, array $saved ): void {
		global $wpdb;
		if ( isset( $saved['metadata'] ) && false !== $saved['metadata'] ) {
			update_post_meta( $attachment_id, '_wp_attachment_metadata', $saved['metadata'] );
		} else {
			self::drop( $attachment_id, '_wp_attachment_metadata' );
		}
		if ( isset( $saved['attached_file'] ) ) {
			update_post_meta( $attachment_id, '_wp_attached_file', $saved['attached_file'] );
		}
		if ( isset( $saved['backup_sizes'] ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', $saved['backup_sizes'] );
		} else {
			self::drop( $attachment_id, '_wp_attachment_backup_sizes' );
		}
		if ( isset( $saved['mime_type'] ) ) {
			$wpdb->update( $wpdb->posts, array( 'post_mime_type' => (string) $saved['mime_type'] ), array( 'ID' => $attachment_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Avoids save_post hooks and a new modified date during recovery.
		}
		clean_post_cache( $attachment_id );
		clean_attachment_cache( $attachment_id );
	}

	/**
	 * Delete one meta key; a non-positive ID has none.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $key           Meta key.
	 */
	private static function drop( int $attachment_id, string $key ): void {
		if ( $attachment_id > 0 ) {
			delete_post_meta( $attachment_id, $key );
		}
	}

	/**
	 * Absolute path for a path relative to the uploads folder, or null when it could leave that folder.
	 *
	 * @param string $relative Relative path.
	 */
	private static function resolve( string $relative ): ?string {
		if ( '' === $relative || str_contains( $relative, "\0" ) || str_contains( $relative, '\\' ) || '/' === $relative[0] || 1 === preg_match( '#^[A-Za-z]:#', $relative ) ) {
			return null;
		}
		if ( in_array( '..', explode( '/', $relative ), true ) ) {
			return null;
		}
		$uploads = wp_upload_dir( null, false );
		$base    = $uploads['basedir'];
		$path    = $base . '/' . $relative;
		// A symlinked folder must not lead out either: check the nearest existing parent.
		$parent = dirname( $path );
		while ( ! file_exists( $parent ) && dirname( $parent ) !== $parent ) {
			$parent = dirname( $parent );
		}
		$real_base   = realpath( $base );
		$real_parent = realpath( $parent );
		if ( false === $real_base || false === $real_parent ) {
			return null;
		}
		if ( $real_parent !== $real_base && ! str_starts_with( $real_parent, $real_base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}
		return $path;
	}
}
