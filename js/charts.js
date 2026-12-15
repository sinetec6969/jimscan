// JimScan charts: small, dependency-free SVG charts for the history views.
//   jimCharts.line(el, points, opts)    one series over time; points [{t (s), v, tip}]; null v = gap
//   jimCharts.strip(el, points, opts)   a state over time; points [{t, s: 'good'|'bad'|null, tip}]
//   jimCharts.spark(points, opts)       an inline sparkline (SVG string), no axes
// Colors come from the theme's CSS variables, so dark and light both work. States are told apart by shape as
// well as color (a problem is a full-height block, OK is a thin line, no data is a gap), so they read without
// color too. Every chart has a hover crosshair and tooltip.
'use strict';
window.jimCharts = (function() {
	const NS = 'http://www.w3.org/2000/svg';
	const esc = s => jim.esc(s);
	let tipEl = null;

	function tip(html, x, y) {
		if(!tipEl) {
			tipEl = document.createElement('div');
			tipEl.className = 'charttip';
			document.body.append(tipEl);
		}
		if(html === null) {
			tipEl.hidden = true;
			return;
		}
		tipEl.innerHTML = html;
		tipEl.hidden = false;
		const w = tipEl.offsetWidth;
		tipEl.style.left = Math.min(window.scrollX + document.documentElement.clientWidth - w - 8, x + 14) + 'px';
		tipEl.style.top = (y + 14) + 'px';
	}

	const when = (t, span) => new Date(t * 1000).toLocaleString([], span > 3 * 86400
		? {weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric'}
		: {weekday: 'short', hour: 'numeric', minute: '2-digit'});

	// Shared frame: x scale over [from, to], day ticks, hover handling. Returns {svg, x, w, h, top, bottom}.
	function frame(el, from, to, height, points, opts) {
		const w = Math.max(240, el.clientWidth || 600), left = opts.left ?? 40, right = 8, top = opts.top ?? 6, bottom = height - 18;
		const x = t => left + (w - left - right) * (t - from) / (to - from);
		let s = `<svg xmlns="${NS}" width="${w}" height="${height}" class="chart" role="img" aria-label="${esc(opts.label || '')}">`;
		// Day ticks: hairlines at local midnight, labelled with the weekday (or date for 30 days)
		const d = new Date(from * 1000);
		d.setHours(24, 0, 0, 0);
		const span = to - from;
		for(let t = d.getTime() / 1000; t < to; t += 86400) {
			const every = span > 10 * 86400 ? 5 : 1;
			const day = Math.round((t - d.getTime() / 1000) / 86400);
			s += `<line class="grid" x1="${x(t)}" x2="${x(t)}" y1="${top}" y2="${bottom}"/>`;
			if(day % every === 0 && x(t) < w - 36)
				s += `<text class="axis" x="${x(t) + 3}" y="${height - 4}">${esc(new Date(t * 1000).toLocaleDateString([],
					span > 10 * 86400 ? {month: 'short', day: 'numeric'} : {weekday: 'short'}))}</text>`;
		}
		return {s, x, w, h: height, left, right, top, bottom, span};
	}

	function hover(el, f, points, from, to) {
		const svg = el.querySelector('svg');
		const cross = document.createElementNS(NS, 'line');
		cross.setAttribute('class', 'cross');
		cross.setAttribute('y1', f.top);
		cross.setAttribute('y2', f.bottom);
		cross.style.display = 'none';
		svg.append(cross);
		const pick = ev => {
			const r = svg.getBoundingClientRect();
			const t = from + (ev.clientX - r.left - f.left) / (f.w - f.left - f.right) * (to - from);
			let best = null;
			for(const p of points)
				if(!best || Math.abs(p.t - t) < Math.abs(best.t - t))
					best = p;
			return best && Math.abs(best.t - t) < (to - from) / 40 ? best : null;
		};
		svg.addEventListener('pointermove', ev => {
			const p = pick(ev);
			if(!p) {
				cross.style.display = 'none';
				return tip(null);
			}
			cross.setAttribute('x1', f.x(p.t));
			cross.setAttribute('x2', f.x(p.t));
			cross.style.display = '';
			tip(`<b>${esc(when(p.t, to - from))}</b><br>${p.tip}`, ev.pageX, ev.pageY);
		});
		svg.addEventListener('pointerleave', () => { cross.style.display = 'none'; tip(null); });
	}

	function line(el, points, opts = {}) {
		const {from, to} = opts, height = opts.height || 120;
		const vals = points.map(p => p.v).filter(v => v != null);
		if(!vals.length) {
			el.innerHTML = '<p class="muted">No data yet.</p>';
			return;
		}
		let min = Math.min(opts.min ?? Infinity, ...vals), max = Math.max(opts.max ?? -Infinity, ...vals);
		for(const r of opts.refs || []) {
			min = Math.min(min, r.v);
			max = Math.max(max, r.v);
		}
		if(max === min)
			max = min + 1;
		const f = frame(el, from, to, height, points, {...opts, top: opts.refs?.length ? 16 : 6});
		const y = v => f.bottom - (f.bottom - f.top) * (v - min) / (max - min);
		let s = f.s;
		// y axis: min and max labels on hairlines
		for(const v of [min, max])
			s += `<line class="grid" x1="${f.left}" x2="${f.w - f.right}" y1="${y(v)}" y2="${y(v)}"/>`
				+ `<text class="axis" x="${f.left - 4}" y="${y(v) + 4}" text-anchor="end">${esc((opts.fmt || String)(Math.round(v)))}</text>`;
		for(const r of opts.refs || [])
			s += `<line class="ref" x1="${f.left}" x2="${f.w - f.right}" y1="${y(r.v)}" y2="${y(r.v)}"/>`
				+ `<text class="axis" x="${f.w - f.right - 2}" y="${y(r.v) - 3}" text-anchor="end">${esc(r.label)}</text>`;
		// The line, broken where data is missing (null value or a gap longer than 1.5 buckets)
		let d = '', prev = null;
		for(const p of points) {
			if(p.v == null) {
				prev = null;
				continue;
			}
			d += `${prev && p.t - prev.t <= 1.5 * opts.bucket ? 'L' : 'M'}${f.x(p.t).toFixed(1)},${y(p.v).toFixed(1)}`;
			prev = p;
		}
		s += `<path class="series" d="${d}"/>`;
		const last = [...points].reverse().find(p => p.v != null);
		s += `<circle class="series-end" cx="${f.x(last.t)}" cy="${y(last.v)}" r="4"/></svg>`;
		el.innerHTML = s;
		hover(el, f, points, from, to);
	}

	function strip(el, points, opts = {}) {
		const {from, to} = opts, height = opts.height || 44;
		if(!points.some(p => p.s)) {
			el.innerHTML = '<p class="muted">No data yet.</p>';
			return;
		}
		const f = frame(el, from, to, height, points, {...opts, left: opts.left ?? 40});
		const mid = (f.top + f.bottom) / 2;
		let s = f.s;
		const wOf = p => Math.max(1.5, f.x(p.t + opts.bucket) - f.x(p.t) - 0.5);
		for(const p of points) {
			if(p.s === 'good')
				s += `<rect class="st-good" x="${f.x(p.t)}" y="${mid - 2}" width="${wOf(p)}" height="4"/>`;
			else if(p.s === 'bad')
				s += `<rect class="st-bad" x="${f.x(p.t)}" y="${f.top}" width="${wOf(p)}" height="${f.bottom - f.top}" rx="1"/>`;
			else if(p.s === 'part')
				s += `<rect class="st-bad" x="${f.x(p.t)}" y="${mid - 7}" width="${wOf(p)}" height="14" rx="1"/>`;
		}
		el.innerHTML = s + '</svg>';
		hover(el, f, points, from, to);
	}

	function spark(points, opts = {}) {
		const w = opts.width || 120, h = opts.height || 26;
		const vals = points.map(p => p.v).filter(v => v != null);
		if(vals.length < 2)
			return '';
		const min = Math.min(...vals), max = Math.max(...vals, min + 1);
		const t0 = points[0].t, t1 = points[points.length - 1].t || t0 + 1;
		let d = '', prev = null;
		for(const p of points) {
			if(p.v == null) {
				prev = null;
				continue;
			}
			const X = 2 + (w - 6) * (p.t - t0) / Math.max(1, t1 - t0), Y = h - 3 - (h - 6) * (p.v - min) / (max - min);
			d += `${prev ? 'L' : 'M'}${X.toFixed(1)},${Y.toFixed(1)}`;
			prev = p;
		}
		const last = [...points].reverse().find(p => p.v != null);
		const lx = 2 + (w - 6) * (last.t - t0) / Math.max(1, t1 - t0), ly = h - 3 - (h - 6) * (last.v - min) / (max - min);
		return `<svg class="spark" width="${w}" height="${h}" role="img" aria-label="${esc(opts.label || '')}">`
			+ `<path class="series" d="${d}"/><circle class="series-end" cx="${lx}" cy="${ly}" r="3"/></svg>`;
	}

	return {line, strip, spark};
})();
