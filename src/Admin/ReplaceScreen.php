<?php
/**
 * The replace screen: its shell and the states that need no upload (SPEC §9 #2, F1, F2, F5).
 *
 * @package Performant\MediaReplace
 */

namespace Performant\MediaReplace\Admin;

use Performant\MediaReplace\Api;
use Performant\MediaReplace\Lifecycle;
use Performant\MediaReplace\Replace\Journal;
use Performant\MediaReplace\Replace\Validator;
use Performant\MediaReplace\Versions\Store;
use WP_Error;

/**
 * A hidden page under Media (no menu item), reached from the three links. Loads nothing on other screens.
 */
final class ReplaceScreen {

	/**
	 * What the load step decided for this request.
	 *
	 * @var array{id:int,recovered:bool,running:bool,refusal:?WP_Error}
	 */
	private static array $state = array(
		'id'        => 0,
		'recovered' => false,
		'running'   => false,
		'refusal'   => null,
	);

	/**
	 * Hook the page. Called from Plugin::boot() on admin requests only.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_head', array( self::class, 'hide_menu_item' ) );
		add_action( 'load-media_page_' . Links::SCREEN, array( self::class, 'load' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Register the page under Media. It is removed from the menu on admin_head, so it stays reachable by URL.
	 */
	public static function add_page(): void {
		add_submenu_page(
			'upload.php',
			__( 'Replace file', 'performant-media-replace' ),
			__( 'Replace file', 'performant-media-replace' ),
			'upload_files',
			Links::SCREEN,
			array( self::class, 'render' )
		);
	}

	/**
	 * Take the page out of the menu (SPEC §9: no menu item).
	 */
	public static function hide_menu_item(): void {
		remove_submenu_page( 'upload.php', Links::SCREEN );
	}

	/**
	 * Checks in the order SPEC §9 fixes: the attachment, the nonce, the Validator, then recovery.
	 */
	public static function load(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is checked below, once the ID is known.
		$id = isset( $_GET['attachment'] ) ? sanitize_text_field( wp_unslash( $_GET['attachment'] ) ) : '';
		if ( ! ctype_digit( $id ) || (int) $id < 1 ) {
			self::die_with( __( 'This file no longer exists.', 'performant-media-replace' ), 404 );
		}
		$id = (int) $id;

		check_admin_referer( 'perfreplace_screen_' . $id );

		$verdict = Validator::check_attachment( $id );
		if ( is_wp_error( $verdict ) ) {
			$status = (int) ( $verdict->get_error_data()['status'] ?? 403 );
			if ( in_array( $verdict->get_error_code(), array( 'perfreplace_forbidden', 'perfreplace_not_found' ), true ) ) {
				self::die_with( $verdict->get_error_message(), $status );
			}
		}

		Journal::recover_if_interrupted( $id );
		$recovered = (bool) get_post_meta( $id, Journal::RECOVERED_KEY, true );
		if ( $recovered && $id > 0 ) {
			delete_post_meta( $id, Journal::RECOVERED_KEY );
		}

		self::$state = array(
			'id'        => $id,
			'recovered' => $recovered,
			'running'   => Journal::exists( $id ),
			'refusal'   => is_wp_error( $verdict ) ? $verdict : null,
		);
	}

