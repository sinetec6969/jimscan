<?php
// JimScan: callsign lookup (QRZ if configured, then HamDB). GET ?call=W1AW[&fresh=1]
require_once('../include/apiInit.php');
$log = jimLogInit();
require_once('../include/Lookup.php');
$lk = new Lookup($log, jimSecrets(), JIM_DATADIR . '/cache/lookup');
$r = $lk->lookup($_GET['call'] ?? '', !empty($_GET['fresh']));
jsonOut($r, $r['ok'] || ($r['error'] ?? '') === 'Not found' ? 200 : 400);
