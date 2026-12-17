// The words the admin shows: what a person can act on, and in their language (the translatable strings of src/ and assets/src/).
//
//   node bin/verify-admin-wording.mjs
//
// The import checks' note said "run bin/verify-import.cjs for those" and Team pages named bin/team-quality.cjs, though bin/ is
// not in the release; seven strings said "(s)" where _n() chooses the form a language needs; "Theme:" was glued to the theme's
// name; "Breadcrumb", a column's "ID" and the KB/MB of a size were not translatable; and a design's report showed the kind of
// its source and the time it was built as they are stored (dc-zip, 2026-12-16T20:18:06+00:00). The built-in template was
// named in the code; it is now the name its theme gives itself.
// Strings are read out of the code as text; formatBytes() runs as it is. No browser, no WordPress. Exit code 1 when a check fails.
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

const files = ( dir, exts ) => {
	const out = [];
	const walk = ( d ) => {
		if ( ! fs.existsSync( path.join( root, d ) ) ) {
			return;
		}
		for ( const e of fs.readdirSync( path.join( root, d ), { withFileTypes: true } ) ) {
			const rel = path.join( d, e.name );
			if ( e.isDirectory() ) {
				walk( rel );
			} else if ( exts.some( ( x ) => e.name.endsWith( x ) ) ) {
				out.push( rel );
			}
		}
	};
	walk( dir );
	return out;
};

