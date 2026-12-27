/**
 * The replace screen's flow: choose, upload, preview, confirm, result (SPEC §9 #2, F2, F3, F6).
 * Plain JavaScript, no build step.
 */
( function () {
	'use strict';

	const cfg = window.perfreplaceScreen;
	const app = document.getElementById( 'perfreplace-app' );
	const input = document.getElementById( 'perfreplace-file' );
	if ( ! cfg || ! app || ! input ) {
		return;
	}
	const __ = wp.i18n.__;
	const sprintf = wp.i18n.sprintf;
	const GUIDE = 'https://performantweb.com/guides/media-replace/';

	let token = null;
	let chosen = null;
	let preview = null;
	let previousOlder = !! cfg.previous;
	const prevBox = document.getElementById( 'perfreplace-previous' );
	let objectUrl = null;

	function el( tag, attrs, children ) {
		const node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			if ( key === 'text' ) {
				node.textContent = attrs[ key ];
			} else {
				node.setAttribute( key, attrs[ key ] );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			node.appendChild( child );
		} );
		return node;
	}

	function button( label, primary, onClick ) {
		const b = el( 'button', {
			type: 'button',
			class: 'button' + ( primary ? ' button-primary' : '' ),
			text: label,
		} );
		b.addEventListener( 'click', onClick );
		return b;
	}

	function formatBytes( bytes ) {
		if ( bytes >= 1048576 ) {
			return ( bytes / 1048576 ).toFixed( 1 ) + ' MB';
		}
		return Math.max( 1, Math.round( bytes / 1024 ) ) + ' KB';
	}

	function clear() {
		while ( app.firstChild ) {
			app.removeChild( app.firstChild );
		}
	}

	function notice( type, message, extra ) {
		const p = el( 'p', { text: message } );
		if ( extra ) {
			p.appendChild( document.createTextNode( ' ' ) );
			p.appendChild( extra );
		}
		return el( 'div', { class: 'notice notice-' + type + ' inline' }, [
			p,
		] );
	}

	function learnMore( error ) {
		const status = error && error.data && error.data.status;
		const slug = status >= 500 ? 'replace-failed' : 'replace-refused';
		return el( 'a', {
			href: GUIDE + slug + '/',
			target: '_blank',
			rel: 'noopener',
			text: __( 'Learn more', 'performant-media-replace' ),
		} );
	}

	function errorBox( error ) {
		let message =
			( error && error.message ) ||
			__( 'Something went wrong.', 'performant-media-replace' );
		if ( error && error.code === 'perfreplace_running' ) {
			message = __(
				'A replace of this file is already running.',
				'performant-media-replace'
			);
		}
		return notice( 'error', message, learnMore( error ) );
	}

	function facts( f, name ) {
		const parts = [];
		if ( f.width && f.height ) {
			parts.push( f.width + ' × ' + f.height );
		}
		parts.push( formatBytes( f.bytes ) );
		parts.push( f.mime );
		return el( 'p', {}, [
			el( 'strong', { text: name } ),
			el( 'br' ),
			document.createTextNode( parts.join( ' · ' ) ),
		] );
	}

	function column( title, src, f, name ) {
		const kids = [ el( 'h3', { text: title } ) ];
		if ( src && f.mime.indexOf( 'image/' ) === 0 ) {
			kids.push( el( 'img', { src, alt: '' } ) );
		}
		kids.push( facts( f, name ) );
		return el( 'div', { class: 'perfreplace-column' }, kids );
	}

	function reset() {
		token = null;
		chosen = null;
		preview = null;
		if ( objectUrl ) {
			URL.revokeObjectURL( objectUrl );
			objectUrl = null;
		}
		input.value = '';
		input.disabled = false;
		clear();
	}

	function cancel() {
		const t = token;
		reset();
		if ( t ) {
			wp.apiFetch( {
				path: cfg.route + '/stage',
				method: 'DELETE',
				data: { token: t },
			} ).catch( function () {} );
		}
	}

	function upload( file ) {
		clear();
		input.disabled = true;
		const bar = el( 'progress', { max: '100', value: '0' } );
		app.appendChild(
			el( 'p', { text: __( 'Uploading…', 'performant-media-replace' ) } )
		);
		app.appendChild( bar );

		const xhr = new window.XMLHttpRequest();
		const body = new FormData();
		body.append( 'file', file );
		xhr.open( 'POST', cfg.stageUrl );
		xhr.setRequestHeader( 'X-WP-Nonce', cfg.nonce );
		xhr.setRequestHeader( 'Accept', 'application/json' );
		xhr.upload.onprogress = function ( e ) {
			if ( e.lengthComputable ) {
				bar.value = Math.round( ( e.loaded / e.total ) * 100 );
			}
		};
		xhr.onload = function () {
			let data = {};
			try {
				data = JSON.parse( xhr.responseText );
			} catch {
				// Not JSON: handled below.
			}
			if ( xhr.status >= 200 && xhr.status < 300 && data.token ) {
				token = data.token;
				preview = data.preview;
				showPreview();
				return;
			}
			reset();
			app.appendChild(
				errorBox(
					data && data.message
						? data
						: {
								message: __(
									'The file could not be uploaded.',
									'performant-media-replace'
								),
								data: { status: xhr.status },
							}
				)
			);
		};
		xhr.onerror = function () {
			reset();
			app.appendChild(
				errorBox( {
					message: __(
						'The file could not be uploaded.',
						'performant-media-replace'
					),
					data: { status: 0 },
				} )
			);
		};
		xhr.send( body );
	}

	function showPreview( error ) {
		clear();
		input.disabled = true;
		if ( error ) {
			app.appendChild( errorBox( error ) );
		}
		if ( ! objectUrl ) {
			objectUrl = URL.createObjectURL( chosen );
		}
		app.appendChild(
			el( 'div', { class: 'perfreplace-columns' }, [
				column(
					__( 'Current file', 'performant-media-replace' ),
					preview.old.url,
					preview.old,
					preview.old.name
				),
				column(
					__( 'New file', 'performant-media-replace' ),
					objectUrl,
					preview.new,
					chosen.name
				),
			] )
		);
		if ( preview.aspect_warning ) {
			app.appendChild(
				notice(
					'warning',
					__(
						'The shape is different. Pages that show a fixed-size copy will crop it.',
						'performant-media-replace'
					)
				)
			);
		}
		if ( preview.other_copies && preview.other_copies.length ) {
			const list = el( 'ul' );
			preview.other_copies.forEach( function ( name ) {
				list.appendChild( el( 'li', { text: name } ) );
			} );
			app.appendChild(
				el( 'h3', {
					text: __(
						"Other copies we don't change",
						'performant-media-replace'
					),
				} )
			);
			app.appendChild( list );
		}
		app.appendChild(
			el( 'p', { class: 'perfreplace-actions' }, [
				button(
					error
						? __( 'Try again', 'performant-media-replace' )
						: __( 'Replace', 'performant-media-replace' ),
					true,
					showConfirm
				),
				button(
					__( 'Cancel', 'performant-media-replace' ),
					false,
					cancel
				),
			] )
		);
	}

	function showConfirm( olderSentence ) {
		clear();
		let text;
		if ( typeof olderSentence === 'string' ) {
			text = olderSentence;
		} else if ( previousOlder ) {
			text = sprintf(
				/* translators: 1: file name, 2: size */
				__(
					'This replaces the file you can restore now. The older one (%1$s, %2$s) will be deleted.',
					'performant-media-replace'
				),
				cfg.previous.name,
				formatBytes( cfg.previous.bytes )
			);
		} else {
			text = sprintf(
				/* translators: %s: file name */
				__(
					'Replace %s? The current file is kept so you can restore it.',
					'performant-media-replace'
				),
				preview.old.name
			);
		}
		const box = el( 'input', {
			type: 'checkbox',
			id: 'perfreplace-caches',
			checked: 'checked',
		} );
		app.appendChild(
			el( 'div', { class: 'perfreplace-confirm', role: 'group' }, [
				el( 'p', { text } ),
				el( 'p', {}, [
					box,
					document.createTextNode( ' ' ),
					el( 'label', {
						for: 'perfreplace-caches',
						text: __(
							'Clear page caches',
							'performant-media-replace'
						),
					} ),
				] ),
				el( 'p', { class: 'perfreplace-actions' }, [
					button(
						__( 'Confirm replace', 'performant-media-replace' ),
						true,
						function () {
							run( box.checked, previousOlder );
						}
					),
					button(
						__( 'Cancel', 'performant-media-replace' ),
						false,
						function () {
							showPreview();
						}
					),
				] ),
			] )
		);
	}

	function run( clearCaches, discardOlder ) {
		clear();
		app.appendChild(
			el( 'p', {}, [
				el( 'span', { class: 'spinner is-active' } ),
				document.createTextNode(
					__( 'Replacing…', 'performant-media-replace' )
				),
			] )
		);
		wp.apiFetch( {
			path: cfg.route + '/replace',
			method: 'POST',
			headers: { 'X-WP-Nonce': cfg.nonce },
			data: {
				token,
				clear_page_caches: clearCaches,
				discard_older: discardOlder,
			},
		} ).then( showResult, function ( error ) {
			if ( error && error.code === 'perfreplace_confirm_older' ) {
				previousOlder = true;
				showConfirm( error.message );
			} else if (
				error &&
				( error.code === 'perfreplace_step' ||
					( error.data && error.data.status >= 500 ) )
			) {
				showPreview( error );
			} else {
				reset();
				app.appendChild( errorBox( error ) );
			}
		} );
	}

	function showResult( result, heading ) {
		const file = result.attachment;
		const sep = file.url.indexOf( '?' ) === -1 ? '?' : '&';
		clear();
		token = null;
		previousOlder = !! result.previous;
		app.appendChild(
			el( 'h2', {
				text: heading || __( 'Replaced', 'performant-media-replace' ),
			} )
		);
		const kids = [];
		if ( file.mime.indexOf( 'image/' ) === 0 ) {
			kids.push(
				el( 'img', {
					src: file.url + sep + 'v=' + Date.now(),
					alt: '',
					style: 'max-width:300px;height:auto',
				} )
			);
		}
		kids.push( facts( file, file.name ) );
		app.appendChild( el( 'div', { class: 'perfreplace-column' }, kids ) );
		app.appendChild(
			el( 'p', {
				text:
					result.caches && result.caches.length
						? sprintf(
								/* translators: %s: names of the caches cleared */
								__(
									'Page caches cleared: %s.',
									'performant-media-replace'
								),
								result.caches.join( ', ' )
							)
						: __(
								'Browsers and any CDN may show the old file until their copy expires. Purge your CDN if you use one.',
								'performant-media-replace'
							),
			} )
		);
		updatePrevious( result.previous );
		input.disabled = false;
		input.value = '';
	}

	function updatePrevious( previous ) {
		cfg.previous = previous
			? { name: previous.name, bytes: previous.bytes }
			: null;
		previousOlder = !! previous;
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

	function setBusy( busy ) {
		prevBox.querySelectorAll( 'button' ).forEach( function ( b ) {
			b.disabled = busy;
		} );
	}

	function busyLine( text ) {
		clear();
		setBusy( true );
		app.appendChild(
			el( 'p', {}, [
				el( 'span', { class: 'spinner is-active' } ),
				document.createTextNode( text ),
			] )
		);
	}

	function openConfirm( children ) {
		if ( token ) {
			cancel();
		}
		clear();
		app.appendChild(
			el(
				'div',
				{ class: 'perfreplace-confirm', role: 'group' },
				children
			)
		);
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
						if ( status.previous ) {
							updatePrevious( status.previous );
						}
					},
					function () {
						setBusy( false );
					}
				);
			}
		);
	}

	bindPrevious();

	// "Copy diagnostics": nothing is sent anywhere (SPEC F7).
	const copyButton = document.querySelector(
		'.perfreplace-copy-diagnostics'
	);
	const diagnostics = document.getElementById( 'perfreplace-diagnostics' );
	if ( copyButton && diagnostics ) {
		copyButton.addEventListener( 'click', function () {
			const show = function () {
				diagnostics.hidden = false;
				diagnostics.focus();
				diagnostics.select();
			};
			if ( ! navigator.clipboard || ! navigator.clipboard.writeText ) {
				show();
				return;
			}
			navigator.clipboard
				.writeText( diagnostics.value )
				.then( function () {
					document.querySelector(
						'.perfreplace-copied'
					).textContent = __( 'Copied.', 'performant-media-replace' );
				}, show );
		} );
	}

	input.addEventListener( 'change', function () {
		if ( ! input.files || ! input.files[ 0 ] ) {
			return;
		}
		chosen = input.files[ 0 ];
		if ( cfg.maxBytes && chosen.size > cfg.maxBytes ) {
			const big = chosen;
			reset();
			app.appendChild(
				notice(
					'error',
					sprintf(
						/* translators: 1: file name, 2: size such as "2 MB" */
						__(
							'%1$s is larger than the %2$s this site accepts.',
							'performant-media-replace'
						),
						big.name,
						formatBytes( cfg.maxBytes )
					)
				)
			);
			return;
		}
		upload( chosen );
	} );
} )();
