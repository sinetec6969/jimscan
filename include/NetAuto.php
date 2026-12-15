<?php
// JimScan: auto-monitor a net through AllScan's scheduler (include/scheduleUtils.php).
//
// Turning it on for a net adds tagged schedule entries ('jimnet' => net id): MONITOR the net's node at the
// start and DISCONNECT from that node at the published end. Monitor is listen-only and never disconnects
// other links ('autodisc' off), so directed nets are respected and nothing transmits.
//
// The scheduler matches local weekday + HH:MM, but many nets are published in UTC or another zone, so the
// local time moves twice a year. jimAutoSync() rebuilds the tagged entries from data/nets.json for the next
// 7 days. _tools/runSchedule.php calls it every minute, so entries follow daylight-saving changes.
// Entries a user deletes or disables in AllScan's schedule list stay deleted or disabled.
require_once(__DIR__ . '/scheduleUtils.php');
require_once(__DIR__ . '/NetSched.php');

// Schedule entries for one net and the given actions, from now (local system time zone).
function jimAutoEntries($net, $now, $actions=['monitor', 'disconnect'], $enabled=[]) {
	$node = (string)($net['nodes'][0] ?? '');
	if(!ctype_digit($node))
		return [];
	$from = $now - 90;
	$occ = jimNetOccurrences($net, $from, $from + 7 * 86400);
	$out = [];
	foreach($actions as $action) {
		$byTime = [];
		foreach($occ as $o) {
			$t = $action === 'monitor' ? $o['start'] : $o['end'];
			if($t < $from || $t >= $from + 7 * 86400)
				continue;
			$byTime[date('H:i', $t)][(int)date('w', $t)] = (int)date('w', $t);
		}
		ksort($byTime);
		foreach($byTime as $time => $days) {
			sort($days);
			$out[] = ['id' => 'jn' . substr(sha1("{$net['id']}|$action|$time"), 0, 8), 'action' => $action,
				'node' => $node, 'time' => $time, 'days' => array_values($days), 'perm' => false, 'autodisc' => false,
				'enabled' => $enabled[$action] ?? true, 'jimnet' => $net['id'], 'jimname' => $net['name']];
		}
	}
	return $out;
}

// Net ids with auto-monitor entries => ['monitor' => enabled?, 'disconnect' => enabled?]
function jimAutoState($entries) {
	$st = [];
	foreach($entries as $e) {
		if(empty($e['jimnet']))
			continue;
		$a = $e['action'];
		$st[$e['jimnet']][$a] = ($st[$e['jimnet']][$a] ?? true) && !empty($e['enabled']);
	}
	return $st;
}

// Rebuild every tagged entry for the current week. Returns true if the schedule file changed.
function jimAutoSync($now=null, &$changes=null) {
	$now = $now ?? time();
	$changes = [];
	$entries = schedLoad();
	$state = jimAutoState($entries);
	if(!$state)
		return false;
	$nets = jimNetsLoad();
	$keep = array_values(array_filter($entries, fn($e) => empty($e['jimnet'])));
	$new = [];
	foreach($state as $id => $acts) {
		if(!isset($nets[$id])) { // net removed from nets.json: keep its entries as they are
			foreach($entries as $e)
				if(($e['jimnet'] ?? '') === $id)
					$new[] = $e;
			continue;
		}
		$new = array_merge($new, jimAutoEntries($nets[$id], $now, array_keys($acts), $acts));
	}
	$old = array_values(array_filter($entries, fn($e) => !empty($e['jimnet'])));
	$sig = fn($l) => json_encode(array_map(fn($e) => [$e['jimnet'], $e['action'], $e['time'], $e['days'], $e['enabled']], $l));
	if($sig($old) === $sig($new))
		return false;
	foreach($new as $e)
		if(!in_array($e['id'], array_column($old, 'id'), true))
			$changes[] = "{$e['jimname']}: " . schedDescribe($e);
	$msg = '';
	return schedSave(array_merge($keep, $new), $msg);
}