// The strings handed to the translation functions, with the file each is in: the first argument, and the plural of _n()/_nx().
const CALL = /\b(__|_e|_x|_n|_nx|esc_html__|esc_attr__|esc_html_e|esc_attr_e)\(\s*/g;
const literal = ( src, at ) => {
	const q = src[ at ];
	if ( q !== "'" && q !== '"' ) {
		return null;
	}
	let i = at + 1;
	let text = '';
	while ( i < src.length && src[ i ] !== q ) {
		if ( src[ i ] === '\\' ) {
			text += src[ i + 1 ];
			i += 2;
			continue;
		}
		text += src[ i ];
		i++;
	}
	return { text, end: i + 1 };
};
const strings = [];
const shipped = [ ...files( 'src', [ '.php' ] ), ...files( 'templates', [ '.php' ] ), ...files( 'assets/src', [ '.js' ] ), 'dx-ui.php', 'uninstall.php' ];
for ( const rel of shipped ) {
	const src = read( rel );
	let m;
	CALL.lastIndex = 0;
	while ( ( m = CALL.exec( src ) ) ) {
		const first = literal( src, m.index + m[ 0 ].length );
		if ( ! first ) {
			continue;
		}
		strings.push( { rel, text: first.text } );
		if ( m[ 1 ] === '_n' || m[ 1 ] === '_nx' ) {
			const rest = /^\s*,\s*/.exec( src.slice( first.end ) );
			const second = rest ? literal( src, first.end + rest[ 0 ].length ) : null;
			if ( second ) {
				strings.push( { rel, text: second.text } );
			}
		}
	}
}
const where = ( list ) => list.slice( 0, 4 ).map( ( s ) => s.rel + ': ' + s.text.slice( 0, 70 ) ).join( ' | ' );

console.log( 'The translatable strings' );
ok( 'the strings are read out of the code (more than 1,000 of them)', strings.length > 1000, String( strings.length ) );
const plural = strings.filter( ( s ) => /\w\(s\)/.test( s.text ) );
ok( 'none says "(s)": _n() chooses the form, as a language needs it', plural.length === 0, where( plural ) );
const tools = strings.filter( ( s ) => /\bbin\/|\.(cjs|mjs)\b/.test( s.text ) );
ok( 'none sends a person to a developer tool (bin/ is not in the release)', tools.length === 0, where( tools ) );

console.log( 'Sentences and labels' );
const admin = files( 'assets/src/admin', [ '.js' ] ).map( ( rel ) => ( { rel, src: read( rel ) } ) );
const glued = admin.filter( ( f ) => /__\(\s*'[^']*:'\s*,\s*'dx-ui'\s*\)\s*\+/.test( f.src ) );
ok( 'no label is glued to its value with + (a language may put the value first)', glued.length === 0, glued.map( ( f ) => f.rel ).join( ', ' ) );
const site = read( 'assets/src/admin/screens/SiteScreen.js' );
ok( 'the Site screen names the theme in one sentence, with a placeholder', /sprintf\(\s*\/\*\s*translators:[^*]*\*\/\s*__\(\s*'[^']*Theme: %s'/.test( site ) );
const words = [];
for ( const f of admin ) {
	for ( const m of f.src.matchAll( /\b(aria-label|title|alt|label)="([^"]*)"/g ) ) {
		if ( /^[A-Za-z][A-Za-z ’']*$/.test( m[ 2 ] ) ) {
			words.push( f.rel + ': ' + m[ 0 ] );
		}
	}
	for ( const m of f.src.matchAll( /<th\b[^>]*>\s*([A-Za-z][^<{]*)</g ) ) {
		words.push( f.rel + ': <th>' + m[ 1 ].trim() );
	}
}
ok( 'no name a screen reader reads, and no column, is a word written as it is (not translatable)', words.length === 0, words.slice( 0, 4 ).join( ' | ' ) );
ok( 'the breadcrumb is named in the person\'s language', /aria-label=\{\s*__\(\s*'Breadcrumb'/.test( read( 'assets/src/admin/components/Page.js' ) ) );

console.log( 'Sizes' );
const flow = read( 'assets/src/admin/importFlow.js' );
const body = ( /export function formatBytes[\s\S]*?\n\}/.exec( flow ) || [ '' ] )[ 0 ];
ok( 'each unit of a size is a translatable string', /__\(\s*'%s MB'/.test( body ) && /__\(\s*'%s KB'/.test( body ) && /__\(\s*'%s B'/.test( body ) && ! /\+\s*' ?(MB|KB|B)'/.test( body ) );
let formatBytes = null;
try {
	( { formatBytes } = await import( '../assets/src/admin/importFlow.js' ) );
} catch ( e ) {
	ok( 'importFlow.js loads', false, e.message );
}
if ( formatBytes ) {
	const got = [ 0, 512, 1536, 5 * 1048576 + 300000, 25 * 1048576 ].map( ( n ) => formatBytes( n ) );
	const want = [ 0, 512, 2, 5.3, 25 ];
	const sameNumber = got.every( ( g, i ) => parseFloat( g.replace( /[^\d.,]/g, '' ).replace( ',', '.' ) ) === want[ i ] );
	ok( '…and says the same sizes as before: 0 B, 512 B, 2 KB, 5.3 MB, 25 MB', sameNumber && /B$/.test( got[ 1 ] ) && /KB$/.test( got[ 2 ] ) && /MB$/.test( got[ 3 ] ), got.join( ', ' ) );
}

console.log( 'A design\'s report' );
const report = read( 'assets/src/admin/components/DesignReport.js' );
const kinds = new Set( [ 'unknown' ] );
for ( const rel of files( 'src', [ '.php' ] ) ) {
	for ( const m of read( rel ).matchAll( /new Source_Document\(\s*'([a-z0-9-]+)'/g ) ) {
		kinds.add( m[ 1 ] );
	}
}
const named = ( /const SOURCES = \{([\s\S]*?)\n\};/.exec( report ) || [ '', '' ] )[ 1 ];
const missing = [ ...kinds ].filter( ( k ) => ! new RegExp( "(^|\\s)'?" + k + "'?\\s*:\\s*__\\(" ).test( named ) );
ok( 'every kind of source a connector writes (' + kinds.size + ') is named in words', kinds.size >= 7 && missing.length === 0, missing.join( ', ' ) );
ok( '…and the report shows the name, not the kind', /SOURCES\[\s*doc\.source\.kind\s*\]/.test( report ) && ! /<span>\{\s*doc\.source\.kind\s*\}/.test( report ) );
ok( 'when the document was built is a date in the person\'s locale', /dateOf\(\s*doc\.built\.at\s*,\s*true\s*\)/.test( report ) && ! /,\s*doc\.built\.at\s*\)/.test( report ) );

console.log( 'The built-in template' );
const template = read( 'src/Pages/Template.php' );
ok( 'its name is not written in the code: it is the name its theme gives itself, where the site has it', /'label'\s*=>\s*self::built_in_label\(\)/.test( template ) && /wp_get_theme\(\s*self::BUILT_IN\s*\)/.test( template ) );

console.log( '' );
console.log( pass + ' passed, ' + fail + ' failed' );
process.exit( fail ? 1 : 0 );
