<?php
// JimScan logbook API.
// GET  ?a=list&q=&via=&limit=&offset=   ?a=get&id=   ?a=dupes&call=&qso_date=&band=&id=
//      ?a=export&fmt=adif|csv          ?a=settings
// POST (header X-JimScan: 1)  a=save (JSON body, id optional)  a=delete&id=  a=import (multipart file)
//      a=settings (JSON body; admin only)
require_once('../include/apiInit.php');
$log = jimLogInit();
$a = $_GET['a'] ?? '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
try {
	switch($post ? "post:$a" : $a) {
	case 'list':
		$r = $log->search(trim($_GET['q'] ?? ''), $_GET['limit'] ?? 100, $_GET['offset'] ?? 0, $_GET['via'] ?? '');
		jsonOut(['ok' => true] + $r);
	case 'get':
		$r = $log->get($_GET['id'] ?? 0);
		$r ? jsonOut(['ok' => true, 'qso' => $r]) : jsonErr('Not found', 404);
	case 'dupes':
		[$r] = $log->normalize($_GET + ['time_on' => '0000']);
		jsonOut(['ok' => true, 'dupes' => $log->dupes($r, $_GET['id'] ?? 0)]);
	case 'export':
		$rows = $log->all();
		$stamp = gmdate('Ymd-His');
		if(($_GET['fmt'] ?? 'adif') === 'csv') {
			header('Content-Type: text/csv; charset=utf-8');
			header("Content-Disposition: attachment; filename=\"jimscan-log-$stamp.csv\"");
			echo $log->exportCsv($rows);
		} else {
			global $JimScanVersion;
			header('Content-Type: text/plain; charset=utf-8');
			header("Content-Disposition: attachment; filename=\"jimscan-log-$stamp.adi\"");
			echo $log->exportAdif($rows, 'JimScan', ltrim($JimScanVersion, 'v'));
		}
		exit();
	case 'settings':
		require_once('../include/Lookup.php');
		$sec = jimSecrets();
		jsonOut(['ok' => true, 'admin' => adminUser(), 'settings' => [
			'station_callsign' => $log->cfg('station_callsign', 'KR4BPW'),
			'my_gridsquare' => $log->cfg('my_gridsquare', ''),
			'default_via' => $log->cfg('default_via', 'AllStar'),
			'default_mode' => $log->cfg('default_mode', 'FM'),
			'qrz_user' => $sec['qrz_user'] ?? '',
			'qrz_configured' => !empty($sec['qrz_user']) && !empty($sec['qrz_pass']),
		], 'via' => LogModel::VIA]);
	case 'post:save':
		$in = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int)($in['qso_id'] ?? 0);
		if($id && !$log->get($id))
			jsonErr('Not found', 404);
		[$r, $err] = $log->normalize($in);
		if($err)
			jsonErr(implode('; ', $err));
		$id = $log->save($r, $id ?: null);
		jsonOut(['ok' => true, 'qso' => $log->get($id), 'dupes' => $log->dupes($r, $id)]);
	case 'post:delete':
		$log->delete($_GET['id'] ?? 0) ? jsonOut(['ok' => true]) : jsonErr('Not found', 404);
	case 'post:import':
		$f = $_FILES['file'] ?? null;
		if(!$f || $f['error'] !== UPLOAD_ERR_OK)
			jsonErr('Upload failed');
		if($f['size'] > 10 * 1048576)
			jsonErr('File too large (10 MB max)');
		$text = file_get_contents($f['tmp_name']);
		$isAdif = stripos($text, '<EOH>') !== false || stripos($text, '<EOR>') !== false;
		$recs = $isAdif ? LogModel::parseAdif($text) : LogModel::parseCsv($text);
		if(!$recs)
			jsonErr('No records found (expecting ADIF or a CSV exported by JimScan)');
		$def = ['station_callsign' => $log->cfg('station_callsign', 'KR4BPW'), 'my_gridsquare' => $log->cfg('my_gridsquare', '')];
		jsonOut(['ok' => true, 'format' => $isAdif ? 'ADIF' : 'CSV'] + $log->import($recs, $def));
	case 'post:settings':
		if(!adminUser())
			jsonErr('Admin only', 403);
		$in = json_decode(file_get_contents('php://input'), true) ?: [];
		$sc = strtoupper(trim($in['station_callsign'] ?? ''));
		if($sc !== '' && !preg_match('#^[A-Z0-9/]{3,15}$#', $sc))
			jsonErr('Station callsign looks invalid');
		$log->setCfg('station_callsign', $sc);
		$log->setCfg('my_gridsquare', LogModel::grid($in['my_gridsquare'] ?? ''));
		$log->setCfg('default_via', in_array($in['default_via'] ?? '', LogModel::VIA, true) ? $in['default_via'] : 'AllStar');
		$log->setCfg('default_mode', strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $in['default_mode'] ?? 'FM'), 0, 12)));
		// QRZ: blank password keeps the stored one; clear_qrz removes both
		$sec = jimSecrets();
		if(!empty($in['clear_qrz'])) {
			unset($sec['qrz_user'], $sec['qrz_pass']);
		} else {
			if(isset($in['qrz_user']))
				$sec['qrz_user'] = trim($in['qrz_user']);
			if(($in['qrz_pass'] ?? '') !== '')
				$sec['qrz_pass'] = $in['qrz_pass'];
		}
		if(!jimSaveSecrets($sec))
			jsonErr('Could not write ' . JIM_DATADIR . '/secrets.ini', 500);
		@unlink(JIM_DATADIR . '/cache/lookup/qrz_session');
		jsonOut(['ok' => true]);
	default:
		jsonErr('Unknown action');
	}
} catch(Exception $e) {
	jsonErr('Logbook error: ' . $e->getMessage(), 500);
}
