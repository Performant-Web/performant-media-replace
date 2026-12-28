import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { mailCalls, mailLogger, runDueCron } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';
import { newJpeg, openFromList, replaceOnce } from '../utils/replace-screen';

// Org pain suite, no-email (QUALITY §3): activating the plugin, the main flow (tests/e2e/utils/main-flow.ts),
// a replace through our screen, a save of the Keep data choice and the due cron events make no wp_mail()
// call. SPEC names no email. The test-only mu-plugin tests/e2e/fixtures/mail-logger.php short-circuits every
// wp_mail() on pre_wp_mail, so nothing is sent, and notes each call with its call stack. None of these
// flows makes core send mail either, so the whole log must stay empty: a mail core sends because of us is caught too.
const OURS = 'plugins/performant-media-replace/';

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( () => mailLogger( 'on' ) );

	test.afterAll( async ( { requestUtils } ) => {
		mailLogger( 'off' );
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'activation, the main flow, a replace, a settings save and cron send no email', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		mailCalls();

		await setPluginStatus( requestUtils, 'active' );
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		const id = await newJpeg( requestUtils );
		await openFromList( admin, page, id );
		await replaceOnce( page );
		await openFromList( admin, page, id );
		await page.getByLabel( 'Keep previous files and records when the plugin is deleted' ).check();
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );
		await page.getByLabel( 'Keep previous files and records when the plugin is deleted' ).uncheck();
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );
		await requestUtils.deleteMedia( id );

		runDueCron();

		const calls = mailCalls();
		console.table( calls.map( ( call ) => ( { subject: call.subject, recipients: call.recipients } ) ) );
		const ours = calls.filter( ( call ) => call.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'wp_mail() calls made from our files (SPEC names no email)' ).toEqual( [] );
		expect( calls, 'wp_mail() calls during flows where core sends none either' ).toEqual( [] );
	} );
} );
