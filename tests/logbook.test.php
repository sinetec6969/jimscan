<?php
// Run: php tests/logbook.test.php [--online]   (uses a temp DB; --online also tests a live HamDB lookup of W1AW)
require __DIR__ . '/../include/LogModel.php';
require __DIR__ . '/../include/Lookup.php';
require __DIR__ . '/../include/QrzLogbook.php';
$tmp = sys_get_temp_dir() . '/jimscan-test-' . getmypid();
@mkdir($tmp);
$n = 0;
function t($name, $cond, $info='') {
	global $n;
	if(!$cond) { fwrite(STDERR, "FAIL $name $info\n"); exit(1); }
	$n++; echo "ok $name\n";
}
$L = new LogModel("$tmp/t.db");

[$r, $e] = $L->normalize(['call' => ' w1aw ', 'qso_date' => '2026-12-13', 'time_on' => '23:05', 'freq' => '146.52', 'mode' => 'fm',
	'gridsquare' => 'fn31PR', 'via' => 'RF', 'name' => 'Hiram']);
t('normalize: clean record', !$e && $r['call'] === 'W1AW' && $r['qso_date'] === '20261213' && $r['time_on'] === '2305'
	&& $r['band'] === '2m' && $r['mode'] === 'FM' && $r['gridsquare'] === 'FN31pr', json_encode([$r, $e]));
[, $e] = $L->normalize(['call' => 'x', 'qso_date' => '2026-02-30', 'time_on' => '2561', 'freq' => 'abc', 'asl_node' => '12a']);
t('normalize: rejects bad call/date/time/freq/node', count($e) === 5, json_encode($e));
t('band lookup', LogModel::band(14.074) === '20m' && LogModel::band(446.0) === '70cm' && LogModel::band(100) === '');

$id = $L->save($r);
t('save + get', ($g = $L->get($id)) && $g['call'] === 'W1AW' && abs($g['freq'] - 146.52) < 1e-9);
[$r2] = $L->normalize(['call' => 'KR4BPW', 'qso_date' => '2026-12-13', 'time_on' => '1300', 'via' => 'AllStar', 'asl_node' => '27339',
	'comment' => "ECR Morning Brew, said \"hi\" & 'bye' <test>", 'mode' => 'FM']);
$id2 = $L->save($r2);
t('search by node and text', $L->search('27339')['total'] === 1 && $L->search('hiram')['total'] === 1 && $L->search('')['total'] === 2);
t('search escapes LIKE wildcards', $L->search('%')['total'] === 0 && $L->search('W_AW')['total'] === 0 && $L->search('W1A')['total'] === 1);
t('dupe warning: same call/day/band', count($L->dupes($r)) === 1 && count($L->dupes($r, $id)) === 0);
$g['comment'] = 'edited';
[$ge] = $L->normalize($g);
$L->save($ge, $id);
t('update', $L->get($id)['comment'] === 'edited');

$adif = $L->exportAdif($L->all());
t('ADIF has header and 2 records', strpos($adif, '<EOH>') !== false && substr_count($adif, '<EOR>') === 2);
t('ADIF length counts bytes', strpos($adif, '<APP_JIMSCAN_ASL_NODE:5>27339') !== false && strpos($adif, '<FREQ:6>146.52') !== false, $adif);
$parsed = LogModel::parseAdif($adif);
$pk = array_column($parsed, null, 'call');
t('ADIF parse round trip', count($parsed) === 2 && $pk['KR4BPW']['comment'] === $r2['comment'] && $pk['KR4BPW']['asl_node'] === '27339', json_encode($parsed));
$res = $L->import($parsed);
t('re-import detects exact duplicates', $res['imported'] === 0 && $res['duplicates'] === 2, json_encode($res));
$ext = "header text\n<ADIF_VER:5>3.1.4<EOH>\n<call:4>N0CL<qso_date:8>20261201<time_on:6>140000<band:3>20m<mode:3>FT8<freq:9>14.074000<rst_sent:3>-10<extra_field:3>xyz<eor>\n";
$res = $L->import(LogModel::parseAdif($ext), ['station_callsign' => 'KR4BPW']);
t('import external ADIF (lowercase tags, unknown fields, defaults)', $res['imported'] === 1 && $L->search('N0CL')['rows'][0]['station_callsign'] === 'KR4BPW', json_encode($res));
$bad = $L->import([['call' => 'K1ABC', 'qso_date' => 'nope', 'time_on' => '1200']]);
t('import reports invalid records', $bad['invalid'] === 1 && count($bad['errors']) === 1);

