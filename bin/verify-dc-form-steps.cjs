#!/usr/bin/env node
/**
 * A form in steps moves on when it is submitted, in the page runtime (src/Compiler/Motion_Runtime.php), in a browser.
 *
 *   node bin/verify-dc-form-steps.cjs [--from <Motion_Runtime.php>]
 *
 * A Claude Design lead form whose Continue is the form's submit button (`<form onSubmit>` with `e.preventDefault()` and a step
 * forward) sent the form and reloaded the page on its first step. The compiler now marks such a form (data-dxui-submit, the trigger's
 * classes, and data-dxui-submit-step / -clamp, bin/verify-dc-form-steps.php); this runs the runtime's script on a form marked so, the
 * markup as the compiler writes it, and submits it as a visitor does — a click on Continue, Enter in a field: the runtime stops the
 * browser's submit, the next step shows and the others hide, the words follow the step (Continue, then "Send my request" on the last
 * one, and Continue again after Back), Back goes back, the step stops at the last one, and a click elsewhere in the form moves nothing.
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
const probe = path.join( fs.mkdtempSync( path.join( os.tmpdir(), 'dxui-form-steps-' ) ), 'runtime.php' );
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

const words = ( map ) => JSON.stringify( map ).replace( /"/g, '&quot;' );
// The form as Dc_Renderer writes it (bin/verify-dc-form-steps.php checks the compiler's side).
const form = '<form id="steps" data-dxui-submit="dxui-toggle-step" data-dxui-submit-step="1" data-dxui-submit-clamp="1">'
	+ '<p><span id="label" class="sc-interp" data-dxui-text-step="' + words( { 2: 'Step 2 of 3', 3: 'Step 3 of 3', 4: 'Done', 1: 'Step 1 of 3' } ) + '">Step 1 of 3</span></p>'
	+ '<div id="pane1" class="dxui-on-step--1"><label for="name">Full name</label><input id="name" name="name"></div>'
	+ '<div id="pane2" class="dxui-on-step--2 hidden">Where should we call you?</div>'
	+ '<div id="pane3" class="dxui-on-step--3 hidden">Anything else?</div>'
	+ '<div id="done" class="dxui-on-step--4 hidden" role="status">Request received</div>'
	+ '<div><button id="back" class="dxui-on-step--2 dxui-on-step--3 hidden dxui-toggle-step" type="button" data-dxui-step="-1" data-dxui-clamp="1" data-dxui-init="1">Back</button>'
	+ '<button id="next" class="dxui-off-step--4" type="submit"><span id="next-words" class="sc-interp" data-dxui-text-step="' + words( { 2: 'Continue', 3: 'Send my request', 4: 'Continue', 1: 'Continue' } ) + '">Continue</span></button></div>'
	+ '<p id="note">By submitting you agree to be contacted.</p>'
	+ '</form>';
const html = '<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0;font:16px sans-serif}.hidden{display:none}</style></head><body>'
	+ '<div class="dx-ui"><section>' + form + '</section></div>'
	// After the runtime's listener (the form's root), whether it stopped the browser's submit; then stopped here, so the page stays.
	+ '<script>window.__submits=[];document.addEventListener("submit",function(e){window.__submits.push(e.defaultPrevented);e.preventDefault();});</script>'
	+ '<script>' + php.stdout + '</script></body></html>';

( async () => {
	let pass = 0, fail = 0;
	const expect = ( what, ok, detail ) => { if ( ok ) { pass++; console.log( '  ok    ' + what ); } else { fail++; console.log( '  FAIL  ' + what + ( detail !== undefined ? '  — ' + JSON.stringify( detail ) : '' ) ); } };
	const browser = await puppeteer.launch( { executablePath: CHROME, headless: 'shell', args: [ '--no-sandbox' ] } );
	try {
		const open = async () => {
			const page = await browser.newPage();
			await page.setViewport( { width: 1280, height: 800 } );
			await page.setContent( html, { waitUntil: 'load' } );
			return page;
		};
		// A click as a visitor makes it; on something not on screen (a step the old runtime never shows) nothing happens.
		const tap = async ( page, selector ) => {
			const el = await page.$( selector );
			if ( el && await el.boundingBox() ) {
				await el.click();
			}
		};
		const seen = ( page ) => page.evaluate( () => {
			const shown = ( id ) => { const el = document.getElementById( id ); return !! el && getComputedStyle( el ).display !== 'none'; };
			return {
				panes: [ 'pane1', 'pane2', 'pane3', 'done' ].filter( shown ),
				back: shown( 'back' ),
				next: shown( 'next' ),
				label: document.getElementById( 'label' ).textContent,
				words: document.getElementById( 'next-words' ).textContent,
				submits: window.__submits.slice(),
			};
		} );

		const page = await open();
		console.log( 'Continue, a submit button' );
		await tap( page, '#next' );
		let at = await seen( page );
		expect( 'the runtime stops the browser\'s submit (the page is not sent and reloaded)', at.submits.length === 1 && at.submits[ 0 ] === true, at.submits );
		expect( 'the second step shows, the first hides, and Back comes', at.panes.join() === 'pane2' && at.back && at.label === 'Step 2 of 3', at );
		await tap( page, '#next' );
		at = await seen( page );
		expect( 'then the third, and Continue says "Send my request"', at.panes.join() === 'pane3' && at.label === 'Step 3 of 3' && at.words === 'Send my request', at );
		console.log( 'Back' );
		await tap( page, '#back' );
		at = await seen( page );
		expect( 'goes back to the second step, and Continue says Continue again', at.panes.join() === 'pane2' && at.label === 'Step 2 of 3' && at.words === 'Continue', at );
		await tap( page, '#next' );
		await tap( page, '#next' );
		at = await seen( page );
		expect( 'the last submit shows the received step and takes Continue and Back away', at.panes.join() === 'done' && ! at.next && ! at.back && at.label === 'Done', at );
		await page.evaluate( () => document.getElementById( 'steps' ).requestSubmit() );
		at = await seen( page );
		expect( 'a submit past it stays on the last step (the step is clamped)', at.panes.join() === 'done', at );
		expect( 'and every submit was stopped', at.submits.length === 5 && at.submits.every( Boolean ), at.submits );

		console.log( 'Enter in a field, and clicks that are no submit' );
		const enter = await open();
		await tap( enter, '#note' );
		await tap( enter, '#name' );
		at = await seen( enter );
		expect( 'a click on the form\'s words or in a field moves nothing', at.panes.join() === 'pane1' && at.submits.length === 0, at );
		await enter.type( '#name', 'Ann' );
		await enter.keyboard.press( 'Enter' );
		at = await seen( enter );
		expect( 'Enter in a field submits it, and the form moves on as with Continue', at.panes.join() === 'pane2' && at.submits.length === 1 && at.submits[ 0 ] === true, at );
	} finally {
		await browser.close();
	}
	console.log( '\n' + pass + ' passed, ' + fail + ' failed' );
	process.exit( fail > 0 ? 1 : 0 );
} )().catch( ( e ) => {
	console.log( 'ERROR: ' + ( e && e.stack ? e.stack : e ) );
	process.exit( 2 );
} );
