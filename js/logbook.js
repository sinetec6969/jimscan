// JimScan Logbook page.
'use strict';
(function() {
	const $ = id => document.getElementById(id);
	const esc = s => jim.esc(s);
	const form = $('qsoForm');
	const F = name => form.elements[name];
	const H = {'X-JimScan': '1'};
	let settings = {}, offset = 0, total = 0, lastLookup = '', lookupTimer = null;
	const LOOKUP_FIELDS = {name: 'name', qth: 'qth', state: 'state', country: 'country', gridsquare: 'grid'};

	const utcNow = () => {
		const d = new Date();
		return {date: d.toISOString().slice(0, 10), time: d.toISOString().slice(11, 16)};
	};
	const fmtDate = d => d ? `${d.slice(0, 4)}-${d.slice(4, 6)}-${d.slice(6, 8)}` : '';
	const fmtTime = t => t ? `${t.slice(0, 2)}:${t.slice(2, 4)}` : '';

	function setNow() {
		const n = utcNow();
		F('qso_date').value = n.date;
		F('time_on').value = n.time;
	}

	function clearForm(prefill = {}) {
		form.reset();
		F('qso_id').value = '';
		F('via').value = settings.default_via || 'AllStar';
		F('mode').value = settings.default_mode || 'FM';
		F('band').value = settings.default_band || '';
		setNow();
		for(const [k, v] of Object.entries(prefill))
			if(form.elements[k] && v)
				form.elements[k].value = v;
		$('formTitle').textContent = 'New contact';
		$('dupeWarn').innerHTML = '';
		$('callHint').innerHTML = '';
		$('lookupStatus').textContent = '';
		$('lookupMeta').textContent = '';
		lastLookup = '';
		if(F('call').value)
			lookup(F('call').value);
		else
			F('call').focus();
	}

	// Lookup fills only empty fields, so anything typed by hand is kept.
	async function lookup(call, fresh = false) {
		call = call.trim().toUpperCase();
		if(call.length < 3 || (call === lastLookup && !fresh))
			return;
		lastLookup = call;
		$('lookupStatus').textContent = 'Looking up…';
		try {
			const r = await jim.api(`/api/lookup.php?call=${encodeURIComponent(call)}${fresh ? '&fresh=1' : ''}`);
			if(F('call').value.trim().toUpperCase() !== call)
				return; // user kept typing
			if(!r.ok) {
				$('lookupStatus').innerHTML = `<span class="pill warn">${esc(call)} not found</span>`;
				return;
			}
			for(const [field, key] of Object.entries(LOOKUP_FIELDS))
				if(!F(field).value && r[key])
					F(field).value = r[key];
			$('lookupStatus').innerHTML = `<span class="pill good">${esc(r.call)}</span> ${esc(r.name || '')}`;
			$('lookupMeta').textContent = [r.provider && `via ${r.provider}${r.cached ? ' (cached)' : ''}`,
				r.class && `class ${r.class}`, r.expires && `expires ${r.expires}`, r.partial && 'partial record'].filter(Boolean).join(' · ');
		} catch(e) {
			$('lookupStatus').innerHTML = `<span class="pill bad">lookup failed</span> ${esc(e.message)}`;
		}
		checkDupes();
	}

	async function checkDupes() {
		const call = F('call').value.trim();
		if(call.length < 3 || !F('qso_date').value)
			return;
		const q = new URLSearchParams({a: 'dupes', call, qso_date: F('qso_date').value, band: F('band').value, id: F('qso_id').value || 0});
		try {
			const r = await jim.api(`/api/log.php?${q}`);
			$('dupeWarn').innerHTML = r.dupes.length ? `<div class="warnbox">Already logged ${esc(call.toUpperCase())} today on this band: `
				+ r.dupes.map(d => `${fmtTime(d.time_on)}Z ${esc(d.mode || '')} ${esc(d.via || '')}`).join(', ') + '</div>' : '';
		} catch(e) { /* advisory only */ }
	}

	async function save(ev) {
		ev.preventDefault();
		const data = Object.fromEntries(new FormData(form));
		try {
			const r = await jim.api('/api/log.php?a=save', {method: 'POST', headers: {...H, 'Content-Type': 'application/json'}, body: JSON.stringify(data)});
			jim.toast(`Saved ${r.qso.call}${r.dupes.length ? ' (duplicate warning)' : ''}`);
			clearForm({via: data.via, mode: data.mode, freq: data.freq, band: data.band});
			loadList(true);
		} catch(e) {
			jim.toast(`Not saved: ${e.message}`, 5000);
		}
	}

	// The Scan page's Log link and the Nets page's check-in pass context, not a callsign: on a hub or a net the
	// node's owner is usually not the station you worked.
	function hint(p) {
		const owner = (p.get('owner') || '').toUpperCase(), net = p.get('netname');
		let h = '';
		if(net)
			h = `Net check-in: <b>${esc(net)}</b>. Enter the net control station's call.`;
		else if(owner && /^[A-Z0-9/]{3,15}$/.test(owner))
			h = `Node ${esc(p.get('node') || '')} belongs to <b>${esc(owner)}</b>. On a hub or a net that's usually not who you worked:`
				+ ` enter the call you heard, or <button type="button" id="useOwner">Use ${esc(owner)}</button>`;
		$('callHint').innerHTML = h ? `<p class="muted">${h}</p>` : '';
		$('useOwner')?.addEventListener('click', () => { F('call').value = owner; $('callHint').innerHTML = ''; lookup(owner); });
	}

	const QRZ = {ok: ['good', '✓ QRZ', 'On QRZ Logbook'], dupe: ['good', '✓ QRZ', 'QRZ Logbook already had this contact'],
		changed: ['warn', 'QRZ: changed', 'Edited since it was uploaded'], fail: ['bad', 'QRZ: failed', '']};
	function qrzCell(q) {
		if(!settings.qrz_logbook_configured)
			return '';
		const [cls, label, title] = QRZ[q.qrz_status] || ['', '', ''];
		const btn = q.qrz_status === 'ok' || q.qrz_status === 'dupe' ? ''
			: `<button type="button" data-qrz="${q.qso_id}">${q.qrz_status ? 'Retry' : 'Upload'}</button>`;
		return (label ? `<span class="pill ${cls}" title="${esc(q.qrz_error || title)}">${label}</span>` : '') + btn;
	}

	function row(q) {
		const where = [q.qth, q.state, q.country !== 'United States' ? q.country : ''].filter(Boolean).join(', ');
		const how = [q.via, q.asl_node && `node ${q.asl_node}`, q.band, q.mode, q.freq && `${q.freq} MHz`].filter(Boolean).join(' · ');
		return `<tr><td>${fmtDate(q.qso_date)}<br><small class="muted">${fmtTime(q.time_on)}Z</small></td>`
			+ `<td><strong>${esc(q.call)}</strong><br><small class="muted">${esc(q.name || '')}</small></td>`
			+ `<td>${esc(where)}${q.gridsquare ? ` <small class="muted">${esc(q.gridsquare)}</small>` : ''}</td>`
			+ `<td><small>${esc(how)}</small></td>`
			+ `<td><small>${esc([q.rst_sent, q.rst_rcvd].filter(Boolean).join(' / '))}</small></td>`
			+ `<td><small>${esc(q.comment || '')}</small></td>`
			+ `<td class="actions">${qrzCell(q)}<button type="button" data-edit="${q.qso_id}">Edit</button><button type="button" data-del="${q.qso_id}" data-call="${esc(q.call)}">Delete</button></td></tr>`;
	}

	async function loadList(reset) {
		if(reset)
			offset = 0;
		const q = new URLSearchParams({a: 'list', q: $('q').value.trim(), via: $('viaFilter').value, limit: 100, offset});
		try {
			const r = await jim.api(`/api/log.php?${q}`);
			total = r.total;
			const body = r.rows.map(row).join('');
			if(reset)
				$('logTable').innerHTML = '<table class="list"><thead><tr><th>Date UTC</th><th>Call</th><th>Location</th><th>How</th><th>RST</th><th>Comment</th><th></th></tr></thead><tbody id="logBody">'
					+ (body || '<tr><td colspan="7" class="muted">No contacts yet.</td></tr>') + '</tbody></table>';
			else
				$('logBody').insertAdjacentHTML('beforeend', body);
			offset += r.rows.length;
			$('logCount').textContent = `${total} contact${total === 1 ? '' : 's'}`;
			$('moreBtn').hidden = offset >= total;
		} catch(e) {
			$('logTable').innerHTML = `<p class="error">${esc(e.message)}</p>`;
		}
	}

	async function edit(id) {
		const r = await jim.api(`/api/log.php?a=get&id=${id}`);
		clearForm();
		const q = r.qso;
		for(const el of form.elements)
			if(el.name && q[el.name] != null)
				el.value = q[el.name];
		F('qso_date').value = fmtDate(q.qso_date);
		F('time_on').value = fmtTime(q.time_on);
		F('qso_id').value = q.qso_id;
		lastLookup = q.call;
		$('formTitle').textContent = `Edit ${q.call}`;
		form.scrollIntoView({behavior: 'smooth'});
	}

	async function del(id, call) {
		if(!confirm(`Delete the contact with ${call}? This cannot be undone (export ADIF first if unsure).`))
			return;
		try {
			await jim.api(`/api/log.php?a=delete&id=${id}`, {method: 'POST', headers: H});
			jim.toast(`Deleted ${call}`);
			loadList(true);
		} catch(e) { jim.toast(e.message, 5000); }
	}

	async function importFile(file) {
		const fd = new FormData();
		fd.append('file', file);
		try {
			const r = await jim.api('/api/log.php?a=import', {method: 'POST', headers: H, body: fd});
			alert(`${r.format} import: ${r.imported} added, ${r.duplicates} duplicates skipped, ${r.invalid} invalid.`
				+ (r.errors.length ? '\n\n' + r.errors.join('\n') : ''));
			loadList(true);
		} catch(e) { alert(`Import failed: ${e.message}`); }
		$('importFile').value = '';
	}

	async function loadSettings() {
		const r = await jim.api('/api/log.php?a=settings');
		settings = r.settings;
		const opts = r.via.map(v => `<option>${esc(v)}</option>`).join('');
		F('via').innerHTML = opts;
		$('viaFilter').insertAdjacentHTML('beforeend', opts);
		const sf = $('settingsForm').elements;
		sf.default_via.innerHTML = opts;
		for(const k of ['station_callsign', 'my_gridsquare', 'default_via', 'default_mode', 'default_band', 'qrz_user'])
			sf[k].value = settings[k] || '';
		$('qrzState').textContent = settings.qrz_configured ? `QRZ login saved for ${settings.qrz_user}. Lookups try QRZ first, then HamDB.` : 'No QRZ login: lookups use HamDB.';
		$('settingsBtn').hidden = !r.admin;
		$('qrzLbState').textContent = settings.qrz_logbook_configured ? 'A QRZ Logbook key is saved.' : 'No QRZ Logbook key: uploading is off.';
		renderQrzBar(r.qrz_counts);
	}

	function renderQrzBar(c) {
		$('qrzBar').hidden = !settings.qrz_logbook_configured;
		const n = k => c[k] || 0, todo = n('new') + n('changed');
		$('qrzSummary').innerHTML = `QRZ Logbook: <b>${n('ok') + n('dupe')}</b> uploaded`
			+ (todo ? ` · <b>${todo}</b> to upload` : '') + (n('fail') ? ` · <span class="error">${n('fail')} failed</span>` : '');
		$('qrzUpload').disabled = !todo;
		$('qrzRetry').hidden = !n('fail');
	}

	// Upload pending contacts in batches of 20 until none are left, or retry the failed ones once each.
	async function qrzUploadAll(retry) {
		const btn = retry ? $('qrzRetry') : $('qrzUpload');
		btn.disabled = true;
		const tot = {ok: 0, dupe: 0, fail: 0}, errors = [];
		const since = Math.floor(Date.now() / 1000);
		try {
			for(let i = 0; i < 200; i++) {
				$('qrzSummary').textContent = `Uploading… ${tot.ok + tot.dupe + tot.fail} sent`;
				const r = await jim.api(`/api/log.php?a=qrz_upload${retry ? '&retry=' + since : ''}`, {method: 'POST', headers: H});
				for(const k in tot)
					tot[k] += r.done[k];
				errors.push(...r.errors);
				renderQrzBar(r.counts);
				if(r.stopped)
					errors.unshift('Stopped: ' + r.stopped);
				if(!r.more)
					break;
			}
			alert(`QRZ Logbook: ${tot.ok} uploaded, ${tot.dupe} were already there, ${tot.fail} failed.`
				+ (errors.length ? '\n\n' + errors.slice(0, 8).join('\n') : ''));
		} catch(e) {
			alert(`QRZ Logbook upload failed: ${e.message}`);
		}
		btn.disabled = false;
		loadSettings().then(() => loadList(true));
	}

	async function qrzOne(id) {
		try {
			const r = await jim.api(`/api/log.php?a=qrz_upload&id=${id}`, {method: 'POST', headers: H});
			jim.toast(r.done.ok ? 'Uploaded to QRZ Logbook' : r.done.dupe ? 'QRZ Logbook already had it' : `QRZ: ${r.errors[0] || 'failed'}`, 6000);
			renderQrzBar(r.counts);
		} catch(e) { jim.toast(e.message, 6000); }
		loadList(true);
	}

	async function showStats() {
		const c = $('statsCard');
		if(!c.hidden) {
			c.hidden = true;
			return;
		}
		try {
			const s = (await jim.api('/api/log.php?a=stats')).stats;
			const nets = await fetch(jim.base() + '/data/nets.json').then(r => r.json()).then(d => Object.fromEntries(d.nets.map(n => [n.id, n.name]))).catch(() => ({}));
			const tbl = (title, list, fmt = k => esc(k), max = 12) => !list.length ? '' : `<div><h4>${title}</h4><table class="list"><tbody>`
				+ list.slice(0, max).map(x => `<tr><td>${fmt(x.k, x)}</td><td style="text-align:right">${x.n}</td></tr>`).join('')
				+ (list.length > max ? `<tr><td class="muted" colspan="2">+ ${list.length - max} more</td></tr>` : '') + '</tbody></table></div>';
			c.innerHTML = `<h3>Stats</h3><p><b>${s.total}</b> contacts with <b>${s.calls}</b> stations`
				+ (s.first ? `, ${fmtDate(s.first)} to ${fmtDate(s.last)}` : '') + '.</p><div class="statgrid">'
				+ tbl('How', s.via) + tbl('Band', s.band) + tbl('Mode', s.mode) + tbl('Year', s.year)
				+ tbl('States', s.state, k => esc(k), 60) + tbl('Countries', s.country) + tbl('Grids', s.grid, k => esc(k), 30)
				+ tbl('Nets checked into', s.net, (k, x) => `<a href="nets.php">${esc(nets[k] || k)}</a> <small class="muted">last ${fmtDate(x.last)}</small>`)
				+ tbl('Worked most', s.top) + '</div>';
			c.hidden = false;
		} catch(e) { jim.toast(e.message, 5000); }
	}

	async function saveSettings(clearQrz) {
		const data = Object.fromEntries(new FormData($('settingsForm')));
		if(clearQrz === 'qrz')
			data.clear_qrz = 1;
		if(clearQrz === 'lb')
			data.clear_qrz_logbook = 1;
		try {
			await jim.api('/api/log.php?a=settings', {method: 'POST', headers: {...H, 'Content-Type': 'application/json'}, body: JSON.stringify(data)});
			$('settingsForm').elements.qrz_pass.value = '';
			$('settingsForm').elements.qrz_logbook_key.value = '';
			await loadSettings();
			jim.toast('Settings saved');
		} catch(e) { jim.toast(e.message, 5000); }
	}

	// Wire up
	form.addEventListener('submit', save);
	F('call').addEventListener('input', () => {
		clearTimeout(lookupTimer);
		lookupTimer = setTimeout(() => lookup(F('call').value), 700);
	});
	F('call').addEventListener('blur', () => lookup(F('call').value));
	for(const n of ['qso_date', 'band'])
		F(n).addEventListener('change', checkDupes);
	F('freq').addEventListener('change', () => { F('band').value = ''; checkDupes(); });
	$('nowBtn').addEventListener('click', setNow);
	$('clearBtn').addEventListener('click', () => clearForm());
	$('q').addEventListener('input', () => { clearTimeout(lookupTimer); lookupTimer = setTimeout(() => loadList(true), 300); });
	$('viaFilter').addEventListener('change', () => loadList(true));
	$('moreBtn').addEventListener('click', () => loadList(false));
	$('importFile').addEventListener('change', e => e.target.files[0] && importFile(e.target.files[0]));
	$('settingsBtn').addEventListener('click', () => $('settingsDlg').showModal());
	$('saveSettings').addEventListener('click', () => saveSettings(false));
	$('clearQrz').addEventListener('click', () => confirm('Remove the saved QRZ login?') && saveSettings('qrz'));
	$('clearQrzLb').addEventListener('click', () => confirm('Remove the saved QRZ Logbook API key?') && saveSettings('lb'));
	$('qrzTest').addEventListener('click', async () => {
		if($('settingsForm').elements.qrz_logbook_key.value)
			await saveSettings(false);
		try {
			const r = await jim.api('/api/log.php?a=qrz_test', {method: 'POST', headers: H});
			$('qrzLbState').textContent = `Key works: logbook ${r.callsign || r.book}${r.count != null ? ` with ${r.count} contacts` : ''}.`
				+ (r.callsign && settings.station_callsign && r.callsign.toUpperCase() !== settings.station_callsign.toUpperCase()
					? ` Note: that isn't your station callsign (${settings.station_callsign}), so QRZ may refuse uploads.` : '');
		} catch(e) { $('qrzLbState').innerHTML = `<span class="error">${esc(e.message)}</span>`; }
	});
	$('qrzUpload').addEventListener('click', () => qrzUploadAll(false));
	$('qrzRetry').addEventListener('click', () => qrzUploadAll(true));
	$('statsBtn').addEventListener('click', showStats);
	$('logTable').addEventListener('click', e => {
		const b = e.target.closest('button');
		if(b?.dataset.edit) edit(b.dataset.edit);
		if(b?.dataset.del) del(b.dataset.del, b.dataset.call);
		if(b?.dataset.qrz) qrzOne(b.dataset.qrz);
	});

	// Prefill from the Scan page's Log link (?node=27339&owner=W1AW&via=AllStar), a Nets page check-in
	// (?net=ecr-brew&netname=...&node=27339&via=AllStar), or ?call=W1AW
	const p = new URLSearchParams(location.search);
	loadSettings().then(() => {
		clearForm({call: (p.get('call') || '').toUpperCase(), asl_node: p.get('node'), via: p.get('via'), net_id: p.get('net'),
			comment: p.get('netname') ? `Net check-in: ${p.get('netname')}` : ''});
		hint(p);
		loadList(true);
	}).catch(e => { $('logTable').innerHTML = `<p class="error">${esc(e.message)}</p>`; });
})();
