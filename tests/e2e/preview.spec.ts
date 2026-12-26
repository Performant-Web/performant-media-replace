import path from 'path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// SPEC §9 "Admin UI", F2, F3: choose a file, see both side by side, confirm, and the same address serves the new one.
test.describe( 'Replace preview', () => {
	test( 'previews a different shape, replaces, and the URL serves the new file', async ( { admin, page, requestUtils } ) => {
		const media = await requestUtils.uploadMedia( path.join( __dirname, 'fixtures', 'media', 'photo-3x2.jpg' ) );

		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const row = page.locator( `#post-${ media.id }` );
		await row.hover();
		await row.getByRole( 'link', { name: 'Replace file' } ).click();

		await page.getByLabel( 'Choose the new file' ).setInputFiles( path.join( __dirname, 'fixtures', 'media', 'photo-4x3.jpg' ) );

		const app = page.locator( '#perfreplace-app' );
		await expect( app.getByText( '300 × 200' ) ).toBeVisible();
		await expect( app.getByText( '320 × 240' ) ).toBeVisible();
		await expect( app.getByText( 'The shape is different. Pages that show a fixed-size copy will crop it.' ) ).toBeVisible();

		await app.getByRole( 'button', { name: 'Replace', exact: true } ).click();
		await app.getByRole( 'button', { name: 'Confirm replace' } ).click();
		await expect( app.getByRole( 'heading', { name: 'Replaced' } ) ).toBeVisible();

		const size = await page.evaluate( async ( url ) => {
			const img = new Image();
			img.src = url + '?nocache=' + Date.now();
			await img.decode();
			return [ img.naturalWidth, img.naturalHeight ];
		}, media.source_url );
		expect( size ).toEqual( [ 320, 240 ] );

		await requestUtils.deleteMedia( media.id );
	} );
} );
