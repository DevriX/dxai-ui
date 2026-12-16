// The admin screens for a keyboard and a screen reader (assets/src/admin/a11y.js and the screens that use it).
//
//   node bin/verify-admin-a11y.mjs
//
// The file pickers of Convert and Transfer › Import were hidden with display:none, so only a mouse could open them; the API key
// fields had an empty label, so a screen reader named five password fields alike; a design's tabs were links that claimed to
// be ARIA tabs (role=tab) without what tabs do; and when another screen opened in the Designs screen the focus was left on
// what had gone and the browser's title stayed "Designs".
// The rules run as they are; the screens are read as text. No browser, no WordPress. Exit code 1 when a check fails.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const read = ( rel ) => ( fs.existsSync( path.join( root, rel ) ) ? fs.readFileSync( path.join( root, rel ), 'utf8' ) : '' );

let fail = 0;
let pass = 0;
const ok = ( what, cond, detail = '' ) => {
	if ( cond ) {
		pass++;
		console.log( '  ok    ' + what );
	} else {
		fail++;
		console.log( '  FAIL  ' + what + ( detail ? '  — ' + detail : '' ) );
	}
};

// Every file of the admin app, by extension.
const files = ( dir, ext ) => {
	const out = [];
	const walk = ( d ) => {
		for ( const e of fs.readdirSync( path.join( root, d ), { withFileTypes: true } ) ) {
			const rel = path.join( d, e.name );
			if ( e.isDirectory() ) {
				walk( rel );
			} else if ( e.name.endsWith( ext ) ) {
				out.push( rel );
			}
		}
	};
	walk( dir );
	return out;
};
// The rules of a sheet: selector and body, comments left out.
const rules = ( css ) => {
	const out = [];
	const re = /([^{}]+)\{([^{}]*)\}/g;
	let m;
	const bare = css.replace( /\/\*[\s\S]*?\*\//g, '' );
	while ( ( m = re.exec( bare ) ) ) {
		out.push( { sel: m[ 1 ].trim(), body: m[ 2 ] } );
	}
	return out;
};

let a11y = null;
try {
	a11y = await import( '../assets/src/admin/a11y.js' );
} catch ( e ) {
	a11y = null;
}

console.log( 'Another screen opened takes the focus to its title' );
{
	const list = { name: 'list', id: 0, tab: '' };
	const design = ( id, tab = 'overview' ) => ( { name: 'design', id, tab } );
	ok( 'the rules are there (assets/src/admin/a11y.js)', a11y !== null && typeof a11y.screenWatch === 'function' );
	if ( a11y ) {
		const w = a11y.screenWatch( design( 5 ) );
		ok( 'the screen the page opened on moves nothing', w.take() === false );
		w.seen( design( 5, 'look' ) );
		w.seen( design( 5, 'pages' ) );
		ok( 'another tab of the same design is the same screen: the focus stays on the tab pressed', w.take() === false );
		w.seen( list );
		ok( 'back to the list, the focus goes to its title', w.take() === true );
		ok( '…once', w.take() === false );
		w.seen( design( 5 ) );
		ok( 'a design opened from the list', w.take() === true );
		w.seen( design( 7, 'speed' ) );
		ok( 'another design opened from this one', w.take() === true );
		w.seen( design( 7, 'speed' ) );
		ok( 'the same address again moves nothing', w.take() === false );
		w.seen( list );
		w.seen( design( 7 ) );
		ok( 'two changes before a screen is drawn take the focus once', w.take() === true && w.take() === false );
	}
}

console.log( '\nThe browser\'s title names the screen' );
if ( a11y ) {
	ok( 'tab, design, then what WordPress named the screen', a11y.pageTitle( [ 'Look', 'Acme' ], 'Designs ‹ Site — WordPress' ) === 'Look ‹ Acme ‹ Designs ‹ Site — WordPress' );
	ok( 'with nothing to add, WordPress\'s title as it was', a11y.pageTitle( [], 'Designs ‹ Site — WordPress' ) === 'Designs ‹ Site — WordPress' );
	ok( 'an empty part is left out', a11y.pageTitle( [ undefined, ' ', 'Acme' ], 'B' ) === 'Acme ‹ B' );
} else {
	ok( 'the title rule is there', false );
}

console.log( '\nThe screens use them' );
{
	const router = read( 'assets/src/admin/router.js' );
	const page = read( 'assets/src/admin/components/Page.js' );
	const design = read( 'assets/src/admin/screens/DesignScreen.js' );
	const designs = read( 'assets/src/admin/screens/DesignsScreen.js' );
	ok( 'the router follows every change of the address', /addEventListener\(\s*'hashchange',\s*\(\)\s*=>\s*watch\.seen\(/.test( router ) );
	ok( 'a page title can take the focus (tabIndex -1), and takes it when another screen opened', /<h1[^>]*tabIndex=\{\s*-1\s*\}[^>]*ref=\{\s*heading\s*\}/.test( page ) && /takeRouteFocus\(\)/.test( page ) && /heading\.current\.focus\(\)/.test( page ) );
	ok( '…not while the design is being read, when its title is "…"', /<Page title="…"[^>]*ready=\{\s*false\s*\}/.test( design ) );
	ok( 'a design names its tab and itself in the browser\'s title', /setTitle\(\s*TAB_LABELS\[\s*tab\s*\],\s*named\s*\)/.test( design ) );
	ok( 'the list puts WordPress\'s title back', /setTitle\(\)/.test( designs ) );
}

console.log( '\nA design\'s tabs are links, the open one current' );
{
	const jsx = files( 'assets/src/admin', '.js' ).map( ( f ) => [ f, read( f ) ] );
	const fake = jsx.filter( ( [ , s ] ) => /role="(tab|tablist|tabpanel)"/.test( s ) ).map( ( [ f ] ) => f );
	ok( 'no element of the admin app says it is an ARIA tab, list of tabs or tab panel', fake.length === 0, fake.join( ', ' ) );
	const design = read( 'assets/src/admin/screens/DesignScreen.js' );
	ok( 'the open tab is aria-current="page"', /aria-current=\{\s*tab === name \? 'page' : undefined\s*\}/.test( design ) );
}

console.log( '\nThe file pickers can be reached from the keyboard' );
{
	const sheets = files( 'assets/css', '.css' ).concat( files( 'assets/src/admin', '.css' ) );
	const hidden = [];
	for ( const f of sheets ) {
		for ( const r of rules( read( f ) ) ) {
			const picker = /\.dxui-file\s+input\b|input\[type=["']?file["']?\]/.test( r.sel );
			if ( picker && /display\s*:\s*none|visibility\s*:\s*hidden/.test( r.body ) ) {
				hidden.push( f + ': ' + r.sel );
			}
		}
	}
	ok( 'no sheet hides a file input with display:none or visibility:hidden', hidden.length === 0, hidden.join( '; ' ) );
	const admin = rules( read( 'assets/css/admin.css' ) );
	const input = admin.find( ( r ) => r.sel === '#dx-ui-app .dxui-file input' );
	ok( 'the Convert and Transfer pickers are out of sight only (clipped to a pixel)', !! input && /clip-path\s*:\s*inset\(50%\)/.test( input.body ) && /width\s*:\s*1px/.test( input.body ) );
	ok( '…and the words that open them show where the keyboard is', admin.some( ( r ) => r.sel === '#dx-ui-app .dxui-file:has(input:focus-visible)' && /outline\s*:\s*2px/.test( r.body ) ) );
	const pickers = files( 'assets/src/admin', '.js' ).filter( ( f ) => /className="dxui-file"/.test( read( f ) ) );
	ok( 'the screens with such a picker: Convert and Transfer › Import', pickers.length === 2 && pickers.some( ( f ) => f.endsWith( 'ConvertWizard.js' ) ) && pickers.some( ( f ) => f.endsWith( 'TransferImport.js' ) ), pickers.join( ', ' ) );
}

console.log( '\nEvery field is named' );
{
	const empty = files( 'assets/src/admin', '.js' ).filter( ( f ) => /\blabel=""/.test( read( f ) ) );
	ok( 'no field of the admin app has an empty label', empty.length === 0, empty.join( ', ' ) );
	const settings = read( 'assets/src/admin/screens/SettingsScreen.js' );
	ok( 'an API key field is named by its key, out of sight (the card shows the name above it)', /label=\{\s*field\.label\s*\}\s*hideLabelFromVision/.test( settings ) );
}

console.log( `\n${ pass } passed, ${ fail } failed` );
process.exit( fail ? 1 : 0 );