[$f] = $L->normalize(['call' => 'K2ABC', 'qso_date' => '20261202', 'time_on' => '0100', 'comment' => '=HYPERLINK("http://x")']);
$L->save($f);
$csv = $L->exportCsv($L->all());
t('CSV neutralizes formulas', strpos($csv, "'=HYPERLINK") !== false);
$L2 = new LogModel("$tmp/t2.db");
$res = $L2->import(LogModel::parseCsv($csv));
t('CSV round trip into empty log', $res['imported'] === 4 && $L2->search('K2ABC')['rows'][0]['comment'] === '=HYPERLINK("http://x")', json_encode($res));

t('baseCall', Lookup::baseCall('ve3/w1aw/p') === 'W1AW' && Lookup::baseCall('KR4BPW') === 'KR4BPW' && Lookup::baseCall('<x>') === '' && Lookup::baseCall('12345') === '');

// ---- v0.5: upgrade of an older logbook, net check-ins, QRZ Logbook state, LoTW, stats ----
$old = new SQLite3("$tmp/old.db");
$old->exec('CREATE TABLE qso (qso_id INTEGER PRIMARY KEY, call TEXT NOT NULL, qso_date TEXT NOT NULL, time_on TEXT NOT NULL,
	band TEXT, freq REAL, mode TEXT, submode TEXT, rst_sent TEXT, rst_rcvd TEXT, name TEXT, qth TEXT, state TEXT, country TEXT,
	gridsquare TEXT, station_callsign TEXT, my_gridsquare TEXT, via TEXT, asl_node TEXT, comment TEXT, created INTEGER NOT NULL,
	updated INTEGER NOT NULL)');
$old->exec("INSERT INTO qso (call, qso_date, time_on, created, updated) VALUES ('W1AW', '20250101', '1200', 1, 1)");
$old->close();
$O = new LogModel("$tmp/old.db");
$g = $O->get(1);
t('older logbook upgraded in place, contacts kept', $g['call'] === 'W1AW' && array_key_exists('net_id', $g) && array_key_exists('qrz_status', $g));
new LogModel("$tmp/old.db");
t('upgrade runs once (second open is fine)', true);

$V = new LogModel("$tmp/v5.db");
$v1 = $V->save($r);
$v2 = $V->save($r2);
[$c] = $V->normalize(['call' => 'N4NCS', 'qso_date' => '2026-12-14', 'time_on' => '1200', 'via' => 'AllStar', 'net_id' => 'ecr-brew', 'mode' => 'FM']);
$vNet = $V->save($c);
[$bad] = $V->normalize(['call' => 'N4NCS', 'qso_date' => '2026-12-14', 'time_on' => '1200', 'net_id' => '../x']);
t('net check-in stored; bad net id dropped', $V->get($vNet)['net_id'] === 'ecr-brew' && $bad['net_id'] === '');
t('ADIF export carries the net', str_contains($V->exportAdif([$V->get($vNet)]), '<APP_JIMSCAN_NET:8>ecr-brew'));
t('ADIF import reads it back', LogModel::parseAdif($V->exportAdif([$V->get($vNet)]))[0]['net_id'] === 'ecr-brew');

t('all three are pending upload', count($V->qrzPending()) === 3);
$V->setQrz($v1, 'ok', '9001');
$V->setQrz($v2, 'fail', null, 'Missing band');
t('pending excludes uploaded and failed', array_column($V->qrzPending(), 'qso_id') === [$vNet]);
t('retry pass finds failures from before it started', array_column($V->qrzPending(50, time() + 1), 'qso_id') === [$v2]
	&& $V->qrzPending(50, time() - 5) === []);
$V->save($V->normalize($V->get($v1))[0], $v1);
t('editing an uploaded contact marks it changed (logid kept)', $V->get($v1)['qrz_status'] === 'changed' && $V->get($v1)['qrz_logid'] === '9001');
t('counts', $V->qrzCounts() == ['changed' => 1, 'fail' => 1, 'new' => 1]);

