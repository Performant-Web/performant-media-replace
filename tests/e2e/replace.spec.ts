import path from 'path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// SPEC §9 "Admin UI", F1: the screen is reached from the Media list and has no menu item of its own.
test.describe( 'Replace screen', () => {
	test( 'opens from the list row and is not in the admin menu', async ( { admin, page, requestUtils } ) => {
		const media = await requestUtils.uploadMedia( path.join( __dirname, 'fixtures', 'sample.png' ) );

		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const row = page.locator( `#post-${ media.id }` );
		await row.hover();
		await row.getByRole( 'link', { name: 'Replace file' } ).click();

		await expect( page.getByRole( 'heading', { name: 'Replace file', level: 1 } ) ).toBeVisible();
		await expect( page.locator( '.perfreplace-current' ) ).toContainText( 'sample' );
		await expect( page.locator( '#adminmenu' ).getByText( 'Replace file' ) ).toHaveCount( 0 );

		await requestUtils.deleteMedia( media.id );
	} );
} );
