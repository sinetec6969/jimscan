// JimScan Scan page: DMR hotspot strip (Pi-Star + BrandMeister), from api/dmr.php. Read-only.
// Collapsed: one line (BM master, talkgroups, last heard, or who is talking now). Tap to open the details.
'use strict';
(function() {
	const box = document.getElementById('dmrStrip');
	if(!box)
		return;
	const esc = s => jim.esc(s);
	const line = box.querySelector('.dmrline'), body = box.querySelector('.dmrbody'), dot = box.querySelector('.dmrdot');
	const KEY = 'jimscan.dmrStrip';
	const LVL = {good: 'OK', warn: 'Check', bad: 'Problem'};

	if(localStorage.getItem(KEY) === 'open')
		box.open = true;
	box.addEventListener('toggle', () => localStorage.setItem(KEY, box.open ? 'open' : 'closed'));

	const pill = (lvl, txt) => `<span class="pill ${lvl}">${esc(txt)}</span>`;
	const ago = t => {
		if(!t) return '';
		const s = Math.max(0, Math.round(Date.now() / 1000 - t));
		return s < 60 ? 'just now' : s < 3600 ? `${Math.round(s / 60)} min ago` : s < 86400 ? `${Math.round(s / 3600)} h ago`
			: `${Math.round(s / 86400)} d ago`;
	};
	const tgName = (d, tg) => (d.tg_names || {})[tg] || '';
	const tg = (d, n, full) => {
		const nm = tgName(d, n);
		return `<span class="tg" title="${esc(nm)}">TG ${esc(n)}</span>` + (full && nm ? ` <span class="muted">${esc(nm)}</span>` : '');
	};

	// The talkgroups BrandMeister will send to the hotspot, most relevant first
	function talkgroups(b) {
		const out = [];
		if(b.auto_static)
			out.push({tg: b.auto_static, kind: 'auto-static', hint: 'the last talkgroup keyed up on; it stays until another one is'});
		for(const s of b.dynamic || [])
			out.push({tg: s.tg, kind: 'dynamic', hint: 'linked by keying up; drops after 15 min without local traffic'});
		for(const s of b.timed || [])
			out.push({tg: s.tg, kind: 'timed', hint: 'linked on a schedule'});
		for(const s of b.static || [])
			out.push({tg: s.tg, kind: 'static', hint: 'always linked'});
		return out;
	}

	function summary(d) {
		const b = d.bm || {}, p = d.pistar || {};
		if(d.level === 'bad' && d.problems && d.problems.length)
			return `<span class="dmrprob">${esc(d.problems[0])}</span>`;
		const now = (d.heard || []).concat(d.local || []).find(h => h.active);
		if(now)
			return `<span class="dmrlive">▶ ${esc(now.call)}</span> on ${now.tg ? tg(d, now.tg) : esc(now.target)}`
				+ (now.src === 'RF' || (d.local || []).includes(now) ? ' <span class="muted">(local RF)</span>' : '');
		const parts = [];
		if(b.master)
			parts.push(`BM ${esc(b.master)}`);
		else if(p.master)
			parts.push(esc(p.master.replace(/\.\.$/, '…')));
		const tgs = talkgroups(b);
		const main = tgs.filter(t => t.kind !== 'static');
		if(main.length)
			parts.push(main.map(t => `${tg(d, t.tg)} <span class="muted">${esc(t.kind === 'auto-static' ? 'auto' : t.kind)}</span>`).join(', '));
		const st = tgs.filter(t => t.kind === 'static');
		if(st.length)
			parts.push(`static ${st.map(t => tg(d, t.tg)).join(', ')}`);
		const h = (d.heard || [])[0];
		if(h)
			parts.push(`heard <b>${esc(h.call)}</b>${h.tg ? ' on ' + esc(h.tg) : ''} ${esc(ago(h.at))}`);
		if(!parts.length && d.problems && d.problems.length)
			return `<span class="dmrprob">${esc(d.problems[0])}</span>`;
		return parts.join(' <span class="sep">·</span> ');
	}

	function heardTable(d, rows, local) {
		if(!rows.length)
			return `<p class="muted">${local ? 'No local RF activity in the Pi-Star\'s list.' : 'Nothing heard yet.'}</p>`;
		return '<table class="list"><thead><tr><th>When</th><th>Call</th><th>Target</th><th>Dur</th><th>'
			+ (local ? 'BER / RSSI' : 'Loss / BER') + '</th></tr></thead><tbody>'
			+ rows.map(h => `<tr${h.active ? ' class="live"' : ''}><td title="${esc(h.time_raw)}">${h.active ? pill('good', 'on air') : esc(ago(h.at) || h.time_raw)}</td>`
				+ `<td><a href="https://www.qrz.com/db/${encodeURIComponent(h.call)}" target="qrz">${esc(h.call)}</a></td>`
				+ `<td>${h.tg ? tg(d, h.tg, true) : esc(h.target)}${h.slot ? ` <span class="muted">TS${h.slot}</span>` : ''}</td>`
				+ `<td>${h.active ? esc(h.active_text || '') : h.stuck ? '<span class="muted" title="Pi-Star never logged the end of this transmission">unfinished</span>' : h.dur == null ? '-' : esc(h.dur) + ' s'}</td>`
				+ `<td>${esc(local ? [h.ber, h.rssi].filter(Boolean).join(' / ') : [h.loss, h.ber].filter(Boolean).join(' / ')) || '-'}</td></tr>`).join('')
			+ '</tbody></table>';
	}

	function details(r) {
		const d = r.dmr, b = d.bm || {}, p = d.pistar || {};
		const kv = rows => '<dl class="kv">' + rows.filter(Boolean).map(([k, v]) => `<dt>${esc(k)}</dt><dd>${v}</dd>`).join('') + '</dl>';
		const tgs = talkgroups(b);
		let out = '';
		if(d.problems && d.problems.length)
			out += '<ul class="dmrproblems">' + d.problems.map(x => `<li>${pill(d.level, LVL[d.level])} ${esc(x)}</li>`).join('') + '</ul>';
		out += '<div class="dmrcols"><section><h4>Talkgroups</h4>'
			+ (!d.hotspot_id ? '<p class="muted">Set the hotspot ID on the Station page to see BrandMeister talkgroups.</p>'
				: b.error && !b.static ? `<p class="muted">${esc(b.error)}</p>`
				: !tgs.length ? '<p class="muted">None linked. Key up on a talkgroup to link it.</p>'
				: '<ul class="tglist">' + tgs.map(t => `<li title="${esc(t.hint)}">${tg(d, t.tg, true)} <span class="pill">${esc(t.kind)}</span></li>`).join('') + '</ul>')
			+ (b.blocked && b.blocked.length ? `<p class="muted">Blocked: ${b.blocked.map(x => esc(x.tg)).join(', ')}</p>` : '')
			+ '<p class="muted small">From BrandMeister. Pi-Star\'s own BrandMeister panel can show "None" here: it uses an API BM retired.</p>'
			+ '</section>';
		out += '<section><h4>Last heard (network)</h4>' + heardTable(d, d.heard || [], false)
			+ ((d.local || []).length ? '<h4>Local RF</h4>' + heardTable(d, d.local, true) : '') + '</section>';
		const freq = p.tx_mhz ? (p.tx_mhz === p.rx_mhz ? `${p.tx_mhz.toFixed(4)} MHz simplex` : `Tx ${p.tx_mhz.toFixed(4)} / Rx ${(p.rx_mhz || 0).toFixed(4)} MHz`) : '-';
		const slots = p.slots ? Object.entries(p.slots).filter(([, on]) => on).map(([k]) => k).join(', ') || 'none' : '-';
		out += '<section><h4>Hotspot</h4>' + kv([
			['Pi-Star', p.reachable ? pill('good', p.ms != null ? `reachable, ${p.ms} ms` : 'reachable') : pill('bad', 'unreachable')],
			p.reachable ? ['DMR network', pill(p.dmr_net === 'on' ? 'good' : 'bad', p.dmr_net === 'on' ? 'connected' : 'down')] : null,
			p.trx ? ['Modem', pill(p.trx_state === 'alert' ? 'warn' : p.trx_state === 'on' ? 'good' : '', p.trx)] : null,
			p.tx_mhz ? ['Frequency', esc(freq)] : null,
			p.cc != null ? ['Color code / slots', `CC${esc(p.cc)} · ${esc(slots)}`] : null,
			p.fw ? ['Firmware', esc(p.fw)] : null,
			b.status_text ? ['BrandMeister', `${esc(b.status_text)}${b.master ? ` on master ${esc(b.master)}` : ''}`] : null,
			b.last_seen ? ['BM last heard it', esc(ago(b.last_seen))] : null,
			d.hotspot_id ? ['Hotspot ID', esc(d.hotspot_id)] : null,
		]) + '<p class="dmrlinks">'
			+ (r.pistar_url ? `<a href="${esc(r.pistar_url)}" target="pistar">Pi-Star dashboard</a> · ` : '')
			+ (d.hotspot_id ? `<a href="https://brandmeister.network/?page=device&amp;id=${encodeURIComponent(d.hotspot_id)}" target="bm">BrandMeister</a> · ` : '')
			+ `<a href="${esc(jim.base())}/status.php">Status</a></p>`
			+ (b.location_default ? '<p class="muted small">BrandMeister shows this hotspot at Pi-Star\'s default location (lat 50, lon −3, in Wales). '
				+ 'Set your latitude and longitude in Pi-Star\'s Configuration page.</p>' : '')
			+ '</section></div>';
		return out;
	}

	function render(r) {
		if(!r.enabled) {
			box.hidden = true;
			return;
		}
		box.hidden = false;
		const d = r.dmr;
		if(!d) {
			dot.className = 'dmrdot warn';
			line.innerHTML = esc(r.error || 'Waiting for the first check (up to 30 s)…');
			body.innerHTML = '';
			return;
		}
		const stale = r.age_s != null && r.age_s > 120;
		const lvl = stale && d.level === 'good' ? 'warn' : d.level;
		dot.className = 'dmrdot ' + lvl;
		dot.title = LVL[lvl];
		box.classList.toggle('onair', d.level !== 'bad' && (d.heard || []).concat(d.local || []).some(h => h.active));
		line.innerHTML = summary(d) + (stale ? ` <span class="pill warn">collector stale: ${esc(Math.round(r.age_s / 60))} min</span>` : '');
		line.classList.remove('muted');
		body.innerHTML = details(r);
	}

	async function poll() {
		if(document.hidden)
			return;
		try {
			render(await jim.api('/api/dmr.php'));
		} catch(e) {
			dot.className = 'dmrdot warn';
			line.textContent = 'DMR status unavailable: ' + e.message;
		}
	}

	poll();
	setInterval(poll, 15000);
	document.addEventListener('visibilitychange', () => { if(!document.hidden) poll(); });
})();
