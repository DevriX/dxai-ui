#!/usr/bin/env node
/**
 * The attributes that change with a state follow it, in the page runtime (src/Compiler/Motion_Runtime.php), in a browser.
 *
 *   node bin/verify-dc-attr-maps.cjs [--from <Motion_Runtime.php>]
 *
 * A Claude Design form in steps shows its progress in a role=progressbar whose aria-valuenow comes from the step, and its choices
 * are role=radio buttons whose aria-checked says which is picked. The compiler now writes such an attribute with a map of every
 * reading, `data-dxui-attr-<state>` (bin/verify-dc-attr-maps.php); this runs the runtime's script on markup written so and moves
 * the states as a visitor does: aria-valuenow follows the step, forward and back, the picked choice is the one checked, a label
 * follows a menu's state, an attribute a reading leaves out is taken away and put back, and a map that names an attribute the
 * compiler never maps (an event handler, a link) sets nothing: a map is not read by kses.
 * --from runs another copy of the runtime's source (the code before a change, to see the checks fail).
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
const probe = path.join( fs.mkdtempSync( path.join( os.tmpdir(), 'dxui-attr-maps-' ) ), 'runtime.php' );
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

const map = ( m ) => JSON.stringify( m ).replace( /"/g, '&quot;' );
// A choice carries its own look for when it is picked (dxui-cls-…), as the compiler writes it; the runtime learns the state from it.
const radio = ( id, value, label ) => '<button id="' + id + '" class="dxui-toggle-help--' + value + ' dxui-cls-help--' + value + '" type="button" role="radio" aria-checked="false"'
	+ ' data-dxui-on-help-' + value.toLowerCase() + '="is-picked" data-dxui-attr-help="'
	+ map( { 'aria-checked': { Waterdamage: value === 'Waterdamage' ? 'true' : 'false', Mold: value === 'Mold' ? 'true' : 'false', null: 'false' } } ) + '">' + label + '</button>';
// The markup as Dc_Renderer writes it (bin/verify-dc-attr-maps.php checks the compiler's side).
const markup = '<div role="progressbar" id="bar" aria-label="Form progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="23" data-dxui-attr-step="'
	+ map( { 'aria-valuenow': { 2: '57', 3: '90', 4: '100', 1: '23' } } ) + '"></div>'
	+ '<p><span id="label" class="sc-interp" data-dxui-text-step="' + map( { 2: 'Step 2 of 3', 3: 'Step 3 of 3', 4: 'Done', 1: 'Step 1 of 3' } ) + '">Step 1 of 3</span></p>'
	+ '<button id="back" class="dxui-toggle-step" type="button" data-dxui-step="-1" data-dxui-clamp="1" data-dxui-init="1">Back</button>'
	+ '<button id="next" class="dxui-toggle-step" type="button" data-dxui-step="1" data-dxui-clamp="1" data-dxui-init="1">Continue</button>'
	+ '<div class="dxui-on-step--1" id="pane1">Step one</div><div class="dxui-on-step--2 hidden">Step two</div><div class="dxui-on-step--3 hidden">Step three</div><div class="dxui-on-step--4 hidden">Done</div>'
	+ '<div role="radiogroup">' + radio( 'water', 'Waterdamage', 'Water damage' ) + radio( 'mold', 'Mold', 'Mold' ) + '</div>'
	+ '<button id="menu" class="dxui-toggle-open" type="button" aria-expanded="false" aria-label="Open menu" title="Open menu" data-dxui-attr-open="'
	+ map( { 'aria-label': { true: 'Close menu', false: 'Open menu' }, title: { true: 'Close menu', false: 'Open menu' } } ) + '">Menu</button>'
	+ '<div class="dxui-on-open hidden">The menu</div>'
	+ '<a id="where" href="#start" data-dxui-attr-open="' + map( { 'aria-hidden': { true: '', false: null } } ) + '">Where</a>'
	// A map that names what the compiler never maps: written by someone, not by the compiler.
	+ '<a id="bait" href="#safe" data-dxui-attr-open="' + map( { onclick: { true: 'window.__ran=1', false: '' }, href: { true: 'javascript:window.__ran=2', false: '#safe' }, style: { true: 'display:none', false: '' }, 'aria-describedby': { true: 'menu', false: null } } ) + '">Bait</a>';
const html = '<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0;font:16px sans-serif}.hidden{display:none}</style></head><body>'
	+ '<div class="dx-ui"><section>' + markup + '</section></div>'
	+ '<script>' + php.stdout + '</script></body></html>';

( async () => {
	let pass = 0, fail = 0;
	const expect = ( what, ok, detail ) => { if ( ok ) { pass++; console.log( '  ok    ' + what ); } else { fail++; console.log( '  FAIL  ' + what + ( detail !== undefined ? '  — ' + JSON.stringify( detail ) : '' ) ); } };
	const browser = await puppeteer.launch( { executablePath: CHROME, headless: 'shell', args: [ '--no-sandbox' ] } );
	try {
		const page = await browser.newPage();
		await page.setViewport( { width: 1280, height: 800 } );
		await page.setContent( html, { waitUntil: 'load' } );
		const tap = ( selector ) => page.click( selector );
		const seen = () => page.evaluate( () => {
			const a = ( id, name ) => document.getElementById( id ).getAttribute( name );
			return {
				now: a( 'bar', 'aria-valuenow' ),
				label: document.getElementById( 'label' ).textContent,
				water: a( 'water', 'aria-checked' ),
				mold: a( 'mold', 'aria-checked' ),
				menuLabel: a( 'menu', 'aria-label' ),
				menuTitle: a( 'menu', 'title' ),
				expanded: a( 'menu', 'aria-expanded' ),
				hidden: a( 'where', 'aria-hidden' ),
				bait: { onclick: a( 'bait', 'onclick' ), href: a( 'bait', 'href' ), style: a( 'bait', 'style' ), described: a( 'bait', 'aria-describedby' ) },
				ran: window.__ran || 0,
			};
		} );

		let at = await seen();
		console.log( 'On load' );
		expect( 'nothing moves: the bar at 23, no choice checked, "Open menu"', at.now === '23' && at.water === 'false' && at.mold === 'false' && at.menuLabel === 'Open menu' && at.hidden === null, at );

		console.log( 'A progress bar that follows the step' );
		await tap( '#next' );
		at = await seen();
		expect( 'Continue: aria-valuenow 57, with the words', at.now === '57' && at.label === 'Step 2 of 3', at );
		await tap( '#next' );
		await tap( '#next' );
		at = await seen();
		expect( 'to the last step: 100', at.now === '100' && at.label === 'Done', at );
		await tap( '#back' );
		at = await seen();
		expect( 'Back: 90', at.now === '90' && at.label === 'Step 3 of 3', at );

		console.log( 'Choices that say which one is picked' );
		await tap( '#mold' );
		at = await seen();
		expect( 'the picked one is checked, the other not', at.mold === 'true' && at.water === 'false', at );
		await tap( '#water' );
		at = await seen();
		expect( 'a value with a space in its words ("Water damage", Waterdamage in the machine) too', at.water === 'true' && at.mold === 'false', at );

		console.log( 'A menu button' );
		await tap( '#menu' );
		at = await seen();
		expect( 'open: its label and title say "Close menu", and its aria-expanded is still the runtime\'s', at.menuLabel === 'Close menu' && at.menuTitle === 'Close menu' && at.expanded === 'true', at );
		expect( 'an attribute a reading sets bare is set', at.hidden === '', at );
		expect( 'a map naming an event handler, a link or a style sets none of them; an aria attribute in it is set', at.bait.onclick === null && at.bait.href === '#safe' && at.bait.style === null && at.bait.described === 'menu' && at.ran === 0, at.bait );
		await tap( '#menu' );
		at = await seen();
		expect( 'closed: "Open menu" again, and the attribute a reading leaves out is taken away', at.menuLabel === 'Open menu' && at.expanded === 'false' && at.hidden === null && at.bait.described === null, at );
		await page.evaluate( () => document.getElementById( 'bait' ).click() );
		at = await seen();
		expect( 'and nothing the bait named ever ran', at.ran === 0, at );
	} finally {
		await browser.close();
	}
	console.log( '\n' + pass + ' passed, ' + fail + ' failed' );
	process.exit( fail > 0 ? 1 : 0 );
} )().catch( ( e ) => {
	console.log( 'ERROR: ' + ( e && e.stack ? e.stack : e ) );
	process.exit( 2 );
} );
