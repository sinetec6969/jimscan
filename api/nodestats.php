<?php
// JimScan: cached public stats for a few AllStar nodes (stats.allstarlink.org).
// GET ?nodes=27339,2560  (max 12). Each node is fetched at most once per CACHE_TTL seconds,
// and at most MAX_FETCH new fetches happen per request, so page refreshes never hammer the API.
require_once('../include/apiInit.php');
if(!readOk())
	jsonErr('Not permitted', 403);

const CACHE_TTL = 120;
const MAX_FETCH = 4;
$dir = JIM_DATADIR . '/cache/nodestats';
if(!is_dir($dir))
	@mkdir($dir, 02775, true);

$nodes = array_slice(array_unique(array_filter(explode(',', $_GET['nodes'] ?? ''), 'ctype_digit')), 0, 12);
if(!$nodes)
	jsonErr('nodes= required');

$out = [];
$fetched = 0;
foreach($nodes as $n) {
	$f = "$dir/$n.json";
	$c = is_file($f) ? json_decode(file_get_contents($f), true) : null;
	if(!$c || time() - ($c['fetched'] ?? 0) > CACHE_TTL) {
		if($fetched < MAX_FETCH) {
			if($fetched)
				usleep(300000);
			$fetched++;
			$fresh = fetchNodeStats($n);
			if($fresh) {
				$c = $fresh;
				@file_put_contents("$f.tmp", json_encode($c));
				@rename("$f.tmp", $f);
			}
		}
	}
	$out[$n] = $c ?: ['error' => 'unavailable'];
}
jsonOut(['ok' => true, 'nodes' => $out]);

function fetchNodeStats($n) {
	$ctx = stream_context_create(['http' => ['timeout' => 8, 'user_agent' => 'JimScan/0.1 (AllScan fork)',
		'ignore_errors' => true]]);
	$raw = @file_get_contents("https://stats.allstarlink.org/api/stats/$n", false, $ctx);
	$d = $raw ? json_decode($raw, true) : null;
	if(!is_array($d) || empty($d['stats']))
		return null;
	$s = $d['stats'];
	$data = $s['data'] ?? [];
	$up = (float)($data['apprptuptime'] ?? 0);
	$tx = (float)($data['totaltxtime'] ?? 0);
	$upd = isset($s['updated_at']) ? strtotime($s['updated_at']) : 0;
	return [
		'fetched' => time(),
		'updated' => $upd,
		'linked' => is_array($data['linkedNodes'] ?? null) ? count($data['linkedNodes']) : 0,
		'keyed' => !empty($data['keyed']),
		'tx_pct' => $up ? round(100 * $tx / $up, 1) : null,
	];
}
