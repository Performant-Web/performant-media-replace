import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { newJpeg, openFromList, replaceOnce, stagePreview } from '../utils/replace-screen';

// Org pain suite, accessibility (QUALITY §3): axe-core on our screen, the replace screen, failing on any
// violation of impact serious or critical. Moderate and minor ones are attached to the test's report.
//
// axe-core is injected from node_modules (the dev image's copy), not through @axe-core/playwright:
// the image doesn't have that wrapper, and calling axe.run() ourselves is all the wrapper would do.
//
// Only our part of the page is checked: #wpbody-content, without WordPress core's chrome around it
// (admin bar, admin menu, footer), which isn't ours to fix.
const AXE = require.resolve( 'axe-core/axe.min.js' );
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const FAIL_ON = [ 'serious', 'critical' ];
const WRAPPER = [ '#wpbody-content' ];

type Violation = { id: string; impact: string | null; help: string; nodes: string[] };

async function axeViolations( page: Page, include: string[] ): Promise< Violation[] > {
	await page.addScriptTag( { path: AXE } );
	return page.evaluate( async ( { tags, selectors } ) => {
		// @ts-expect-error axe is the global the injected script defines.
		const results = await window.axe.run( { include: selectors.map( ( s: string ) => [ s ] ) }, { runOnly: { type: 'tag', values: tags } } );
		return results.violations.map( ( v: { id: string; impact: string | null; help: string; nodes: { target: string[] }[] } ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			nodes: v.nodes.map( ( node ) => node.target.join( ' ' ) ),
		} ) );
	}, { tags: TAGS, selectors: include } );
}

async function expectAccessible( page: Page, name: string ): Promise< void > {
	const violations = await axeViolations( page, WRAPPER );
	await test.info().attach( `axe-${ name }`, { body: JSON.stringify( violations, null, '\t' ), contentType: 'application/json' } );
	const blocking = violations.filter( ( v ) => FAIL_ON.includes( v.impact ?? '' ) );
	expect( blocking, `serious or critical axe violations on ${ name }` ).toEqual( [] );
}

test.describe( 'Org pain suite: accessibility', () => {
	let id = 0;

	test.beforeEach( async ( { requestUtils } ) => {
		id = await newJpeg( requestUtils );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.deleteMedia( id );
	} );

	test( 'the replace screen, no previous file', async ( { admin, page } ) => {
		await openFromList( admin, page, id );
		await expect( page.getByLabel( 'Choose the new file' ) ).toBeVisible();
		await expectAccessible( page, 'replace-screen' );
	} );

	test( 'the replace screen, with a staged preview', async ( { admin, page } ) => {
		await openFromList( admin, page, id );
		await stagePreview( page );
		await expectAccessible( page, 'replace-screen-preview' );
	} );

	test( 'the replace screen, with a previous file', async ( { admin, page } ) => {
		await openFromList( admin, page, id );
		await replaceOnce( page );
		await openFromList( admin, page, id );
		await expect( page.locator( '.perfreplace-previous' ) ).toBeVisible();
		await expectAccessible( page, 'replace-screen-previous' );
	} );
} );
