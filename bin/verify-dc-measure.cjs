#!/usr/bin/env node
/**
 * What follows a size the page measures follows it, in the page runtime (src/Compiler/Motion_Runtime.php), in a browser.
 *
 *   node bin/verify-dc-measure.cjs [--from <Motion_Runtime.php>]
 *
 * A Claude Design page with a fixed header puts a box under it as high as the header, which it measures (a ResizeObserver
 * that sets `hh` to the header's offsetHeight). The compiler draws the box as the design first renders it (130px) and marks
 * what the page measures and what follows it (bin/verify-dc-measure.php): `data-dxui-measured="hh:offsetHeight"` on the
 * header, `data-dxui-measure="height:hh:1:0"` on the box. This runs the runtime's script on markup marked so, as the compiler
 * writes it, the box's first height an important class as an import leaves it, and checks that:
 *
 *   - the box is as high as the header at every width, and again when the header grows (a menu opening in it);
 *   - a scroll margin of hh + 16 follows it too;
 *   - a header drawn outside the design's scope (a template part) is found, and of its copies the one shown at that width;
 *   - a size the design rounds up is rounded up;
 *   - a box whose size is measured of nothing keeps the height it was drawn with.
 *
 * --from runs another copy of the runtime's source (the code before a change, to see the check fail).
 *
 * Needs PHP ($DXUI_PHP, else `php`) and Chrome ($DXUI_CHROME, else the usual places). Exit code 1 when a check fails.
 */
'use strict';

const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const { spawnSync } = require( 'child_process' );
const puppeteer = require( 'puppeteer-core' );

