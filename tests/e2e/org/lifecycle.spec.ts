import path from 'node:path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, lifecycle (QUALITY §3 and §3.1, SPEC §14): activate → the main flow → deactivate →
// uninstall, with nothing of ours in debug.log and, after uninstall, nothing with our prefix left
// (tests/e2e/fixtures/leftovers.php). Uninstall runs uninstall.php through WP-CLI with --skip-delete:
// the plugin's folder is this checkout, which deleting would remove. The second run ticks "Keep data"
// on our screen first (SPEC §14, §15 item 4): uninstall then leaves our options and folder, and a
// final uninstall with it unticked clears them.
function leftovers(): string[] {
	return JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-media-replace/tests/e2e/fixtures/leftovers.php' ) );
}

test.describe( 'Org pain suite: lifecycle', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.afterAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'activate, use, deactivate and uninstall leaves nothing behind', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		clearDebugLog();
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-media-replace --skip-delete' ) ).toContain( 'Success' );

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		expect( leftovers(), 'nothing with our prefix after uninstall (QUALITY §3.1)' ).toEqual( [] );
	} );

	test( 'with "Keep data" ticked, uninstall leaves our data', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' ); // Activation makes the version option and our folder.
		clearDebugLog();
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		const media = await requestUtils.uploadMedia( path.join( __dirname, '..', 'fixtures', 'sample.png' ) );
		await admin.visitAdminPage( 'upload.php', 'mode=list' );
		const row = page.locator( `#post-${ media.id }` );
		await row.hover();
		await row.getByRole( 'link', { name: 'Replace file' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Plugin data' } ) ).toBeVisible();
		await page.getByRole( 'checkbox', { name: 'Keep previous files and records when the plugin is deleted' } ).check();
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '.notice-success' ) ).toHaveText( 'Saved.' );
		await expect( page.getByRole( 'checkbox', { name: 'Keep previous files and records when the plugin is deleted' } ) ).toBeChecked();

		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-media-replace --skip-delete' ) ).toContain( 'Success' );

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		const kept = leftovers();
		expect( kept, 'the choice and the version are kept' ).toEqual( expect.arrayContaining( [ 'option:perfreplace_keep_data', 'option:perfreplace_version', 'uploads:performant-media-replace' ] ) );

		// Untick through WP-CLI (the plugin is inactive, so its screen is gone) and uninstall again.
		wpCli( 'option update perfreplace_keep_data 0' );
		expect( wpCli( 'plugin uninstall performant-media-replace --skip-delete' ) ).toContain( 'Success' );
		expect( leftovers(), 'nothing with our prefix after the unticked uninstall' ).toEqual( [] );
		await requestUtils.deleteMedia( media.id );
	} );
} );
