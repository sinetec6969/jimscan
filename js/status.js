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
			['CPU temp', t == null ? '-' : `${pill(tl, `${t}°C / ${tF}°F`)}`],
			['Power / throttling', thrNow.length ? pill('bad', 'now: ' + thrNow.join(', ')) : thrBoot.length ? pill('warn', 'since boot: ' + thrBoot.join(', ')) : pill('good', 'none')],
			['Load (1/5/15 min)', esc((sy.load || []).join(' / '))],
			['Memory free', memPct == null ? '-' : `${gb(sy.mem_avail)} (${memPct.toFixed(0)}%)`],
			['Disk free', diskPct == null ? '-' : `${gb(sy.disk_free)} of ${gb(sy.disk_total)} (${diskPct.toFixed(0)}%)`],
			['Uptime', dur(sy.uptime_s)],
			['Kernel', esc(sy.kernel || '-')],
		])));
		// Radio interface
		const usb = s.usb || [];
		out.push(card('Radio interface (SHARI)', usb.every(u => u.present) ? 'good' : 'bad',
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
			['Linked / keyed', me.linked == null ? '-' : `${me.linked} linked${me.keyed ? ' · ' + pill('good', 'keyed') : ''}`],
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
		// Internet
		const il = net.dns && net.stats_api ? 'good' : 'bad';
		out.push(card('Internet / ASL services', il, kv([
			['DNS (register.allstarlink.org)', pill(net.dns ? 'good' : 'bad', net.dns ? 'resolves' : 'failed')],
			['stats.allstarlink.org', net.stats_api ? pill('good', `${net.stats_ms} ms`) : pill('bad', net.stats_error || 'unreachable')],
			['Checked', net.checked ? `${dur(Math.round(Date.now() / 1000 - net.checked))} ago` : '-'],
		])));
		return out;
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

	document.getElementById('favsSel').addEventListener('change', loadFavs);
	loadStatus();
	setInterval(loadStatus, 30000);
	favLoop();
})();
