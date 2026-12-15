// JimScan shared UI helpers: theme toggle, toast, fetch wrapper. Loaded on every page (defer).
'use strict';
(function() {
	const root = document.documentElement;
	const saved = localStorage.getItem('jimscan.theme');
	if(saved === 'light' || saved === 'dark')
		root.dataset.theme = saved;
	document.addEventListener('DOMContentLoaded', () => {
		const hdr = document.querySelector('header');
		if(!hdr)
			return;
		const b = document.createElement('button');
		b.id = 'themeToggle';
		b.type = 'button';
		const cur = () => root.dataset.theme || (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark');
		const label = () => { b.textContent = cur() === 'light' ? '☾ Dark' : '☀ Light'; };
		b.addEventListener('click', () => {
			root.dataset.theme = cur() === 'light' ? 'dark' : 'light';
			localStorage.setItem('jimscan.theme', root.dataset.theme);
			label();
		});
		label();
		hdr.appendChild(b);
	});
})();

window.jim = {
	base: () => (document.querySelector('a.logo') || {}).getAttribute?.('href')?.replace(/\/$/, '') ?? '',
	toast(msg, ms = 2500) {
		const t = document.createElement('div');
		t.className = 'toast';
		t.textContent = msg;
		document.body.appendChild(t);
		setTimeout(() => t.remove(), ms);
	},
	async api(path, opts = {}) {
		const r = await fetch(jim.base() + path, { credentials: 'same-origin', ...opts });
		let j;
		try { j = await r.json(); } catch(e) { throw new Error(`HTTP ${r.status}`); }
		if(!r.ok || j.ok === false)
			throw new Error(j.error || `HTTP ${r.status}`);
		return j;
	},
	esc: s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])),
};

// Scan page: add "Log" and "Cmd" links to each connected node in the Connection Status table.
// main.js rebuilds the table about twice a second, so links are re-added after each rebuild.
document.addEventListener('DOMContentLoaded', () => {
	const logLink = document.querySelector('header a[href$="/logbook.php"]');
	const cmdLink = document.querySelector('header a[href$="/commands.php"]');
	const tables = document.querySelectorAll('table.grid[id^="table_"]');
	if((!logLink && !cmdLink) || !tables.length)
		return;
	const link = (href, text, title) => {
		const a = document.createElement('a');
		a.className = 'loglink';
		a.href = href;
		a.textContent = text;
		a.title = title;
		return a;
	};
	const decorate = tbody => {
		for(const tr of tbody.rows) {
			const c0 = tr.cells[0], info = tr.cells[1];
			if(!c0 || !info || !c0.classList.contains('nodeNum') || info.querySelector('a.loglink'))
				continue;
			const node = c0.textContent.trim();
			if(logLink) {
				const call = (info.textContent.trim().split(/\s+/)[0] || '').toUpperCase();
				const q = new URLSearchParams({node, via: 'AllStar'});
				// The node owner is only a hint: on a hub the station you worked is usually someone else
				if(/^[A-Z0-9/]{3,15}$/.test(call) && /\d/.test(call) && /[A-Z]/.test(call))
					q.set('owner', call);
				info.append(' ', link(`${logLink.getAttribute('href')}?${q}`, '✎ Log', `Log a contact made through node ${node}`));
			}
			if(cmdLink && /^\d+$/.test(node))
				info.append(' ', link(`${cmdLink.getAttribute('href')}?target=${node}`, '⌘ Cmd', `Run a command with node ${node} as the target (%)`));
		}
	};
	for(const t of tables) {
		const tb = t.tBodies[0];
		new MutationObserver(() => decorate(tb)).observe(tb, {childList: true});
		decorate(tb);
	}
});

// Color keys: open by default, remember if the user closes one.
document.querySelectorAll('details.colorkey').forEach(d => {
	const k = 'jimscan.' + d.id;
	if(localStorage.getItem(k) === 'closed')
		d.open = false;
	d.addEventListener('toggle', () => localStorage.setItem(k, d.open ? 'open' : 'closed'));
});
