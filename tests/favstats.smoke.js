// Scan page cache smoke test: runs the real js/main.js in Node against a running JimScan and checks that
// loadCachedStats() fills the favorites table's Keyed / Rx% / LCnt cells from api/favstats.php in one request.
// Usage: node tests/favstats.smoke.js http://127.0.0.1:8099/jimscan [cookie-jar-file] [favorites.ini]
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const BASE = process.argv[2] || 'http://127.0.0.1/jimscan';
const jar = process.argv[3];
const favsIni = process.argv[4];

// Cookie header from a curl cookie jar (optional: needed when Public Permission is None)
let cookie = '';
if(jar && fs.existsSync(jar))
	cookie = fs.readFileSync(jar, 'utf8').split('\n').filter(l => l && (!l.startsWith('#') || l.startsWith('#HttpOnly_')))
		.map(l => l.split('\t')).filter(f => f.length >= 7).map(f => `${f[5]}=${f[6]}`).join('; ');

const nodes = favsIni ? [...fs.readFileSync(favsIni, 'utf8').matchAll(/ilink 3 (\d+)/g)].map(m => m[1]) : ['27339', '2560'];
const cell = v => ({innerHTML: v, style: {}});
const ftbl = {rows: [{cells: []}, ...nodes.map((n, i) => ({cells: [cell(String(i + 1)), cell(n), cell(''), cell(''), cell(''), cell(''), cell(''), cell('')]}))]};

let requests = [];
// main.js keeps its state in a closure: expose what the test needs just before the closure ends
let src = fs.readFileSync(path.join(__dirname, '../js/main.js'), 'utf8');
const end = src.lastIndexOf('})();');
src = src.slice(0, end) + 'globalThis.__t = {loadCachedStats, setFtbl: t => { ftbl = t; }, statsIdx: () => statsIdx};\n' + src.slice(end);
const ctx = {
	console, URLSearchParams, setTimeout: (f, ms) => { ctx.nextTimer = ms; return 0; }, clearTimeout() {},
	document: {getElementById: () => null, addEventListener() {}, title: ''}, window: {addEventListener() {}},
	// main.js's post() uses fetch with a page-relative URL
	fetch: (url, opt) => { requests.push(url); return fetch(`${BASE}/${url}`, {...opt, headers: {...opt.headers, Cookie: cookie}}); },
};
vm.createContext(ctx);
vm.runInContext(src, ctx);
ctx.__t.setFtbl(ftbl);

const t0 = Date.now();
ctx.__t.loadCachedStats();
setTimeout(() => {
	const rows = ftbl.rows.slice(1);
	const filled = rows.filter(r => r.cells[7].innerHTML !== '');
	const ms = Date.now() - t0;
	console.log(`requests: ${requests.join(', ')}`);
	console.log(`filled ${filled.length}/${rows.length} favorites in one request (${ms} ms incl. wait); next loop node index ${ctx.__t.statsIdx()}`);
	for(const r of rows.slice(0, 4))
		console.log(`  ${r.cells[1].innerHTML}: keyed=${r.cells[5].innerHTML} rx%=${r.cells[6].innerHTML} lcnt=${r.cells[7].innerHTML} #bg=${r.cells[0].style.backgroundColor || '-'}`);
	const ok = requests.length === 1 && requests[0] === 'api/favstats.php' && filled.length > 0 && ctx.nextTimer === 250;
	if(!filled.length)
		console.log('  (no favorite has stats cached in the last 30 min: open the Scan page or let the collector run, then retry)');
	console.log(ok ? 'PASS' : 'FAIL');
	process.exit(ok ? 0 : 1);
}, 1500);
