<?php
// JimScan: per-net choices from the Nets page.
//   GET                                        -> followed nets, auto-monitored nets, whether the scheduler is on
//   POST {"net": id, "follow": true|false}      -> follow a net (reminders through alerts). Full permission or higher.
//   POST {"net": id, "auto": true|false}        -> auto-monitor a net through AllScan's scheduler. Same permission
//                                                 as AllScan's own Schedule button (modify), and the Scheduled
//                                                 Connects cfg must be on.
// POST needs the X-JimScan: 1 header.
require_once('../include/apiInit.php');
require_once('../include/NetAuto.php');
if(!readOk())
	jsonErr('Not allowed', 401);

function state() {
	$auto = [];
	foreach(jimAutoState(schedLoad()) as $id => $acts)
		$auto[$id] = ['monitor' => $acts['monitor'] ?? null, 'disconnect' => $acts['disconnect'] ?? null];
	return ['ok' => true, 'followed' => jimSettings()['followed_nets'], 'auto' => (object)$auto,
		'scheduler' => schedEnabled(), 'runner' => schedEnabled() && schedRunnerActive(),
		'can_follow' => jimCmdOk(), 'can_auto' => modifyOk(), 'alerts' => jimSettings()['alerts']['enabled']];
}

if($_SERVER['REQUEST_METHOD'] !== 'POST')
	jsonOut(state());
if(($_SERVER['HTTP_X_JIMSCAN'] ?? '') !== '1')
	jsonErr('Missing request header', 400);
$in = json_decode((string)file_get_contents('php://input'), true);
$id = is_array($in) ? (string)($in['net'] ?? '') : '';
$nets = jimNetsLoad();
if(!isset($nets[$id]))
	jsonErr('Unknown net');
schedSetTimezone();

if(array_key_exists('follow', $in)) {
	if(!jimCmdOk())
		jsonErr('Following nets needs Full permission', 401);
	$s = jimSettings();
	$f = array_values(array_diff($s['followed_nets'], [$id]));
	if($in['follow'] === true)
		$f[] = $id;
	$s['followed_nets'] = $f;
	$err = [];
	$clean = jimSettingsClean($s, $err);
	if(!jimSettingsSave($clean))
		jsonErr('Could not save ' . JIM_SETTINGSFILE . '. Check that it is writable by the web server', 500);
	jsonOut(state());
}

if(array_key_exists('auto', $in)) {
	if(!modifyOk())
		jsonErr('Auto-monitor needs Read/Modify permission or higher', 401);
	if(!schedEnabled())
		jsonErr('Turn on Scheduled Connects on the Cfgs page first (Admin)');
	[$ok, $msg, $added] = jimAutoSet($id, $in['auto'] === true);
	if(!$ok)
		jsonErr($msg);
	global $user;
	schedActivity(($in['auto'] === true ? 'Auto-monitor on: ' : 'Auto-monitor off: ') . $nets[$id]['name']
		. ' (by ' . ($user->name ?? 'user') . ')');
	$out = state();
	$out['added'] = array_map('schedDescribe', $added);
	jsonOut($out);
}
jsonErr('Nothing to change');
