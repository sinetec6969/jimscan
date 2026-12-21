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

	function alertsBody() {
		const trig = {};
		document.querySelectorAll('[data-trig]').forEach(c => trig[c.dataset.trig] = c.checked);
		const tok = $('alToken').value.trim();
		return {enabled: $('alEnabled').checked, ntfy_url: $('alUrl').value.trim(), ntfy_topic: $('alTopic').value.trim(),
			ntfy_token: tok === '' ? null : tok, clear_token: tok === '' && $('alToken').dataset.clear === '1',
			temp_c: parseInt($('alTemp').value, 10), net_minutes: parseInt($('alNetMin').value, 10), triggers: trig};
	}

	function renderAlerts(a) {
		$('alEnabled').checked = a.enabled;
		$('alUrl').value = a.ntfy_url;
		$('alTopic').value = a.ntfy_topic;
		$('alToken').value = '';
		$('alToken').dataset.clear = '';
		$('alTokenNote').innerHTML = a.has_token ? 'a token is saved (leave empty to keep it) <button type="button" id="alClear">Remove</button>' : '';
		$('alTemp').value = a.temp_c;
		$('alNetMin').value = a.net_minutes;
		document.querySelectorAll('[data-trig]').forEach(c => c.checked = a.triggers[c.dataset.trig] !== false);
		const f = data.settings.followed_nets.map(id => data.nets[id] || id);
		$('alFollowed').innerHTML = f.length ? `(following: ${f.map(esc).join(', ')})`
			: '(follow nets with ☆ on the <a href="nets.php">Nets</a> page)';
		const st = data.alerts_status;
		$('alStatus').innerHTML = !a.enabled ? '' : !st || !st.enabled ? '<span class="muted">the collector picks this up within 30 s</span>'
			: (st.error ? `<span class="pill bad">last send failed</span> ${esc(st.error)} ` : '')
			+ (Object.keys(st.active || {}).length ? `<span class="pill warn">active</span> ${Object.values(st.active).map(esc).join('; ')} ` : '<span class="pill good">all clear</span> ')
			+ (st.last ? `<span class="muted">last sent ${new Date(st.last.at * 1000).toLocaleString()}: ${esc(st.last.title)}</span>` : '');
	}

	async function testAlert() {
		$('alTest').disabled = true;
		try {
			await jim.api('/api/settings.php?a=test', {method: 'POST',
				headers: {'X-JimScan': '1', 'Content-Type': 'application/json'}, body: JSON.stringify({alerts: alertsBody()})});
			jim.toast('Test alert sent. Check your phone.', 5000);
		} catch(e) {
			jim.toast(e.message, 8000);
		}
		$('alTest').disabled = false;
	}

	function dmrBody() {
		return {enabled: $('dmrEnabled').checked, pistar_host: $('dmrHost').value.trim(), hotspot_id: $('dmrId').value.trim()};
	}

	function renderDmrDetected() {
		const det = (data.dmr_detected || []).filter(d => d.host && d.host !== $('dmrHost').value.trim());
		$('dmrDetected').innerHTML = det.length ? 'Found on your tailnet: ' + det.map(d => `<code>${esc(d.host)}</code>`
			+ (d.online ? '' : ' <span class="muted">(offline)</span>') + ` <button type="button" data-dmrhost="${esc(d.host)}">Use</button>`).join(' ') : '';
	}

	async function testDmr() {
		const host = $('dmrHost').value.trim();
		const out = $('dmrProbe');
		if(!host)
			return jim.toast('Enter the Pi-Star address first');
		$('dmrTest').disabled = true;
		out.innerHTML = '<p class="muted">Looking&hellip;</p>';
		try {
			const r = await jim.api('/api/dmr.php?a=probe&host=' + encodeURIComponent(host));
			if(!r.reachable) {
				out.innerHTML = `<p class="warnbox">Couldn't reach ${esc(r.host)}: ${esc(r.error)}</p>`;
			} else if(!r.pistar) {
				out.innerHTML = `<p class="warnbox">${esc(r.error)}</p>`;
			} else {
				let msg = `<span class="pill good">Pi-Star found</span> ${esc(r.version || '')} <span class="muted">(${esc(r.ms)} ms)</span>`;
				if(r.dmr_id)
					msg += `<br>DMR ID ${esc(r.dmr_id)}${r.rx_mhz ? ` · ${esc(r.rx_mhz)} MHz` : ''}`;
				if(r.hotspot_id) {
					msg += `<br>BrandMeister hotspot ID <b>${esc(r.hotspot_id)}</b>${r.master ? ` on ${esc(r.master)}` : ''}`;
					msg += r.bm ? ` · ${pillTxt('good', `BrandMeister knows it: ${r.bm.callsign}, ${r.bm.status_text}`)}`
						: ` · ${pillTxt('warn', r.bm_error || 'not checked')}`;
					if($('dmrId').value.trim() !== r.hotspot_id) {
						$('dmrId').value = r.hotspot_id;
						changed();
					}
				} else {
					msg += '<br><span class="pill warn">no BrandMeister ID found</span> Is DMR on BrandMeister set up on the Pi-Star? '
						+ 'You can type the hotspot ID in by hand.';
				}
				if(!$('dmrEnabled').checked) {
					$('dmrEnabled').checked = true;
					changed();
				}
				out.innerHTML = `<p>${msg}</p><p class="muted">Press <b>Save</b> to use it.</p>`;
			}
		} catch(e) {
			out.innerHTML = `<p class="error">${esc(e.message)}</p>`;
		}
		$('dmrTest').disabled = false;
	}
	const pillTxt = (lvl, t) => `<span class="pill ${lvl}">${esc(t)}</span>`;

	function fill(s) {
		$('tz').value = s.display_tz;
		usb = s.usb_devices.map(d => ({...d}));
		$('services').value = s.services.join('\n');
		$('lan').value = s.lan_ranges.join('\n');
		renderTz();
		renderUsb();
		renderLan();
		renderAlerts(s.alerts);
		$('dmrEnabled').checked = s.dmr.enabled;
		$('dmrHost').value = s.dmr.pistar_host;
		$('dmrId').value = s.dmr.hotspot_id;
		renderDmrDetected();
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
		const body = {display_tz: $('tz').value.trim(), usb_devices: usb, services: lines('services'), lan_ranges: lines('lan'),
			alerts: alertsBody(), dmr: dmrBody()};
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
	$('alertsCard').addEventListener('input', changed);
	$('alertsCard').addEventListener('change', changed);
	$('alTest').addEventListener('click', testAlert);
	$('dmrCard').addEventListener('input', changed);
	$('dmrCard').addEventListener('change', changed);
	$('dmrHost').addEventListener('input', renderDmrDetected);
	$('dmrTest').addEventListener('click', testDmr);
	$('alGen').addEventListener('click', () => {
		const b = crypto.getRandomValues(new Uint8Array(8));
		$('alTopic').value = 'jimscan-' + [...b].map(x => 'abcdefghjkmnpqrstuvwxyz23456789'[x % 31]).join('');
		changed();
	});
	$('alertsCard').addEventListener('click', ev => {
		if(ev.target.id === 'alClear') {
			$('alToken').dataset.clear = '1';
			$('alTokenNote').textContent = 'the token will be removed when you save';
			changed();
		}
	});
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
		} else if(t.dataset.dmrhost !== undefined) {
			$('dmrHost').value = t.dataset.dmrhost;
			renderDmrDetected();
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
