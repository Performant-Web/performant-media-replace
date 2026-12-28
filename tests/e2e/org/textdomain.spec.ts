import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, readDebugLog, siteLanguage } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { newJpeg, openFromList } from '../utils/replace-screen';

// Org pain suite, textdomain (QUALITY §3): in German, the admin, our screen and the front end log no
// "translation loading … triggered too early" notice for our domain: we translate nothing before
// `init`. WordPress loads a domain just in time only when a translation file exists, so the spec
// brings a test-only one (tests/e2e/fixtures/performant-media-replace-de_DE.l10n.php); our screen's
// heading in German shows it was used. Untranslatable strings are PHPCS's i18n sniffs' job.
const DOMAIN = 'performant-media-replace';

test.describe( 'Org pain suite: text domain', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		siteLanguage( 'de_DE' );
	} );

	test.afterAll( () => siteLanguage( 'en_US' ) );

	test( 'no early text-domain loading of ours in a non-English locale', async ( { admin, browser, page, requestUtils } ) => {
		const id = await newJpeg( requestUtils );
		clearDebugLog();

		await page.goto( '/wp-admin/index.php' );
		await openFromList( admin, page, id );
		await expect( page.getByRole( 'heading', { level: 1, name: 'Datei ersetzen' } ), 'our strings are translated' ).toBeVisible();

		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		await ( await visitor.newPage() ).goto( '/' );
		await visitor.close();

		const early = readDebugLog()
			.split( '\n' )
			.filter( ( line ) => line.includes( '_load_textdomain_just_in_time' ) && line.includes( `<code>${ DOMAIN }</code>` ) );
		expect( early, 'translations of ours loaded before init' ).toEqual( [] );

		siteLanguage( 'en_US' );
		await requestUtils.deleteMedia( id );
	} );
} );
