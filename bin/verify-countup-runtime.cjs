#!/usr/bin/env node
/**
 * A counter counts to the number the design wrote, and says it as the design wrote it, in the page runtime
 * (src/Compiler/Motion_Runtime.php), in a browser.
 *
 *   node bin/verify-countup-runtime.cjs [--from <Motion_Runtime.php>]
 *
 * The runtime wrote `Math.round(n).toLocaleString() + suffix` on every frame, so a prefix the page showed ("$2M") was gone once
 * the count ran, a decimal ("4.9/5") ended as "5/5", and a separator the design named was the locale's. It now reads data-prefix,
 * data-decimals (else the digits data-countup has) and data-separator, which the compiler writes (bin/verify-countup.php). Counted
 * here on the markup as the compiler writes it, and on a dx-ui/countup block and an older `data-to` counter, which must count as
 * before. --from runs another copy of the runtime's source (the code before a change, to see the check fail).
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
const probe = path.join( fs.mkdtempSync( path.join( os.tmpdir(), 'dxui-countup-' ) ), 'runtime.php' );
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

// The counters as Jsx_Compiler::builtin_countup() and Html_To_Blocks::countup_html() write them.
const counters = {
	plain: '<span class="rv-num" data-countup="500" data-suffix="+">500+<span class="sr-only">500+</span></span>',
	decimal: '<span class="rv-num" data-countup="4.9" data-suffix="/5">4.9/5<span class="sr-only">4.9/5</span></span>',
	decimals: '<span class="rv-num" data-countup="5" data-suffix="" data-decimals="1">5.0<span class="sr-only">5.0</span></span>',
	prefix: '<span class="rv-num" data-countup="2" data-suffix="M" data-prefix="$">$2M<span class="sr-only">$2M</span></span>',
	separator: '<span class="rv-num" data-countup="12500" data-suffix="" data-separator=" ">12 500<span class="sr-only">12 500</span></span>',
	block: '<span data-countup="62" data-suffix="%" class="wp-block-dx-ui-countup rv-num">62%<span class="sr-only">62%</span></span>',
	legacy: '<span class="rv-num" data-to="1500" data-suffix="">0</span>',
	text: '<span class="rv-num">24/7</span>',
};
const html = '<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0;font:16px sans-serif}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}</style></head><body>'
	+ '<div style="height:3000px">Above the counters.</div><div class="dx-ui"><section>'
	+ Object.entries( counters ).map( ( [ id, span ] ) => '<p id="' + id + '">' + span + '</p>' ).join( '' )
	+ '</section></div>'
	// Every text the counters show, from before the runtime runs.
	+ '<script>window.__frames={};new MutationObserver(function(){document.querySelectorAll(".dx-ui p").forEach(function(p){var s=p.firstElementChild,t=s.firstChild&&s.firstChild.nodeType===3?s.firstChild.nodeValue:"",f=window.__frames[p.id]=window.__frames[p.id]||[];if(f[f.length-1]!==t){f.push(t);}});}).observe(document.body,{subtree:true,characterData:true,childList:true});</script>'
	+ '<script>' + php.stdout + '</script></body></html>';

( async () => {
	let pass = 0, fail = 0;
	const expect = ( what, ok, detail ) => { if ( ok ) { pass++; console.log( '  ok    ' + what ); } else { fail++; console.log( '  FAIL  ' + what + ( detail !== undefined ? '  — ' + JSON.stringify( detail ) : '' ) ); } };
	const browser = await puppeteer.launch( { executablePath: CHROME, headless: 'shell', args: [ '--no-sandbox', '--lang=en-US' ] } );
	try {
		const page = await browser.newPage();
		await page.setViewport( { width: 1280, height: 800 } );
		await page.setContent( html, { waitUntil: 'load' } );
		await page.evaluate( () => document.querySelector( '.dx-ui' ).scrollIntoView() );
		await new Promise( ( r ) => setTimeout( r, 1800 ) );
		const at = await page.evaluate( () => {
			const out = {};
			document.querySelectorAll( '.dx-ui p' ).forEach( ( p ) => {
				const s = p.firstElementChild;
				const sr = s.querySelector( '.sr-only' );
				out[ p.id ] = { end: s.firstChild && s.firstChild.nodeType === 3 ? s.firstChild.nodeValue : '', sr: sr ? sr.textContent : null, frames: window.__frames[ p.id ] || [] };
			} );
			return out;
		} );
		// Every frame of a count, read as the pattern it must keep: what the design put around it, and its digits.
		const every = ( id, re ) => at[ id ].frames.length > 3 && at[ id ].frames.every( ( t ) => re.test( t ) );

		console.log( 'As the compiler writes them' );
		expect( 'end={500} suffix="+" counts up and ends at 500+', at.plain.frames.length > 3 && at.plain.end === '500+' && every( 'plain', /^\d[\d,]*\+$/ ), at.plain );
		expect( '4.9/5 ends at 4.9/5, one digit on every frame', at.decimal.end === '4.9/5' && every( 'decimal', /^\d\.\d\/5$/ ), at.decimal );
		expect( 'decimals={1} ends at 5.0, one digit on every frame', at.decimals.end === '5.0' && every( 'decimals', /^\d\.\d$/ ), at.decimals );
		expect( 'prefix="$" keeps its $ on every frame and ends at $2M', at.prefix.end === '$2M' && every( 'prefix', /^\$\dM$/ ), at.prefix );
		expect( 'separator=" " groups with it and ends at 12 500', at.separator.end === '12 500' && every( 'separator', /^\d{1,3}( \d{3})*$/ ), at.separator );
		expect( 'the screen-reader copies stay the final value', at.plain.sr === '500+' && at.prefix.sr === '$2M' && at.decimal.sr === '4.9/5', [ at.plain.sr, at.prefix.sr, at.decimal.sr ] );
		expect( 'a count with nothing to count stays as written', at.text.end === '24/7' && at.text.frames.every( ( t ) => t === '24/7' ), at.text );

		console.log( '\nAs before' );
		expect( 'a dx-ui/countup block ends at 62%', at.block.end === '62%' && at.block.sr === '62%' && every( 'block', /^\d+%$/ ), at.block );
		expect( 'an older data-to counter ends at 1,500 (the locale groups it)', at.legacy.end === '1,500', at.legacy );
	} finally {
		await browser.close();
	}
	console.log( '\n' + pass + ' passed, ' + fail + ' failed' );
	process.exit( fail > 0 ? 1 : 0 );
} )().catch( ( e ) => {
	console.log( 'ERROR: ' + ( e && e.stack ? e.stack : e ) );
	process.exit( 2 );
} );
