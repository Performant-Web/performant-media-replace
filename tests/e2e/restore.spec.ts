import path from 'path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const fixtures = path.join( __dirname, 'fixtures', 'media' );

// SPEC §9 #2, F3, F4: restore the previous file, then discard it with a confirmation that names it.
test.describe( 'Restore and discard', () => {
	test( 'restores the 3:2 file at the same address, then discards the previous file', async ( { admin, page, requestUtils } ) => {
		const media = await requestUtils.uploadMedia( path.join( fixtures, 'photo-3x2.jpg' ) );

		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const row = page.locator( `#post-${ media.id }` );
		await row.hover();
		await row.getByRole( 'link', { name: 'Replace file' } ).click();

		await page.locator( '#perfreplace-file' ).setInputFiles( path.join( fixtures, 'photo-4x3.jpg' ) );
		await page.getByRole( 'button', { name: 'Replace', exact: true } ).click();
		await page.getByRole( 'button', { name: 'Confirm replace' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Replaced' } ) ).toBeVisible();

		await page.getByRole( 'button', { name: 'Restore previous file' } ).click();
		await expect( page.locator( '.perfreplace-confirm' ) ).toContainText( 'Restore' );
		await page.getByRole( 'button', { name: 'Confirm restore' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Restored' } ) ).toBeVisible();

		const size = await page.evaluate( async ( url: string ) => {
			const img = new Image();
			img.src = url + ( url.includes( '?' ) ? '&' : '?' ) + 'v=' + Date.now();
			await img.decode();
			return { w: img.naturalWidth, h: img.naturalHeight };
		}, media.source_url );
		expect( size.w / size.h ).toBeCloseTo( 3 / 2, 1 );

		await page.getByRole( 'button', { name: 'Discard previous file' } ).click();
		await expect( page.locator( '.perfreplace-confirm' ) ).toContainText( 'Delete the previous file' );
		await page.getByRole( 'button', { name: 'Delete previous file' } ).click();
		await expect( page.getByText( 'Previous file deleted.' ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Discard previous file' } ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'button', { name: 'Restore previous file' } ) ).toHaveCount( 0 );

		await requestUtils.deleteMedia( media.id );
	} );

	test( 'a failed discard shows the server message and keeps both buttons', async ( { admin, page, requestUtils } ) => {
		const media = await requestUtils.uploadMedia( path.join( fixtures, 'photo-3x2.jpg' ) );
		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const row = page.locator( `#post-${ media.id }` );
		await row.hover();
		await row.getByRole( 'link', { name: 'Replace file' } ).click();
		await page.locator( '#perfreplace-file' ).setInputFiles( path.join( fixtures, 'photo-4x3.jpg' ) );
		await page.getByRole( 'button', { name: 'Replace', exact: true } ).click();
		await page.getByRole( 'button', { name: 'Confirm replace' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Replaced' } ) ).toBeVisible();

		const message = 'The previous file could not be deleted. Check that the uploads folder is writable, then try again.';
		await page.route( '**/attachments/*/discard*', ( route ) =>
			route.fulfill( {
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify( { code: 'perfreplace_discard_failed', message, data: { status: 500 } } ),
			} )
		);

		await page.getByRole( 'button', { name: 'Discard previous file' } ).click();
		await page.getByRole( 'button', { name: 'Delete previous file' } ).click();
		await expect( page.getByText( message ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Restore previous file' } ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Discard previous file' } ) ).toBeVisible();

		await requestUtils.deleteMedia( media.id );
	} );

	test( 'a failed discard that removed the previous file drops its buttons and line', async ( { admin, page, requestUtils } ) => {
		const media = await requestUtils.uploadMedia( path.join( fixtures, 'photo-3x2.jpg' ) );
		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const row = page.locator( `#post-${ media.id }` );
		await row.hover();
		await row.getByRole( 'link', { name: 'Replace file' } ).click();
		await page.locator( '#perfreplace-file' ).setInputFiles( path.join( fixtures, 'photo-4x3.jpg' ) );
		await page.getByRole( 'button', { name: 'Replace', exact: true } ).click();
		await page.getByRole( 'button', { name: 'Confirm replace' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Replaced' } ) ).toBeVisible();
		await expect( page.locator( '.perfreplace-previous' ) ).toBeVisible();

		const message = 'The previous file could not be deleted. Check that the uploads folder is writable, then try again.';
		await page.route( '**/attachments/*/discard*', ( route ) =>
			route.fulfill( {
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify( { code: 'perfreplace_discard_failed', message, data: { status: 500 } } ),
			} )
		);
		// The file is gone after the failed delete: the status now reports no previous file.
		await page.route( '**/attachments/*/status*', ( route ) =>
			route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { previous: null } ),
			} )
		);

		await page.getByRole( 'button', { name: 'Discard previous file' } ).click();
		await page.getByRole( 'button', { name: 'Delete previous file' } ).click();
		await expect( page.getByText( message ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Restore previous file' } ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'button', { name: 'Discard previous file' } ) ).toHaveCount( 0 );
		await expect( page.locator( '.perfreplace-previous' ) ).toHaveCount( 0 );

		await requestUtils.deleteMedia( media.id );
	} );
} );
