<?php
// JimScan: Station page API (Admin only).
//   GET               -> settings, defaults, detected USB devices and LAN ranges, the LAN rule in effect
//   POST (JSON body)  -> validate and save settings; returns the cleaned settings and any problems
// POST needs the X-JimScan: 1 header. LAN changes take effect at the next sudo ./deploy.sh.
require_once('../include/apiInit.php');
if(!adminUser())
	jsonErr('Only an Admin user can change station settings', 401);

if($_SERVER['REQUEST_METHOD'] !== 'POST') {
	$st = json_decode((string)@file_get_contents(JIM_STATUSFILE), true) ?: [];
	jsonOut(['ok' => true, 'settings' => jimSettings(), 'defaults' => jimSettingsDefaults(),
		'saved' => is_file(JIM_SETTINGSFILE), 'usb_detected' => jimUsbScan(),
		'lan_detected' => $st['lan_detected'] ?? [], 'lan_applied' => jimLanApplied(),
		'tz_list' => DateTimeZone::listIdentifiers()]);
}
if(($_SERVER['HTTP_X_JIMSCAN'] ?? '') !== '1')
	jsonErr('Missing request header', 400);
$in = json_decode((string)file_get_contents('php://input'), true);
if(!is_array($in))
	jsonErr('Expected a JSON body');
$err = [];
$clean = jimSettingsClean($in, $err);
if($err)
	jsonOut(['ok' => false, 'error' => 'Nothing saved: ' . implode('; ', $err), 'problems' => $err], 400);
if(!jimSettingsSave($clean))
	jsonErr('Could not write ' . JIM_SETTINGSFILE, 500);
$applied = jimLanApplied();
jsonOut(['ok' => true, 'settings' => $clean,
	'lan_pending' => $applied !== null && $applied != $clean['lan_ranges']]);
