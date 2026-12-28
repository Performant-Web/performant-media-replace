import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './debug-log';

// The known state for tests/e2e/accuracy.spec.ts, and the readers of its sources of truth. Images are
// made at test time (none committed).
const ROUTES = '/performant-media-replace/v1/attachments';
const PLUGIN_DIR = 'wp-content/plugins/performant-media-replace/tests/e2e/fixtures';

/** A JPEG of the given size: a gradient with some shapes, so it is not trivially small. `shade` makes files differ. */
export function makeJpeg( width: number, height: number, shade: number ): Buffer {
	const code =
		`$w=${ width };$h=${ height };$im=imagecreatetruecolor($w,$h);` +
		`for($x=0;$x<$w;$x+=4){$c=imagecolorallocate($im,intval($x*255/$w),${ shade },intval(($x*7)%256));imagefilledrectangle($im,$x,0,$x+3,$h-1,$c);}` +
		'for($i=0;$i<40;$i++){$c=imagecolorallocate($im,($i*37)%256,($i*91)%256,($i*53)%256);imagefilledellipse($im,($i*97)%$w,($i*61)%$h,60+$i,40+$i,$c);}' +
		'ob_start();imagejpeg($im,null,80);echo base64_encode(ob_get_clean());';
	return Buffer.from( wpCli( `eval '${ code }'` ).trim(), 'base64' );
}

export type Source = {
	name: string;
	width: number;
	height: number;
	bytes: number;
	size: string;
	previous: { name: string; bytes: number; size: string } | null;
	totals: { count: number; bytes: number; size: string };
	caches: string[];
	wp: string;
	php: string;
	editor: string;
	threshold: number | false;
};

/** Everything the screen claims, read from the functions that own it (the issue's table). */
export function readSource( id: number ): Source {
	const code =
		`$id=${ id };$p=get_attached_file($id);$m=wp_get_attachment_metadata($id);$r=\\Performant\\MediaReplace\\Versions\\Store::get($id);` +
		'$t=\\Performant\\MediaReplace\\Versions\\Store::totals();' +
		'echo wp_json_encode(array("name"=>basename($p),"width"=>(int)$m["width"],"height"=>(int)$m["height"],"bytes"=>filesize($p),"size"=>size_format(filesize($p)),' +
		'"previous"=>$r?array("name"=>wp_basename($r["attached_file"]),"bytes"=>(int)$r["bytes"],"size"=>size_format((int)$r["bytes"])):null,' +
		'"totals"=>array("count"=>$t["count"],"bytes"=>$t["bytes"],"size"=>size_format($t["bytes"])),' +
		'"caches"=>array_column(\\Performant\\MediaReplace\\Cache\\Notifier::caches(),"name"),' +
		'"wp"=>get_bloginfo("version"),"php"=>PHP_VERSION,"editor"=>(string)_wp_image_editor_choose(),' +
		'"threshold"=>apply_filters("big_image_size_threshold",2560,array(0,0),"",0)));';
	return JSON.parse( wpCli( `eval '${ code }'` ) ) as Source;
}

/** Write a `.webp` next to the attachment's file, as an image optimiser would; returns its name. */
export function writeWebpCopy( id: number ): string {
	const code = `$p=get_attached_file(${ id })."."."webp";file_put_contents($p,"RIFFxxxxWEBP");echo basename($p);`;
	return wpCli( `eval '${ code }'` ).trim();
}

/** The test-only page cache (fixtures/fake-page-cache.php), on or off. */
export function fakePageCache( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? `mkdir -p wp-content/mu-plugins && cp ${ PLUGIN_DIR }/fake-page-cache.php wp-content/mu-plugins/perfreplace-fake-page-cache.php`
			: 'rm -f wp-content/mu-plugins/perfreplace-fake-page-cache.php'
	);
}

/** A 1200×800 JPEG attachment, replaced once through the API so it has one previous file. */
export async function buildKnownState( requestUtils: RequestUtils ): Promise< number > {
	const { nonce } = await requestUtils.setupRest();
	const jpeg = ( name: string, shade: number ) => ( { name, mimeType: 'image/jpeg', buffer: makeJpeg( 1200, 800, shade ) } );
	const media = ( await requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/media',
		multipart: { file: jpeg( 'accuracy.jpg', 60 ) },
	} ) ) as { id: number };
	const headers = { 'X-WP-Nonce': nonce };
	const staged = await requestUtils.request.post( `/index.php?rest_route=${ ROUTES }/${ media.id }/stage`, {
		headers,
		multipart: { file: jpeg( 'first-replacement.jpg', 180 ) },
	} );
	const { token } = ( await staged.json() ) as { token: string };
	const done = await requestUtils.request.post( `/index.php?rest_route=${ ROUTES }/${ media.id }/replace`, {
		headers,
		data: { token },
	} );
	if ( done.status() !== 200 ) {
		throw new Error( `The first replace returned ${ done.status() }` );
	}
	return media.id;
}
