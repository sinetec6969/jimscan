// Run: node tests/netsched.test.js
'use strict';
const assert = require('assert');
const path = require('path');
const S = require('../js/netsched.js');
const nets = require('../data/nets.json').nets;
const byId = id => nets.find(n => n.id === id);
const et = ms => new Intl.DateTimeFormat('en-US', {timeZone: 'America/New_York', weekday: 'short',
	hour: '2-digit', minute: '2-digit', hourCycle: 'h23'}).format(new Date(ms));
let n = 0;
function t(name, fn) { fn(); n++; console.log('ok', name); }
const first = (id, fromIso) => S.occurrences(byId(id), Date.parse(fromIso), Date.parse(fromIso) + 8 * S.DAY)[0];

t('UTC net: 1300Z = 08:00 ET in winter (EST)', () => {
	const o = first('philippine', '2026-12-14T00:00:00Z');
	assert.strictEqual(new Date(o.start).toISOString(), '2026-12-14T13:00:00.000Z');
	assert.strictEqual(et(o.start), 'Mon 08:00');
});
t('UTC net: 1300Z = 09:00 ET in summer (EDT, after 2027-03-14)', () => {
	const o = first('philippine', '2027-03-15T00:00:00Z');
	assert.strictEqual(et(o.start), 'Mon 09:00');
});
t('Pacific net: Insomniac 22:00 PT = 01:00 ET next day, winter and summer', () => {
	const w = first('insomniac-trivia', '2026-12-14T12:00:00Z');
	assert.strictEqual(new Date(w.start).toISOString(), '2026-12-15T06:00:00.000Z');
	assert.match(et(w.start), / 01:00$/);
	const s = first('insomniac-trivia', '2027-07-01T12:00:00Z');
	assert.match(et(s.start), / 01:00$/);
});
t('Alaska net: 09:00 AKST = 13:00 ET, Mon-Fri only', () => {
	const occ = S.occurrences(byId('amn'), Date.parse('2026-12-13T00:00:00Z'), Date.parse('2026-12-20T00:00:00Z'));
	assert.deepStrictEqual(occ.map(o => et(o.start)), ['Mon 13:00', 'Tue 13:00', 'Wed 13:00', 'Thu 13:00', 'Fri 13:00']);
});
t('UTC weekday crossing: PSRG Net Tue 0230Z = Mon 21:30 ET', () => {
	assert.strictEqual(et(first('psrg-net', '2026-12-14T00:00:00Z').start), 'Mon 21:30');
});
t('Net with a start date is not shown before it starts', () => {
	assert.strictEqual(S.occurrences(byId('skyhub-tech'), Date.parse('2026-12-13T00:00:00Z'), Date.parse('2027-01-05T00:00:00Z')).length, 0);
	const o = first('skyhub-tech', '2027-01-01T00:00:00Z');
	assert.strictEqual(et(o.start), 'Wed 21:00');
});
t('DST change day: ECR Brew Mon 2027-03-15 07:00 ET = 11:00Z', () => {
	const o = first('ecr-brew', '2027-03-15T00:00:00Z');
	assert.strictEqual(new Date(o.start).toISOString(), '2027-03-15T11:00:00.000Z');
});
t('"On now" at a mocked time: Tue 2026-12-15 20:30 ET has ECR Tech Net', () => {
	const now = Date.parse('2026-12-16T01:30:00Z');
	const on = S.allOccurrences(nets, now - 1, now + 1).filter(o => o.start <= now && now < o.end).map(o => o.net.id);
	assert.ok(on.includes('ecr-tech'), on.join(','));
});
t('weekStart is Sunday 00:00 ET', () => {
	const ws = S.weekStart(Date.parse('2026-12-16T15:00:00Z'), 'America/New_York');
	assert.strictEqual(new Date(ws).toISOString(), '2026-12-13T05:00:00.000Z');
});
t('every net in nets.json is well formed', () => {
	for(const x of nets) {
		assert.match(x.time, /^\d\d:\d\d$/, x.id);
		assert.ok(x.days.length && x.days.every(d => S.WD.includes(d)), x.id);
		assert.ok(x.nodes.length && x.nodes.every(v => Number.isInteger(v)), x.id);
		new Intl.DateTimeFormat('en-US', {timeZone: x.tz}); // throws on bad zone
	}
});
console.log(`${n} tests passed`);
