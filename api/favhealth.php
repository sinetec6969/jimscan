<?php
// JimScan: activity check of the nodes in a favorites file (same rules as check_nodes.py).
// GET ?favsfile=<path from the selector> (default: active favorites file).
// Each node is re-checked at most every 30 min (the collector keeps them warm) and at most 3 nodes are fetched per request,
// so the list fills in over a few refreshes without hammering stats.allstarlink.org.
require_once('../include/apiInit.php');
if(!readOk())
	jsonErr('Not permitted', 403);
chdir('..');
$active = '';
$files = findFavsFiles($active);
$file = $_GET['favsfile'] ?? $active;
if(!in_array($file, $files, true))
	jsonErr('Unknown favorites file');

$ini = @parse_ini_file($file, true);
if($ini === false)
	jsonErr('Could not parse favorites file');
$favs = [];
foreach($ini as $sec) {
	foreach(($sec['cmd'] ?? []) as $i => $c) {
		if(preg_match('/[0-9]{4,8}/', $c, $m) && !isset($favs[$m[0]]))
			$favs[$m[0]] = trim($sec['label'][$i] ?? '');
	}
}
$astdb = readAstDb2() ?: [];
$stats = jimNodeStats(array_keys($favs), 1800, 3);
$rows = [];
$counts = [];
foreach($favs as $n => $label) {
	$s = $stats[$n] ?? null;
	$in = isset($astdb[$n]);
	$cls = jimClassify($s, $in);
	$counts[$cls] = ($counts[$cls] ?? 0) + 1;
	$rows[] = ['node' => (string)$n, 'label' => $label, 'call' => $in ? $astdb[$n][1] : '', 'class' => $cls,
		'linked' => $s['linked'] ?? null, 'tx_pct' => $s['tx_pct'] ?? null, 'keyed' => $s['keyed'] ?? null,
		'checked' => $s['fetched'] ?? null];
}
jsonOut(['ok' => true, 'file' => basename($file), 'files' => array_map('basename', $files), 'paths' => $files,
	'counts' => $counts, 'pending' => $counts['UNKNOWN'] ?? 0, 'nodes' => $rows]);
