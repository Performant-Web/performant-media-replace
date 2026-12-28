/**
 * Restore and discard the previous file (SPEC §9 #2, F3, F4).
 * Uses the helpers replace-screen.js exposes on window.perfreplaceScreenUi.
 */
( function () {
	'use strict';

	const ui = window.perfreplaceScreenUi;
	if ( ! ui ) {
		return;
	}
	const cfg = ui.cfg;
	const app = ui.app;
	const prevBox = ui.prevBox;
	const __ = wp.i18n.__;
	const sprintf = wp.i18n.sprintf;
	const {
		el,
		button,
		notice,
		errorBox,
		formatBytes,
		clear,
		busyLine,
		openConfirm,
		setBusy,
		showResult,
	} = ui;

	function updatePrevious( previous ) {
		cfg.previous = previous
			? { name: previous.name, bytes: previous.bytes }
			: null;
		ui.setPreviousOlder( !! previous );
		while ( prevBox.firstChild ) {
			prevBox.removeChild( prevBox.firstChild );
		}
		if ( ! previous ) {
			return;
		}
		prevBox.appendChild(
			el( 'p', {
				class: 'perfreplace-previous',
				text: sprintf(
					/* translators: 1: file name, 2: size such as "1.2 MB", 3: date. */
					__(
						'Previous file: %1$s, %2$s, replaced %3$s',
						'performant-media-replace'
					),
					previous.name,
					formatBytes( previous.bytes ),
					new Date( previous.replaced * 1000 ).toLocaleDateString()
				),
			} )
		);
		prevBox.appendChild(
			el( 'p', { class: 'perfreplace-previous-actions' }, [
				button(
					__( 'Restore previous file', 'performant-media-replace' ),
					false,
					showRestoreConfirm
				),
				document.createTextNode( ' ' ),
				button(
					__( 'Discard previous file', 'performant-media-replace' ),
					false,
					showDiscardConfirm
				),
			] )
		);
	}

	function bindPrevious() {
		const restore = prevBox.querySelector( '.perfreplace-restore' );
		const discard = prevBox.querySelector( '.perfreplace-discard' );
		if ( restore ) {
			restore.addEventListener( 'click', showRestoreConfirm );
		}
		if ( discard ) {
			discard.addEventListener( 'click', showDiscardConfirm );
		}
	}

	function showRestoreConfirm() {
		const box = el( 'input', {
			type: 'checkbox',
			id: 'perfreplace-restore-caches',
			checked: 'checked',
		} );
		openConfirm( [
			el( 'p', {
				text: sprintf(
					/* translators: %s: file name */
					__(
						'Restore %s? The current file becomes the previous file, so you can undo this.',
						'performant-media-replace'
					),
					cfg.previous.name
				),
			} ),
			el( 'p', {}, [
				box,
				document.createTextNode( ' ' ),
				el( 'label', {
					for: 'perfreplace-restore-caches',
					text: __( 'Clear page caches', 'performant-media-replace' ),
				} ),
			] ),
			el( 'p', { class: 'perfreplace-actions' }, [
				button(
					__( 'Confirm restore', 'performant-media-replace' ),
					true,
					function () {
						runRestore( box.checked );
					}
				),
				button(
					__( 'Cancel', 'performant-media-replace' ),
					false,
					clear
				),
			] ),
		] );
	}

	function runRestore( clearCaches ) {
		busyLine( __( 'Restoring…', 'performant-media-replace' ) );
		wp.apiFetch( {
			path: cfg.route + '/restore',
			method: 'POST',
			headers: { 'X-WP-Nonce': cfg.nonce },
			data: { clear_page_caches: clearCaches },
		} ).then(
			function ( result ) {
				setBusy( false );
				showResult(
					result,
					__( 'Restored', 'performant-media-replace' )
				);
			},
			function ( error ) {
				setBusy( false );
				clear();
				app.appendChild( errorBox( error ) );
			}
		);
	}

	function showDiscardConfirm() {
		openConfirm( [
			el( 'p', {
				text: sprintf(
					/* translators: 1: file name, 2: size such as "1.2 MB" */
					__(
						"Delete the previous file %1$s (%2$s)? This can't be undone.",
						'performant-media-replace'
					),
					cfg.previous.name,
					formatBytes( cfg.previous.bytes )
				),
			} ),
			el( 'p', { class: 'perfreplace-actions' }, [
				button(
					__( 'Delete previous file', 'performant-media-replace' ),
					true,
					runDiscard
				),
				button(
					__( 'Cancel', 'performant-media-replace' ),
					false,
					clear
				),
			] ),
		] );
	}

	function runDiscard() {
		busyLine( __( 'Deleting…', 'performant-media-replace' ) );
		wp.apiFetch( {
			path: cfg.route + '/discard',
			method: 'POST',
			headers: { 'X-WP-Nonce': cfg.nonce },
			data: { confirm: cfg.previous.name },
		} ).then(
			function () {
				setBusy( false );
				updatePrevious( null );
				clear();
				app.appendChild(
					notice(
						'success',
						__(
							'Previous file deleted.',
							'performant-media-replace'
						)
					)
				);
			},
			function ( error ) {
				clear();
				app.appendChild( errorBox( error ) );
				// A failed delete may have removed part of the file: show its size now.
				wp.apiFetch( { path: cfg.route + '/status' } ).then(
					function ( status ) {
						setBusy( false );
						// A null previous means the delete removed the file: drop its buttons too.
						updatePrevious( status.previous || null );
					},
					function () {
						setBusy( false );
					}
				);
			}
		);
	}
	ui.updatePrevious = updatePrevious;
	bindPrevious();
} )();
