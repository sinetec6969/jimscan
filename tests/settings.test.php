<?php
// Station settings: validation (include/JimSettings.php) and its twin in tools/jimscan_settings.py, which
// deploy.sh uses to write the Apache access rule. Both must agree, and neither may ever let a public range,
// the tailnet range or injected text into the rule.
// Usage: php tests/settings.test.php
$tmp = sys_get_temp_dir() . '/jimscan-settings-test-' . getmypid();
@mkdir($tmp);
define('JIM_DATADIR', $tmp);
$wwwroot = dirname(__DIR__, 2);
$asdir = basename(dirname(__DIR__));
require __DIR__ . '/../include/JimSettings.php';
$root = dirname(__DIR__);
$py = "$root/tools/jimscan_settings.py";
$n = 0;
function ok($c, $m) { global $n; if(!$c) { echo "FAIL $m\n"; exit(1); } $n++; echo "ok $m\n"; }

// LAN ranges: PHP and Python must give the same answer for every input
$cases = [
	'192.168.1.0/24' => '192.168.1.0/24', '192.168.1.77/24' => '192.168.1.0/24', '10.132.28.28/22' => '10.132.28.0/22',
	'172.16.0.0/12' => '172.16.0.0/12', '172.31.5.0/24' => '172.31.5.0/24', '10.0.0.0/8' => '10.0.0.0/8',
	'192.168.1.10' => '192.168.1.10/32', 'fd12:3456::/64' => 'fd12:3456::/64',
	'0.0.0.0/0' => null, '8.8.8.0/24' => null, '172.32.0.0/16' => null, '100.64.0.0/10' => null,
	'10.0.0.0/7' => null, '192.168.0.0/15' => null, '127.0.0.1' => null, 'fd7a:115c:a1e0::/48' => null,
	'fd7a:115c:a1e0:ab12::/64' => null, '2001:db8::/32' => null, '::/0' => null, 'fe80::/10' => null,
	'192.168.1.0/33' => null, 'garbage' => null, "192.168.1.0/24\nRequire all granted" => null, '' => null,
];
$pyOut = json_decode(shell_exec('python3 -I -c ' . escapeshellarg(
	'import json,sys; sys.path.insert(0, sys.argv[1]); import jimscan_settings as j; ' .
	'print(json.dumps([str(n) if (n := j.lan_network(x)) else None for x in json.loads(sys.argv[2])]))')
	. ' ' . escapeshellarg("$root/tools") . ' ' . escapeshellarg(json_encode(array_keys($cases)))), true);
ok(is_array($pyOut) && count($pyOut) === count($cases), 'python validator ran');
$i = 0;
foreach($cases as $in => $want) {
	$php = jimLanNetwork($in);
	ok($php === $want, 'php  ' . json_encode($in) . ' -> ' . json_encode($want));
	ok($pyOut[$i] === $want, 'py   ' . json_encode($in) . ' -> ' . json_encode($want));
	$i++;
}

// Whole-settings validation
$err = [];
$c = jimSettingsClean(['display_tz' => 'America/Chicago', 'lan_ranges' => ['192.168.1.5/24', '192.168.1.0/24'],
	'usb_devices' => [['id' => '0D8C:013C', 'name' => " URI\taudio "]], 'services' => ['asterisk', 'allmon3', 'asterisk']], $err);
ok(!$err, 'valid settings accepted');
ok($c['lan_ranges'] === ['192.168.1.0/24'], 'LAN ranges normalized and de-duplicated');
ok($c['usb_devices'] === [['id' => '0d8c:013c', 'name' => 'URIaudio']], 'USB ID lower-cased, control characters removed from name');
ok($c['services'] === ['asterisk', 'allmon3'], 'services de-duplicated');
$err = [];
jimSettingsClean(['display_tz' => '../../etc/passwd', 'lan_ranges' => ['8.8.8.8/32'], 'usb_devices' => [['id' => 'zzzz:1']],
	'services' => ['x; rm -rf /']], $err);
ok(count($err) === 4, 'bad time zone, public range, bad USB ID and bad service name all reported');

