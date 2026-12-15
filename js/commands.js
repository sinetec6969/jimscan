// JimScan Commands page: Allmon3-style CLI command templates run through api/syscmd.php.
'use strict';
(function() {
	const $ = id => document.getElementById(id);
	const esc = s => jim.esc(s);
	const H = {'X-JimScan': '1', 'Content-Type': 'application/x-www-form-urlencoded'};
	// Same rule as jimCmdReadOnly() in include/SysCmds.php: these only show information, so no prompt
	const READONLY = /^(rpt\s+(stats|lstats|show|nodes|xnode|localnodes)\b|(iax2|core|sip|pjsip|voter|echolink|dialplan|module|manager)\s+show\b|database\s+(show|get)\b|echolink\s+dbget\b)/i;
	let data = null, lastFilled = '';

	function fill() {
		const tpl = $('cmdTpl').value;
		if(!tpl)
			return;
		const target = $('cmdTarget').value.trim();
		let cmd = tpl.replaceAll('@', data.node);
		if(target)
			cmd = cmd.replaceAll('%', target);
		$('cmdText').value = lastFilled = cmd;
		hint();
	}

	function hint() {
		const cmd = $('cmdText').value.trim();
		$('cmdHint').innerHTML = !cmd ? ''
			: /(^|\s)%(\s|$|\/)/.test(cmd) ? '<span class="pill warn">enter a target node for %</span>'
			: READONLY.test(cmd) ? '<span class="pill good">shows info</span>'
			: '<span class="pill warn">changes the node: asks first</span>';
	}

	async function load() {
		try {
			data = await jim.api('/api/syscmd.php');
		} catch(e) {
			$('cmdOut').innerHTML = `<p class="error">${esc(e.message)}</p>`;
			return;
		}
		$('cmdNode').textContent = `node ${data.node}`;
		const info = data.templates.filter(t => t.readonly), change = data.templates.filter(t => !t.readonly);
		const opts = list => list.map(t => `<option value="${esc(t.cmd)}" title="${esc(t.cmd)}">${esc(t.label)}</option>`).join('');
		$('cmdTpl').innerHTML = '<option value="">Choose a command&hellip;</option>'
			+ (info.length ? `<optgroup label="Show information">${opts(info)}</optgroup>` : '')
			+ (change.length ? `<optgroup label="Change the node (asks first)">${opts(change)}</optgroup>` : '')
			+ '<option value="">Custom command (type below)</option>';
		$('connList').innerHTML = data.connected.map(n => `<option value="${esc(n)}">`).join('');
		$('connHint').textContent = data.connected.length ? `connected now: ${data.connected.join(', ')}` : 'nothing connected now';
		$('cmdSrc').innerHTML = `${data.templates.length} templates from <code>${esc(data.file)}</code>`
			+ (data.saved ? '' : ' (JimScan reads this until you save your own copy with Edit templates)');
		$('editBtn').hidden = !data.admin;
		renderLog(data.log);
	}

	function renderLog(log) {
		$('cmdLog').innerHTML = !log.length ? '<p class="muted">None yet.</p>'
			: '<table class="list"><thead><tr><th>Time</th><th>User</th><th>Result</th><th>Command</th></tr></thead><tbody>'
			+ log.map(l => `<tr><td>${esc(new Date(l.time).toLocaleString())}</td><td>${esc(l.user)}</td>`
				+ `<td><span class="pill ${l.result === 'ok' ? 'good' : 'bad'}">${esc(l.result)}</span></td>`
				+ `<td><code>${esc(l.cmd)}</code></td></tr>`).join('') + '</tbody></table>';
	}

	async function run(ev) {
		ev.preventDefault();
		const cmd = $('cmdText').value.trim();
		if(!cmd)
			return jim.toast('Pick a template or type a command');
		if(/(^|\s)%(\s|$|\/)/.test(cmd))
			return jim.toast('Enter a target node for % first');
		if(!READONLY.test(cmd) && !confirm(`Run this command on node ${data.node}?\n\n${cmd}`))
			return;
		const btn = $('runBtn');
		btn.disabled = true;
		btn.textContent = 'Running…';
		const out = $('cmdOut');
		if(out.querySelector('p.muted'))
			out.innerHTML = '';
		try {
			const r = await jim.api('/api/syscmd.php', {method: 'POST', headers: H, body: new URLSearchParams({action: 'run', cmd})});
			out.insertAdjacentHTML('afterbegin', `<div class="card cmdres"><div class="row"><code class="grow">${esc(r.cmd)}</code>`
				+ `<span class="pill ${r.success ? 'good' : 'bad'}">${r.success ? 'done' : 'error'}</span>`
				+ `<span class="muted">${new Date().toLocaleTimeString()} &middot; ${r.ms} ms</span></div><pre>${esc(r.output)}</pre></div>`);
		} catch(e) {
			out.insertAdjacentHTML('afterbegin', `<div class="card cmdres"><code>${esc(cmd)}</code> <span class="pill bad">${esc(e.message)}</span></div>`);
		} finally {
			btn.disabled = false;
			btn.textContent = 'Execute';
		}
		try {
			renderLog((await jim.api('/api/syscmd.php')).log);
		} catch(e) {}
	}

	$('cmdTpl').addEventListener('change', () => {
		if(!$('cmdTpl').value) {
			$('cmdText').value = lastFilled = '';
			$('cmdText').focus();
		}
		fill();
	});
	$('cmdTarget').addEventListener('input', () => {
		// Re-fill only if the command still holds what the template produced (keep the user's own edits)
		if($('cmdText').value === lastFilled)
			fill();
		hint();
	});
	$('cmdText').addEventListener('input', hint);
	$('cmdForm').addEventListener('submit', run);
	$('editBtn').addEventListener('click', () => {
		$('editText').value = data.text || '[syscmds]\n';
		$('editErr').textContent = '';
		$('editDlg').showModal();
	});
	$('editCancel').addEventListener('click', () => $('editDlg').close());
	$('editSave').addEventListener('click', async () => {
		try {
			const r = await jim.api('/api/syscmd.php', {method: 'POST', headers: H,
				body: new URLSearchParams({action: 'save', text: $('editText').value})});
			$('editDlg').close();
			jim.toast(`Saved ${r.saved} templates`);
			load();
		} catch(e) {
			$('editErr').textContent = e.message;
		}
	});
	load();
})();
