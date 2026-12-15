<?php
// Auto-monitor (include/NetAuto.php): schedule entries from data/nets.json, the weekly resync across daylight
// saving, and the guards that keep it from touching links the user made. Uses a temporary schedule file and a
// fake AMI; sends nothing. Usage: php tests/netauto.test.php
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/jimscan-netauto-' . getmypid();
@mkdir($tmp);
define('SCHED_FILE', "$tmp/schedule.json");
define('JIM_AUTO_STATE', "$tmp/netauto.json");
$wwwroot = dirname($root);
$asdir = basename($root);
require "$root/include/NetAuto.php";
$n = 0;
function ok($c, $m) { global $n; if(!$c) { echo "FAIL $m\n"; exit(1); } $n++; echo "ok $m\n"; }
function at($s, $tz) { return (new DateTime($s, new DateTimeZone($tz)))->getTimestamp(); }
$nets = jimNetsLoad();

// A net published in Eastern time, shown on an Eastern Pi
date_default_timezone_set('America/New_York');
$now = at('2027-01-04 12:00', 'America/New_York'); // a Monday
$e = jimAutoEntries($nets['ecr-brew'], $now);
ok(count($e) === 2, 'ECR Morning Brew: a monitor and a disconnect entry');
ok($e[0]['action'] === 'monitor' && $e[0]['time'] === '07:00' && $e[0]['days'] === [1, 2, 3, 4, 5], 'monitor 07:00 Mon-Fri');
ok($e[1]['action'] === 'disconnect' && $e[1]['time'] === '09:00' && $e[1]['node'] === '27339', 'disconnect from 27339 at 09:00 (2 h)');
ok(!$e[0]['perm'] && !$e[0]['autodisc'], 'not permanent, never disconnects other links');

// The same net on a Pi in Chicago
date_default_timezone_set('America/Chicago');
$e = jimAutoEntries($nets['ecr-brew'], $now);
ok($e[0]['time'] === '06:00' && $e[1]['time'] === '08:00', 'Chicago Pi: 06:00 / 08:00 local');

// A UTC net across the US spring change (Sunday March 14, 2027)
date_default_timezone_set('America/New_York');
$psrg = $nets['psrg-nine-am']; // 1600Z daily
$e = jimAutoEntries($psrg, at('2027-03-10 12:00', 'America/New_York'), ['monitor']);
$times = array_column($e, 'days', 'time');
ok(($times['11:00'] ?? null) === [4, 5, 6] && ($times['12:00'] ?? null) === [0, 1, 2, 3], 'from noon Wed before the change: 11:00 Thu-Sat, then 12:00 Sun-Wed');
$all = array_merge(...array_values($times));
ok(count($all) === 7 && count(array_unique($all)) === 7, 'each weekday exactly once (never twice in one day)');

// A net crossing midnight: Insomniac Trivia 22:00 Pacific = 01:00 Eastern the next day
$ins = $nets['insomniac-trivia'] ?? null;
ok($ins !== null, 'Insomniac Trivia net found');
$e = jimAutoEntries($ins, $now, ['monitor']);
ok($e[0]['time'] === '01:00' && count($e[0]['days']) === 7, 'Insomniac: 01:00 Eastern, daily');

// Turning it on and off, and the resync
@unlink(SCHED_FILE);
schedSave([['id' => 'user1', 'action' => 'connect', 'node' => '2000', 'time' => '08:00', 'days' => [1], 'perm' => false,
	'autodisc' => false, 'enabled' => true]], $msg);
[$okSet, $msg, $added] = jimAutoSet('psrg-nine-am', true);
ok($okSet && count($added) >= 2, 'auto-monitor on: ' . implode('; ', array_map('schedDescribe', $added)));
$s = schedLoad();
ok($s[0]['id'] === 'user1' && count($s) === 1 + count($added), "the user's own entry is untouched");
ok(!jimAutoSync(time()), 'resync with nothing changed writes nothing');
// Jump to the week of the change: the resync moves the entries
ok(jimAutoSync(at('2027-03-10 12:00', 'America/New_York'), $changes) && count($changes) > 0, 'resync across DST updates entries');
$s = schedLoad();
ok(count(array_filter($s, fn($x) => ($x['jimnet'] ?? '') === 'psrg-nine-am' && $x['action'] === 'monitor')) === 2, 'two monitor entries that week');
// A user pauses one entry in AllScan's list: it stays paused through resyncs
foreach($s as &$x)
	if(($x['jimnet'] ?? '') && $x['action'] === 'disconnect')
		$x['enabled'] = false;
