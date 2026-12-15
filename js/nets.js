// JimScan Nets page. Renders On now / Up next / This week from data/nets.json in the station's time zone
// (Station page setting, passed as data-tz).
'use strict';
(function() {
	const page = document.getElementById('netsPage');
	const TZ = page.dataset.tz || 'America/New_York';
	const localNode = page.dataset.localnode;
	const canConnect = page.dataset.canconnect === 'true';
	const S = window.NetSched;
	const esc = s => jim.esc(s);
	const fmt = (ms, o) => new Intl.DateTimeFormat('en-US', {timeZone: TZ, ...o}).format(new Date(ms));
	const hm = ms => fmt(ms, {hour: 'numeric', minute: '2-digit'});
	// Short zone name at a given moment, e.g. "EST" / "EDT" / "CST" (or "GMT-5" where no abbreviation exists)
	const zab = ms => new Intl.DateTimeFormat('en-US', {timeZone: TZ, timeZoneName: 'short'})
		.formatToParts(new Date(ms)).find(p => p.type === 'timeZoneName')?.value || TZ;
	const STATUS = {organizer: ['good', 'organizer'], directory: ['warn', 'directory'], unverified: ['bad', 'unverified']};
	let nets = [], meta = {}, stats = {};

	function visible() {
		const all = document.getElementById('showUnverified').checked;
		return nets.filter(n => all || n.status === 'organizer');
	}

	function nodeButtons(n) {
		const node = n.nodes[0];
		let h = `<a href="http://stats.allstarlink.org/stats/${node}" target="stats">${n.nodes.map(esc).join(' / ')}</a>`;
		if(canConnect && localNode)
			h += ` <button type="button" data-act="monitor" data-node="${node}">Monitor</button>`
				+ `<button type="button" data-act="connect" data-node="${node}">Connect</button>`;
		return h;
	}

	function statLine(node) {
		const s = stats[node];
		if(!s || s.error)
			return '';
		const age = Math.round((Date.now() / 1000 - s.updated) / 60);
		return `<div class="row" style="margin-top:6px">`
			+ (s.keyed ? '<span class="pill good">keyed now</span>' : '<span class="pill">idle</span>')
			+ `<span class="pill">${s.linked} linked</span>`
			+ (age > 15 ? `<span class="pill warn">stats ${age} min old</span>` : '') + '</div>';
	}

	function card(o, mode) {
		const n = o.net, [cls, label] = STATUS[n.status] || ['', n.status];
		const when = mode === 'now'
			? `Until ${hm(o.end)}${n.duration_known ? '' : ' (approx.)'}`
			: `${fmt(o.start, {weekday: 'short'})} ${hm(o.start)} ${zab(o.start)}`;
		return `<div class="card${n.status === 'unverified' ? ' dim' : ''}">
<h3>${esc(n.name)}</h3>
<div class="row"><strong>${when}</strong><span class="muted">published ${esc(S.publishedLabel(n, o.start))}</span></div>
<div class="row" style="margin-top:6px">Node ${nodeButtons(n)}</div>
${statLine(n.nodes[0])}
<div class="row muted" style="margin-top:6px;font-size:12px"><span class="pill ${cls}">${label}</span>
<a href="${esc(n.source)}" target="_blank" rel="noopener">source</a>${n.notes ? ' &middot; ' + esc(n.notes) : ''}</div>
</div>`;
	}

	function render() {
		const now = Date.now();
		const list = visible();
		document.getElementById('clock').textContent = fmt(now, {weekday: 'short', hour: 'numeric', minute: '2-digit', timeZoneName: 'short'});
		const occ = S.allOccurrences(list, now - 6 * 3600e3, now + S.DAY);
		const on = occ.filter(o => o.start <= now && now < o.end);
		const next = occ.filter(o => o.start > now).slice(0, 8);
		document.getElementById('onNow').innerHTML = on.length ? on.map(o => card(o, 'now')).join('')
			: '<p class="muted">No scheduled nets right now.</p>';
		document.getElementById('upNext').innerHTML = next.map(o => card(o, 'next')).join('') || '<p class="muted">Nothing in the next 24 hours.</p>';

		// Weekly grid: Sunday-Saturday of the current week in TZ, DST-correct per occurrence.
		const ws = S.weekStart(now, TZ);
		const week = S.allOccurrences(list, ws, ws + 7 * S.DAY + 3600e3).filter(o => o.start >= ws && o.start < ws + 7 * S.DAY + 3600e3);
		const byDay = {};
		for(const o of week)
			(byDay[fmt(o.start, {weekday: 'short'})] ??= []).push(o);
		const today = fmt(now, {weekday: 'short'});
		document.getElementById('weekLabel').textContent = `(${fmt(ws, {month: 'short', day: 'numeric'})} – ${fmt(ws + 6 * S.DAY + 3600e3, {month: 'short', day: 'numeric'})}, ${TZ.replace(/_/g, ' ')})`;
		let t = '<table class="list"><thead><tr><th>Day</th><th>Time ' + esc(zab(now)) + '</th><th>Net</th><th>Node</th><th>Published</th></tr></thead><tbody>';
		for(const d of S.WD) {
			for(const [i, o] of (byDay[d] || []).entries()) {
				const past = o.end < now ? ' class="dim"' : '';
				t += `<tr${past}><td>${i === 0 ? `<strong${d === today ? ' style="color:var(--accent)"' : ''}>${d}</strong>` : ''}</td>`
					+ `<td>${hm(o.start)}</td><td>${esc(o.net.name)} <span class="pill ${(STATUS[o.net.status] || [''])[0]}">${o.net.status}</span></td>`
					+ `<td>${o.net.nodes.map(esc).join(' / ')}</td><td class="muted">${esc(S.publishedLabel(o.net, o.start))}</td></tr>`;
			}
		}
		document.getElementById('week').innerHTML = t + '</tbody></table>';
		document.getElementById('netsFoot').innerHTML = `${list.length} nets &middot; schedule verified ${esc(meta.updated)}`
			+ ` &middot; ${Object.entries(meta.status_help || {}).map(([k, v]) => `<b>${k}</b>: ${esc(v)}`).join(' &middot; ')}`;
		return [...on, ...next];
	}

	async function refreshStats(shown) {
		const nodes = [...new Set(shown.map(o => o.net.nodes[0]))].slice(0, 12);
		if(!nodes.length)
			return;
		try {
			const r = await jim.api(`/api/nodestats.php?nodes=${nodes.join(',')}`);
			stats = {...stats, ...r.nodes};
			render();
		} catch(e) { /* stats are optional */ }
	}

	async function act(btn) {
		const node = btn.dataset.node, mode = btn.dataset.act;
		const q = mode === 'connect'
			? `Connect node ${localNode} to ${node} (transceive)? You will be able to transmit into this net.`
			: `Monitor ${node} on node ${localNode} (receive only)?`;
		if(!confirm(q))
			return;
		const body = new URLSearchParams({remotenode: node, button: mode, localnode: localNode,
			perm: 'false', autodisc: 'false', automondisc: 'false'});
		const r = await fetch(jim.base() + '/astapi/connect.php', {method: 'POST', body, credentials: 'same-origin'});
		jim.toast((await r.text()).trim().slice(0, 200) || `HTTP ${r.status}`, 4000);
	}

	page.addEventListener('click', e => {
		const b = e.target.closest('button[data-act]');
		if(b)
			act(b);
	});
	document.getElementById('showUnverified').addEventListener('change', render);

	fetch(jim.base() + '/data/nets.json', {cache: 'no-cache'}).then(r => r.json()).then(d => {
		meta = d;
		nets = d.nets;
		refreshStats(render());
		setInterval(render, 30000);
		setInterval(() => refreshStats(render()), 120000);
	}).catch(e => {
		document.getElementById('onNow').innerHTML = `<p class="error">Could not load nets.json: ${esc(e.message)}</p>`;
	});
})();
