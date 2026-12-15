// What the end of an import says about the page it saved (importFlow.js: auditFindings(), summaryProblems(); ImportSummary.js).
//
//   node bin/verify-import-summary.mjs
//
// The import checks (Import_Audit::page()) read the saved page: an image with no source, a template part that is missing,
// source code as copy. The screen said "It is in WordPress" in green when they found something, with the findings in a closed
// Details. A finding is a problem of the import now, and the screen lists it open above its buttons.
// Plain data in, plain data out: no browser, no WordPress. Exit code 1 when a check fails.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { auditFindings, summaryProblems } from '../assets/src/admin/importFlow.js';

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

const clean = { header: { mode: 'keep' }, footer: { mode: 'keep' } };
const report = { menusError: '', widgetsError: '', notices: [] };
const saved = ( audit, extra = {} ) => ( { page: { id: 12 }, audit, ...extra } );
const logo = { check: 'images', detail: '1 <img> without src: the header logo' };
const passed = { ok: true, checked: 8, findings: [], notices: [ { check: 'editability', detail: '12% raw HTML' } ], note: 'Geometry is not covered.' };

console.log( 'The import checks' );
ok( 'a page whose checks found a problem has something to look at', summaryProblems( saved( { ok: false, checked: 8, findings: [ logo ], notices: [] } ), { report, outcome: clean } ) === true );
ok( '…and that finding is the one the screen lists', JSON.stringify( auditFindings( saved( { findings: [ logo ] } ) ) ) === JSON.stringify( [ logo ] ) );
ok( 'checks that all passed are no problem, though they noted measurements', summaryProblems( saved( passed ), { report, outcome: clean } ) === false && auditFindings( saved( passed ) ).length === 0 );
ok( 'a save with no audit (an older server) is no problem and lists nothing', summaryProblems( saved( undefined ), { report, outcome: clean } ) === false && auditFindings( saved( undefined ) ).length === 0 && auditFindings( null ).length === 0 );
ok( 'an audit whose findings are not a list lists nothing', auditFindings( saved( { findings: 'images' } ) ).length === 0 && auditFindings( saved( { findings: { 0: logo } } ) ).length === 0 );
ok( 'an empty entry is no finding', auditFindings( saved( { findings: [ null, {}, logo ] } ) ).length === 1 );
ok( 'two findings of one check are both listed', auditFindings( saved( { findings: [ logo, { check: 'images', detail: 'a card picture without src' } ] } ) ).length === 2 );

console.log( '\nWhat counted before still counts' );
ok( 'a page the crawl could not build', summaryProblems( saved( passed, { crawl_errors: [ { url: '/a', message: 'x' } ] } ), { report, outcome: clean } ) === true );
ok( 'a crawl that stopped', summaryProblems( saved( passed ), { crawlStopped: 'Stopped at 20 pages.', report, outcome: clean } ) === true );
ok( 'a menu or widget error', summaryProblems( saved( passed ), { report: { ...report, menusError: 'x' }, outcome: clean } ) === true && summaryProblems( saved( passed ), { report: { ...report, widgetsError: 'x' }, outcome: clean } ) === true );
ok( 'a part that was refused, or built though keeping it was asked', summaryProblems( saved( passed ), { report, outcome: { header: { refused: true }, footer: {} } } ) === true && summaryProblems( saved( passed ), { report, outcome: { header: {}, footer: { differs: true } } } ) === true );
ok( 'with nothing of these: no problem', summaryProblems( saved( passed ), { report, outcome: clean } ) === false && summaryProblems( saved( passed ) ) === false );

// The screen: the findings sit open above the buttons, and Details does not list them a second time.
console.log( '\nThe screen' );
const here = path.dirname( fileURLToPath( import.meta.url ) );
const summary = fs.readFileSync( path.join( here, '../assets/src/admin/components/ImportSummary.js' ), 'utf8' );
const wizard = fs.readFileSync( path.join( here, '../assets/src/admin/screens/ConvertWizard.js' ), 'utf8' );
const checks = summary.indexOf( 'dxui-done__checks' );
const actions = summary.indexOf( 'dxui-done__actions' );
const details = summary.indexOf( 'dxui-done__details' );
ok( 'the summary reads its problems from summaryProblems()', /const problems = summaryProblems\(/.test( summary ) );
const before = summary.slice( 0, checks );
const open = ( before.match( /<details\b/g ) || [] ).length - ( before.match( /<\/details>/g ) || [] ).length;
ok( 'the findings are listed in the summary, before its buttons and in no Details', checks > 0 && checks < actions && actions < details && open === 0, JSON.stringify( [ checks, actions, details, open ] ) );
const audit = wizard.slice( wizard.indexOf( 'function ImportAudit(' ), wizard.indexOf( 'function HarvestGallery(' ) );
ok( 'Details does not list the findings a second time', audit.length > 0 && ! /findings\.map\(/.test( audit ), audit.slice( 0, 120 ) );

console.log( `\n${ pass } passed, ${ fail } failed` );
process.exit( fail > 0 ? 1 : 0 );
