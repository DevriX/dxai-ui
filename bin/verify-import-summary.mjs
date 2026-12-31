// What the end of an import says about the pages it saved (importFlow.js: auditFindings(), pageAudits(), summaryProblems(), brandLine();
// ImportSummary.js, TransferResult.js).
//
//   node bin/verify-import-summary.mjs
//
// The import checks (Import_Audit::page()) read the saved page: an image with no source, a template part that is missing,
// source code as copy. The screen said "It is in WordPress" in green when they found something, with the findings in a closed
// Details. A finding is a problem of the import now, and the screen lists it open above its buttons. And which design is the
// site's brand after the import (Design_Theme_Json::claim()): the wizard's screen did not say, and Transfer's did not name it.
// Plain data in, plain data out: no browser, no WordPress. Exit code 1 when a check fails.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { auditFindings, brandApplyUrl, brandLine, findingLinkLabel, homeFindingLink, mergeAudits, pageAudits, summaryCounts, summaryProblems } from '../assets/src/admin/importFlow.js';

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

// Which design is the brand: this one, or the one that kept it, by name. The save's `brand` (Design_Theme_Json::claim()).
console.log( '\nThe site\'s brand' );
ok( 'a design that takes a site with no brand says so', /no brand/.test( brandLine( { action: 'adopted', page_id: 4, title: 'Home' } ) ) );
ok( 'the brand imported again says its presets were updated', /updated/.test( brandLine( { action: 'updated', page_id: 4, title: 'Home' } ) ) );
ok( 'a design that takes the brand from another names the one before', /in place of “Old Home”/.test( brandLine( { action: 'replaced', page_id: 4, title: 'Home', previous: { page_id: 2, title: 'Old Home' } } ) ) );
ok( '…and says it without a name when there is none', /in place of the one before/.test( brandLine( { action: 'replaced', page_id: 4, previous: { page_id: 2, title: '' } } ) ) );
ok( 'a page that leaves the brand names the design that keeps it, and why', /still “Old Home”, because the site’s header and footer were kept/.test( brandLine( { action: 'unchanged', page_id: 2, title: 'Old Home' } ) ) );
ok( '…and says it without a name when there is none', /left as it was/.test( brandLine( { action: 'unchanged', page_id: 2, title: '' } ) ) );
ok( 'a theme that keeps its palette says so', /theme keeps its own colour palette/.test( brandLine( { action: 'theme', page_id: 0, title: '' } ) ) );
ok( 'a save that did not say (an older server) gets no line', brandLine( undefined ) === '' && brandLine( null ) === '' && brandLine( {} ) === '' && brandLine( { action: 'later' } ) === '' );
ok( 'a design that left the brand to another links to its page, where it is applied as the site’s style', brandApplyUrl( { action: 'unchanged', page_id: 2 }, 4, 'admin.php?page=dx-ui' ) === 'admin.php?page=dx-ui#/design/4' );
ok( '…and only then: not when it took the brand, nor with no page or no link to Designs', [ 'adopted', 'updated', 'replaced', 'theme' ].every( ( action ) => brandApplyUrl( { action }, 4, 'x' ) === '' ) && brandApplyUrl( { action: 'unchanged' }, 0, 'x' ) === '' && brandApplyUrl( { action: 'unchanged' }, 4, '' ) === '' && brandApplyUrl( undefined, 4, 'x' ) === '' );
ok( 'the import screen shows the line, from the save', /brandLine\( saved\?\.brand \)/.test( summary ) );
ok( '…with the link to the design\'s page', /brandApplyUrl\( saved\.brand, saved\.page\?\.id, links\?\.designs \)/.test( summary ) );
const transfer = fs.readFileSync( path.join( here, '../assets/src/admin/components/TransferResult.js' ), 'utf8' );
ok( 'Transfer\'s screen shows the same line', /import \{[^}]*\bbrandLine\b[^}]*\} from '\.\.\/importFlow'/.test( transfer ) && /brandLine\( result\.brand \)/.test( transfer ) && /brandApplyUrl\( result\.brand, page\.id, link\( 'designs' \) \)/.test( transfer ) && ! /function brandLine/.test( transfer ) );

