#!/usr/bin/env node
/**
 * What lucide.createIcons() makes of each `<i data-lucide>` in fixtures/lucide-parity.json, in a browser, is what that file says.
 *
 *   node bin/verify-lucide-parity.cjs            (exit 1 when the bundled Lucide draws a case differently from the file)
 *   node bin/verify-lucide-parity.cjs --write    (write the file from what Lucide draws, after updating assets/vendor/lucide.min.js)
 *
 * The server draws a page's icons into its HTML (Blocks\Lucide_Icons) instead of loading Lucide to draw them, and has to draw
 * exactly what Lucide would: same attributes in the same order, same class, same shapes. bin/verify-lucide-icons.php checks the
 * server against this file on a site; this checks the file against the bundled Lucide in Chrome, with the same createIcons()
 * call the page runtime makes ({ attrs: { 'stroke-width': 2 } }). Together: the server draws what Lucide draws.
 *
 * Needs Chrome ($DXUI_CHROME, else the usual places); no site, no PHP. SKIP (exit 77) without Chrome.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer-core');

const FILE = path.join(__dirname, '..', 'fixtures', 'lucide-parity.json');
const LUCIDE = path.join(__dirname, '..', 'assets', 'vendor', 'lucide.min.js');
const CHROME = process.env.DXUI_CHROME || ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe', '/usr/bin/google-chrome', '/usr/bin/chromium', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].find((p) => fs.existsSync(p));

// The shapes an icon arrives in: from the JSX compiler (class, size, stroke width, style, aria), from an HTML export (any
// attribute order, upper-case names, single quotes, entities, a boolean attribute), Lucide's aliases, and a name it lacks.
const CASES = [
	'<i data-lucide="arrow-right"></i>',
	'<i data-lucide="arrow-right" class="h-4 w-4"></i>',
	'<i class="w-5 h-5 text-primary" data-lucide="check-circle-2" aria-hidden="true"></i>',
	'<i data-lucide="bar-chart-2" width="20" height="20" stroke-width="1.5"></i>',
	'<i data-lucide="mail" style="color:red; width:18px" class="  lucide  x x mail "></i>',
	'<i data-lucide="clock" class="" title="Time &amp; date &quot;now&quot;"></i>',
	'<i data-lucide="user" hidden></i>',
	'<i DATA-LUCIDE="phone" Class="A b"></i>',
	'<i data-lucide="not-an-icon-xyz" class="h-4"></i>',
	'<i data-lucide="file-spreadsheet" viewBox="0 0 10 10" fill="currentColor"></i>',
	'<i data-lucide="star" class="fill-yellow-400"> </i>',
	"<i data-lucide='heart' data-x='a>b'></i>",
	'<i id="icon-1" data-lucide="chevron-down" class="lucide-chevron-down transition-transform"></i>',
	'<i data-lucide="Arrow-Right"></i>',
	'<i data-lucide="arrow_up_right" stroke="#fff"></i>',
];

if (!CHROME) {
	console.log('SKIP: no Chrome found (set DXUI_CHROME)');
	process.exit(77);
}

(async () => {
	const browser = await puppeteer.launch({ executablePath: CHROME, headless: 'shell', args: ['--no-sandbox'] });
	let drawn;
	try {
		const page = await browser.newPage();
		await page.setContent('<!doctype html><html><head><meta charset="utf-8"></head><body>'
			+ CASES.map((c, i) => '<div id="case-' + i + '">' + c + '</div>').join('') + '</body></html>');
		await page.addScriptTag({ content: fs.readFileSync(LUCIDE, 'utf8') });
		drawn = await page.evaluate((n) => {
			// Lucide warns about a name it lacks; that case stays an <i>.
			console.warn = () => {};
			window.lucide.createIcons({ attrs: { 'stroke-width': 2 } });
			const out = [];
			for (let i = 0; i < n; i++) {
				const el = document.getElementById('case-' + i).firstElementChild;
				out.push(el && el.tagName.toLowerCase() === 'svg' ? { attrs: [...el.attributes].map((a) => [a.name, a.value]), inner: el.innerHTML } : null);
			}
			return out;
		}, CASES.length);
	} finally {
		await browser.close();
	}
	const now = { lucide: (fs.readFileSync(LUCIDE, 'utf8').match(/lucide v(\d+\.\d+\.\d+)/) || [])[1], cases: CASES.map((input, i) => ({ input, svg: drawn[i] })) };

	if (process.argv.includes('--write')) {
		fs.writeFileSync(FILE, JSON.stringify(now, null, '\t') + '\n');
		console.log(`wrote fixtures/lucide-parity.json: lucide ${now.lucide}, ${CASES.length} cases, ${drawn.filter(Boolean).length} drawn`);
		return;
	}
	const want = fs.existsSync(FILE) ? JSON.parse(fs.readFileSync(FILE, 'utf8')) : { cases: [] };
	let pass = 0;
	let fail = 0;
	const expect = (what, ok, detail) => { if (ok) { pass++; console.log('  ok    ' + what); } else { fail++; console.log('  FAIL  ' + what + (detail !== undefined ? '  — ' + JSON.stringify(detail).slice(0, 400) : '')); } };
	expect(`the file is for the bundled Lucide (${now.lucide})`, want.lucide === now.lucide, want.lucide);
	now.cases.forEach((c, i) => {
		const w = (want.cases || [])[i];
		expect(c.input, !!w && w.input === c.input && JSON.stringify(w.svg) === JSON.stringify(c.svg), w ? { file: w.svg, lucide: c.svg } : 'not in the file');
	});
	console.log(`\n${pass} passed, ${fail} failed${fail ? ' (node bin/verify-lucide-parity.cjs --write, after checking why)' : ''}`);
	process.exit(fail > 0 ? 1 : 0);
})().catch((e) => {
	console.error(e);
	process.exit(2);
});
