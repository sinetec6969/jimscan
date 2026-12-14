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
		setNow();
		for(const [k, v] of Object.entries(prefill))
			if(form.elements[k] && v)
				form.elements[k].value = v;
		$('formTitle').textContent = 'New contact';
		$('dupeWarn').innerHTML = '';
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

	function row(q) {
		const where = [q.qth, q.state, q.country !== 'United States' ? q.country : ''].filter(Boolean).join(', ');
		const how = [q.via, q.asl_node && `node ${q.asl_node}`, q.band, q.mode, q.freq && `${q.freq} MHz`].filter(Boolean).join(' · ');
		return `<tr><td>${fmtDate(q.qso_date)}<br><small class="muted">${fmtTime(q.time_on)}Z</small></td>`
			+ `<td><strong>${esc(q.call)}</strong><br><small class="muted">${esc(q.name || '')}</small></td>`
			+ `<td>${esc(where)}${q.gridsquare ? ` <small class="muted">${esc(q.gridsquare)}</small>` : ''}</td>`
			+ `<td><small>${esc(how)}</small></td>`
			+ `<td><small>${esc([q.rst_sent, q.rst_rcvd].filter(Boolean).join(' / '))}</small></td>`
			+ `<td><small>${esc(q.comment || '')}</small></td>`
			+ `<td class="actions"><button type="button" data-edit="${q.qso_id}">Edit</button><button type="button" data-del="${q.qso_id}" data-call="${esc(q.call)}">Delete</button></td></tr>`;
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
		for(const k of ['station_callsign', 'my_gridsquare', 'default_via', 'default_mode', 'qrz_user'])
			sf[k].value = settings[k] || '';
		$('qrzState').textContent = settings.qrz_configured ? `QRZ login saved for ${settings.qrz_user}. Lookups try QRZ first, then HamDB.` : 'No QRZ login: lookups use HamDB.';
		$('settingsBtn').hidden = !r.admin;
	}

	async function saveSettings(clearQrz) {
		const data = Object.fromEntries(new FormData($('settingsForm')));
		if(clearQrz)
			data.clear_qrz = 1;
		try {
			await jim.api('/api/log.php?a=settings', {method: 'POST', headers: {...H, 'Content-Type': 'application/json'}, body: JSON.stringify(data)});
			$('settingsForm').elements.qrz_pass.value = '';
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
	$('clearQrz').addEventListener('click', () => confirm('Remove the saved QRZ login?') && saveSettings(true));
	$('logTable').addEventListener('click', e => {
		const b = e.target.closest('button');
		if(b?.dataset.edit) edit(b.dataset.edit);
		if(b?.dataset.del) del(b.dataset.del, b.dataset.call);
	});

	// Prefill from the Scan page's "Log" button: logbook.php?call=W1AW&node=27339&via=AllStar
	const p = new URLSearchParams(location.search);
	loadSettings().then(() => {
		clearForm({call: (p.get('call') || '').toUpperCase(), asl_node: p.get('node'), via: p.get('via')});
		loadList(true);
	}).catch(e => { $('logTable').innerHTML = `<p class="error">${esc(e.message)}</p>`; });
})();
