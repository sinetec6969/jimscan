<?php
// JimScan: Asterisk CLI commands, Allmon3-style templates (include/SysCmds.php).
//   GET                        -> templates for this node, template file, recent command log
//   POST action=run  cmd=...   -> run one CLI command through the Asterisk Manager, return its output
//   POST action=save text=...  -> save templates to /etc/jimscan/commands.ini (Admin)
// Requires a logged-in user with Full permission; POSTs need the X-JimScan: 1 header (CSRF guard).
require_once('../include/apiInit.php');
require_once('../include/SysCmds.php');
require_once('../astapi/AMI.php');

if(!jimCmdOk())
	jsonErr('Log in as a user with Full permission to run commands', 401);
chdir('..');
$msg = [];
if(!getAmiCfg($msg))
	jsonErr('AMI credentials not found', 500);
$node = (string)$amicfg->node;

if($_SERVER['REQUEST_METHOD'] !== 'POST') {
	$t = jimCmdTemplates($node);
	// Nodes connected directly to this node right now, to fill in %. "rpt lstats" lists only direct links
	// (one row per link: NODE PEER RECONNECTS ...); "rpt nodes" would list every node in the linked network.
	$connected = [];
	$ami = new AMI();
	if(($fp = $ami->connect($amicfg->host, $amicfg->port)) !== false) {
		if($ami->login($fp, $amicfg->user, $amicfg->pass) !== false
				&& preg_match_all('/^\s*(\d{3,7})\s+\S/m', (string)$ami->command($fp, "rpt lstats $node"), $m))
			$connected = array_values(array_unique(array_diff($m[1], [$node])));
		fclose($fp);
	}
	jsonOut(['ok' => true, 'node' => $node, 'connected' => $connected, 'file' => $t['file'], 'saved' => $t['file'] === JIM_CMDFILE,
		'templates' => $t['templates'], 'admin' => adminUser(), 'log' => jimCmdLogTail(),
		'text' => adminUser() ? jimCmdSource()[1] : null]);
}
if(($_SERVER['HTTP_X_JIMSCAN'] ?? '') !== '1')
	jsonErr('Missing request header', 400);

switch($_POST['action'] ?? '') {
case 'run':
	$cmd = trim((string)($_POST['cmd'] ?? ''));
	if(($err = jimCmdCheck($cmd)) !== '')
		jsonErr($err);
	$ami = new AMI();
	$fp = $ami->connect($amicfg->host, $amicfg->port);
	if($fp === false)
		jsonErr('Could not connect to the Asterisk Manager', 502);
	if($ami->login($fp, $amicfg->user, $amicfg->pass) === false) {
		fclose($fp);
		jsonErr('Asterisk Manager login failed', 502);
	}
	$t0 = microtime(true);
	$out = $ami->command($fp, $cmd);
	fclose($fp);
	$ok = $out !== 'ERROR' && strpos((string)$out, 'No such command') === false;
	jimCmdLog($user, $cmd, $ok);
	jsonOut(['ok' => true, 'cmd' => $cmd, 'success' => $ok, 'output' => (string)$out,
		'ms' => (int)((microtime(true) - $t0) * 1000)]);

case 'save':
	if(!adminUser())
		jsonErr('Only an Admin user can edit templates', 403);
	$text = str_replace("\r\n", "\n", (string)($_POST['text'] ?? ''));
	if(strlen($text) > 64 * 1024)
		jsonErr('Too long');
	$p = jimCmdParse($text);
	if(empty($p['syscmds']) && !array_filter(array_keys($p), fn($k) => strpos($k, 'syscmds-') === 0))
		jsonErr('No templates found: put lines like "rpt stats @ = Show Node Status" under a [syscmds] heading');
	$tmp = JIM_CMDFILE . '.' . getmypid() . '.tmp';
	if(@file_put_contents($tmp, rtrim($text) . "\n") === false)
		jsonErr('Could not write ' . JIM_CMDFILE, 500);
	@chmod($tmp, 0664);
	if(file_exists(JIM_CMDFILE))
		@copy(JIM_CMDFILE, JIM_CMDFILE . '.bak');
	if(!@rename($tmp, JIM_CMDFILE))
		jsonErr('Could not save ' . JIM_CMDFILE, 500);
	$n = array_sum(array_map('count', $p));
	jsonOut(['ok' => true, 'saved' => $n]);

default:
	jsonErr('Unknown action');
}
