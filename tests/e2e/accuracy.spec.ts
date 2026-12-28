import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { buildKnownState, fakePageCache, makeJpeg, readSource, writeWebpCopy } from './utils/known-state';

// Accuracy (QUALITY §9, #85): every claim the replace screen makes about the site, compared with the
// function that owns it, on a known state: a 1200×800 JPEG replaced once (one previous file), then a
// 600×400 JPEG staged. Emails and exports: none exist, so none are tested here.

// The page's own byte format (assets/js/replace-screen.js formatBytes).
const pageBytes = ( bytes: number ): string =>
	bytes >= 1048576 ? ( bytes / 1048576 ).toFixed( 1 ) + ' MB' : Math.max( 1, Math.round( bytes / 1024 ) ) + ' KB';

const jpeg = ( name: string, width: number, height: number, shade: number ) => ( {
	name,
	mimeType: 'image/jpeg',
	buffer: makeJpeg( width, height, shade ),
} );

async function choose( page: Page, file: ReturnType< typeof jpeg > ): Promise< void > {
	await page.getByLabel( 'Choose the new file' ).setInputFiles( file );
}

test.describe( 'Accuracy: the replace screen against its sources', () => {
	test.describe.configure( { timeout: 300_000 } );

	let id = 0;

	test.afterAll( async ( { requestUtils } ) => {
		fakePageCache( 'off' );
		if ( id ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/media/${ id }`, params: { force: true } } ).catch( () => undefined );
		}
	} );

	test( 'every number and name on the screen matches its source', async ( { admin, page, requestUtils } ) => {
		id = await buildKnownState( requestUtils );
		fakePageCache( 'on' );
		const webp = writeWebpCopy( id );
		const source = readSource( id );
		expect( source.previous, 'the known state has one previous file' ).not.toBeNull();
		const previous = source.previous!;

		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const row = page.locator( `#post-${ id }` );
		await row.hover();
		await row.getByRole( 'link', { name: 'Replace file' } ).click();
		const app = page.locator( '#perfreplace-app' );

		// Row 1: current file name, dimensions and size.
		await expect( page.locator( '.perfreplace-current p' ) ).toHaveText(
			`${ source.name }${ source.width } × ${ source.height } · ${ source.size } · image/jpeg`
		);
		await expect( page.locator( '.perfreplace-previous' ) ).toContainText( `${ previous.name }, ${ previous.size }` );

		// Row 4: the discard confirmation names the previous file and its size.
		await page.locator( '.perfreplace-discard' ).click();
		await expect( page.locator( '.perfreplace-confirm p' ).first() ).toHaveText(
			`Delete the previous file ${ previous.name } (${ pageBytes( previous.bytes ) })? This can't be undone.`
		);
		await app.getByRole( 'button', { name: 'Cancel' } ).click();

		// Row 2: the preview's two columns. The 600×400 file has the shape of the 1200×800 one: no warning.
		const small = jpeg( 'small.jpg', 600, 400, 120 );
		await choose( page, small );
		const columns = app.locator( '.perfreplace-column' );
		await expect( columns.nth( 0 ).locator( 'p' ) ).toHaveText(
			`${ source.name }${ source.width } × ${ source.height } · ${ pageBytes( source.bytes ) } · image/jpeg`
		);
		await expect( columns.nth( 1 ).locator( 'p' ) ).toHaveText(
			`small.jpg600 × 400 · ${ pageBytes( small.buffer.length ) } · image/jpeg`
		);
		await expect( app.locator( '.notice-warning' ) ).toHaveCount( 0 );

		// Row 3: other copies, from the files next to the original.
		await expect( app.locator( 'ul li' ) ).toHaveText( [ webp ] );

		// Row 2, aspect warning: an 800×800 file has another shape.
		await app.getByRole( 'button', { name: 'Cancel' } ).click();
		await choose( page, jpeg( 'square.jpg', 800, 800, 30 ) );
		await expect( app.locator( '.notice-warning' ) ).toContainText( 'The shape is different' );
		await app.getByRole( 'button', { name: 'Cancel' } ).click();

		// Row 6: Copy diagnostics, read from the box on the page. It is printed when the page loads, so it is compared
		// with the state at that moment (it is not refreshed by a replace made on the page).
		const editors: Record< string, string > = { WP_Image_Editor_GD: 'GD', WP_Image_Editor_Imagick: 'Imagick' };
		const text = await page.locator( '#perfreplace-diagnostics' ).inputValue();
		const lines = Object.fromEntries( text.split( '\n' ).map( ( line ) => line.split( /: (.*)/s ).slice( 0, 2 ) ) );
		expect( lines[ 'WordPress version' ], 'WordPress version' ).toBe( source.wp );
		expect( lines[ 'PHP version' ], 'PHP version' ).toBe( source.php );
		expect( lines[ 'Image editor' ], 'Image editor' ).toBe( editors[ source.editor ] ?? source.editor );
		expect( lines[ 'Big-image threshold' ], 'threshold' ).toBe( source.threshold === false ? 'Off' : `${ source.threshold } px` );
		expect( lines[ 'Page caches found' ], 'page caches' ).toBe( source.caches.join( ', ' ) );
		expect( lines[ 'Previous files' ], 'previous files' ).toBe( `${ source.totals.count } (${ source.totals.size })` );

		// Replace with the 600×400 file. The previous file is older, so the confirmation names it (row 4).
		await choose( page, small );
		await expect( columns ).toHaveCount( 2 );
		await app.getByRole( 'button', { name: 'Replace', exact: true } ).click();
		await expect( app.locator( '.perfreplace-confirm p' ).first() ).toHaveText(
			`This replaces the file you can restore now. The older one (${ previous.name }, ${ pageBytes( previous.bytes ) }) will be deleted.`
		);
		await app.getByRole( 'button', { name: 'Confirm replace' } ).click();
		await expect( app.getByRole( 'heading', { name: 'Replaced' } ) ).toBeVisible();

		// Row 5: the caches the result names are Notifier::caches().
		const after = readSource( id );
		await expect( app.getByText( 'Page caches cleared:' ) ).toHaveText( `Page caches cleared: ${ after.caches.join( ', ' ) }.` );
		expect( after.caches ).toEqual( [ 'Fake Page Cache' ] );

		// Row 1 again, on the result: the new current file.
		await expect( app.locator( '.perfreplace-column p' ) ).toHaveText(
			`${ after.name }${ after.width } × ${ after.height } · ${ pageBytes( after.bytes ) } · image/jpeg`
		);
	} );
} );
