<?php
/**
 * The REST routes (SPEC §9 component 13).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace;

use Performant\MediaReplace\Replace\Journal;
use Performant\MediaReplace\Replace\Preview;
use Performant\MediaReplace\Replace\Staging;
use Performant\MediaReplace\Replace\Swapper;
use Performant\MediaReplace\Replace\Validator;
use Performant\MediaReplace\Versions\Restorer;
use Performant\MediaReplace\Versions\Store;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Six thin routes over Staging, Preview, Swapper, Restorer, Store and Journal. Core's cookie auth and
 * `wp_rest` nonce guard them; each callback then asks the Validator. No path is ever read from a request (§13).
 */
final class Api {

	const NAMESPACE = 'performant-media-replace/v1';

	/**
	 * Hook the route registration.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Register the six routes.
	 */
	public static function routes(): void {
		$base   = '/attachments/(?P<id>\d+)';
		$token  = array(
			'type'              => 'string',
			'required'          => true,
			'validate_callback' => array( self::class, 'valid_token' ),
		);
		$caches = array(
			'type'    => 'boolean',
			'default' => true,
		);

		self::route(
			$base . '/stage',
			array(
				array(
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => array( self::class, 'stage' ),
				),
				array(
					'methods'  => WP_REST_Server::DELETABLE,
					'callback' => array( self::class, 'unstage' ),
					'args'     => array( 'token' => $token ),
				),
			)
		);
		self::route(
			$base . '/replace',
			array(
				array(
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => array( self::class, 'replace' ),
					'args'     => array(
						'token'             => $token,
						'clear_page_caches' => $caches,
						'discard_older'     => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
		self::route(
			$base . '/restore',
			array(
				array(
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => array( self::class, 'restore' ),
					'args'     => array( 'clear_page_caches' => $caches ),
				),
			)
		);
		self::route(
			$base . '/discard',
			array(
				array(
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => array( self::class, 'discard' ),
					'args'     => array(
						'confirm' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);
		self::route(
			$base . '/status',
			array(
				array(
					'methods'  => WP_REST_Server::READABLE,
					'callback' => array( self::class, 'status' ),
				),
			)
		);
	}

	/**
	 * Register one route with the shared permission check.
	 *
	 * @param non-falsy-string               $path      Route path.
	 * @param array<int,array<string,mixed>> $endpoints Endpoints.
	 */
	private static function route( string $path, array $endpoints ): void {
		foreach ( $endpoints as &$endpoint ) {
			$endpoint['permission_callback'] = array( self::class, 'can_use' );
			$endpoint['args']                = ( $endpoint['args'] ?? array() ) + array(
				'id' => array(
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
			);
		}
		unset( $endpoint );
		register_rest_route( self::NAMESPACE, $path, $endpoints );
	}

	/**
	 * Permission callback.
	 */
	public static function can_use(): bool {
		return current_user_can( 'upload_files' );
	}

	/**
	 * Whether a value looks like a staging token.
	 *
	 * @param mixed $value Value.
	 */
	public static function valid_token( $value ): bool {
		return is_string( $value ) && 1 === preg_match( Staging::TOKEN_PATTERN, $value );
	}

	/**
	 * POST stage: keep the upload and compare it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function stage( WP_REST_Request $request ) {
		$id = self::guard( $request );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$files = $request->get_file_params();
		$file  = $files['file'] ?? null;
		if ( ! is_array( $file ) || empty( $file['tmp_name'] ) || ! empty( $file['error'] ) ) {
			return new WP_Error( 'perfreplace_no_file', __( 'Choose a file to upload.', 'performant-media-replace' ), array( 'status' => 400 ) );
		}

		$staged = Staging::receive( $id, $file );
		if ( is_wp_error( $staged ) ) {
			return $staged;
		}
		$preview = Preview::compare( $id, $staged['path'] );
		if ( is_wp_error( $preview ) ) {
			Staging::drop( $id, $staged['token'] );
			return $preview;
		}
		return new WP_REST_Response(
			array(
				'token'   => $staged['token'],
				'preview' => $preview,
			),
			201
		);
	}

	/**
	 * DELETE stage: drop a staged file.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function unstage( WP_REST_Request $request ) {
		$id = self::guard( $request );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return new WP_REST_Response( array( 'deleted' => Staging::drop( $id, (string) $request['token'] ) ) );
	}

	/**
	 * POST replace.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function replace( WP_REST_Request $request ) {
		$id = self::guard( $request );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$token = (string) $request['token'];
		$path  = Staging::find( $id, $token );
		if ( null === $path ) {
			return new WP_Error( 'perfreplace_staged_missing', __( 'The uploaded file is gone. Choose the file again.', 'performant-media-replace' ), array( 'status' => 410 ) );
		}
		$result = Swapper::replace( max( 1, $id ), $path, (bool) $request['discard_older'], (bool) $request['clear_page_caches'] );
		if ( is_wp_error( $result ) ) {
			return $result; // The staged file stays for a retry.
		}
		Staging::drop( $id, $token );
		return new WP_REST_Response( self::outcome( 'replaced', $id, $result ) );
	}

	/**
	 * POST restore.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function restore( WP_REST_Request $request ) {
		$id = self::guard( $request );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$result = Restorer::restore( max( 1, $id ), (bool) $request['clear_page_caches'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( self::outcome( 'restored', $id, $result ) );
	}

	/**
	 * POST discard.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function discard( WP_REST_Request $request ) {
		$id = self::guard( $request );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$done = Store::discard( $id, (string) $request['confirm'] );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		return new WP_REST_Response(
			array(
				'discarded' => true,
				'previous'  => null,
			)
		);
	}

	/**
	 * GET status.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function status( WP_REST_Request $request ) {
		$id = self::guard( $request );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return new WP_REST_Response(
			array(
				'running'    => Journal::exists( $id ),
				'recovered'  => (bool) get_post_meta( $id, Journal::RECOVERED_KEY, true ),
				'attachment' => self::attachment( $id ),
				'previous'   => self::previous( $id ),
			)
		);
	}

	/**
	 * Check the attachment, then recover an interrupted replace.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int|WP_Error The attachment ID.
	 */
	private static function guard( WP_REST_Request $request ) {
		$id = absint( $request['id'] );
		$ok = Validator::check_attachment( $id );
		if ( is_wp_error( $ok ) && in_array( $ok->get_error_code(), array( 'perfreplace_forbidden', 'perfreplace_not_found' ), true ) ) {
			return $ok;
		}
		// An interrupted swap can leave the file missing, which would fail the check: recover first, as the screen does.
		if ( Journal::recover_if_interrupted( $id ) && is_wp_error( $ok ) ) {
			$ok = Validator::check_attachment( $id );
		}
		return is_wp_error( $ok ) ? $ok : $id;
	}

	/**
	 * Response body of a replace or a restore.
	 *
	 * @param string              $status Status word.
	 * @param int                 $id     Attachment ID.
	 * @param array<string,mixed> $result Swapper result.
	 * @return array<string,mixed>
	 */
	private static function outcome( string $status, int $id, array $result ): array {
		return array(
			'status'     => $status,
			'attachment' => self::attachment( $id ),
			'caches'     => $result['caches'] ?? array(),
			'previous'   => self::previous( $id ),
		);
	}

	/**
	 * The current file's facts.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,mixed>
	 */
	private static function attachment( int $id ): array {
		$path = (string) get_attached_file( $id, true );
		$mime = (string) get_post_mime_type( $id );
		$meta = wp_get_attachment_metadata( $id );
		$img  = str_starts_with( $mime, 'image/' ) && is_array( $meta );
		return array(
			'id'     => $id,
			'name'   => basename( $path ),
			'url'    => (string) wp_get_attachment_url( $id ),
			'width'  => $img ? (int) ( $meta['width'] ?? 0 ) : null,
			'height' => $img ? (int) ( $meta['height'] ?? 0 ) : null,
			'bytes'  => is_file( $path ) ? (int) filesize( $path ) : 0,
			'mime'   => $mime,
		);
	}

	/**
	 * The previous file's facts, or null.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,mixed>|null
	 */
	private static function previous( int $id ): ?array {
		$record = Store::get( $id );
		if ( null === $record ) {
			return null;
		}
		return array(
			'name'     => wp_basename( (string) ( $record['attached_file'] ?? '' ) ),
			'bytes'    => (int) ( $record['bytes'] ?? 0 ),
			'replaced' => (int) ( $record['replaced'] ?? 0 ),
		);
	}
}
