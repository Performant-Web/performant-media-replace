import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { perfHarness, perfSamples, wpCli } from './utils/debug-log';

// SPEC §10, "One replace": the time of the request where the product does its job, for a 6000×4000
// JPEG with WordPress's default sizes and big-image threshold. Measured server-side by the test-only
// mu-plugin (tests/e2e/fixtures/perf-mu-plugin.php) and attached as replace-time.txt on every run.
// Not asserted (factory DECISIONS row 109): the nightly run is where it is read. The 30-query half
// of the row is SwapperTest's.
const ROUTES = '/performant-media-replace/v1/attachments';

// A 6000×4000 JPEG (a gradient with some shapes, so it is not trivially small), as base64 on stdout.
// `shade` makes the two files differ.
const cache = new Map< number, Buffer >();
function makeJpeg( shade: number ): Buffer {
	const cached = cache.get( shade );
	if ( cached ) {
		return cached;
	}
	const code =
		'ini_set("memory_limit","1G");$w=6000;$h=4000;$im=imagecreatetruecolor($w,$h);' +
		`for($x=0;$x<$w;$x+=16){$c=imagecolorallocate($im,intval($x*255/$w),${ shade },intval(($x*7)%256));imagefilledrectangle($im,$x,0,$x+15,$h-1,$c);}` +
		'for($i=0;$i<40;$i++){$c=imagecolorallocate($im,($i*37)%256,($i*91)%256,($i*53)%256);imagefilledellipse($im,($i*997)%$w,($i*613)%$h,200+$i,150+$i,$c);}' +
		'ob_start();imagejpeg($im,null,80);echo base64_encode(ob_get_clean());';
	const made = Buffer.from( wpCli( `eval '${ code }'` ).trim(), 'base64' );
	cache.set( shade, made );
	return made;
}

type Metadata = { width?: number; height?: number; original_image?: string };

function metadata( id: number ): Metadata {
	return JSON.parse( wpCli( `eval 'echo wp_json_encode( wp_get_attachment_metadata( ${ id } ) );'` ) ) as Metadata;
}

test.describe( 'Replace time: one 6000×4000 JPEG', () => {
	test.describe.configure( { timeout: 600_000 } );

	const attachments: number[] = [];

	test.afterAll( async ( { requestUtils } ) => {
		perfHarness( 'off' );
		for ( const id of attachments ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/media/${ id }`, params: { force: true } } ).catch( () => undefined );
		}
	} );

	test( 'the replace request is measured', async ( { requestUtils }, testInfo ) => {
		const { nonce } = await requestUtils.setupRest();
		const request = requestUtils.request;
		const jpeg = ( name: string, shade: number ) => ( { name, mimeType: 'image/jpeg', buffer: makeJpeg( shade ) } );

		const upload = async ( name: string, shade: number ): Promise< number > => {
			const media = ( await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/media',
				multipart: { file: jpeg( name, shade ) },
			} ) ) as { id: number };
			attachments.push( media.id );
			return media.id;
		};

		const stage = async ( id: number, shade: number ): Promise< string > => {
			const response = await request.post( `/index.php?rest_route=${ ROUTES }/${ id }/stage`, {
				headers: { 'X-WP-Nonce': nonce },
				multipart: { file: jpeg( 'replacement.jpg', shade ) },
			} );
			expect( response.status(), 'the stage request' ).toBe( 201 );
			return ( ( await response.json() ) as { token: string } ).token;
		};

		const replace = ( id: number, token: string, headers: Record< string, string > ) =>
			request.post( `/index.php?rest_route=${ ROUTES }/${ id }/replace`, {
				headers: { 'X-WP-Nonce': nonce, ...headers },
				data: { token, clear_page_caches: true },
			} );

		// One unmeasured replace on another attachment warms the opcache and the autoloader.
		const warm = await upload( 'replace-time-warm.jpg', 40 );
		expect( ( await replace( warm, await stage( warm, 90 ), {} ) ).status(), 'the warm-up replace' ).toBe( 200 );

		const id = await upload( 'replace-time.jpg', 120 );
		const urlBefore = ( ( await requestUtils.rest( { path: `/wp/v2/media/${ id }` } ) ) as { source_url: string } ).source_url;
		const token = await stage( id, 200 );

		perfHarness( 'on' );
		const response = await replace( id, token, { 'X-Perfreplace-Perf': '1' } );
		const samples = Object.entries( perfSamples() ).filter( ( [ uri ] ) => uri.includes( `/${ id }/replace` ) );
		perfHarness( 'off' );

		expect( response.status(), 'the measured replace' ).toBe( 200 );
		const urlAfter = ( ( await requestUtils.rest( { path: `/wp/v2/media/${ id }` } ) ) as { source_url: string } ).source_url;
		expect( urlAfter, 'the address is unchanged' ).toBe( urlBefore );
		const meta = metadata( id );
		expect( meta.original_image, 'core kept the full-size original' ).toBeTruthy();
		expect( [ meta.width, meta.height ], 'the scaled size core made' ).toEqual( [ 2560, 1707 ] );

		expect( samples, 'one sample for the replace request' ).toHaveLength( 1 );
		const rows = samples[ 0 ][ 1 ];
		expect( rows ).toHaveLength( 1 );
		const { total_ms: ms, queries, memory } = rows[ 0 ];
		const line = `replace 6000x4000: ${ ms.toFixed( 1 ) } ms, ${ queries } queries, ${ Math.round( memory / 1048576 ) } MB`;
		await testInfo.attach( 'replace-time.txt', { body: line, contentType: 'text/plain' } );
		console.log( line );
	} );
} );