// Pages created and pages updated: a re-import updates the pages an earlier one made, and said "1 page created" for them. The save
// names them (structures.updated_page_ids, Structure_Repository) and the crawl marks its rows (`updated`, Site_From_Menu).
console.log( '\nPages created and updated' );
const tally = ( s ) => {
	const c = summaryCounts( s );
	return { pages: c.pages, updated: c.updated, made: c.made, again: c.again };
};
ok( 'a first import: the design\'s page is created', JSON.stringify( tally( { page: { id: 5 }, structures: { extra_page_ids: [], updated_page_ids: [] } } ) ) === JSON.stringify( { pages: 1, updated: 0, made: { main: 1, extra: 0, crawled: 0 }, again: { main: 0, extra: 0, crawled: 0 } } ) );
ok( 'imported again: it is updated, and none is created', ( ( c ) => c.pages === 0 && c.updated === 1 && c.again.main === 1 )( tally( { page: { id: 5 }, structures: { extra_page_ids: [], updated_page_ids: [ 5 ] } } ) ) );
ok( 'route pages and the menu\'s pages are counted where they belong', JSON.stringify( tally( { page: { id: 5 }, structures: { extra_page_ids: [ 6, 7 ], updated_page_ids: [ 5, 7 ] }, pages_created: [ { id: 8, updated: true }, { id: 9 } ] } ) ) === JSON.stringify( { pages: 2, updated: 3, made: { main: 0, extra: 1, crawled: 1 }, again: { main: 1, extra: 1, crawled: 1 } } ) );
ok( 'a page the save crawled itself, in its extra pages too, is counted once, as a page from the menu', ( ( c ) => c.pages === 2 && c.made.extra === 0 && c.made.crawled === 1 )( tally( { page: { id: 5 }, structures: { extra_page_ids: [ 8 ], updated_page_ids: [] }, pages_created: [ { id: 8 } ] } ) ) );
ok( 'an older server that names no updated page: every page is created, as before', ( ( c ) => c.pages === 2 && c.updated === 0 )( tally( { page: { id: 5 }, structures: { extra_page_ids: [ 6 ] } } ) ) );
ok( 'no answer: nothing', ( ( c ) => c.pages === 0 && c.updated === 0 )( tally( undefined ) ) );
ok( 'the summary shows the pages it updated apart from those it created', /counts\.updated > 0 &&/.test( summary ) && /'page updated', 'pages updated'/.test( summary ) && /\( counts\.pages > 0 \|\| counts\.updated === 0 \)/.test( summary ) );
const progress = fs.readFileSync( path.join( here, '../assets/src/admin/components/ImportProgress.js' ), 'utf8' );
// The crawl's progress has `updated` already: when the job last moved, a time (Crawl_Job::progress()).
ok( 'the crawl\'s progress reads its count of updated pages, not the time it last moved', /p\.pages_updated/.test( progress ) && /p\.pages_updated/.test( wizard ) && ! /\bp\.updated\b/.test( progress ) && ! /\bp\.updated\b/.test( wizard ) );

