<?php
// Commands page: template parsing (Allmon3 [syscmds] format), safety checks and read-only detection.
// Usage: php tests/syscmds.test.php
define('JIM_DATADIR', sys_get_temp_dir());
function validDbID($x) { return true; }
require __DIR__ . '/../include/SysCmds.php';
$n = 0;
function ok($c, $m) { global $n; if(!$c) { echo "FAIL $m\n"; exit(1); } $n++; echo "ok $m\n"; }

$ini = <<<'INI'
;; comment
[general]
ignored = Not a command
[syscmds]
rpt stats @ = Show Node Status
database put allowlist/@ % &quot;Reason Here&quot; = Add Allowlist Entry
'core show uptime' = Uptime
# hash comment
[syscmds-1999]
rpt cmd @ cop 999 xxx = Execute function 999
[node-overrides]
1999 = Something
INI;
$p = jimCmdParse($ini);
ok(array_keys($p) === ['syscmds', 'syscmds-1999'], 'only [syscmds] and [syscmds-NODE] sections are read');
ok(count($p['syscmds']) === 3, 'three templates in [syscmds]');
ok($p['syscmds'][1] === ['database put allowlist/@ % "Reason Here"', 'Add Allowlist Entry'], 'HTML entities decoded like Allmon3');
ok($p['syscmds'][2][0] === 'core show uptime', 'quotes around the command are stripped');
$allmon = @file_get_contents('/etc/allmon3/web.ini');
if($allmon !== false)
	ok(count(jimCmdParse($allmon)['syscmds'] ?? []) >= 20, 'parses the installed Allmon3 web.ini');
$def = jimCmdParse(file_get_contents(__DIR__ . '/../data/commands-default.ini'));
ok(count($def['syscmds'] ?? []) >= 20, 'bundled default templates parse');

ok(jimCmdCheck('core show uptime') === '', 'plain command accepted');
ok(jimCmdCheck('') !== '', 'empty rejected');
ok(jimCmdCheck("core show uptime\r\nAction: Logoff") !== '', 'CR/LF (AMI injection) rejected');
ok(jimCmdCheck('!rm -rf /') !== '', 'shell escape rejected');
ok(jimCmdCheck('rpt stats @') !== '', 'unfilled @ rejected');
ok(jimCmdCheck('database put allowlist/1999 % "x"') !== '', 'unfilled % rejected');
ok(jimCmdCheck('database put allowlist/1999 63001 "x"') === '', 'filled % accepted');
ok(jimCmdCheck(str_repeat('a', 301)) !== '', 'over-long rejected');

foreach(['rpt stats 1999', 'rpt lstats 1999', 'iax2 show registry', 'core show uptime', 'database show denylist/1999', 'rpt nodes 1999'] as $c)
	ok(jimCmdReadOnly($c), "read-only: $c");
foreach(['rpt cmd 1999 cop 3 xxx', 'core restart now', 'database del denylist/1999', 'rpt fun 1999 *3123', 'database put allowlist/1999 1 x'] as $c)
	ok(!jimCmdReadOnly($c), "asks first: $c");
echo "$n tests passed\n";
