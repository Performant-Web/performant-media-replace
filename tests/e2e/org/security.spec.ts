import path from 'node:path';
import { createHash } from 'node:crypto';
import { request, type APIRequestContext, type APIResponse } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
// The namespace index (WordPress adds it for every namespace) is listed because the probe reports it; it
// is a public route description with no writes, so it has no refusals below.
const REST: string[] = [
	'/performant-media-replace/v1',
	'/performant-media-replace/v1/attachments/(?P<id>\\d+)/stage',
	'/performant-media-replace/v1/attachments/(?P<id>\\d+)/replace',
	'/performant-media-replace/v1/attachments/(?P<id>\\d+)/restore',
	'/performant-media-replace/v1/attachments/(?P<id>\\d+)/discard',
	'/performant-media-replace/v1/attachments/(?P<id>\\d+)/status',
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perfreplace_keep_data' ];
const KEEP_DATA = 'perfreplace_keep_data';

// Every method of every REST endpoint above: POST and DELETE share /stage. The query carries the
// arguments WordPress requires before it runs the permission check (a missing one answers 400 first),
// so each refusal is the permission check's own.
const TOKEN = 'A'.repeat( 32 );
const REST_CALLS: { method: 'GET' | 'POST' | 'DELETE'; path: string; query: string }[] = [
	{ method: 'POST', path: 'stage', query: '' },
	{ method: 'DELETE', path: 'stage', query: `token=${ TOKEN }` },
	{ method: 'POST', path: 'replace', query: `token=${ TOKEN }` },
	{ method: 'POST', path: 'restore', query: '' },
	{ method: 'POST', path: 'discard', query: 'confirm=x' },
	{ method: 'GET', path: 'status', query: '' },
];

// The "Keep data" form (SPEC §15 item 4) posts here; a refusal must leave the option as it was.
function keepDataForm( nonce?: string ): Record< string, string > {
	return { action: KEEP_DATA, perfreplace_keep_data: '1', ...( nonce === undefined ? {} : { _wpnonce: nonce } ) };
}

async function postKeepData( context: APIRequestContext, form: Record< string, string > ): Promise< APIResponse > {
	return context.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0, failOnStatusCode: false } );
}

// A subscriber we create for the run; the administrator's session comes from the saved storage state.
const RUN = Date.now();
const SUBSCRIBER = { username: `perfreplace_sub_${ RUN }`, password: 'password', email: `perfreplace-sub-${ RUN }@example.invalid` };

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

function fileHash( body: Buffer ): string {
	return createHash( 'sha256' ).update( body ).digest( 'hex' );
}

// Logs a user in through the login form and returns a context that keeps their cookies.
async function loggedInContext( baseURL: string, login: { username: string; password: string } ): Promise< APIRequestContext > {
	const context = await request.newContext( { baseURL } );
	await context.post( '/wp-login.php', {
		form: { log: login.username, pwd: login.password, 'wp-submit': 'Log In', testcookie: '1' },
	} );
	return context;
}

// The user's own wp_rest nonce, from the probe (admin-ajax answers any logged-in user).
async function restNonce( context: APIRequestContext ): Promise< string > {
	const response = await context.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
	return ( ( await response.json() ) as Probe ).nonce;
}

function callUrl( attachmentId: number, endpoint: string ): string {
	return `/wp-json/performant-media-replace/v1/attachments/${ attachmentId }/${ endpoint }`;
}

async function send( context: APIRequestContext, method: string, url: string, headers: Record< string, string > ): Promise< APIResponse > {
	return context.fetch( url, { method, headers, failOnStatusCode: false } );
}

