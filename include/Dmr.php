<?php
// JimScan: DMR hotspot (Pi-Star + BrandMeister). The collector reads the hotspot (tools/jimscan_dmr.py); this file
// holds the Scan-page strip and the Station page's one-off probe. Nothing here changes the hotspot.

define('JIM_BM_API', 'https://api.brandmeister.network/v2');

// The strip above Connection Status on the Scan page. js/dmr.js fills it in. Empty when DMR is off.
function jimDmrStrip() {
	global $urlbase;
	if(!jimSettings()['dmr']['enabled'])
		return '';
	$v = jimAssetVer();
	return '<details class="dmrstrip" id="dmrStrip"><summary><span class="dmrdot"></span><b>DMR</b> '
		. '<span class="dmrline muted">checking the hotspot&hellip;</span></summary><div class="dmrbody"></div></details>' . NL
		. "<script src=\"$urlbase/js/dmr.js?v=$v\" defer></script>" . NL;
}

// One live look at a Pi-Star for the Station page: is it a Pi-Star, which DMR ID and BrandMeister hotspot ID
// does it use, and does BrandMeister know that ID. $host must already be checked with jimDmrHost().
function jimDmrProbe($host) {
	$r = ['host' => $host, 'reachable' => false];
	$code = 0;
	$error = '';
	$t0 = microtime(true);
	$info = jimHttpGet("http://$host/mmdvmhost/repeaterinfo.php", $code, $error, 5);
	if($info === null || $code != 200) {
		$r['error'] = $error ?: "HTTP $code";
		return $r;
	}
	$r['reachable'] = true;
	$r['ms'] = (int)round((microtime(true) - $t0) * 1000);
	if(stripos($info, 'Modes Enabled') === false) {
		$r['error'] = 'It answered, but not like a Pi-Star dashboard. Is this the right address?';
		return $r;
	}
	$r['pistar'] = true;
	if(preg_match('#<th>DMR ID</th>\s*<td[^>]*>\s*([0-9]{6,8})\s*<#i', $info, $m))
		$r['dmr_id'] = $m[1];
	if(preg_match('#<th>Rx</th>\s*<td[^>]*>\s*([0-9.]+)\s*MHz#i', $info, $m))
		$r['rx_mhz'] = (float)$m[1];
	$idx = jimHttpGet("http://$host/", $code, $error, 5);
	if($idx && preg_match('#Pi-Star:\s*([0-9][0-9.]*)\s*/\s*Dashboard:\s*([0-9]+)#', $idx, $m))
		$r['version'] = "Pi-Star $m[1] (dashboard $m[2])";
	// The BrandMeister panel shows the hotspot ID it logs in with (the DMR ID plus an optional 2-digit suffix)
	$bm = jimHttpGet("http://$host/mmdvmhost/bm_links.php", $code, $error, 8);
	if($bm && preg_match('#<td>\s*([^<]*)</td>\s*<td>\s*([0-9]{6,9})\s*</td>#', $bm, $m)) {
		$r['master'] = trim(html_entity_decode($m[1]));
		$r['hotspot_id'] = $m[2];
	}
	if(empty($r['hotspot_id']))
		return $r;
	$dev = jimHttpGet(JIM_BM_API . '/device/' . $r['hotspot_id'], $code, $error, 8);
	$d = $dev ? json_decode($dev, true) : null;
	if($code == 200 && is_array($d) && !empty($d['id']))
		$r['bm'] = ['callsign' => (string)($d['callsign'] ?? ''), 'status_text' => (string)($d['statusText'] ?? ''),
			'master' => $d['lastKnownMaster'] ?? null, 'last_seen' => (string)($d['last_seen'] ?? '')];
	else
		$r['bm_error'] = $code == 404 ? 'BrandMeister doesn\'t know this ID' : ($error ?: "BrandMeister API: HTTP $code");
	return $r;
}
