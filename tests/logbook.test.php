<?php
// Run: php tests/logbook.test.php [--online]   (uses a temp DB; --online also tests a live HamDB lookup of W1AW)
require __DIR__ . '/../include/LogModel.php';
require __DIR__ . '/../include/Lookup.php';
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