unset($x);
schedSave($s, $msg);
jimAutoSync(at('2027-03-20 12:00', 'America/New_York'));
$d = array_values(array_filter(schedLoad(), fn($x) => ($x['jimnet'] ?? '') && $x['action'] === 'disconnect'));
ok(count($d) === 1 && $d[0]['enabled'] === false && $d[0]['time'] === '13:00', 'paused disconnect stays paused (now 13:00)');
ok(str_starts_with(schedDescribe($d[0]), 'Auto-monitor PSRG'), 'list shows the net name: ' . schedDescribe($d[0]));
jimAutoSet('psrg-nine-am', false);
$s = schedLoad();
ok(count($s) === 1 && $s[0]['id'] === 'user1', 'auto-monitor off removes only its own entries');
[$okSet, $msg] = jimAutoSet('no-such-net', true);
ok(!$okSet, 'unknown net refused');

// Link-mode parsing (AMI XStat)
$x = ['Conn: 2462 1.2.3.4 0 OUT 00:01:02 ESTABLISHED', 'LinkedNodes: T2462, R2463, T40000'];
ok(jimParseLinkMode($x, '2462') === 'T', 'direct transceive link');
ok(jimParseLinkMode(['Conn: 2462 1.2.3.4 0 OUT 1 ESTABLISHED', 'LinkedNodes: R2462'], '2462') === 'R', 'direct monitor link');
ok(jimParseLinkMode($x, '40000') === null, 'a node further along the network is not a direct link');
ok(jimParseLinkMode($x, '246') === null, 'no partial match');

// The guards, with a fake AMI that records commands
class FakeAmi { public $sent = []; function command($fp, $c) { $this->sent[] = $c; return 'OK'; } }
$ami = new FakeAmi();
$mon = ['action' => 'monitor', 'node' => '2462'];
$dis = ['action' => 'disconnect', 'node' => '2462'];
@unlink(JIM_AUTO_STATE);
$r = jimAutoExecute($ami, null, '1999', $mon, 'T');
ok(!$ami->sent && str_contains($r, 'already linked'), "start: already transceiving -> left alone ($r)");
$r = jimAutoExecute($ami, null, '1999', $dis, 'T');
ok(!$ami->sent && str_contains($r, "wasn't started by auto-monitor"), "end: the user's own link is never disconnected");
$r = jimAutoExecute($ami, null, '1999', $mon, null);
ok($ami->sent === ['rpt cmd 1999 ilink 2 2462'], 'start: not linked -> monitor (ilink 2, receive only)');
$r = jimAutoExecute($ami, null, '1999', $dis, 'T');
ok(count($ami->sent) === 1 && str_contains($r, 'transceive'), "end: user switched to transceive to check in -> stays connected ($r)");
jimAutoExecute($ami, null, '1999', $mon, null);
$r = jimAutoExecute($ami, null, '1999', $dis, 'R');
ok(end($ami->sent) === 'rpt cmd 1999 ilink 11 2462', 'end: still monitoring -> disconnect only that node (ilink 11)');
$ami->sent = [];
$r = jimAutoExecute($ami, null, '1999', $dis, 'R');
ok(!$ami->sent, 'a second disconnect does nothing');
$r = jimAutoExecute($ami, null, '1999', $mon, false);
ok(!$ami->sent && str_contains($r, "didn't report"), 'no answer from Asterisk -> nothing sent');
foreach(['ilink 3', 'ilink 13', 'ilink 6', 'ilink 12'] as $bad)
	ok(!preg_grep("/$bad\b/", $ami->sent), "never $bad (connect / permanent / disconnect all)");

array_map('unlink', glob("$tmp/*"));
rmdir($tmp);
echo "$n tests passed\n";
