#!/usr/bin/env node
/**
 * A design's rules for its root's children reach them where the page is drawn, in a browser.
 *
 *   node bin/verify-root-children.cjs [--from <plugin folder>]
 *
 * The design's root class sits on the page's scope element (Compiler\Css_Scoper), but the DX templates draw the page's content in a
 * <main> inside it, after the header (Chrome\Template_Chrome::main_open()), and the block editor in its root container. A rule such as
 * `.rv-root > section { position: relative; display: block }`, which DevriX's Lovable designs write, then reached the <main> and no
 * section: an absolute element in a section was placed against the page, so a phone's page grew wider than the screen, and a
 * section's own `display:flex` won over the root's `display:block`. This scopes a small design sheet with the plugin's own code and
 * checks that the page as the template draws it, and as the editor draws it, gets what the design's own structure gets:
 *
 *   - every section is relative and a block, the hero's content where the design has it, and the page no wider than the screen;
 *   - a rule for the root's next sections (`> section + section`) reaches them too;
 *   - a rule that picks a child by its place (`> :first-child`, `> section ~ :last-child`) reaches no section in the <main>, where the
 *     first and last children are not the root's.
 *
 * --from runs another copy of the plugin's src (the code before a change, to see the checks fail).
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
const root = args.includes( '--from' ) ? path.resolve( args[ args.indexOf( '--from' ) + 1 ] ) : path.join( __dirname, '..' );
const PHP = process.env.DXUI_PHP || 'php';
const CHROME = process.env.DXUI_CHROME || [ 'C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe', '/usr/bin/google-chrome', '/usr/bin/chromium', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' ].find( ( p ) => fs.existsSync( p ) );

// The design's own sheet: its root clips the page sideways, its sections are relative blocks, its hero a flex box by its own class.
const sheet = '.rv-root{overflow-x:hidden}'
	+ '.rv-root > section{display:block;position:relative;margin:0}'
	+ '.rv-root > section + section{border-top:2px solid rgb(0, 128, 0)}'
	+ '.rv-root > :first-child{outline:3px solid rgb(255, 0, 0)}'
	+ '.rv-root > section ~ :last-child{color:rgb(255, 0, 0)}'
	+ '.rv-hero{display:block;padding:8px 0 0}'
	+ '.rv-hero-center{display:flex;align-items:center;min-height:300px}'
	+ '.rv-far{position:absolute;left:600px;top:0;width:10px;height:10px}';

// The sheet as the plugin scopes it, and the <main> the template opens, from the plugin's own code.
const probe = path.join( fs.mkdtempSync( path.join( os.tmpdir(), 'dxui-root-children-' ) ), 'probe.php' );
fs.writeFileSync( probe, '<?php require ' + JSON.stringify( path.join( root, 'src', 'Compiler', 'Css_Scoper.php' ) ) + '; require '
	+ JSON.stringify( path.join( root, 'src', 'Chrome', 'Template_Chrome.php' ) ) + ';'
	+ ' echo json_encode( array( "css" => \\DX_UI\\Compiler\\Css_Scoper::apply( ".dx-ui.dx-ui--7", ' + JSON.stringify( sheet ) + ' ),'
	+ ' "main" => \\DX_UI\\Chrome\\Template_Chrome::main_open( "<p>Body</p>" ), "main_taken" => \\DX_UI\\Chrome\\Template_Chrome::main_open( "<section id=\\"main\\">Hero</section>" ) ) );' );
const php = spawnSync( PHP, process.env.DXUI_PHP_INI ? [ '-c', process.env.DXUI_PHP_INI, probe ] : [ probe ], { encoding: 'utf8' } );
fs.rmSync( path.dirname( probe ), { recursive: true, force: true } );
let out = null;
try {
	out = JSON.parse( php.stdout );
} catch ( e ) {
	out = null;
}
if ( php.status !== 0 || ! out || ! String( out.css ).includes( 'dx-ui--7' ) ) {
	console.log( 'SKIP: PHP could not scope the sheet (' + ( php.stderr || php.error || php.stdout || '' ).toString().trim().slice( 0, 200 ) + ')' );
	process.exit( 77 );
}
if ( ! CHROME ) {
	console.log( 'SKIP: no Chrome found (set DXUI_CHROME)' );
	process.exit( 77 );
}

const sections = '<section id="hero" class="rv-hero rv-hero-center"><div id="hero-in">Hero</div></section>'
	+ '<section id="leak" class="rv-leak"><span class="rv-far"></span>Leak</section>'
	+ '<section id="faq">FAQ</section>';
const scope = 'dx-ui dx-ui--7 rv-root';
const pages = {
	// The design as it was written: the sections are the root's children.
	design: '<body><div class="' + scope + '"><header>Header</header>' + sections + '<footer>Footer</footer></div></body>',
	// The page as the template draws it: the header, then the content in its <main>, then the footer.
	template: '<body><div class="' + scope + '"><header>Header</header>' + out.main + sections + '</main><footer>Footer</footer></div></body>',
	// The page in the block editor: the canvas body carries the scope classes, the blocks are in its root container.
	editor: '<body class="' + scope + ' editor-styles-wrapper"><div class="is-root-container">' + sections + '</div></body>',
};
const html = ( body ) => '<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0;font:16px sans-serif}' + out.css + '</style></head>' + body + '</html>';

( async () => {
	let pass = 0, fail = 0;
	const expect = ( what, ok, detail ) => { if ( ok ) { pass++; console.log( '  ok    ' + what ); } else { fail++; console.log( '  FAIL  ' + what + ( detail !== undefined ? '  — ' + JSON.stringify( detail ) : '' ) ); } };
	expect( 'the template\'s <main> is marked as the content (dxui-main), with the id a skip link goes to and without it when the page has one', /^<main\b[^>]*\bclass="dxui-main"/.test( out.main ) && /\bid="main"/.test( out.main ) && /^<main class="dxui-main">$/.test( out.main_taken ), [ out.main, out.main_taken ] );

	const browser = await puppeteer.launch( { executablePath: CHROME, headless: 'shell', args: [ '--no-sandbox' ] } );
	try {
		const read = async ( name ) => {
			const page = await browser.newPage();
			await page.setViewport( { width: 390, height: 800 } );
			await page.setContent( html( pages[ name ] ), { waitUntil: 'load' } );
			const got = await page.evaluate( () => {
				const s = ( id ) => getComputedStyle( document.getElementById( id ) );
				const hero = document.getElementById( 'hero' );
				return {
					position: [ 'hero', 'leak', 'faq' ].map( ( id ) => s( id ).position ),
					heroDisplay: s( 'hero' ).display,
					heroIn: Math.round( document.getElementById( 'hero-in' ).getBoundingClientRect().top - hero.getBoundingClientRect().top ),
					next: [ 'leak', 'faq' ].map( ( id ) => s( id ).borderTopColor + ' ' + s( id ).borderTopWidth ),
					heroOutline: s( 'hero' ).outlineStyle,
					lastColor: s( 'faq' ).color,
					wide: document.documentElement.scrollWidth,
					farIn: ( document.querySelector( '.rv-far' ).offsetParent || {} ).id || '',
				};
			} );
			await page.close();
			return got;
		};
		const design = await read( 'design' );
		expect( 'the design itself: its sections relative blocks, the hero\'s content at its top, the page as wide as the screen', design.position.every( ( p ) => p === 'relative' ) && design.heroDisplay === 'block' && design.heroIn === 8 && design.wide === 390 && design.farIn === 'leak', design );

		for ( const [ name, label ] of [ [ 'template', 'drawn by the template, in its <main>' ], [ 'editor', 'in the block editor' ] ] ) {
			console.log( 'The page ' + label );
			const got = await read( name );
			expect( 'every section is relative, as in the design', got.position.every( ( p ) => p === 'relative' ), got.position );
			expect( '…so the hero is a block and its content where the design has it', got.heroDisplay === 'block' && got.heroIn === design.heroIn, [ got.heroDisplay, got.heroIn ] );
			expect( '…and an absolute element in a section is placed against its section, not the page', got.farIn === 'leak', got.farIn );
			if ( name === 'template' ) {
				// (In the editor the canvas body is the root, and a body's overflow is the window's: it clips, and the width is not the page's.)
				expect( '…so the page is as wide as the screen', got.wide === 390, got.wide );
			}
			expect( 'a rule for the root\'s next sections reaches them', JSON.stringify( got.next ) === JSON.stringify( design.next ), got.next );
			if ( name === 'template' ) {
				expect( 'a rule that picks the root\'s first child reaches no section in the <main>', got.heroOutline === 'none', got.heroOutline );
				expect( '…nor one that picks its last, further along a run of siblings', got.lastColor === design.lastColor, [ got.lastColor, design.lastColor ] );
			}
		}
	} finally {
		await browser.close();
	}
	console.log( '\n' + pass + ' passed, ' + fail + ' failed' );
	process.exit( fail > 0 ? 1 : 0 );
} )().catch( ( e ) => {
	console.log( 'ERROR: ' + ( e && e.stack ? e.stack : e ) );
	process.exit( 1 );
} );
