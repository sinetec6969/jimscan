// Render smoke test: runs the real page scripts in Node with a minimal DOM stub against a running JimScan.
// Usage: node tests/pages.smoke.js http://127.0.0.1:8099/jimscan
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const BASE = process.argv[2] || 'http://127.0.0.1/jimscan';
const origin = new URL(BASE).origin;

function makeDom(ids, data = {}) {
	const els = {};
	const el = id => els[id] ??= {id, innerHTML: '', textContent: '', value: '', checked: true, hidden: false,
		dataset: data[id] || {}, options: [], className: '', listeners: {},
		addEventListener(t, f) { (this.listeners[t] ??= []).push(f); },
		insertAdjacentHTML(_, h) { this.innerHTML += h; }, appendChild() {}, append() {},
		querySelector(sel) { return el(id + ' ' + sel); }, classList: {add() {}, remove() {}, toggle() {}}};
	ids.forEach(el);
	const document = {
		documentElement: {dataset: {}},
		getElementById: el,
		hidden: false,
		querySelector: sel => sel === 'a.logo' ? {getAttribute: () => new URL(BASE).pathname + '/'} : null,
		querySelectorAll: () => [],
		createElement: () => el('_tmp' + Math.random()),
		addEventListener: () => {},
		body: {appendChild() {}},
	};
	return {els, document};
}

async function run(name, scripts, ids, data, waitMs, check) {
	const {els, document} = makeDom(ids, data);
	const errors = [];
	const ctx = {document, console, URLSearchParams, Intl, Date, Math, JSON, Object, Array, Number, String, Promise, Set, Error,
		localStorage: {getItem: () => null, setItem() {}}, matchMedia: () => ({matches: false}), location: {search: ''},
		setTimeout, clearTimeout, setInterval: () => 0, confirm: () => false, alert() {},
		fetch: (u, o) => fetch(u.startsWith('/') ? origin + u : u, o).catch(e => { errors.push(String(e)); throw e; })};
	ctx.window = ctx;
	ctx.globalThis = ctx;
	vm.createContext(ctx);
	process.on('unhandledRejection', e => errors.push(String(e)));
	for(const s of scripts)
		vm.runInContext(fs.readFileSync(path.join(__dirname, '..', s), 'utf8'), ctx, {filename: s});
	await new Promise(r => setTimeout(r, waitMs));
	const problems = check(els);
	if(errors.length || problems.length) {
		console.log(`FAIL ${name}:`, [...errors, ...problems].join(' | '));
		process.exitCode = 1;
	} else console.log(`ok ${name}`);
	return els;
}

(async () => {
	const nets = await run('nets page renders', ['js/jimscan.js', 'js/netsched.js', 'js/nets.js'],
		['netsPage', 'clock', 'showUnverified', 'onNow', 'upNext', 'week', 'weekLabel', 'netsFoot'],
		{netsPage: {localnode: '67260', canconnect: 'false'}}, 4000, els => {
			const p = [];
			if(!els.clock.textContent) p.push('clock empty');
			if(!/class="card/.test(els.upNext.innerHTML)) p.push('no Up next cards');
			if((els.week.innerHTML.match(/<tr/g) || []).length < 20) p.push('weekly grid too short');
			if(!/26 nets/.test(els.netsFoot.innerHTML)) p.push('footer count');
			if(/Monitor/.test(els.upNext.innerHTML)) p.push('connect buttons shown without permission');
			return p;
		});
	console.log('   clock:', nets.clock.textContent, '| week rows:', (nets.week.innerHTML.match(/<tr/g) || []).length - 1,
		'| first up next:', (nets.upNext.innerHTML.match(/<h3>([^<]+)/) || [])[1], (nets.upNext.innerHTML.match(/<strong>([^<]+)/) || [])[1]);
	const st = await run('status page renders', ['js/jimscan.js', 'js/status.js'],
		['statusPage', 'overall', 'statusAge', 'statusErr', 'statusCards', 'favsSel', 'favsSummary', 'favsHealth'],
		{}, 8000, els => {
			const p = [];
			const want = /<h3 class="grow">DMR hotspot</.test(els.statusCards.innerHTML) ? 7 : 6;
			if((els.statusCards.innerHTML.match(/class="card"/g) || []).length !== want) p.push(`expected ${want} status cards: ` + els.statusErr.innerHTML);
			if(!/<table/.test(els.favsHealth.innerHTML)) p.push('no favorites health table: ' + els.favsHealth.innerHTML);
			return p;
		});
	console.log('   overall:', st.overall.textContent, '|', st.statusAge.textContent, '| favs:', st.favsSummary.textContent);
	for(const m of st.statusCards.innerHTML.matchAll(/<h3 class="grow">([^<]+)<\/h3><span class="pill (\w+)">/g))
		console.log(`   card ${m[1]}: ${m[2]}`);
	const dmrOn = await fetch(BASE + '/api/dmr.php').then(r => r.json()).catch(() => ({}));
	const dm = await run('dmr strip renders', ['js/jimscan.js', 'js/dmr.js'], ['dmrStrip'], {}, 4000, els => {
		const p = [], line = els['dmrStrip .dmrline'], body = els['dmrStrip .dmrbody'];
		if(!dmrOn.ok)
			p.push('api/dmr.php: ' + (dmrOn.error || 'no answer'));
		else if(!dmrOn.enabled)
			!els.dmrStrip.hidden && p.push('strip shown with DMR off');
		else if(dmrOn.dmr && (!line.innerHTML || !/Talkgroups/.test(body.innerHTML)))
			p.push('strip empty: ' + line.innerHTML);
		return p;
	});
	console.log('   dmr:', dmrOn.enabled ? `${dm['dmrStrip .dmrdot'].className} | ${dm['dmrStrip .dmrline'].innerHTML.replace(/<[^>]+>/g, '')}` : 'off');
	process.exit(process.exitCode || 0); // page timers keep running otherwise
})();
