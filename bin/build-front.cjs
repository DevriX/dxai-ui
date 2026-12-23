#!/usr/bin/env node
/**
 * Minified copies of the plugin's hand-written scripts, and the motion runtime as one shared file.
 *
 *   node bin/build-front.cjs            (part of `npm run build`, which the release runs)
 *
 * Writes next to the sources, as WordPress names its own (not committed, like assets/build/):
 *   - assets/js/<name>.min.js for every assets/js/<name>.js but admin.js (loaded only where assets/build is
 *     missing, so never beside a build). Support\Script_Files serves it in place of the readable file
 *     unless SCRIPT_DEBUG is on or the readable file was edited after the build. Beside the source and named `.min.js`,
 *     so load_script_textdomain() finds the source's translations for it.
 *   - assets/js/motion-runtime.min.js: Compiler\Motion_Runtime::javascript(), the runtime every imported page carried a copy of in its
 *     own uploads/dx-ui/pattern-{id}.js. Asked from PHP so the file is the runtime the PHP side compiles pages for, mark
 *     and version included; Motion_Runtime::shared_src() serves it only while its version is the current one.
 *
 * The `/*!` marks are kept (terser keeps them by default): the runtime's first line is how the server knows its version.
 * Needs PHP on the PATH for the runtime (DXUI_PHP to name another binary); without it the runtime is skipped with a
 * warning, and pages keep loading their own copy.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');
const { minify } = require('terser');

const ROOT = path.resolve(__dirname, '..');
const SRC = path.join(ROOT, 'assets/js');

const kb = (n) => (n / 1024).toFixed(1) + ' KB';

async function squeeze(code, file, module) {
	const out = await minify(code, {
		module,
		compress: { passes: 2 },
		mangle: true,
		format: { comments: /^!/ },
		ecma: 2018,
	});
	if (typeof out.code !== 'string' || out.code === '') {
		throw new Error(file + ': terser returned nothing');
	}
	return out.code;
}

function runtime() {
	const php = process.env.DXUI_PHP || 'php';
	const code = [
		'define("ABSPATH", sys_get_temp_dir() . "/");',
		'define("DX_UI_DIR", ' + JSON.stringify(ROOT + '/') + ');',
		'require DX_UI_DIR . "src/Autoloader.php";',
		'DX_UI\\Autoloader::register();',
		'echo DX_UI\\Compiler\\Motion_Runtime::javascript();',
	].join(' ');
	const r = spawnSync(php, ['-r', code], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 });
	if (r.error || r.status !== 0 || !r.stdout.startsWith('/*! dx-ui motion runtime ')) {
		const why = r.error ? r.error.message : (r.stderr || r.stdout || '').trim().split('\n').slice(-2).join(' | ');
		return { error: why || 'no runtime printed' };
	}
	return { js: r.stdout };
}

(async () => {
	for (const old of fs.readdirSync(SRC)) {
		if (old.endsWith('.min.js')) {
			fs.unlinkSync(path.join(SRC, old));
		}
	}

	let before = 0;
	let after = 0;
	// admin.js is what the admin loads only where assets/build is missing — never beside a build — so it gets no copy.
	for (const name of fs.readdirSync(SRC).filter((f) => f.endsWith('.js') && !f.endsWith('.min.js') && f !== 'admin.js').sort()) {
		const code = fs.readFileSync(path.join(SRC, name), 'utf8');
		const module = /^\s*(?:import|export)\s/m.test(code);
		const min = await squeeze(code, name, module);
		fs.writeFileSync(path.join(SRC, name.replace(/\.js$/, '.min.js')), min);
		before += code.length;
		after += min.length;
		console.log(`  ${name.padEnd(24)} ${kb(code.length).padStart(9)} -> ${kb(min.length)}${module ? '  (module)' : ''}`);
	}

	const rt = runtime();
	if (rt.error) {
		console.warn(`  motion-runtime.min.js    SKIPPED: ${rt.error}. Pages keep their own copy of the runtime.`);
	} else {
		const min = await squeeze(rt.js, 'motion-runtime.min.js', false);
		const head = rt.js.split('\n', 1)[0].trim();
		if (!min.startsWith(head)) {
			throw new Error('motion-runtime.min.js: the minified file lost its version mark (' + head + ')');
		}
		fs.writeFileSync(path.join(SRC, 'motion-runtime.min.js'), min);
		before += rt.js.length;
		after += min.length;
		console.log(`  ${'motion-runtime.min.js'.padEnd(24)} ${kb(rt.js.length).padStart(9)} -> ${kb(min.length)}  (${head.slice(4, -3)})`);
	}
	console.log(`assets/js/*.min.js: ${kb(before)} -> ${kb(after)}`);
})().catch((e) => {
	console.error('build-front: ' + e.message);
	process.exit(1);
});
