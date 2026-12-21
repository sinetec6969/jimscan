<?php
// JimScan: DMR hotspot status (Scan-page strip, Status-page card). Read-only.
//   GET                       -> the "dmr" section of the collector snapshot (tools/jimscan_dmr.py)
//   GET ?a=probe&host=HOST    -> Admin: check that HOST is a Pi-Star and find its IDs, for the Station page
require_once('../include/apiInit.php');
if(!readOk())
	jsonErr('Not permitted', 403);
$cfg = jimSettings()['dmr'];
$loggedIn = isset($user->user_id) && validDbID($user->user_id);

if(($_GET['a'] ?? '') === 'probe') {
	if(!adminUser())
		jsonErr('Only an Admin user can set up the DMR hotspot', 401);
	$host = jimDmrHost($_GET['host'] ?? '');
	if($host === null)
		jsonErr('Not an allowed address: use the Pi-Star\'s name on your network or tailnet, or a private or Tailscale IP');
	jsonOut(['ok' => true] + jimDmrProbe($host));
}

$raw = @file_get_contents(JIM_STATUSFILE);
$s = $raw ? json_decode($raw, true) : null;
$out = ['ok' => true, 'enabled' => $cfg['enabled'], 'age_s' => is_array($s) ? time() - (int)($s['generated'] ?? 0) : null,
	'dmr' => null];
if(!$cfg['enabled'])
	jsonOut($out);
if(!is_array($s))
	jsonOut(['error' => 'No status yet. Is jimscan-collect.timer running?'] + $out);
$d = $s['dmr'] ?? null;
// A snapshot from before the hotspot's settings changed would describe the wrong hotspot
if(is_array($d) && ($d['pistar']['host'] ?? '') === $cfg['pistar_host'] && ($d['hotspot_id'] ?? '') === $cfg['hotspot_id'])
	$out['dmr'] = $d;
if($loggedIn) {
	$out['pistar_url'] = 'http://' . $cfg['pistar_host'] . '/';
} elseif($out['dmr']) {
	unset($out['dmr']['pistar']['host']);
	$out['dmr']['problems'] = array_map(fn($p) => str_replace($cfg['pistar_host'], 'the Pi-Star', $p), $out['dmr']['problems'] ?? []);
}
jsonOut($out);