[$lotw, $skip] = $V->lotwRows();
t('LoTW: only the RF contact with band and mode', count($lotw) === 1 && $lotw[0]['call'] === 'W1AW' && $skip === 2);
$rec = LogModel::adifRecord($lotw[0]);
t('upload/LoTW record: standard fields only', str_contains($rec, '<BAND:2>2m') && str_ends_with($rec, '<EOR>') && !str_contains($rec, 'APP_'));

$st = $V->stats();
t('stats', $st['total'] === 3 && $st['calls'] === 3 && $st['net'][0]['k'] === 'ecr-brew' && $st['net'][0]['last'] === '20261214'
	&& in_array(['k' => 'AllStar', 'n' => 2], $st['via']) && $st['grid'] === [['k' => 'FN31', 'n' => 1]], json_encode($st));

// ---- QRZ Logbook client, with a fake QRZ ----
$sent = [];
$reply = '';
$q = new QrzLogbook('ABCD-1234-EF56-7890');
$q->transport = function($f) use (&$sent, &$reply) { $sent[] = $f; return is_array($reply) ? $reply : [200, $reply]; };
$reply = 'RESULT=OK&LOGID=123456&COUNT=1';
t('upload ok', $q->upload($V->get($vNet)) === ['ok', '123456', null]);
t('sends KEY, INSERT and one ADIF record', $sent[0]['KEY'] === 'ABCD-1234-EF56-7890' && $sent[0]['ACTION'] === 'INSERT'
	&& str_contains($sent[0]['ADIF'], '<CALL:5>N4NCS') && substr_count($sent[0]['ADIF'], '<EOR>') === 1 && !isset($sent[0]['OPTION']));
$q->upload($V->get($v1));
t('a changed contact is sent with OPTION=REPLACE', ($sent[1]['OPTION'] ?? '') === 'REPLACE');
$reply = 'RESULT=FAIL&REASON=Unable to add QSO to database: duplicate&EXTENDED=';
t('duplicate counts as already there', $q->upload($V->get($vNet))[0] === 'dupe');
$reply = 'RESULT=FAIL&REASON=wrong station_callsign for this logbook W1AW';
t('failure keeps QRZ\'s reason', $q->upload($V->get($vNet)) === ['fail', null, 'wrong station_callsign for this logbook W1AW']);
$reply = 'RESULT=AUTH&REASON=invalid api key';
$u = $q->upload($V->get($vNet));
t('bad key: auth (stops a batch)', $u[0] === 'auth' && str_contains($u[2], 'refused the API key'));
$reply = [0, 'Could not resolve host'];
t('no internet: net (stops a batch)', $q->upload($V->get($vNet))[0] === 'net');
$reply = [503, 'busy'];
t('HTTP error: net', $q->upload($V->get($vNet))[2] === 'QRZ answered HTTP 503');
$reply = 'RESULT=OK&COUNT=42&DATA=' . rawurlencode('CALLSIGN=KR4BPW&BOOK_NAME=Main&COUNT=42');
$s = $q->status();
t('status: logbook call and count', $s['ok'] && $s['callsign'] === 'KR4BPW' && $s['count'] === 42, json_encode($s));
t('key format check', QrzLogbook::validKey('ABCD-1234-EF56-7890') && !QrzLogbook::validKey("AB\nCD") && !QrzLogbook::validKey('x'));

if(in_array('--online', $argv)) {
	$lk = new Lookup($L, [], "$tmp/cache");
	$a = $lk->lookup('W1AW');
	t('HamDB live lookup W1AW', $a['ok'] && $a['provider'] === 'hamdb' && $a['grid'] === 'FN31pr' && $a['state'] === 'CT', json_encode($a));
	$b = $lk->lookup('W1AW');
	t('second lookup is a cache hit', !empty($b['cached']));
	$c = $lk->lookup('ZZ9ZZZ');
	t('unknown call -> not found (cached 1 day)', !$c['ok'] && !empty($lk->lookup('ZZ9ZZZ')['cached']));
}
exec('rm -rf ' . escapeshellarg($tmp));
echo "$n tests passed\n";
