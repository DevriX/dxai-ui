#!/usr/bin/env node
/**
 * The plugin's style sheets, made compact as they go into a page, mean to a browser what their files mean.
 *
 *   node bin/verify-css-minify.cjs
 *
 * WordPress writes the plugin's small sheets into a design's page (Inline_Styles); those of assets/css go in without their comments
 * and spaces (Inline_Styles::minify()): blank-canvas.css, on every design's page, from 4.7 KB to 1.5 KB. Each of them, and a set of
 * cases where a space or a comment means something, is read here by Chrome as written and as made compact, and the rules Chrome
 * reads must be the same as the CSS object model writes them (where it keeps the spaces as written, both sides are written alike).
 * Comparisons that must tell two sheets apart are run too.
 *
 * Needs PHP ($DXUI_PHP, else `php`) and Chrome ($DXUI_CHROME, else the usual places). Exit code 1 when a check fails.
 */
'use strict';

const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const { spawnSync } = require( 'child_process' );
const puppeteer = require( 'puppeteer-core' );

const ROOT = path.join( __dirname, '..' );
const PHP = process.env.DXUI_PHP || 'php';
const CHROME = process.env.DXUI_CHROME || [ 'C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe', '/usr/bin/google-chrome', '/usr/bin/chromium', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' ].find( ( p ) => fs.existsSync( p ) );

// Where a space, a comment or a quote means something.
const cases = {
	'a descendant of a pseudo-class': 'a :hover , b:hover { color : red ; }',
	'an escaped comma and space in a class name': '.a\\, .b { x: 1 }  .c\\ d { y: 2 }',
	'an escaped ; before a }': '.a\\; { x: 1; }',
	'calc() and its signs': 'p { width: calc( 100% - 2px ); margin: calc(1px + 2px) calc( -1 * var( --g ) ); }',
	'a comment between two values': 'p { margin: 1px/**/2px; }',
	'a comment in a string, and a } in one': '.x::before { content: "/* not a comment */  ;}" }  .y::after { content: \'a  b\' }',
	'a media query and combinators': '@media screen and (min-width: 600px) , print {\n  .a > .b + .c ~ .d { color: red }\n}',
	'a font shorthand and a quoted family': '.a { font: 12px / 1.5 "A  B" , sans-serif ; }',
	'@supports, :is() and :not()': '@supports ( display : grid ) and ( not ( display : inline-grid ) ) { :is( .a , .b ) :not( .c ) { display: grid } }',
	'custom properties': ':root { --a : 1px ; --b: var( --a ) ; } .a { margin: var(--a) var( --b , 2px ) }',
	'url() quoted and not': '.a { background: url( "a b.png" ) , url(c.png) no-repeat ; }',
	'!important and nesting': '.a { color: red !important ; & .b { color: blue } }',
	'keyframes': '@keyframes k { from { opacity : 0 } 50% { opacity: .5 } to { opacity: 1 } }',
};
const sheets = fs.readdirSync( path.join( ROOT, 'assets', 'css' ) ).filter( ( f ) => f.endsWith( '.css' ) ).sort();
const inputs = Object.assign( {}, ...sheets.map( ( f ) => ( { [ 'assets/css/' + f ]: fs.readFileSync( path.join( ROOT, 'assets', 'css', f ), 'utf8' ) } ) ), cases );

// Each made compact by the plugin's own code.
const work = fs.mkdtempSync( path.join( os.tmpdir(), 'dxui-minify-' ) );
const probe = path.join( work, 'minify.php' );
fs.writeFileSync( path.join( work, 'in.json' ), JSON.stringify( inputs ) );
fs.writeFileSync( probe, '<?php require ' + JSON.stringify( path.join( ROOT, 'src', 'Media', 'Inline_Styles.php' ) ) + '; $in = json_decode( file_get_contents( __DIR__ . "/in.json" ), true ); echo json_encode( array_map( array( \\DX_UI\\Media\\Inline_Styles::class, "minify" ), $in ) );' );
const php = spawnSync( PHP, process.env.DXUI_PHP_INI ? [ '-c', process.env.DXUI_PHP_INI, probe ] : [ probe ], { encoding: 'utf8' } );
fs.rmSync( work, { recursive: true, force: true } );
let made;
try {
	made = JSON.parse( php.stdout );
} catch ( e ) {
	console.log( 'SKIP: PHP could not make the sheets compact (' + ( php.stderr || php.error || php.stdout || '' ).toString().trim().slice( 0, 200 ) + ')' );
	process.exit( 77 );
}
if ( ! CHROME ) {
	console.log( 'SKIP: no Chrome found (set DXUI_CHROME)' );
	process.exit( 77 );
}

( async () => {
	let pass = 0, fail = 0;
	const expect = ( what, ok, detail ) => { if ( ok ) { pass++; console.log( '  ok    ' + what ); } else { fail++; console.log( '  FAIL  ' + what + ( detail !== undefined ? '  — ' + JSON.stringify( detail ).slice( 0, 600 ) : '' ) ); } };
	const browser = await puppeteer.launch( { executablePath: CHROME, headless: 'shell', args: [ '--no-sandbox' ] } );
	try {
		const page = await browser.newPage();
		// The rules a browser reads from a sheet, as the CSS object model writes them.
		const read = ( css ) => page.evaluate( ( text ) => {
			const sheet = new CSSStyleSheet();
			sheet.replaceSync( text );
			return Array.from( sheet.cssRules, ( r ) => r.cssText );
		}, css );
		// A value with var() in it, a custom property and an @supports condition are kept by the object model as written, spaces and
		// all, where they mean the same with fewer: both sides are written alike, one space for a run, none around a comma, after a ( or
		// before a ) or after a :. A space before a ( or a : is kept (`and (` is not `and(`, `a :hover` not `a:hover`), and so is every other.
		const alike = ( t ) => t.replace( /\s+/g, ' ' ).replace( /\s*,\s*/g, ',' ).replace( /:\s+/g, ':' ).replace( /\(\s+/g, '(' ).replace( /\s+\)/g, ')' ).trim();
		const same = async ( a, b ) => {
			const x = ( await read( a ) ).map( alike );
			const y = ( await read( b ) ).map( alike );
			return { ok: x.length > 0 && JSON.stringify( x ) === JSON.stringify( y ), x, y };
		};

		console.log( 'The comparison' );
		const apart = await same( 'p { margin: 1px/**/2px; }', 'p{margin:1px2px}' );
		expect( 'tells apart two sheets a browser reads differently (two values run together)', ! apart.ok && apart.x.length > 0, apart );
		const apart2 = await same( '.a .b { x: 1 }', '.a.b{x:1}' );
		expect( '…and a descendant selector from a compound one', ! apart2.ok, apart2 );
		const apart3 = await same( '@media screen and (min-width: 1px) { a { x: 1 } }', '@media screen and(min-width:1px){a{x:1}}' );
		expect( '…and `and (` from `and(`', ! apart3.ok, apart3 );
		const apart4 = await same( 'p { width: calc(1px + 2px) }', 'p{width:calc(1px +2px)}' );
		expect( '…and a sign of calc() without its space', ! apart4.ok, apart4 );
		const apart5 = await same( 'a :hover { x: 1 }', 'a:hover{x:1}' );
		expect( '…and `a :hover` from `a:hover`', ! apart5.ok, apart5 );

		console.log( '\nThe plugin\'s sheets (assets/css)' );
		let before = 0, after = 0;
		for ( const name of sheets.map( ( f ) => 'assets/css/' + f ) ) {
			const r = await same( inputs[ name ], made[ name ] );
			before += inputs[ name ].length;
			after += made[ name ].length;
			expect( name + ': the same ' + r.x.length + ' rules, ' + inputs[ name ].length + ' bytes made ' + made[ name ].length, r.ok && made[ name ].length < inputs[ name ].length && ! made[ name ].includes( '\n' ), r.ok ? undefined : { written: r.x.filter( ( t, i ) => t !== r.y[ i ] ).slice( 0, 2 ), compact: r.y.filter( ( t, i ) => t !== r.x[ i ] ).slice( 0, 2 ) } );
		}
		console.log( '  (' + sheets.length + ' sheets: ' + before + ' bytes, ' + after + ' made compact)' );

		console.log( '\nWhere a space, a comment or a quote means something' );
		for ( const name of Object.keys( cases ) ) {
			const r = await same( cases[ name ], made[ name ] );
			expect( name + ': ' + JSON.stringify( made[ name ] ), r.ok && made[ name ].length <= cases[ name ].length, r );
		}
		expect( 'the space of a descendant selector, before a : and of `and (` stays; none after a : or a (, nor before a )', made[ 'a descendant of a pseudo-class' ] === 'a :hover,b:hover{color :red}' && made[ 'a media query and combinators' ].startsWith( '@media screen and (min-width:600px),print{' ) && made[ 'calc() and its signs' ] === 'p{width:calc(100% - 2px);margin:calc(1px + 2px) calc(-1 * var(--g))}', [ made[ 'a descendant of a pseudo-class' ], made[ 'a media query and combinators' ], made[ 'calc() and its signs' ] ] );
		expect( 'an escaped character and a string are kept whole', made[ 'an escaped comma and space in a class name' ] === '.a\\, .b{x:1}.c\\ d{y:2}' && made[ 'an escaped ; before a }' ] === '.a\\;{x:1}' && made[ 'a comment in a string, and a } in one' ].includes( '"/* not a comment */  ;}"' ) && made[ 'a comment in a string, and a } in one' ].includes( "'a  b'" ), [ made[ 'an escaped comma and space in a class name' ], made[ 'an escaped ; before a }' ], made[ 'a comment in a string, and a } in one' ] ] );
		expect( 'a comment right between two values stays as an empty one', made[ 'a comment between two values' ] === 'p{margin:1px/**/2px}', made[ 'a comment between two values' ] );
	} finally {
		await browser.close();
	}
	console.log( '\n' + pass + ' passed, ' + fail + ' failed' );
	process.exit( fail > 0 ? 1 : 0 );
} )();