const args = process.argv.slice( 2 );
const from = args.includes( '--from' ) ? path.resolve( args[ args.indexOf( '--from' ) + 1 ] ) : path.join( __dirname, '..', 'src', 'Compiler', 'Motion_Runtime.php' );
const PHP = process.env.DXUI_PHP || 'php';
const CHROME = process.env.DXUI_CHROME || [ 'C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe', '/usr/bin/google-chrome', '/usr/bin/chromium', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' ].find( ( p ) => fs.existsSync( p ) );

// The runtime's script, as the plugin prints it.
const probe = path.join( fs.mkdtempSync( path.join( os.tmpdir(), 'dxui-measure-' ) ), 'runtime.php' );
fs.writeFileSync( probe, '<?php require ' + JSON.stringify( from ) + '; echo \\DX_UI\\Compiler\\Motion_Runtime::javascript();' );
const php = spawnSync( PHP, process.env.DXUI_PHP_INI ? [ '-c', process.env.DXUI_PHP_INI, probe ] : [ probe ], { encoding: 'utf8' } );
fs.rmSync( path.dirname( probe ), { recursive: true, force: true } );
if ( php.status !== 0 || ! php.stdout.includes( 'dx-ui' ) ) {
	console.log( 'SKIP: PHP could not print the runtime (' + ( php.stderr || php.error || '' ).toString().trim().slice( 0, 200 ) + ')' );
	process.exit( 77 );
}
if ( ! CHROME ) {
	console.log( 'SKIP: no Chrome found (set DXUI_CHROME)' );
	process.exit( 77 );
}

// A header that is 72px high on a computer and 160px on a phone (its links wrap), taller with its menu open.
const css = 'body{margin:0;font:16px sans-serif}.hidden{display:none}'
	+ '.h-130px{height:130px !important}.mt-146{scroll-margin-top:146px !important}'
	+ 'header{position:fixed;top:0;left:0;right:0;background:#111;color:#fff}'
	+ '.bar{height:72px}.drawer{height:90px}'
	+ '@media (max-width:760px){.bar{height:160px}.wide{display:none !important}}@media (min-width:761px){.narrow{display:none !important}}';
const header = ( attrs ) => '<header ' + attrs + '><div class="bar">Logo</div><div class="drawer hidden" id="drawer">Links</div></header>';
const pages = {
	// The header in the design's scope, as a converted page draws it.
	inside: '<div class="dx-ui">' + header( 'data-dxui-measured="hh:offsetHeight"' )
		+ '<div id="spacer" aria-hidden="true" class="h-130px" data-dxui-measure="height:hh:1:0"></div>'
		+ '<section id="anchor" class="mt-146" data-dxui-measure="scroll-margin-top:hh:1:16">Anchored</section><p style="height:1500px">Page</p></div>',
	// The header a template part of the theme draws, outside the page's scope, a copy for each side of the breakpoint.
	outside: '<div class="wp-site-blocks"><div class="dx-ui">'
		+ '<header class="wide" data-dxui-measured="hh:offsetHeight"><div style="height:88px">Wide</div></header>'
		+ '<header class="narrow" data-dxui-measured="hh:offsetHeight"><div style="height:57px">Narrow</div></header></div>'
		+ '<div class="dx-ui"><div id="spacer" aria-hidden="true" class="h-130px" data-dxui-measure="height:hh:1:0"></div><p style="height:1500px">Page</p></div></div>',
	// A header 100.4px high, which the design rounds up.
	ceil: '<div class="dx-ui"><header data-dxui-measured="hh:rectHeight:ceil"><div style="height:100.4px">Logo</div></header>'
		+ '<div id="spacer" aria-hidden="true" class="h-130px" data-dxui-measure="height:hh:1:0"></div></div>',
	// A box that follows a size measured of nothing on the page.
	none: '<div class="dx-ui"><div id="spacer" aria-hidden="true" class="h-130px" data-dxui-measure="height:hh:1:0"></div></div>',
};
const html = ( body ) => '<!doctype html><html><head><meta charset="utf-8"><style>' + css + '</style></head><body>' + body
	+ '<script>' + php.stdout + '</script></body></html>';

( async () => {
	let pass = 0, fail = 0;
	const expect = ( what, ok, detail ) => { if ( ok ) { pass++; console.log( '  ok    ' + what ); } else { fail++; console.log( '  FAIL  ' + what + ( detail !== undefined ? '  — ' + JSON.stringify( detail ) : '' ) ); } };
	const settle = () => new Promise( ( r ) => setTimeout( r, 150 ) );
	const browser = await puppeteer.launch( { executablePath: CHROME, headless: 'shell', args: [ '--no-sandbox' ] } );
	try {
		const open = async ( name, width ) => {
			const page = await browser.newPage();
			await page.setViewport( { width, height: 800 } );
			await page.setContent( html( pages[ name ] ), { waitUntil: 'load' } );
			await settle();
			return page;
		};
		const sizes = ( page ) => page.evaluate( () => {
			const h = [ ...document.querySelectorAll( 'header' ) ].find( ( el ) => el.getClientRects().length > 0 );
			const anchor = document.getElementById( 'anchor' );
			return {
				header: h ? h.getBoundingClientRect().height : null,
				spacer: document.getElementById( 'spacer' ).getBoundingClientRect().height,
				margin: anchor ? getComputedStyle( anchor ).scrollMarginTop : null,
			};
		} );

		console.log( 'The header in the page' );
		const page = await open( 'inside', 1280 );
		let at = await sizes( page );
		expect( 'on a computer the box under the header is as high as the header (72px), not the 130px it was drawn with', at.header === 72 && at.spacer === 72, at );
		expect( 'and the scroll margin is the header and 16px', at.margin === '88px', at );
		await page.evaluate( () => document.getElementById( 'drawer' ).classList.remove( 'hidden' ) );
		await settle();
		at = await sizes( page );
		expect( 'the header grows with its menu open, and the box with it', at.header === 162 && at.spacer === 162 && at.margin === '178px', at );
		await page.evaluate( () => document.getElementById( 'drawer' ).classList.add( 'hidden' ) );
		await page.setViewport( { width: 390, height: 800 } );
		await settle();
		at = await sizes( page );
		expect( 'made a phone\'s width, the header is 160px and the box follows it', at.header === 160 && at.spacer === 160 && at.margin === '176px', at );
		const phone = await open( 'inside', 390 );
		at = await sizes( phone );
		expect( 'opened on a phone, the same', at.header === 160 && at.spacer === 160, at );

		console.log( 'A header outside the page\'s scope, a copy for each width' );
		const wide = await sizes( await open( 'outside', 1280 ) );
		expect( 'on a computer, the wide copy\'s height', wide.header === 88 && wide.spacer === 88, wide );
		const narrow = await sizes( await open( 'outside', 390 ) );
		expect( 'on a phone, the narrow copy\'s', narrow.header === 57 && narrow.spacer === 57, narrow );

		console.log( 'Rounded, and measured of nothing' );
		const ceil = await sizes( await open( 'ceil', 1280 ) );
		expect( 'a height of 100.4px the design rounds up is 101px', Math.abs( ceil.header - 100.4 ) < 0.01 && ceil.spacer === 101, ceil );
		const none = await sizes( await open( 'none', 1280 ) );
		expect( 'a box whose size is measured of nothing keeps the height it was drawn with', none.spacer === 130, none );
	} finally {
		await browser.close();
	}
	console.log( '\n' + pass + ' passed, ' + fail + ' failed' );
	process.exit( fail > 0 ? 1 : 0 );
} )().catch( ( e ) => {
	console.log( 'ERROR: ' + ( e && e.stack ? e.stack : e ) );
	process.exit( 2 );
} );
