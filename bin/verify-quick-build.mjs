// "Build my site" (importFlow.js: buildOnce(); ConvertWizard's quickBuild(), QuickStart's holdNewPages()).
//
//   node bin/verify-quick-build.mjs
//
// The press first holds the pages the import makes as drafts for the person to see (Network\Site_Review), then saves. The
// button was disabled only once the save had started, so a second press while the pages were being held started a second
// save; and when the pages could not be held, the save went on and published them unseen, with no word. Now a press while one
// runs does nothing, and when the pages are not held nothing is saved and the screen says so.
// Plain functions in, calls counted out: no browser, no WordPress. Exit code 1 when a check fails.
import { buildOnce } from '../assets/src/admin/importFlow.js';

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

// A hold the test answers when it likes, and what was done.
const world = () => {
	const w = { holds: 0, builds: 0, fails: 0, answer: null };
	w.steps = {
		hold: () => {
			w.holds++;
			return new Promise( ( resolve, reject ) => {
				w.answer = { resolve, reject };
			} );
		},
		build: () => w.builds++,
		fail: () => w.fails++,
	};
	return w;
};
const tick = () => new Promise( ( r ) => setTimeout( r, 0 ) );

console.log( 'One press' );
{
	const w = world();
	const guard = { running: false };
	const first = buildOnce( guard, true, w.steps );
	await tick();
	const second = buildOnce( guard, true, w.steps );
	const third = buildOnce( guard, true, w.steps );
	ok( 'a press while the pages are held does nothing', w.holds === 1 && w.builds === 0, JSON.stringify( w ) );
	w.answer.resolve( true );
	ok( '…and the first press saves once, when they are held', ( await first ) === true && w.builds === 1 && w.holds === 1 && w.fails === 0, JSON.stringify( w ) );
	ok( '…the other presses say they started nothing', ( await second ) === false && ( await third ) === false );
	const again = buildOnce( guard, true, w.steps );
	await tick();
	ok( 'once it is over, a press is a press again', w.holds === 2 && guard.running === true );
	w.answer.resolve( true );
	await again;
	ok( '…and saves again', w.builds === 2 && guard.running === false );
}

console.log( '\nWhen the pages cannot be held' );
{
	const w = world();
	const guard = { running: false };
	const press = buildOnce( guard, true, w.steps );
	await tick();
	w.answer.resolve( false );
	ok( 'nothing is saved, and the screen is told', ( await press ) === false && w.builds === 0 && w.fails === 1, JSON.stringify( w ) );
	const thrown = buildOnce( guard, true, w.steps );
	await tick();
	w.answer.reject( new Error( 'Forbidden' ) );
	ok( '…the same when the request fails', ( await thrown ) === false && w.builds === 0 && w.fails === 2, JSON.stringify( w ) );
	const sync = buildOnce( guard, true, { ...w.steps, hold: () => {
		throw new Error( 'no apiFetch' );
	} } );
	ok( '…or when holding throws', ( await sync ) === false && w.builds === 0 && w.fails === 3 && guard.running === false, JSON.stringify( w ) );
	const retry = buildOnce( guard, true, w.steps );
	await tick();
	w.answer.resolve( true );
	ok( 'and a press after a failure tries again', ( await retry ) === true && w.builds === 1 );
}

console.log( '\nAn import that makes no pages' );
{
	const w = world();
	const guard = { running: false };
	const press = buildOnce( guard, false, w.steps );
	const second = buildOnce( guard, false, w.steps );
	ok( 'nothing is held, and the site is saved once', ( await press ) === true && ( await second ) === false && w.holds === 0 && w.builds === 1 && w.fails === 0, JSON.stringify( w ) );
}

console.log( `\n${ pass } passed, ${ fail } failed` );
process.exit( fail > 0 ? 1 : 0 );