// deploy.sh path: python renders the Apache rule from a settings file that contains hostile values
file_put_contents("$tmp/settings.json", json_encode(['lan_ranges' => ['0.0.0.0/0', '192.168.50.0/24', "10.1.1.0/24\nRequire all granted"],
	'display_tz' => 'Not/AZone']));
$conf = shell_exec('python3 -I ' . escapeshellarg($py) . ' apache ' . escapeshellarg("$tmp/settings.json") . ' '
	. escapeshellarg("$root/data/settings-default.json") . ' ' . escapeshellarg("$root/conf/jimscan-apache.conf"));
preg_match_all('/^\s*Require (.+)$/m', (string)$conf, $m);
ok($m[1] === ['ip 127.0.0.1 ::1', 'ip 100.64.0.0/10 fd7a:115c:a1e0::/48', 'ip 192.168.50.0/24', 'all denied', 'all denied'],
	'rendered rule allows only localhost, the tailnet and the valid private range');
ok(strpos($conf, '@LAN_RANGES@') === false, 'placeholder replaced');
file_put_contents("$tmp/settings.json", '{}');
$conf = shell_exec('python3 -I ' . escapeshellarg($py) . ' apache ' . escapeshellarg("$tmp/settings.json") . ' '
	. escapeshellarg("$root/data/settings-default.json") . ' ' . escapeshellarg("$root/conf/jimscan-apache.conf"));
ok(strpos($conf, 'tailnet and localhost only') !== false && !preg_match('/Require ip (10|172|192)\./', $conf),
	'no LAN ranges: rule says tailnet and localhost only');

// Defaults file and the collector's built-in copy agree
$builtin = json_decode(shell_exec('python3 -I -c ' . escapeshellarg('import json,sys; sys.path.insert(0, sys.argv[1]); import jimscan_settings as j; print(json.dumps(j.BUILTIN))') . ' ' . escapeshellarg("$root/tools")), true);
ok($builtin == json_decode(file_get_contents("$root/data/settings-default.json"), true), 'data/settings-default.json matches the collector built-in defaults');

// Alerts: PHP (web form) and Python (collector, which re-reads the web-written file) clean them the same way
$alertCases = [
	['enabled' => true, 'ntfy_topic' => 'pi-node-7f3k9q2x'],
	['enabled' => true, 'ntfy_topic' => ''],
	['enabled' => true, 'ntfy_topic' => 'has space', 'ntfy_url' => 'https://ntfy.example.org/'],
	['ntfy_topic' => 'x', 'ntfy_url' => "https://ntfy.sh\r\nX-Evil: 1"],
	['ntfy_topic' => 'x', 'ntfy_url' => 'javascript:alert(1)', 'ntfy_token' => "tk\nAuthorization: x"],
	['ntfy_topic' => 'x', 'ntfy_token' => 'tk_AbC.123-x', 'temp_c' => 200, 'net_minutes' => 0],
	['ntfy_topic' => 'x', 'temp_c' => '70', 'net_minutes' => 15.5, 'triggers' => ['nets' => false, 'bogus' => false]],
	['enabled' => 'yes', 'ntfy_topic' => '../../etc'],
];
$pyAlerts = json_decode(shell_exec('python3 -I -c ' . escapeshellarg('import json,sys; sys.path.insert(0, sys.argv[1]); import jimscan_settings as j; print(json.dumps([j.clean_alerts(c) for c in json.loads(sys.argv[2])]))')
	. ' ' . escapeshellarg("$root/tools") . ' ' . escapeshellarg(json_encode($alertCases))), true);
foreach($alertCases as $i => $c) {
	$e = [];
	$php = jimAlertsClean($c, $e);
	ok($php == $pyAlerts[$i], "alerts case $i: PHP and Python agree" . ($e ? ' (refused: ' . count($e) . ' problem(s))' : ''));
	ok(!preg_match('/[\r\n]/', json_encode($php)) && preg_match('#^https?://[A-Za-z0-9.-]+#', $php['ntfy_url']), "alerts case $i: no header injection");
	ok(!$php['enabled'] || $php['ntfy_topic'] !== '', "alerts case $i: never on without a topic");
}

array_map('unlink', glob("$tmp/*"));
rmdir($tmp);
echo "$n tests passed\n";
