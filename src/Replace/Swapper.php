<?php
/**
 * The swap: one journalled transaction from a staged file (SPEC §9 component 8, F3, F5).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Replace;

use Performant\MediaReplace\Cache\Notifier;
use Performant\MediaReplace\Sizes\OldNames;
use Performant\MediaReplace\Sizes\Regenerator;
use Performant\MediaReplace\Versions\Store;
use Throwable;
use WP_Error;

/**
 * Writes only the attachment's own meta and files. Step 8 hands caches and the replaced action to the Notifier.
 */
final class Swapper {

	/**
	 * The step that last started, for the error message.
	 *
	 * @var int
	 */
	private static int $step = 0;

	/**
	 * Attachments whose journal this request holds, so a shutdown can roll them back.
	 *
	 * @var array<int,bool>
	 */
	private static array $open = array();

	/** Names of the steps, for the error message. */
	private const STEPS = array(
		1 => 'lock',
		2 => 'save state',
		3 => 'move old files',
		4 => 'move new file',
		5 => 'make sizes',
		6 => 'old names',
		7 => 'save record',
	);

	/**
	 * Replace the attachment's file with a staged file.
	 *
	 * @param positive-int $id            Attachment ID.
	 * @param string       $source_path   Absolute path of the staged file, inside uploads.
	 * @param bool         $discard_older Whether the owner confirmed deleting the older previous file.
	 * @param bool         $clear_page_caches Whether to purge the supported page caches (step 8).
	 * @return array{old:array<string,mixed>,new:array<string,mixed>,caches:string[]}|WP_Error
	 */
	public static function replace( int $id, string $source_path, bool $discard_older, bool $clear_page_caches = true ) {
		$ok = Validator::check_attachment( $id );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$previous = Store::get( $id );
		if ( null !== $previous && ! $discard_older ) {
			return self::confirm_error( $previous );
		}
		return self::transact( $id, $source_path, $discard_older, $clear_page_caches, 'replace' );
	}