// Turn auto-monitor on or off for one net. Returns [ok, message, entries added].
function jimAutoSet($netId, $on) {
	$nets = jimNetsLoad();
	if(!isset($nets[$netId]))
		return [false, 'Unknown net', []];
	$entries = array_values(array_filter(schedLoad(), fn($e) => ($e['jimnet'] ?? '') !== $netId));
	$added = [];
	if($on) {
		$added = jimAutoEntries($nets[$netId], time());
		if(!$added)
			return [false, 'This net has no node number to monitor', []];
		if(count($entries) + count($added) > SCHED_MAX_ENTRIES)
			return [false, 'The schedule is full (' . SCHED_MAX_ENTRIES . ' entries)', []];
		$entries = array_merge($entries, $added);
	}
	$msg = '';
	if(!schedSave($entries, $msg))
		return [false, $msg, []];
	return [true, '', $added];
}

// ---- Running the entries (called by _tools/runSchedule.php in place of schedExecute) ----
// Never interrupt a connection the user made: MONITOR only if the node isn't linked already, and DISCONNECT only
// a link that auto-monitor itself started and that is still monitor-only (a user may have switched it to
// transceive to check in). Links started here are remembered in JIM_AUTO_STATE.
defined('JIM_AUTO_STATE') || define('JIM_AUTO_STATE', '/etc/jimscan/netauto.json');

// Mode of a direct link from $local to $node via AMI XStat: 'T' transceive, 'R' monitor, other letters as
// app_rpt reports them, null if not directly linked, false if Asterisk didn't answer.
function jimLinkMode($ami, $fp, $local, $node) {
	$id = 'jimx' . mt_rand();
	if(fwrite($fp, "ACTION: RptStatus\r\nCOMMAND: XStat\r\nNODE: $local\r\nActionID: $id\r\n\r\n") === false)
		return false;
	$lines = $ami->getResponse($fp, $id);
	if(!$lines)
		return false;
	return jimParseLinkMode($lines, $node);
}

function jimParseLinkMode($lines, $node) {
	$direct = false;
	$mode = '';
	foreach($lines as $l) {
		if(preg_match('/^Conn:\s+(\d+)\b/', $l, $m) && $m[1] === (string)$node)
			$direct = true;
		if(preg_match('/^LinkedNodes:\s*(.*)$/', $l, $m))
			foreach(preg_split('/,\s*/', trim($m[1])) as $ln)
				if(substr($ln, 1) === (string)$node)
					$mode = substr($ln, 0, 1);
	}
	return $direct ? ($mode ?: '?') : null;
}

// $mode is for tests; by default the link's mode is read from Asterisk.
function jimAutoExecute($ami, $fp, $local, $e, $mode='ask') {
	$node = $e['node'];
	$st = json_decode((string)@file_get_contents(JIM_AUTO_STATE), true) ?: [];
	if($mode === 'ask')
		$mode = jimLinkMode($ami, $fp, $local, $node);
	if($mode === false)
		return "skipped: Asterisk didn't report the node's links";
	if($e['action'] === 'monitor') {
		if($mode !== null)
			return "skipped: already linked to $node (" . ($mode === 'T' ? 'transceive' : "mode $mode") . '), left as it is';
		$out = $ami->command($fp, "rpt cmd $local ilink 2 $node");
		$st[$node] = time();
	} elseif($e['action'] === 'disconnect') {
		if(empty($st[$node]))
			return "skipped: the link to $node wasn't started by auto-monitor";
		unset($st[$node]);
		if($mode === null)
			$out = "already disconnected from $node";
		elseif($mode !== 'R')
			$out = "left connected: the link to $node was changed to transceive";
		else
			$out = $ami->command($fp, "rpt cmd $local ilink 11 $node");
	} else {
		return 'skipped: unexpected action';
	}
	foreach($st as $n => $t) // forget links older than a day
		if($t < time() - 86400)
			unset($st[$n]);
	schedWrite(JIM_AUTO_STATE, json_encode($st));
	return trim(is_string($out) ? $out : json_encode($out));
}
