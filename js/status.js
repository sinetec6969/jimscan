// JimScan Status page: renders collector snapshot cards and favorites health.
'use strict';
(function() {
	const esc = s => jim.esc(s);
	const RANK = {good: 0, warn: 1, bad: 2};
	const worst = levels => levels.reduce((a, b) => RANK[b] > RANK[a] ? b : a, 'good');
	const gb = b => b == null ? '-' : (b / 1073741824).toFixed(1) + ' GB';
	const dur = s => {
		if(s == null) return '-';
		const d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
		return d ? `${d}d ${h}h` : h ? `${h}h ${m}m` : `${m}m`;
	};
	const pill = (lvl, txt) => `<span class="pill ${lvl}">${esc(txt)}</span>`;
	const kv = rows => '<dl class="kv">' + rows.filter(Boolean).map(([k, v]) => `<dt>${esc(k)}</dt><dd>${v}</dd>`).join('') + '</dl>';
	const card = (title, lvl, body) => ({lvl, html: `<div class="card"><div class="row"><h3 class="grow">${esc(title)}</h3>${pill(lvl, {good: 'OK', warn: 'Check', bad: 'Problem'}[lvl])}</div>${body}</div>`});

	function build(s) {
		const out = [];
		const sy = s.system || {};
		// Pi
		const t = sy.cpu_temp_c, tF = t == null ? null : Math.round(t * 1.8 + 32);
		const tl = t == null ? 'warn' : t < 70 ? 'good' : t < 80 ? 'warn' : 'bad';
		const thrNow = sy.throttle_now || [], thrBoot = sy.throttle_since_boot || [];
		const thl = thrNow.length ? 'bad' : thrBoot.length ? 'warn' : 'good';
		const diskPct = sy.disk_total ? 100 * sy.disk_free / sy.disk_total : null;
		const dl = diskPct == null ? 'warn' : diskPct < 5 ? 'bad' : diskPct < 10 ? 'warn' : 'good';
		const memPct = sy.mem_total ? 100 * sy.mem_avail / sy.mem_total : null;
		const ml = memPct == null ? 'warn' : memPct < 10 ? 'warn' : 'good';
		const ll = sy.load && sy.load[0] > (sy.cpus || 4) ? 'warn' : 'good';
		out.push(card(`Raspberry Pi (${sy.hostname || '?'})`, worst([tl, thl, dl, ml, ll]), kv([
			['CPU temp', (t == null ? '-' : `${pill(tl, `${t}°C / ${tF}°F`)}`) + '<span class="sparkslot" data-spark="temp"></span>'],
			['Power / throttling', thrNow.length ? pill('bad', 'now: ' + thrNow.join(', ')) : thrBoot.length ? pill('warn', 'since boot: ' + thrBoot.join(', ')) : pill('good', 'none')],
			['Load (1/5/15 min)', esc((sy.load || []).join(' / '))],
			['Memory free', memPct == null ? '-' : `${gb(sy.mem_avail)} (${memPct.toFixed(0)}%)`],
			['Disk free', diskPct == null ? '-' : `${gb(sy.disk_free)} of ${gb(sy.disk_total)} (${diskPct.toFixed(0)}%)`],
			['Uptime', dur(sy.uptime_s)],
			['Kernel', esc(sy.kernel || '-')],
		])));
		// Radio interface
		const usb = s.usb || [];
		out.push(card('Radio interface', usb.every(u => u.present) ? 'good' : 'bad',
			kv(usb.map(u => [u.name, u.present ? pill('good', 'connected') : pill('bad', 'missing')]))));
		// Services
		const sv = s.services || {};
		out.push(card('Services', Object.values(sv).every(v => v === 'active') ? 'good' : 'bad',
			kv(Object.entries(sv).map(([k, v]) => [k, pill(v === 'active' ? 'good' : 'bad', v)]))));
		// AllStarLink
		const a = s.asterisk || {}, net = s.network || {}, me = net.my_node || {};
		const reg = a.registry_error ? 'warn' : a.registered ? 'good' : 'bad';
		const updAge = me.updated_at ? Math.round((Date.now() - Date.parse(me.updated_at)) / 60000) : null;
		const rep = updAge == null ? 'warn' : updAge <= 15 ? 'good' : 'warn';
		const adb = a.astdb_age_s == null ? 'warn' : a.astdb_age_s < 2 * 86400 ? 'good' : 'warn';
		out.push(card(`AllStarLink node ${a.node || ''}`, worst([reg, rep, adb]), kv([
			['Registration', a.registry_error ? pill('warn', 'unknown') + ` <span class="muted">${esc(a.registry_error)}</span>`
				: pill(reg, a.registered ? 'registered' : 'not registered')],
			...(a.registration_raw || []).map(l => ['', `<small class="muted">${esc(l)}</small>`]),
			['Asterisk uptime', dur(a.asterisk_uptime_s)],
			['Network sees node', updAge == null ? '-' : pill(rep, updAge <= 1 ? 'reporting now' : `last report ${updAge} min ago`)],
			['Linked / keyed', (me.linked == null ? '-' : `${me.linked} linked${me.keyed ? ' · ' + pill('good', 'keyed') : ''}`)
				+ '<span class="sparkslot" data-spark="links"></span>'],
			['Registered (7 days)', '<span class="sparkslot" data-spark="reg">-</span>'],
			['Airtime since restart', me.tx_pct == null ? '-' : `${me.tx_pct}%`],
			['Node database', a.astdb_age_s == null ? '-' : pill(adb, `${(a.astdb_nodes || 0).toLocaleString()} nodes, ${dur(a.astdb_age_s)} old`)],
			a.node ? ['Public stats', `<a href="http://stats.allstarlink.org/stats/${esc(a.node)}" target="stats">stats.allstarlink.org</a>`] : null,
		])));
		// Tailscale
		const ts = s.tailscale || {};
		out.push(card('Tailscale', ts.ok ? 'good' : 'bad', kv([
			['State', pill(ts.ok ? 'good' : 'bad', ts.state || ts.error || 'unknown')],
			['Name', esc(ts.dns_name || '-')],
			ts.ips ? ['Addresses', esc(ts.ips.join(', '))] : null,
			['Devices online', ts.peers_total == null ? '-' : `${ts.peers_online} of ${ts.peers_total}`],
		])));
		// DMR hotspot (Pi-Star + BrandMeister; tools/jimscan_dmr.py)
		if(s.dmr)
			out.push(dmrCard(s.dmr));
		// Internet
		const il = net.dns && net.stats_api ? 'good' : 'bad';
		out.push(card('Internet / ASL services', il, kv([
			['DNS (register.allstarlink.org)', pill(net.dns ? 'good' : 'bad', net.dns ? 'resolves' : 'failed')],
			['stats.allstarlink.org', net.stats_api ? pill('good', `${net.stats_ms} ms`) : pill('bad', net.stats_error || 'unreachable')],
			['Checked', net.checked ? `${dur(Math.round(Date.now() / 1000 - net.checked))} ago` : '-'],
		])));
		return out;
	}

	function dmrCard(d) {
		const p = d.pistar || {}, b = d.bm || {}, names = d.tg_names || {};
		const ago = t => t ? dur(Math.max(0, Math.round(Date.now() / 1000 - t))) + ' ago' : '-';
		const tg = n => `TG ${esc(n)}` + (names[n] ? ` <span class="muted">${esc(names[n])}</span>` : '');
		const tgs = [
			...(b.auto_static ? [`${tg(b.auto_static)} (auto-static)`] : []),
			...(b.dynamic || []).map(x => `${tg(x.tg)} (dynamic)`),
			...(b.timed || []).map(x => `${tg(x.tg)} (timed)`),
			...(b.static || []).map(x => `${tg(x.tg)} (static)`),
		];
		const h = (d.heard || [])[0];
		const lvl = d.level || 'warn';
		return card('DMR hotspot', lvl, kv([
			['Pi-Star', p.reachable ? pill('good', `reachable${p.ms != null ? `, ${p.ms} ms` : ''}`) : pill('bad', p.error || 'unreachable')],
			p.reachable ? ['DMR network', pill(p.dmr_net === 'on' ? 'good' : 'bad', p.dmr_net === 'on' ? 'connected' : 'down')] : null,
			p.trx ? ['Modem', esc(p.trx)] : null,
			p.tx_mhz ? ['Frequency', `${p.tx_mhz.toFixed(4)} MHz · CC${esc(p.cc ?? '?')}`] : null,
			['BrandMeister', !d.hotspot_id ? '<span class="muted">no hotspot ID set</span>' : b.error ? pill('warn', b.error)
				: `${esc(b.status_text || '?')}${b.master ? ` · master ${esc(b.master)}` : ''}`],
			b.last_seen ? ['BM last heard it', ago(b.last_seen)] : null,
			...tgs.map((t, i) => [i ? '' : 'Talkgroups', t]),
			d.hotspot_id && !tgs.length && !b.error ? ['Talkgroups', '<span class="muted">none linked</span>'] : null,
			h ? ['Last heard', `${esc(h.call)}${h.tg ? ` on TG ${esc(h.tg)}` : ''}, ${ago(h.at)}`] : null,
			...(d.problems || []).map(x => ['', `<small class="muted">${esc(x)}</small>`]),
		]));
	}

	async function loadStatus() {
		const err = document.getElementById('statusErr');
		try {
			const r = await jim.api('/api/status.php');
			const s = r.status, cards = build(s);
			const stale = s.age_s > 120;
			let lvl = worst(cards.map(c => c.lvl));
			if(stale)
				lvl = worst([lvl, 'warn']);
			document.getElementById('statusCards').innerHTML = cards.map(c => c.html).join('');
			fillSparks();
			const o = document.getElementById('overall');
			o.className = 'pill ' + lvl;
			o.textContent = {good: 'All good', warn: 'Needs a look', bad: 'Problem'}[lvl];
			document.getElementById('statusAge').textContent = stale ? `collector stale: last run ${dur(s.age_s)} ago` : `updated ${s.age_s}s ago`;
			err.innerHTML = '';
		} catch(e) {
			err.innerHTML = `<div class="card"><span class="pill bad">Status unavailable</span> ${esc(e.message)}</div>`;
		}
	}

	const CLS = {ACTIVE: 'good', QUIET: 'warn', REGISTERED: 'warn', RETIRED: 'bad', UNKNOWN: ''};
	async function loadFavs() {
		const sel = document.getElementById('favsSel');
		const q = sel.value ? `?favsfile=${encodeURIComponent(sel.value)}` : '';
		try {
			const r = await jim.api('/api/favhealth.php' + q);
			if(!sel.options.length) {
				sel.innerHTML = r.paths.map((p, i) => `<option value="${esc(p)}"${r.files[i] === r.file ? ' selected' : ''}>${esc(r.files[i])}</option>`).join('');
			}
			document.getElementById('favsSummary').textContent = Object.entries(r.counts).map(([k, v]) => `${v} ${k.toLowerCase()}`).join(' · ')
				+ (r.pending ? ` · checking ${r.pending} more…` : '');
			const rows = r.nodes.sort((a, b) => (RANK[CLS[b.class]] ?? -1) - (RANK[CLS[a.class]] ?? -1));
			document.getElementById('favsHealth').innerHTML = '<table class="list"><thead><tr><th>Node</th><th>Label</th><th>Status</th><th>Linked</th><th>Airtime</th></tr></thead><tbody>'
				+ rows.map(n => `<tr><td><a href="http://stats.allstarlink.org/stats/${esc(n.node)}" target="stats">${esc(n.node)}</a></td>`
					+ `<td>${esc(n.call)} ${esc(n.label)}</td><td>${n.class === 'UNKNOWN' ? '<span class="muted">checking…</span>' : pill(CLS[n.class], n.class.toLowerCase())}${n.keyed ? ' ' + pill('good', 'keyed') : ''}</td>`
					+ `<td>${n.linked ?? '-'}</td><td>${n.tx_pct == null ? '-' : n.tx_pct + '%'}</td></tr>`).join('') + '</tbody></table>';
			return r.pending;
		} catch(e) {
			document.getElementById('favsHealth').innerHTML = `<p class="error">${esc(e.message)}</p>`;
			return 0;
		}
	}

	async function favLoop() {
		const pending = await loadFavs();
		setTimeout(favLoop, pending ? 10000 : 120000); // fill quickly at first, then slowly
	}

	// ---- History (api/history.php; the collector samples every 5 minutes) ----
	let hist = null, hist7 = null, days = 7;
	const pct = (u, d) => u[d].pct == null ? '-' : `${u[d].pct}%`;
	const regState = p => p.reg_avg == null ? null : p.reg_avg >= 1 ? 'good' : p.reg_avg <= 0 ? 'bad' : 'part';
	const fmtPct = v => v == null ? 'no data' : v >= 1 ? 'yes' : v <= 0 ? 'no' : `${Math.round(100 * v)}% of the time`;

	function fillSparks() {
		if(!hist7 || hist7.empty)
			return;
		const se = hist7.series;
		for(const el of document.querySelectorAll('.sparkslot')) {
			const k = el.dataset.spark;
			if(k === 'temp')
				el.innerHTML = ' ' + jimCharts.spark(se.map(p => ({t: p.t, v: p.temp})), {label: 'CPU temperature, last 7 days'});
			else if(k === 'links')
				el.innerHTML = ' ' + jimCharts.spark(se.map(p => ({t: p.t, v: p.links})), {label: 'Links, last 7 days'});
			else if(k === 'reg') {
				const u = hist7.uptime.registered['7'];
				const lvl = u.pct == null ? 'warn' : u.pct >= 99 ? 'good' : u.pct >= 95 ? 'warn' : 'bad';
				el.innerHTML = u.pct == null ? '-' : pill(lvl, `${u.pct}%`) + ` <span class="muted">of the time</span>`;
			}
		}
	}

	function tiles(h) {
		const u = h.uptime, cov = u.registered['30'].coverage;
		const tile = (label, val, sub) => `<div class="card tile"><div class="muted">${label}</div><div class="big">${val}</div><div class="muted">${sub}</div></div>`;
		document.getElementById('uptimeTiles').innerHTML =
			tile('Registered, last 7 days', pct(u.registered, '7'), `30 days: ${pct(u.registered, '30')}`)
			+ tile('Internet reachable, last 7 days', pct(u.internet, '7'), `30 days: ${pct(u.internet, '30')}`)
			+ tile('History recorded', `${u.registered['30'].samples.toLocaleString()}`, `samples, ${cov}% of the last 30 days`);
	}

	function table(h) {
		const byDay = {};
		for(const p of h.series) {
			const k = new Date(p.t * 1000).toLocaleDateString([], {weekday: 'short', month: 'short', day: 'numeric'});
			const d = byDay[k] ??= {tmin: Infinity, tmax: -Infinity, regN: 0, regUp: 0, links: 0, n: 0};
			if(p.temp != null) {
				d.tmin = Math.min(d.tmin, p.temp);
				d.tmax = Math.max(d.tmax, p.temp_max ?? p.temp);
			}
			if(p.reg_avg != null) {
				d.regN += p.n;
				d.regUp += p.reg_avg * p.n;
			}
			d.links = Math.max(d.links, p.links || 0);
			d.n += p.n;
		}
		document.getElementById('histTable').innerHTML = '<table class="list"><thead><tr><th>Day</th><th>CPU °C (min–max)</th>'
			+ '<th>Registered</th><th>Most links</th><th>Samples</th></tr></thead><tbody>'
			+ Object.entries(byDay).reverse().map(([k, d]) => `<tr><td>${esc(k)}</td><td>${d.tmin === Infinity ? '-' : `${d.tmin}–${d.tmax}`}</td>`
				+ `<td>${d.regN ? Math.round(1000 * d.regUp / d.regN) / 10 + '%' : '-'}</td><td>${d.links}</td><td>${d.n}</td></tr>`).join('')
			+ '</tbody></table>';
	}

	function charts(h) {
		const o = {from: h.from, to: h.now, bucket: h.bucket};
		const se = h.series;
		jimCharts.line(document.getElementById('chTemp'), se.map(p => ({t: p.t, v: p.temp,
			tip: p.temp == null ? 'no data' : `average ${p.temp} °C, highest ${p.temp_max} °C`})),
			{...o, fmt: v => v + '°', refs: [{v: 80, label: '80 °C throttles'}], min: 30, label: 'CPU temperature'});
		jimCharts.strip(document.getElementById('chReg'), se.map(p => ({t: p.t, s: regState(p),
			tip: 'registered: ' + fmtPct(p.reg_avg)})), {...o, label: 'Registration'});
		jimCharts.strip(document.getElementById('chNet'), se.map(p => ({t: p.t, s: p.net_min == null ? null : p.net_min ? 'good' : 'bad',
			tip: p.net_min == null ? 'no data' : p.net_min ? 'reachable' : 'unreachable at least once'})), {...o, label: 'Internet'});
		jimCharts.line(document.getElementById('chLinks'), se.map(p => ({t: p.t, v: p.links,
			tip: p.links == null ? 'no data' : `up to ${p.links} links`})), {...o, min: 0, fmt: String, label: 'Links'});
		const last = [...se].reverse().find(p => p.temp != null);
		document.getElementById('tempNow').textContent = last ? `(${h.days} days)` : '';
	}

	async function loadHistory() {
		try {
			const h = await jim.api(`/api/history.php?a=station&days=${days}`);
			if(h.empty) {
				document.getElementById('histNote').textContent = h.note;
				return;
			}
			hist = h;
			if(days === 7)
				hist7 = h;
			else if(!hist7)
				hist7 = await jim.api('/api/history.php?a=station&days=7');
			tiles(h);
			charts(h);
			table(h);
			fillSparks();
			document.getElementById('histNote').textContent = `one sample every 5 minutes, shown ${h.bucket === 3600 ? 'hourly' : 'every 4 hours'}`;
		} catch(e) {
			document.getElementById('histNote').textContent = 'History unavailable: ' + e.message;
		}
	}
	document.querySelectorAll('.seg button[data-days]').forEach(b => b.addEventListener('click', () => {
		days = +b.dataset.days;
		document.querySelectorAll('.seg button').forEach(x => x.classList.toggle('on', x === b));
		loadHistory();
	}));
	let rz;
	window.addEventListener('resize', () => { clearTimeout(rz); rz = setTimeout(() => hist && charts(hist), 200); });
	setInterval(loadHistory, 300000);
	loadHistory();

	document.getElementById('favsSel').addEventListener('change', loadFavs);
	loadStatus();
	setInterval(loadStatus, 30000);
	favLoop();
})();