	/**
	 * Run the steps with rollback on failure, then notify. The Restorer's entry (permissions already checked).
	 *
	 * @internal
	 *
	 * @param positive-int $id                Attachment ID.
	 * @param string       $source_path       Absolute path of the source file.
	 * @param bool         $discard_older     Delete the older previous folder.
	 * @param bool         $clear_page_caches Whether to purge the supported page caches.
	 * @param string       $context           'replace' or 'restore'.
	 * @return array{old:array<string,mixed>,new:array<string,mixed>,caches:string[]}|WP_Error
	 */
	public static function transact( int $id, string $source_path, bool $discard_older, bool $clear_page_caches, string $context ) {
		$names_before = get_post_meta( $id, OldNames::META_KEY, true );
		register_shutdown_function(
			static function () use ( $id ): void {
				if ( isset( self::$open[ $id ] ) && Journal::exists( $id ) ) {
					Journal::rollback( $id );
				}
			}
		);

		try {
			$result = self::run_steps( $id, $source_path, $discard_older );
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'perfreplace_step', $e->getMessage() );
		}
		if ( is_wp_error( $result ) ) {
			if ( isset( self::$open[ $id ] ) ) {
				Journal::rollback( $id );
				self::restore_names( $id, $names_before );
				unset( self::$open[ $id ] );
			}
			return self::failure( $result );
		}
		$result['caches'] = Notifier::notify( $id, $result['old'], $result['new'], $context, $clear_page_caches );
		return $result;
	}

	/**
	 * Run the seven steps. Public for the interruption tests and the Restorer; an exception escapes with the journal kept.
	 *
	 * @internal
	 *
	 * @param positive-int $id            Attachment ID.
	 * @param string       $source_path   Absolute path of the staged file.
	 * @param bool         $discard_older Delete the older previous folder.
	 * @return array{old:array<string,mixed>,new:array<string,mixed>}|WP_Error
	 */
	public static function run_steps( int $id, string $source_path, bool $discard_older ) {
		$older = Store::get( $id );
		$saved = self::saved_state( $id );

		self::$step = 1;
		$begun      = Journal::begin( $id, $saved );
		if ( is_wp_error( $begun ) ) {
			return $begun;
		}
		self::$open[ $id ] = true;
		self::after( 1, $id );
		self::after( 2, $id ); // Step 2: the saved state went into the journal with begin().

		self::$step = 3;
		$original   = Regenerator::original_path( $id );
		$folder     = Store::create_folder( $id );
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		$moved = self::move_old_files( $id, $folder, $original );
		if ( is_wp_error( $moved ) ) {
			return $moved;
		}
		delete_post_meta( $id, '_wp_attachment_backup_sizes' ); // Core's "Restore original image" must not bring the old image back.
		self::after( 3, $id );

		self::$step = 4;
		$moved      = self::move_all( $id, array( $source_path => $original ) );
		if ( is_wp_error( $moved ) ) {
			return $moved;
		}
		self::after( 4, $id );

		$new = self::generate( $id, $original, $saved );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		self::after( 5, $id );

		self::$step = 6;
		$names      = OldNames::write( $id, (array) $saved['metadata'], $new );
		if ( is_wp_error( $names ) ) {
			return $names;
		}
		self::log_created( $id, $names );
		$fresh = wp_get_attachment_metadata( $id );
		$new   = is_array( $fresh ) ? $fresh : array();
		self::after( 6, $id );
		self::after( 7, $id );

		self::$step = 7;
		self::finish( $id, $folder, $saved, $older, $discard_older );
		unset( self::$open[ $id ] );
		return array(
			'old' => (array) $saved['metadata'],
			'new' => $new,
		);
	}

	/**
	 * Fire the interruption seam.
	 *
	 * @param int $step Step number just completed.
	 * @param int $id   Attachment ID.
	 */
	private static function after( int $step, int $id ): void {
		do_action( 'perfreplace_swap_step', $step, $id );
	}

	/**
	 * The state the journal can put back.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,mixed>
	 */
	private static function saved_state( int $id ): array {
		$saved   = array(
			'metadata'      => wp_get_attachment_metadata( $id ),
			'attached_file' => get_post_meta( $id, '_wp_attached_file', true ),
			'mime_type'     => get_post_mime_type( $id ),
		);
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		if ( '' !== $backups ) {
			$saved['backup_sizes'] = $backups;
		}
		return $saved;
	}

	/**
	 * Step 3: move the original, the generated sizes and core's backups into the previous folder.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $folder   Absolute previous-file folder.
	 * @param string $original Absolute path of the old original.
	 * @return true|WP_Error
	 */
	private static function move_old_files( int $id, string $folder, string $original ) {
		$base  = trailingslashit( wp_upload_dir( null, false )['basedir'] );
		$files = array_merge( array( self::relative( $original ) ), Regenerator::generated_files( $id ) );
		$moves = array();
		foreach ( array_unique( $files ) as $relative ) {
			if ( file_exists( $base . $relative ) ) {
				$moves[ $base . $relative ] = $folder . '/' . wp_basename( $relative );
			}
		}
		return self::move_all( $id, $moves );
	}

	/**
	 * Log every move in one write, then run them.
	 *
	 * @param int                  $id    Attachment ID.
	 * @param array<string,string> $moves Absolute from => absolute to.
	 * @return true|WP_Error
	 */
	private static function move_all( int $id, array $moves ) {
		$steps = array();
		foreach ( $moves as $from => $to ) {
			$steps[] = array( 'move', self::relative( $from ), self::relative( $to ) );
		}
		if ( array() !== $steps && Journal::log_all( $id, $steps ) < 0 ) {
			return new WP_Error( 'perfreplace_path', __( 'a file is outside the uploads folder', 'performant-media-replace' ) );
		}
		foreach ( $moves as $from => $to ) {
			if ( ! wp_mkdir_p( dirname( $to ) ) || ! rename( $from, $to ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-volume move of our own step.
				return new WP_Error( 'perfreplace_move', __( 'a file could not be moved', 'performant-media-replace' ) );
			}
		}
		return true;
	}

	/**
	 * Step 5: new metadata; the attachment keeps its old address.
	 *
	 * @param int                 $id       Attachment ID.
	 * @param string              $original Absolute path of the new original.
	 * @param array<string,mixed> $saved    Saved state.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function generate( int $id, string $original, array $saved ) {
		self::$step = 5;
		self::log_created( $id, self::not_yet_there( Regenerator::expected_files( $id, $original ) ) );
		$new = Regenerator::generate( $id, $original );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$created = Regenerator::generated_files( $id );
		if ( ! empty( $new['original_image'] ) ) {
			$created[] = (string) $new['file'];
		}
		self::log_created( $id, $created );
		update_post_meta( $id, '_wp_attached_file', $saved['attached_file'] );
		return $new;
	}

	/**
	 * Keep the files that do not exist yet: one that was already there is not ours to delete on rollback.
	 *
	 * @param string[] $paths Relative paths.
	 * @return string[]
	 */
	private static function not_yet_there( array $paths ): array {
		$base = trailingslashit( wp_upload_dir( null, false )['basedir'] );
		return array_values(
			array_filter(
				$paths,
				static function ( $relative ) use ( $base ) {
					return ! file_exists( $base . $relative );
				}
			)
		);
	}

	/**
	 * Record files a step made, so a rollback deletes them. Files already logged are skipped.
	 *
	 * @param int      $id    Attachment ID.
	 * @param string[] $paths Relative paths.
	 */
	private static function log_created( int $id, array $paths ): void {
		$steps  = array();
		$logged = Journal::created_paths( $id );
		foreach ( array_diff( array_unique( $paths ), $logged ) as $relative ) {
			$steps[] = array( 'create', null, $relative );
		}
		Journal::log_all( $id, $steps );
	}

	/**
	 * Step 7: delete the older previous folder if confirmed, save the record, release the lock.
	 *
	 * @param int                      $id            Attachment ID.
	 * @param string                   $folder        Absolute new previous folder.
	 * @param array<string,mixed>      $saved         Saved state.
	 * @param array<string,mixed>|null $older         The previous record from before.
	 * @param bool                     $discard_older Whether the owner confirmed.
	 */
	private static function finish( int $id, string $folder, array $saved, ?array $older, bool $discard_older ): void {
		if ( null !== $older && $discard_older ) {
			Store::delete_for_attachment( $id );
		}
		Store::save(
			$id,
			array(
				'folder'        => wp_basename( $folder ),
				'metadata'      => $saved['metadata'],
				'attached_file' => $saved['attached_file'],
				'mime_type'     => $saved['mime_type'],
				'backup_sizes'  => $saved['backup_sizes'] ?? null,
				'replaced'      => time(),
			)
		);
		Journal::finish( $id );
		self::touch_modified( $id );
	}

	/**
	 * Set the modified date to now, so the Media Library, sitemaps and caches see the swap. Runs after the journal
	 * is gone, so a rollback never has to put an old date back. Only the two modified columns are written, and a
	 * failure here does not undo the swap: the file is already in place.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function touch_modified( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- wp_update_post() would run save hooks and other plugins' code.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			),
			array( 'ID' => $id )
		);
	}

	/**
	 * Path relative to the uploads folder.
	 *
	 * @param string $path Absolute path.
	 */
	private static function relative( string $path ): string {
		$base = trailingslashit( wp_upload_dir( null, false )['basedir'] );
		return 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : $path;
	}

	/**
	 * Put the old-names record back as it was.
	 *
	 * @param positive-int $id     Attachment ID.
	 * @param mixed        $before Its value before the replace ('' when absent).
	 */
	private static function restore_names( int $id, $before ): void {
		if ( '' === $before ) {
			delete_post_meta( $id, OldNames::META_KEY );
		} else {
			update_post_meta( $id, OldNames::META_KEY, $before );
		}
	}

	/**
	 * The "needs confirmation" refusal naming the older file.
	 *
	 * @param array<string,mixed> $previous The previous-file record.
	 */
	private static function confirm_error( array $previous ): WP_Error {
		$name  = wp_basename( (string) ( $previous['attached_file'] ?? '' ) );
		$bytes = (int) ( $previous['bytes'] ?? 0 );
		return new WP_Error(
			'perfreplace_confirm_older',
			sprintf(
				/* translators: 1: file name, 2: size */
				__( 'This replaces the file you can restore now. The older one (%1$s, %2$s) will be deleted.', 'performant-media-replace' ),
				$name,
				size_format( $bytes )
			),
			array(
				'status' => 409,
				'name'   => $name,
				'bytes'  => $bytes,
			)
		);
	}

	/**
	 * Wrap a step failure; the lock refusal passes through.
	 *
	 * @param WP_Error $error What went wrong.
	 */
	private static function failure( WP_Error $error ): WP_Error {
		if ( 'perfreplace_running' === $error->get_error_code() ) {
			return $error;
		}
		return new WP_Error(
			'perfreplace_step',
			sprintf(
				/* translators: 1: step number, 2: step name, 3: reason */
				__( 'The replace stopped at step %1$d (%2$s): %3$s. The original was put back.', 'performant-media-replace' ),
				self::$step,
				self::STEPS[ self::$step ] ?? '',
				rtrim( $error->get_error_message(), '.' )
			),
			array( 'status' => 500 )
		);
	}
}
