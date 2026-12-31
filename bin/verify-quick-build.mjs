// "Build my site" (importFlow.js: buildOnce(); ConvertWizard's quickBuild(), QuickStart's holdNewPages()).
//
//   node bin/verify-quick-build.mjs
//
// The press first holds the pages the import makes as drafts for the person to see (Network\Site_Review), then saves. The
// button was disabled only once the save had started, so a second press while the pages were being held started a second
// save; and when the pages could not be held, the save went on and published them unseen, with no word. Now a press while one
// runs does nothing, and when the pages are not held nothing is saved and the screen says so.
//
// Then the menu's pages are made, one request a page (QuickStart's MenuPagesRun). A page asked for while another request still
// made the design's pages (the one before, cut off by the host while the server went on) was answered 409 and named as not
// made, and so was every page after it. Now it waits for that request and is asked for again (askWhenFree()); any other error
// ends it at once, and nothing is asked again once the screen is gone.
// Plain functions in, calls counted out: no browser, no WordPress. Exit code 1 when a check fails.
import { buildOnce, askWhenFree, BUSY_FOR, BUSY_WAITS } from '../assets/src/admin/importFlow.js';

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

console.log( '\nA page asked for while another request makes the design\'s pages' );
{
	// A clock the waits move, and a request that answers what the test says.
	const server = ( answers ) => {
		const w = { asked: 0, waits: [], told: 0, at: 0 };
		w.ask = () => {
			const a = answers[ Math.min( w.asked, answers.length - 1 ) ];
			w.asked++;
			return 'ok' === a ? Promise.resolve( { pages: [ { id: 7 } ] } ) : Promise.reject( a );
		};
		w.opts = {
			wait: ( ms ) => {
				w.waits.push( ms );
				w.at += ms;
				return Promise.resolve();
			},
			now: () => w.at,
			onWait: () => w.told++,
		};
		return w;
	};
	const busy = { code: 'dx_ui_team_busy', message: 'The pages of this design are being made or given back in another request.', data: { status: 409 } };
	const cut  = { code: 'invalid_json', message: 'The response is not a valid JSON response.' };
	const caught = ( p ) => p.then( () => null, ( e ) => e );

	const w1  = server( [ busy, busy, 'ok' ] );
	const got = await askWhenFree( w1.ask, w1.opts );
	ok( 'answered busy, the page waits and is asked for again until it is made', got.pages[ 0 ].id === 7 && 3 === w1.asked && 2 === w1.told && JSON.stringify( w1.waits ) === JSON.stringify( BUSY_WAITS.slice( 0, 2 ) ), JSON.stringify( w1 ) );

	const w2 = server( [ cut, 'ok' ] );
	ok( 'an answer the host cut off is not asked for again (the server may be making that page)', cut === ( await caught( askWhenFree( w2.ask, w2.opts ) ) ) && 1 === w2.asked && 0 === w2.waits.length, JSON.stringify( w2 ) );

	const w3 = server( [ { code: 'dx_ui_team_design', message: 'That is not an imported design.', data: { status: 404 } } ] );
	ok( '…nor any other error', 'dx_ui_team_design' === ( await caught( askWhenFree( w3.ask, w3.opts ) ) ).code && 1 === w3.asked );

	const w4   = server( [ busy ] );
	const last = await caught( askWhenFree( w4.ask, w4.opts ) );
	ok( 'busy for good, it gives up with the answer, after as long as a lock nobody lets go can last', busy === last && w4.at >= 15 * 60 * 1000 && w4.at - Math.max( ...w4.waits ) < BUSY_FOR && w4.asked < 100, JSON.stringify( { at: w4.at, asked: w4.asked } ) );
	ok( '…asking less often as it waits, never more than every 15 seconds at the end', w4.waits[ 0 ] <= 3000 && w4.waits[ w4.waits.length - 1 ] === 15000 && w4.waits.every( ( ms, i ) => 0 === i || ms >= w4.waits[ i - 1 ] ) );

	const w5   = server( [ busy, 'ok' ] );
	let open   = true;
	const gone = await caught( askWhenFree( w5.ask, { ...w5.opts, live: () => open, wait: ( ms ) => {
		open = false;
		return w5.opts.wait( ms );
	} } ) );
	ok( 'the screen gone while it waits, nothing is asked again', busy === gone && 1 === w5.asked, JSON.stringify( w5 ) );
}

console.log( `\n${ pass } passed, ${ fail } failed` );
process.exit( fail > 0 ? 1 : 0 );
