<?php
// JimScan: Asterisk CLI command templates, in the same format as Allmon3's [syscmds] in /etc/allmon3/web.ini:
//
//   [syscmds]
//   rpt stats @ = Show Node Status          ; @ = your node, % = the target node
//   [syscmds-67260]                         ; only shown for that node
//   rpt cmd @ cop 999 xxx = Execute function 999
//
// Templates come from /etc/jimscan/commands.ini once it has been saved from the Commands page; until
// then the Allmon3 file is read directly, then the bundled data/commands-default.ini.

define('JIM_CMDFILE', JIM_DATADIR . '/commands.ini');
define('JIM_CMDLOG', JIM_DATADIR . '/commands.log');
define('JIM_ALLMON3_WEBINI', '/etc/allmon3/web.ini');

// Running commands: a logged-in user with Full permission (AllScan's level for Restart Asterisk / DTMF).
// Never anonymous, even if Public Permission is raised.
function jimCmdOk() {
	global $user;
	return isset($user->user_id) && validDbID($user->user_id) && userPermission() >= PERMISSION_FULL;
}

// Returns [file path, text] of the template source in use.
function jimCmdSource() {
	global $wwwroot, $asdir;
	foreach([JIM_CMDFILE, JIM_ALLMON3_WEBINI, "$wwwroot/$asdir/data/commands-default.ini"] as $f) {
		if(is_readable($f) && ($t = @file_get_contents($f)) !== false && jimCmdParse($t))
			return [$f, $t];
	}
	return ['', ''];
}

// Parse INI text the way Allmon3 does (configparser: key = value split at the first '=', ';' or '#' comments).
// Returns [section => [[cmd, label], ...]] for [syscmds] and [syscmds-NODE] sections only.
function jimCmdParse($text) {
	$out = [];
	$sec = null;
	foreach(preg_split('/\r\n|\r|\n/', $text) as $line) {
		$t = trim($line);
		if($t === '' || $t[0] === ';' || $t[0] === '#')
			continue;
		if(preg_match('/^\[([^\]]+)\]$/', $t, $m)) {
			$sec = preg_match('/^syscmds(-\d+)?$/', $m[1]) ? $m[1] : null;
			continue;
		}
		if($sec === null || ($p = strpos($t, '=')) === false)
			continue;
		$cmd = html_entity_decode(trim(substr($t, 0, $p)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$cmd = trim($cmd, "'");
		$label = trim(substr($t, $p + 1));
		if($cmd !== '' && $label !== '')
			$out[$sec][] = [$cmd, $label];
	}
	return $out;
}

// Templates for one node: [syscmds] then [syscmds-NODE].
function jimCmdTemplates($node) {
	[$file, $text] = jimCmdSource();
	$p = jimCmdParse($text);
	$list = [];
	foreach(array_merge($p['syscmds'] ?? [], $p["syscmds-$node"] ?? []) as [$cmd, $label])
		$list[] = ['cmd' => $cmd, 'label' => $label, 'readonly' => jimCmdReadOnly($cmd)];
	return ['file' => $file, 'templates' => $list];
}

// Commands that only show information run without a confirmation prompt.
function jimCmdReadOnly($cmd) {
	return (bool)preg_match('/^(rpt\s+(stats|lstats|show|nodes|xnode|localnodes)\b|(iax2|core|sip|pjsip|voter|echolink|dialplan|module|manager)\s+show\b|database\s+(show|get)\b|echolink\s+dbget\b)/i', trim($cmd));
}

// Validate a command before it is sent to the Asterisk Manager. Returns an error string or ''.
function jimCmdCheck($cmd) {
	if($cmd === '')
		return 'Enter a command';
	if(strlen($cmd) > 300)
		return 'Command too long';
	if(preg_match('/[\x00-\x1F\x7F]/', $cmd))
		return 'Command contains control characters'; // would let one line inject extra AMI actions
	if($cmd[0] === '!')
		return 'Shell commands (!) are not allowed';
	if(strpos($cmd, '@') !== false || preg_match('/(^|\s)%(\s|$|\/)/', $cmd))
		return 'Fill in the @ / % placeholders first';
	return '';
}

function jimCmdLog($user, $cmd, $ok) {
	$line = gmdate('Y-m-d\TH:i:s\Z') . "\t" . ($user->name ?? '?') . "\t" . ($_SERVER['REMOTE_ADDR'] ?? '') . "\t"
		. ($ok ? 'ok' : 'error') . "\t$cmd\n";
	if(@filesize(JIM_CMDLOG) > 512 * 1024)
		@rename(JIM_CMDLOG, JIM_CMDLOG . '.1');
	@file_put_contents(JIM_CMDLOG, $line, FILE_APPEND | LOCK_EX);
}

function jimCmdLogTail($n=30) {
	if(!is_readable(JIM_CMDLOG))
		return [];
	$lines = array_slice(file(JIM_CMDLOG, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -$n);
	$out = [];
	foreach(array_reverse($lines) as $l) {
		$f = explode("\t", $l, 5);
		if(count($f) === 5)
			$out[] = ['time' => $f[0], 'user' => $f[1], 'ip' => $f[2], 'result' => $f[3], 'cmd' => $f[4]];
	}
	return $out;
}
