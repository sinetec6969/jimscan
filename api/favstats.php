<?php
// JimScan: cached stats for every Scan-page favorite in one request, so the Keyed / Rx% / LCnt columns
// fill in at page load instead of one node per second. Never contacts stats.allstarlink.org itself:
// nodes not yet cached are left to the normal one-at-a-time loop (stats/stats.php).
// POST nodes=27339,2560,...  (max 300)
require_once('../include/apiInit.php');
if(!readOk())
	jsonErr('Not permitted', 403);
$nodes = array_slice(array_unique(array_filter(explode(',', $_POST['nodes'] ?? ''), 'ctype_digit')), 0, 300);
$time = time();
$out = [];
foreach($nodes as $n) {
	$r = jimAslStats($n, 0, false);
	if(!$r['raw'] || $time - $r['fetched'] > 1800)
		continue;
	$s = parseStats(json_decode($r['raw']), $time);
	if(!isset($s->node))
		continue;
	$s->ktf = isset($s->keytime) ? secsToTimeUnits($s->keytime) : '-';
	$s->age = $time - $r['fetched'];
	$out[] = $s;
}
jsonOut(['ok' => true, 'stats' => $out]);
