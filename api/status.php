<?php
// JimScan: system + AllStarLink status snapshot written by the jimscan-collect timer.
require_once('../include/apiInit.php');
if(!readOk())
	jsonErr('Not permitted', 403);
$raw = @file_get_contents(JIM_STATUSFILE);
$s = $raw ? json_decode($raw, true) : null;
if(!is_array($s))
	jsonErr('No status yet. Is jimscan-collect.timer running? (sudo ./deploy.sh installs it)', 503);
$s['age_s'] = time() - (int)($s['generated'] ?? 0);
// Addresses and raw registration lines only for logged-in users
if(!(isset($user->user_id) && validDbID($user->user_id))) {
	unset($s['tailscale']['ips'], $s['asterisk']['registration_raw']);
	$s['tailscale']['dns_name'] = isset($s['tailscale']['dns_name']) ? preg_replace('/^[^.]+/', '(hidden)', $s['tailscale']['dns_name']) : null;
}
jsonOut(['ok' => true, 'status' => $s]);
