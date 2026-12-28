import path from 'node:path';
import type { Page } from '@playwright/test';
import type { Admin, RequestUtils } from '@wordpress/e2e-test-utils-playwright';

const MEDIA = path.join( __dirname, '..', 'fixtures', 'media' );

/** A new JPEG attachment. */
export async function newJpeg( requestUtils: RequestUtils ): Promise< number > {
	const media = await requestUtils.uploadMedia( path.join( MEDIA, 'photo-3x2.jpg' ) );
	return media.id;
}

/** Open the replace screen from the Media list row, as a person does. */
export async function openFromList( admin: Admin, page: Page, id: number ): Promise< void > {
	await admin.visitAdminPage( 'upload.php', 'mode=list' );
	const row = page.locator( `#post-${ id }` );
	await row.hover();
	await row.getByRole( 'link', { name: /Replace file|Datei ersetzen/ } ).click();
	await page.getByRole( 'heading', { name: /Replace file|Datei ersetzen/, level: 1 } ).waitFor();
}

/** Stage the second photo on the open screen, so the side-by-side preview shows. */
export async function stagePreview( page: Page ): Promise< void > {
	await page.getByLabel( 'Choose the new file' ).setInputFiles( path.join( MEDIA, 'photo-4x3.jpg' ) );
	await page.locator( '#perfreplace-app' ).getByText( '320 × 240' ).waitFor();
}

/** Replace once through the screen, so the attachment has a previous file; the screen is left open on "Replaced". */
export async function replaceOnce( page: Page ): Promise< void > {
	await stagePreview( page );
	const app = page.locator( '#perfreplace-app' );
	await app.getByRole( 'button', { name: 'Replace', exact: true } ).click();
	await app.getByRole( 'button', { name: 'Confirm replace' } ).click();
	await app.getByRole( 'heading', { name: 'Replaced' } ).waitFor();
}
