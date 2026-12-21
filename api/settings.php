<?php
// JimScan: Station page API (Admin only).
//   GET               -> settings, defaults, detected USB devices and LAN ranges, the LAN rule in effect
//   POST (JSON body)  -> validate and save settings; returns the cleaned settings and any problems
// POST needs the X-JimScan: 1 header. LAN changes take effect at the next sudo ./deploy.sh.
require_once('../include/apiInit.php');
require_once('../include/NetSched.php');
if(!adminUser())
	jsonErr('Only an Admin user can change station settings', 401);

if($_SERVER['REQUEST_METHOD'] !== 'POST') {
	$st = json_decode((string)@file_get_contents(JIM_STATUSFILE), true) ?: [];
	$s = jimSettings();
	$s['alerts']['has_token'] = $s['alerts']['ntfy_token'] !== '';
	$s['alerts']['ntfy_token'] = ''; // write-only, like the QRZ password
	jsonOut(['ok' => true, 'settings' => $s, 'defaults' => jimSettingsDefaults(),
		'saved' => is_file(JIM_SETTINGSFILE), 'usb_detected' => jimUsbScan(),
		'lan_detected' => $st['lan_detected'] ?? [], 'lan_applied' => jimLanApplied(), 'dmr_detected' => $st['dmr_detected'] ?? [],
		'alerts_status' => $st['alerts'] ?? null, 'nets' => array_map(fn($n) => $n['name'], jimNetsLoad()),
		'tz_list' => DateTimeZone::listIdentifiers()]);
}
if(($_SERVER['HTTP_X_JIMSCAN'] ?? '') !== '1')
	jsonErr('Missing request header', 400);
$in = json_decode((string)file_get_contents('php://input'), true);
if(!is_array($in))
	jsonErr('Expected a JSON body');
$cur = jimSettings();
// Station-wide lists edited on other pages are kept unless sent
$in['followed_nets'] = $in['followed_nets'] ?? $cur['followed_nets'];
$in['dmr'] = $in['dmr'] ?? $cur['dmr'];
// The ntfy token is write-only: null keeps the saved one, '' with clear_token removes it
if(is_array($in['alerts'] ?? null) && ($in['alerts']['ntfy_token'] ?? null) === null)
	$in['alerts']['ntfy_token'] = empty($in['alerts']['clear_token']) ? $cur['alerts']['ntfy_token'] : '';
if(($_GET['a'] ?? '') === 'test') { // send a test alert with the settings on screen, without saving them
	$err = [];
	$a = jimAlertsClean((array)($in['alerts'] ?? []), $err);
	if($a['ntfy_topic'] === '')
		jsonErr('Choose an ntfy topic first');
	$e = jimNtfySend($a, 'JimScan test alert', 'Alerts from ' . gethostname() . ' work. 73!', 'white_check_mark');
	$e === '' ? jsonOut(['ok' => true]) : jsonErr($e, 502);
}
$err = [];
$clean = jimSettingsClean($in, $err);
if($err)
	jsonOut(['ok' => false, 'error' => 'Nothing saved: ' . implode('; ', $err), 'problems' => $err], 400);
if(!jimSettingsSave($clean))
	jsonErr('Could not write ' . JIM_SETTINGSFILE, 500);
$applied = jimLanApplied();
$clean['alerts']['has_token'] = $clean['alerts']['ntfy_token'] !== '';
$clean['alerts']['ntfy_token'] = '';
jsonOut(['ok' => true, 'settings' => $clean,
	'lan_pending' => $applied !== null && $applied != $clean['lan_ranges']]);
