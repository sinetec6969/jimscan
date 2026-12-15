<?php
// Net schedule parity: js/netsched.js (Nets page), include/NetSched.php (auto-monitor scheduler) and
// tools/jimscan_nets.py (collector reminders) must produce identical occurrences for every net in
// data/nets.json, including across daylight-saving changes. JavaScript is the reference.
// Usage: php tests/netsched.parity.test.php
$root = dirname(__DIR__);
$wwwroot = dirname($root);
$asdir = basename($root);
require "$root/include/NetSched.php";
$n = 0;
function ok($c, $m) { global $n; if(!$c) { echo "FAIL $m\n"; exit(1); } $n++; echo "ok $m\n"; }

$windows = [
	'now' => [time(), time() + 8 * 86400],
	'US spring forward 2027' => [gmmktime(0, 0, 0, 3, 7, 2027), gmmktime(0, 0, 0, 3, 28, 2027)],
	'US fall back 2027' => [gmmktime(0, 0, 0, 10, 31, 2027), gmmktime(0, 0, 0, 11, 21, 2027)],
	'start date 2027-01-06' => [gmmktime(0, 0, 0, 1, 1, 2027), gmmktime(0, 0, 0, 1, 15, 2027)],
];
$nets = jimNetsLoad();
ok(count($nets) >= 20, count($nets) . ' nets loaded');
$js = <<<'JS'
const S = require(process.argv[1] + '/js/netsched.js'), d = require(process.argv[1] + '/data/nets.json');
const [from, to] = [+process.argv[2] * 1000, +process.argv[3] * 1000], out = {};
for(const n of d.nets) out[n.id] = S.occurrences(n, from, to).map(o => [o.start / 1000, o.end / 1000]);
console.log(JSON.stringify(out));
JS;
foreach($windows as $name => [$from, $to]) {
	$jsOut = json_decode(shell_exec('node -e ' . escapeshellarg($js) . ' ' . escapeshellarg($root) . " $from $to"), true);
	$pyOut = json_decode(shell_exec('python3 -I ' . escapeshellarg("$root/tools/jimscan_nets.py") . ' '
		. escapeshellarg("$root/data/nets.json") . " $from $to"), true);
	ok(is_array($jsOut) && is_array($pyOut), "$name: JS and Python ran");
	$phpOut = [];
	foreach($nets as $id => $net)
		$phpOut[$id] = array_map(fn($o) => [$o['start'], $o['end']], jimNetOccurrences($net, $from, $to));
	$total = array_sum(array_map('count', $jsOut));
	ok($total > 0, "$name: $total occurrences");
	foreach($jsOut as $id => $occ) {
		if(($phpOut[$id] ?? null) != $occ)
			ok(false, "$name: PHP differs for $id: " . json_encode($phpOut[$id] ?? null) . ' vs ' . json_encode($occ));
		if(($pyOut[$id] ?? null) != $occ)
			ok(false, "$name: Python differs for $id: " . json_encode($pyOut[$id] ?? null) . ' vs ' . json_encode($occ));
	}
	ok(true, "$name: PHP and Python match JavaScript for all " . count($jsOut) . ' nets');
}
// A UTC net keeps its UTC time while its Eastern time moves an hour across the US change
$psrg = $nets['psrg-nine-am'] ?? null;
ok($psrg !== null, 'PSRG Nine O\'clock (1600Z) found');
if($psrg) {
	$tz = new DateTimeZone('America/New_York');
	$before = jimNetOccurrences($psrg, gmmktime(0, 0, 0, 3, 8, 2027), gmmktime(0, 0, 0, 3, 9, 2027))[0]['start'] ?? 0;
	$after = jimNetOccurrences($psrg, gmmktime(0, 0, 0, 3, 15, 2027), gmmktime(0, 0, 0, 3, 16, 2027))[0]['start'] ?? 0;
	ok(gmdate('H:i', $before) === '16:00' && gmdate('H:i', $after) === '16:00', 'PSRG stays at 1600Z');
	ok((new DateTime("@$before"))->setTimezone($tz)->format('H:i') === '11:00'
		&& (new DateTime("@$after"))->setTimezone($tz)->format('H:i') === '12:00', 'and moves 11:00 -> 12:00 Eastern');
}
echo "$n tests passed\n";