	/**
	 * Our script and style, on this screen only (SPEC §10).
	 *
	 * @param string $hook_suffix The admin page's hook suffix.
	 */
	public static function enqueue( $hook_suffix ): void {
		$id = self::$state['id'];
		if ( 'media_page_' . Links::SCREEN !== $hook_suffix || $id < 1 || self::$state['running'] || self::$state['refusal'] instanceof WP_Error ) {
			return;
		}
		$url = plugins_url( 'assets/', PERFREPLACE_FILE );
		wp_enqueue_style( 'perfreplace-screen', $url . 'css/replace-screen.css', array(), PERFREPLACE_VERSION );
		wp_enqueue_script( 'perfreplace-screen', $url . 'js/replace-screen.js', array( 'wp-api-fetch', 'wp-i18n' ), PERFREPLACE_VERSION, true );
		wp_set_script_translations( 'perfreplace-screen', 'performant-media-replace' );
		wp_enqueue_script( 'perfreplace-previous', $url . 'js/replace-previous.js', array( 'perfreplace-screen', 'wp-api-fetch', 'wp-i18n' ), PERFREPLACE_VERSION, true );
		wp_set_script_translations( 'perfreplace-previous', 'performant-media-replace' );
		$previous = Store::get( $id );
		$data     = array(
			'id'       => $id,
			'route'    => '/' . Api::NAMESPACE . '/attachments/' . $id,
			'stageUrl' => rest_url( Api::NAMESPACE . '/attachments/' . $id . '/stage' ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'accept'   => (string) get_post_mime_type( $id ),
			'maxBytes' => (int) wp_max_upload_size(),
			'previous' => null === $previous ? null : array(
				'name'  => wp_basename( (string) ( $previous['attached_file'] ?? '' ) ),
				'bytes' => (int) ( $previous['bytes'] ?? 0 ),
			),
		);
		wp_add_inline_script( 'perfreplace-screen', 'window.perfreplaceScreen = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * Print the page.
	 */
	public static function render(): void {
		$id = self::$state['id'];
		if ( $id < 1 ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Replace file', 'performant-media-replace' ) . '</h1>';
		if ( self::$state['recovered'] ) {
			self::notice( __( 'The last replace did not finish. The original was put back.', 'performant-media-replace' ), 'warning' );
		}
		self::current_file( $id );
		self::previous_file( $id );
		if ( self::$state['running'] ) {
			self::notice( __( 'A replace of this file is already running.', 'performant-media-replace' ), 'info' );
		} elseif ( self::$state['refusal'] instanceof WP_Error ) {
			self::refusal( self::$state['refusal'] );
		} else {
			self::chooser();
		}
		self::plugin_data();
		self::diagnostics();
		echo '</div>';
	}

	/**
	 * The "Keep data" choice (SPEC §14, §15 item 4), for users who can delete plugins only.
	 */
	private static function plugin_data(): void {
		if ( ! current_user_can( 'delete_plugins' ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Plugin data', 'performant-media-replace' ) . '</h2>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the message after the redirect.
		if ( isset( $_GET['perfreplace_saved'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Saved.', 'performant-media-replace' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perfreplace-plugin-data">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Lifecycle::KEEP_OPTION ) . '">';
		wp_nonce_field( Lifecycle::KEEP_OPTION );
		echo '<p><label><input type="checkbox" name="perfreplace_keep_data" value="1"' . checked( Lifecycle::keeps_data(), true, false ) . '> ';
		echo esc_html__( 'Keep previous files and records when the plugin is deleted', 'performant-media-replace' ) . '</label></p>';
		submit_button( __( 'Save', 'performant-media-replace' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * "Copy diagnostics": the text sits in a read-only box, hidden when the script that copies it is loaded.
	 */
	private static function diagnostics(): void {
		$lines = array();
		foreach ( Lifecycle::diagnostics() as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		$script = ! self::$state['running'] && ! ( self::$state['refusal'] instanceof WP_Error );
		echo '<h2>' . esc_html__( 'Support', 'performant-media-replace' ) . '</h2><p>';
		if ( $script ) {
			echo '<button type="button" class="button perfreplace-copy-diagnostics">' . esc_html__( 'Copy diagnostics', 'performant-media-replace' ) . '</button> ';
			echo '<span class="perfreplace-copied" role="status"></span>';
		}
		echo '</p><textarea id="perfreplace-diagnostics" class="large-text code" rows="' . count( $lines ) . '" readonly aria-label="' . esc_attr__( 'Diagnostics', 'performant-media-replace' ) . '"' . ( $script ? ' hidden' : '' ) . '>';
		echo esc_textarea( implode( "\n", $lines ) ) . '</textarea>';
	}

	/**
	 * End the request with a message and a status.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function die_with( string $message, int $status ): void {
		wp_die( esc_html( $message ), esc_html( $message ), array( 'response' => (int) $status ) );
	}

	/**
	 * A native notice box, on our screen only.
	 *
	 * @param string $message Message.
	 * @param string $type    warning, info or error.
	 */
	private static function notice( string $message, string $type ): void {
		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * The refused state: the cause and a guide, no upload control.
	 *
	 * @param WP_Error $error What Validator::check_attachment() returned.
	 */
	private static function refusal( WP_Error $error ): void {
		$guides = array(
			'perfreplace_not_local'    => 'not-stored-on-this-server',
			'perfreplace_not_writable' => 'uploads-folder-not-writable',
		);
		echo '<div class="notice notice-error inline"><p>' . esc_html( $error->get_error_message() );
		$guide = $guides[ $error->get_error_code() ] ?? null;
		if ( null !== $guide ) {
			$link = 'https://performantweb.com/guides/media-replace/' . $guide . '/';
			echo ' <a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more', 'performant-media-replace' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * The current file panel.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function current_file( int $id ): void {
		$path  = get_attached_file( $id, true );
		$meta  = wp_get_attachment_metadata( $id );
		$thumb = wp_attachment_is_image( $id ) ? wp_get_attachment_image( $id, 'medium' ) : wp_get_attachment_image( $id, 'medium', true );

		$facts = array( basename( (string) $path ) );
		if ( is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
			$facts[] = (int) $meta['width'] . ' × ' . (int) $meta['height'];
		}
		if ( is_string( $path ) && is_file( $path ) ) {
			$facts[] = (string) size_format( (int) filesize( $path ) );
		}
		$facts[] = (string) get_post_mime_type( $id );

		echo '<h2>' . esc_html__( 'Current file', 'performant-media-replace' ) . '</h2><div class="perfreplace-current">';
		echo wp_kses_post( $thumb );
		echo '<p><strong>' . esc_html( array_shift( $facts ) ) . '</strong><br>' . esc_html( implode( ' · ', $facts ) ) . '</p></div>';
	}

	/**
	 * The previous file with its restore and discard buttons, when there is one. The box is always printed so the script can fill it after a replace.
	 *
	 * @param int $id Attachment ID.
	 */
	private static function previous_file( int $id ): void {
		echo '<div id="perfreplace-previous">';
		$record = Store::get( $id );
		if ( null !== $record ) {
			self::previous_line( $record );
		}
		echo '</div>';
	}

	/**
	 * The "Previous file" line and its two buttons.
	 *
	 * @param array<string,mixed> $record The Store record.
	 */
	private static function previous_line( array $record ): void {
		$name = basename( (string) ( $record['attached_file'] ?? '' ) );
		$when = isset( $record['replaced'] ) ? wp_date( get_option( 'date_format' ), (int) $record['replaced'] ) : '';
		printf(
			'<p class="perfreplace-previous">%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: file name, 2: size such as "1.2 MB", 3: date. */
					__( 'Previous file: %1$s, %2$s, replaced %3$s', 'performant-media-replace' ),
					$name,
					(string) size_format( (int) ( $record['bytes'] ?? 0 ) ),
					(string) $when
				)
			)
		);
		if ( self::$state['running'] || self::$state['refusal'] instanceof WP_Error ) {
			return;
		}
		echo '<p class="perfreplace-previous-actions">';
		echo '<button type="button" class="button perfreplace-restore">' . esc_html__( 'Restore previous file', 'performant-media-replace' ) . '</button> ';
		echo '<button type="button" class="button perfreplace-discard">' . esc_html__( 'Discard previous file', 'performant-media-replace' ) . '</button></p>';
	}

	/**
	 * The file input; the script builds the rest of the flow in the app box.
	 */
	private static function chooser(): void {
		echo '<p><label for="perfreplace-file">' . esc_html__( 'Choose the new file', 'performant-media-replace' ) . '</label><br>';
		echo '<input type="file" id="perfreplace-file" name="perfreplace_file" accept="' . esc_attr( (string) get_post_mime_type( self::$state['id'] ) ) . '"></p>';
		echo '<div id="perfreplace-app" aria-live="polite"></div>';
	}
}
