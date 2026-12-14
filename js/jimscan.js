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