// The import's other pages: a whole site's import said only what the checks found on its Home. The save and the crawl answer with
// the others' (`audits`, Converter_Controller::page_audits()), and the screen lists them a page each, with where each is fixed.
console.log( '\nThe checks of the import\'s other pages' );
const code = { check: 'no-leaked-source', detail: 'Component source…', where: 'page', fix: 'Open the page in the editor and delete the code it shows as text.', link: 'post.php?post=31&action=edit' };
const row = ( id, findings, title = 'About' ) => ( { id, title, edit: 'post.php?post=' + id + '&action=edit', view: '/?page_id=' + id, checks: { found: findings.length, findings } } );
const whole = ( audits, extra = {} ) => ( { page: { id: 12 }, audit: passed, audits, ...extra } );
ok( 'a page of the import the checks found something on is listed, with its title, links and findings', JSON.stringify( pageAudits( whole( [ row( 31, [ code ] ) ] ) ) ) === JSON.stringify( [ { id: 31, title: 'About', edit: 'post.php?post=31&action=edit', view: '/?page_id=31', findings: [ code ] } ] ) );
ok( '…and the import has something to look at, though its Home passed', summaryProblems( whole( [ row( 31, [ code ] ) ] ), { report, outcome: clean } ) === true && summaryProblems( whole( [] ), { report, outcome: clean } ) === false );
ok( 'the Home is not listed again among them, nor a page twice, nor one with nothing found', pageAudits( whole( [ row( 12, [ code ] ), row( 31, [ code ] ), row( 31, [ code ] ), row( 32, [] ), row( 0, [ code ] ) ] ) ).map( ( r ) => r.id ).join() === '31' );
ok( 'an older server that sends none, or something else: nothing', pageAudits( whole( undefined ) ).length === 0 && pageAudits( whole( 'x' ) ).length === 0 && pageAudits( whole( [ null, { id: 4 }, { id: 5, checks: { findings: 'x' } } ] ) ).length === 0 && pageAudits( null ).length === 0 );
ok( 'the crawl\'s are added to the save\'s, the save\'s first', mergeAudits( [ row( 31, [ code ] ) ], [ row( 40, [ code ] ) ] ).map( ( r ) => r.id ).join() === '31,40' && mergeAudits( undefined, [ row( 40, [ code ] ) ] ).length === 1 && mergeAudits( [ row( 31, [ code ] ) ], undefined ).length === 1 );
ok( 'the wizard adds them when the crawl ends', /audits: mergeAudits\( base\.audits, r\.audits \)/.test( wizard ) );
ok( 'the summary lists them, a page each, with its findings', /const others = pageAudits\( saved \)/.test( summary ) && /others\.map\(/.test( summary ) && /<CheckFinding finding=\{ finding \} link=\{ finding\.link/.test( summary ) );

console.log( '\nWhere a finding of the Home is fixed' );
const home = { page: { id: 12, edit: 'post.php?post=12&action=edit', edit_header: 'site-editor.php?postId=t//dxui-header-a', edit_footer: 'widgets.php' } };
ok( 'one in the page\'s content: the page in the editor', homeFindingLink( { check: 'image-sources', where: 'page' }, home ) === 'post.php?post=12&action=edit' && homeFindingLink( { check: 'image-sources' }, home ) === 'post.php?post=12&action=edit' );
ok( 'one in the header: where the header is edited', homeFindingLink( { check: 'image-sources', where: 'header' }, home ) === 'site-editor.php?postId=t//dxui-header-a' );
ok( '…but not Appearance › Menus, where no picture or text of the header is', homeFindingLink( { check: 'image-sources', where: 'header' }, { page: { ...home.page, edit_header: 'nav-menus.php' } } ) === '' );
ok( 'one in the footer: where the footer is edited (Widgets for the site\'s footer)', homeFindingLink( { check: 'image-sources', where: 'footer' }, home ) === 'widgets.php' );
ok( 'one a tab of the design fixes, or about the page itself: none', homeFindingLink( { check: 'editability', where: 'page' }, home ) === '' && homeFindingLink( { check: 'page' }, home ) === '' && homeFindingLink( null, home ) === '' && homeFindingLink( { check: 'stylesheet' }, {} ) === '' );
ok( 'the link says where it leads', findingLinkLabel( { where: 'header' } ) === 'Edit the header' && findingLinkLabel( { where: 'footer' } ) === 'Edit the footer' && findingLinkLabel( { where: 'page' } ) === 'Edit the page' && findingLinkLabel( {} ) === 'Edit the page' );
ok( 'the Home\'s findings are shown with it', /<CheckFinding finding=\{ finding \} link=\{ homeFindingLink\( finding, saved \) \}/.test( summary ) );

console.log( `\n${ pass } passed, ${ fail } failed` );
process.exit( fail > 0 ? 1 : 0 );
