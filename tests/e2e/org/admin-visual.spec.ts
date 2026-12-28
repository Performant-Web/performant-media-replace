import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from '../utils/debug-log';
import { newJpeg, openFromList, replaceOnce, stagePreview } from '../utils/replace-screen';

// Visual regression (QUALITY §2, STANDARDS §7.5): the replace screen with a staged preview, and with a
// previous file, left-to-right and right-to-left. Baselines are made in the dev image (chrome-linux).
// To accept a change on purpose, run the spec there with --update-snapshots and show the before and
// after in the PR.
//
// Right-to-left without a language pack: tests/e2e/fixtures/rtl.php, copied into mu-plugins, turns the
// locale rtl while the option perfreplace_e2e_rtl is 1.
const MU_PLUGIN = 'wp-content/mu-plugins/perfreplace-e2e-rtl.php';
const SHOT = { maxDiffPixelRatio: 0.01, threshold: 0.05, animations: 'disabled' } as const;

function option( name: string ): string {
	return testsCli( `wp option get ${ name } 2>/dev/null || true` ).trim();
}

function rtl( on: boolean ): void {
	testsCli( on ? 'wp option update perfreplace_e2e_rtl 1 --autoload=no >/dev/null' : 'wp option delete perfreplace_e2e_rtl >/dev/null 2>&1 || true' );
}

/** Only our screen's own content, with nothing that changes between runs. */
async function steady( page: Page ): Promise< void > {
	await page.addStyleTag( { content: '#wpbody-content .notice:not(.perfreplace-notice) { display: none !important; }' } );
	// The admin bar's empty middle: a corner would open its account menu in one direction or the other.
	await page.mouse.move( ( page.viewportSize()?.width ?? 1280 ) / 2, 4 );
	await page.evaluate( () => ( document.activeElement as HTMLElement | null )?.blur() );
	await page.evaluate( () => document.fonts.ready );
}

async function shoot( page: Page, name: string ): Promise< void > {
	await steady( page );
	await expect( page.locator( '#wpbody-content .wrap' ) ).toHaveScreenshot( name, {
		...SHOT,
		// File names, sizes and dates change with every run; the diagnostics too.
		mask: [ page.locator( '#perfreplace-diagnostics, .perfreplace-current, .perfreplace-previous, .perfreplace-copied' ) ],
	} );
}

test.describe( 'Replace screen, visual', () => {
	let timezone = '';
	let id = 0;

	test.beforeAll( () => {
		timezone = option( 'timezone_string' );
		testsCli( 'wp option update timezone_string UTC >/dev/null' );
		testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-media-replace/tests/e2e/fixtures/rtl.php ${ MU_PLUGIN }` );
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		id = await newJpeg( requestUtils );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		rtl( false );
		await requestUtils.deleteMedia( id );
	} );

	test.afterAll( () => {
		rtl( false );
		testsCli( `rm -f ${ MU_PLUGIN }` );
		testsCli( `wp option update timezone_string '${ timezone.replace( /'/g, '' ) }' >/dev/null` );

		// Nothing of the spec stays behind.
		expect( option( 'perfreplace_e2e_rtl' ) ).toBe( '' );
		expect( testsCli( `test -e ${ MU_PLUGIN } && echo yes || echo no` ).trim() ).toBe( 'no' );
		expect( option( 'timezone_string' ) ).toBe( timezone );
	} );

	for ( const dir of [ 'ltr', 'rtl' ] as const ) {
		test( `with a staged preview, ${ dir }`, async ( { admin, page } ) => {
			rtl( dir === 'rtl' );
			await openFromList( admin, page, id );
			if ( dir === 'rtl' ) {
				await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'rtl' );
			} else {
				await expect( page.locator( 'html' ) ).not.toHaveAttribute( 'dir', 'rtl' );
			}
			await stagePreview( page );
			await shoot( page, `preview-${ dir }.png` );
		} );

		test( `with a previous file, ${ dir }`, async ( { admin, page } ) => {
			await openFromList( admin, page, id );
			await replaceOnce( page );
			rtl( dir === 'rtl' );
			await openFromList( admin, page, id );
			await expect( page.locator( '.perfreplace-previous' ) ).toBeVisible();
			await shoot( page, `previous-${ dir }.png` );
		} );
	}
} );
