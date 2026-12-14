// JimScan net schedule math. Nets are stored in the time zone they are published in (IANA zone or UTC);
// occurrences are computed as real instants so DST in either zone is handled automatically.
// Works in the browser (window.NetSched) and in Node (module.exports) for unit tests.
'use strict';
(function(root) {
	const DAY = 86400000;
	const WD = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
	const fmtCache = {};

	function parts(ms, tz) {
		const f = fmtCache[tz] || (fmtCache[tz] = new Intl.DateTimeFormat('en-US', {
			timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit',
			hour: '2-digit', minute: '2-digit', weekday: 'short'}));
		const o = {};
		for(const p of f.formatToParts(new Date(ms)))
			o[p.type] = p.value;
		return {y: +o.year, m: +o.month, d: +o.day, h: +o.hour % 24, mi: +o.minute, wd: o.weekday};
	}

	// Wall-clock time in tz -> UTC ms. Two passes settle the offset, including across DST changes.
	function zonedToUtc(y, m, d, h, mi, tz) {
		const want = Date.UTC(y, m - 1, d, h, mi);
		let guess = want;
		for(let i = 0; i < 3; i++) {
			const p = parts(guess, tz);
			const diff = Date.UTC(p.y, p.m - 1, p.d, p.h, p.mi) - want;
			if(diff === 0)
				break;
			guess -= diff;
		}
		return guess;
	}

	function ymd(ms) { // calendar fields of a UTC-midnight "date" value
		const t = new Date(ms);
		return {y: t.getUTCFullYear(), m: t.getUTCMonth() + 1, d: t.getUTCDate(), wd: WD[t.getUTCDay()],
			iso: t.toISOString().slice(0, 10)};
	}

	// All occurrences of a net overlapping [fromMs, toMs).
	function occurrences(net, fromMs, toMs) {
		const out = [];
		const [hh, mm] = net.time.split(':').map(Number);
		const dur = (net.duration_min || 60) * 60000;
		const p = parts(fromMs, net.tz);
		const base = Date.UTC(p.y, p.m - 1, p.d);
		const ndays = Math.ceil((toMs - fromMs) / DAY) + 2;
		for(let k = -1; k <= ndays; k++) {
			const c = ymd(base + k * DAY);
			if(!net.days.includes(c.wd))
				continue;
			if(net.starts && c.iso < net.starts)
				continue;
			const start = zonedToUtc(c.y, c.m, c.d, hh, mm, net.tz);
			const end = start + dur;
			if(end > fromMs && start < toMs)
				out.push({net, start, end});
		}
		return out;
	}

	function allOccurrences(nets, fromMs, toMs) {
		return nets.flatMap(n => occurrences(n, fromMs, toMs)).sort((a, b) => a.start - b.start);
	}

	// Start of the current week (Sunday 00:00) in the display zone, as UTC ms.
	function weekStart(nowMs, tz) {
		const p = parts(nowMs, tz);
		const today = Date.UTC(p.y, p.m - 1, p.d);
		const sun = ymd(today - WD.indexOf(p.wd) * DAY);
		return zonedToUtc(sun.y, sun.m, sun.d, 0, 0, tz);
	}

	// "13:00 UTC" / "9:00 AM AKST" style label for how the net publishes its time.
	function publishedLabel(net, startMs) {
		if(net.tz === 'UTC')
			return net.time.replace(':', '') + 'Z';
		return new Intl.DateTimeFormat('en-US', {timeZone: net.tz, hour: 'numeric', minute: '2-digit',
			timeZoneName: 'short'}).format(new Date(startMs));
	}

	const api = {parts, zonedToUtc, occurrences, allOccurrences, weekStart, publishedLabel, WD, DAY};
	if(typeof module === 'object' && module.exports)
		module.exports = api;
	else
		root.NetSched = api;
})(typeof window !== 'undefined' ? window : globalThis);