test.describe( 'Org pain suite: our entry points', () => {
	let attachmentId = 0;
	let subscriberId = 0;
	let sourceUrl = '';
	let adminContext: APIRequestContext;
	let subscriberContext: APIRequestContext;
	let anonymousContext: APIRequestContext;
	let hashBefore = '';
	let previousBefore = '';
	let keepBefore = '';

	test.beforeAll( async ( { requestUtils } ) => {
		const baseURL = process.env.WP_BASE_URL || 'http://localhost:8889';
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );

		adminContext = await request.newContext( { baseURL, storageState: process.env.STORAGE_STATE_PATH } );
		anonymousContext = await request.newContext( { baseURL } );

		const media = await requestUtils.uploadMedia( path.join( __dirname, '..', 'fixtures', 'sample.png' ) );
		attachmentId = media.id;
		sourceUrl = media.source_url;
		hashBefore = fileHash( await ( await adminContext.get( sourceUrl ) ).body() );
		previousBefore = wpCli( `post meta get ${ attachmentId } _perfreplace_previous` ).trim();
		keepBefore = wpCli( `option get ${ KEEP_DATA }` ).trim();

		const subscriber = await requestUtils.rest( { method: 'POST', path: '/wp/v2/users', data: { ...SUBSCRIBER, roles: [ 'subscriber' ] } } ) as { id: number };
		subscriberId = subscriber.id;
		subscriberContext = await loggedInContext( baseURL, SUBSCRIBER );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await adminContext?.dispose();
		await subscriberContext?.dispose();
		await anonymousContext?.dispose();
		await requestUtils.deleteMedia( attachmentId );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ subscriberId }`, params: { force: true, reassign: 1 } } );
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'off' );
	} );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	for ( const { method, path: endpoint, query } of REST_CALLS ) {
		test( `${ method } ${ endpoint } refuses anonymous, subscriber, and bad nonces`, async () => {
			const url = callUrl( attachmentId, endpoint ) + ( query ? `?${ query }` : '' );

			const anonymous = await send( anonymousContext, method, url, {} );
			expect( anonymous.status(), 'anonymous' ).toBe( 401 );

			const subscriberNonce = await restNonce( subscriberContext );
			const subscriber = await send( subscriberContext, method, url, { 'X-WP-Nonce': subscriberNonce } );
			expect( subscriber.status(), 'subscriber with their own nonce' ).toBe( 403 );

			const missing = await send( adminContext, method, url, {} );
			// Core treats a cookie request without a nonce as logged out: the permission check fails with 401.
			expect( missing.status(), 'administrator, no nonce (cookie auth)' ).toBe( 401 );
			expect( ( await missing.json() ).code ).toBe( 'rest_forbidden' );

			const wrong = await send( adminContext, method, url, { 'X-WP-Nonce': '0000000000' } );
			expect( wrong.status(), 'administrator, wrong nonce' ).toBe( 403 );
			expect( ( await wrong.json() ).code ).toBe( 'rest_cookie_invalid_nonce' );
		} );
	}

	test( 'admin-post perfreplace_keep_data refuses anonymous, subscriber, and bad nonces', async () => {
		// No nopriv handler: admin-post.php refuses a logged-out request before anything of ours runs.
		expect( ( await postKeepData( anonymousContext, keepDataForm() ) ).status(), 'anonymous' ).toBe( 403 );

		const subscriberNonce = ( ( await ( await subscriberContext.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ KEEP_DATA }` ) ).json() ) as Probe ).nonce;
		expect( ( await postKeepData( subscriberContext, keepDataForm( subscriberNonce ) ) ).status(), 'subscriber with their own nonce' ).toBe( 403 );

		expect( ( await postKeepData( adminContext, keepDataForm() ) ).status(), 'administrator, no nonce' ).toBe( 403 );
		expect( ( await postKeepData( adminContext, keepDataForm( '0000000000' ) ) ).status(), 'administrator, wrong nonce' ).toBe( 403 );

		expect( wpCli( `option get ${ KEEP_DATA }` ).trim(), KEEP_DATA ).toBe( keepBefore );
	} );

	test( 'the attachment is unchanged after every refusal', async () => {
		const hashAfter = fileHash( await ( await adminContext.get( sourceUrl ) ).body() );
		expect( hashAfter, 'file hash' ).toBe( hashBefore );
		expect( wpCli( `post meta get ${ attachmentId } _perfreplace_previous` ).trim(), '_perfreplace_previous' ).toBe( previousBefore );
	} );
} );
