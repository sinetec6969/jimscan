<?php
// JimScan: cached public stats for a few AllStar nodes (stats.allstarlink.org).
// GET ?nodes=27339,2560  (max 12). Cached 120 s per node; at most 4 new fetches per request.
require_once('../include/apiInit.php');
if(!readOk())
	jsonErr('Not permitted', 403);
$nodes = array_slice(array_unique(array_filter(explode(',', $_GET['nodes'] ?? ''), 'ctype_digit')), 0, 12);
if(!$nodes)
	jsonErr('nodes= required');
$out = [];
foreach(jimNodeStats($nodes, 120, 4) as $n => $s)
	$out[$n] = $s ?: ['error' => 'unavailable'];
jsonOut(['ok' => true, 'nodes' => $out]);
