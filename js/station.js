// JimScan Station page: edit /etc/jimscan/settings.json through api/settings.php (Admin only).
'use strict';
(function() {
	const $ = id => document.getElementById(id);
	const esc = s => jim.esc(s);
	let data = null, usb = [], dirty = false;

	const lines = id => $(id).value.split(/[\n,]+/).map(s => s.trim()).filter(Boolean);
	const same = (a, b) => JSON.stringify([...a].sort()) === JSON.stringify([...b].sort());
	function changed() {
		dirty = true;
		$('saveBtn').disabled = false;
		$('savedNote').textContent = 'unsaved changes';
		renderLan();
	}

	function renderTz() {
		const tz = $('tz').value.trim();
		try {
			$('tzNow').textContent = tz ? 'now ' + new Intl.DateTimeFormat('en-US', {timeZone: tz, weekday: 'short',
				hour: 'numeric', minute: '2-digit', timeZoneName: 'short'}).format(new Date()) : '';
		} catch(e) {
			$('tzNow').innerHTML = '<span class="error">unknown time zone</span>';
		}
	}

	function renderUsb() {
		const present = new Set(data.usb_detected.map(d => d.id));
		$('usbCfg').innerHTML = !usb.length ? '<p class="warnbox">No devices: the Status page will not check the radio interface.</p>'
			: '<table class="list"><thead><tr><th>USB ID</th><th>Name</th><th>Attached now</th><th></th></tr></thead><tbody>'
			+ usb.map((d, i) => `<tr><td><code>${esc(d.id)}</code></td>`
				+ `<td><input type="text" data-i="${i}" class="usbName" value="${esc(d.name)}" size="24"></td>`
				+ `<td>${present.has(d.id) ? '<span class="pill good">yes</span>' : '<span class="pill bad">no</span>'}</td>`
				+ `<td><button type="button" data-del="${i}">Remove</button></td></tr>`).join('') + '</tbody></table>';
		const have = new Set(usb.map(d => d.id));
		$('usbNow').innerHTML = !data.usb_detected.length ? '<p class="muted">No USB devices found.</p>'
			: '<table class="list"><thead><tr><th>USB ID</th><th>Device</th><th>Looks like</th><th></th></tr></thead><tbody>'
			+ data.usb_detected.map(d => `<tr${d.radio ? '' : ' class="dim"'}><td><code>${esc(d.id)}</code></td><td>${esc(d.product) || '-'}</td>`
				+ `<td>${d.radio ? `<span class="pill good">${esc(d.kind)}</span>` : '<span class="muted">other</span>'}</td>`
				+ `<td>${have.has(d.id) ? '<span class="muted">added</span>' : `<button type="button" data-add="${esc(d.id)}">Add</button>`}</td></tr>`).join('')
			+ '</tbody></table>';
	}

	function renderLan() {
		const want = lines('lan');
		const det = data.lan_detected || [];
		$('lanDetected').innerHTML = det.length ? 'This Pi is on: ' + det.map(n => `<code>${esc(n)}</code>`
			+ (want.includes(n) ? '' : ` <button type="button" data-lan="${esc(n)}">Add</button>`)).join(' ') : '';
		const ap = data.lan_applied;
		$('lanApplied').innerHTML = ap === null ? '<p class="muted">Access rule not found: run <code>sudo ./deploy.sh</code>.</p>'
			: same(ap, want) ? `<p><span class="pill good">in effect</span> ${ap.length ? ap.map(esc).join(', ') : 'tailnet and the Pi only'}</p>`
			: `<p class="warnbox">In effect now: ${ap.length ? ap.map(esc).join(', ') : 'no LAN ranges'}. `
				+ 'Changes to this list take effect after you <b>save</b> and then run <code>sudo ./deploy.sh</code> on the Pi '
				+ '(changing who can reach JimScan needs root).</p>';
		if(!want.length)
			$('lanApplied').innerHTML += '<p class="warnbox">With no LAN ranges, JimScan is reachable only over Tailscale and from the Pi itself.</p>';
	}

	function fill(s) {
		$('tz').value = s.display_tz;
		usb = s.usb_devices.map(d => ({...d}));
		$('services').value = s.services.join('\n');
		$('lan').value = s.lan_ranges.join('\n');
		renderTz();
		renderUsb();
		renderLan();
	}

	async function load() {
		try {
			data = await jim.api('/api/settings.php');
		} catch(e) {
			$('stErr').innerHTML = `<p class="error">${esc(e.message)}</p>`;
			return;
		}
		$('tzList').innerHTML = data.tz_list.map(z => `<option value="${esc(z)}">`).join('');
		fill(data.settings);
		$('savedNote').textContent = data.saved ? '' : 'using defaults (not saved yet)';
	}

	async function save() {
		const body = {display_tz: $('tz').value.trim(), usb_devices: usb, services: lines('services'), lan_ranges: lines('lan')};
		$('stErr').innerHTML = '';
		try {
			const r = await jim.api('/api/settings.php', {method: 'POST',
				headers: {'X-JimScan': '1', 'Content-Type': 'application/json'}, body: JSON.stringify(body)});
			data.settings = r.settings;
			data.saved = true;
			fill(r.settings);
			dirty = false;
			$('saveBtn').disabled = true;
			$('savedNote').textContent = r.lan_pending ? 'saved: run sudo ./deploy.sh for the LAN change' : 'saved';
			jim.toast(r.lan_pending ? 'Saved. Run sudo ./deploy.sh to apply the LAN change.' : 'Saved');
		} catch(e) {
			$('stErr').innerHTML = `<p class="error">${esc(e.message)}</p>`;
		}
	}

	$('tz').addEventListener('input', () => { renderTz(); changed(); });
	$('services').addEventListener('input', changed);
	$('lan').addEventListener('input', changed);
	$('svcDefaults').addEventListener('click', () => { $('services').value = data.defaults.services.join('\n'); changed(); });
	$('saveBtn').addEventListener('click', save);
	document.addEventListener('click', ev => {
		const t = ev.target;
		if(t.dataset.del !== undefined) {
			usb.splice(+t.dataset.del, 1);
			renderUsb();
			changed();
		} else if(t.dataset.add !== undefined) {
			const d = data.usb_detected.find(x => x.id === t.dataset.add);
			usb.push({id: d.id, name: d.kind || d.product || d.id});
			renderUsb();
			changed();
		} else if(t.dataset.lan !== undefined) {
			$('lan').value = [...lines('lan'), t.dataset.lan].join('\n');
			changed();
		}
	});
	document.addEventListener('input', ev => {
		if(ev.target.classList.contains('usbName')) {
			usb[+ev.target.dataset.i].name = ev.target.value;
			changed();
		}
	});
	$('usbAdd').addEventListener('click', () => {
		const id = $('usbId').value.trim().toLowerCase();
		if(!/^[0-9a-f]{4}:[0-9a-f]{4}$/.test(id))
			return jim.toast('USB IDs look like 0d8c:0012 (from lsusb)');
		if(!usb.some(d => d.id === id))
			usb.push({id, name: $('usbName').value.trim() || id});
		$('usbId').value = $('usbName').value = '';
		renderUsb();
		changed();
	});
	window.addEventListener('beforeunload', ev => { if(dirty) ev.preventDefault(); });
	load();
})();
