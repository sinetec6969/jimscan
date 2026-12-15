<?php
// JimScan: station and net history, written by the collector (tools/jimscan_history.py). Read-only here.
//   GET ?a=station&days=7|30   -> bucketed series (temperature, registration, internet, links, throttling)
//                                and uptime for the last 7 and 30 days
//   GET ?a=nets                -> per net: recent occurrences with link counts and active / quiet / unknown
require_once('../include/apiInit.php');
if(!readOk())
	jsonErr('Not allowed', 401);
define('JIM_HISTORYDB', JIM_DATADIR . '/history/history.db');

function hdb() {
	if(!is_readable(JIM_HISTORYDB))
		jsonOut(['ok' => true, 'empty' => true, 'note' => 'No history yet: the collector starts it after the next deploy']);
	try {
		$db = new SQLite3(JIM_HISTORYDB, SQLITE3_OPEN_READONLY);
		$db->busyTimeout(3000);
		$db->enableExceptions(true);
		return $db;
	} catch(Exception $e) {
		jsonErr('History unavailable: ' . $e->getMessage(), 500);
	}
}

function rows($st) {
	$res = $st->execute();
	$out = [];
	while($r = $res->fetchArray(SQLITE3_ASSOC))
		$out[] = $r;
	return $out;
}

// Share of samples with col = 1 since $from, and how much of that time has samples at all
function uptime($db, $col, $from, $now) {
	$st = $db->prepare("SELECT COUNT($col) n, SUM($col) up, COUNT(*) total, MIN(ts) first FROM samples WHERE ts >= :f");
	$st->bindValue(':f', $from, SQLITE3_INTEGER);
	$r = $st->execute()->fetchArray(SQLITE3_ASSOC);
	$span = $now - max($from, (int)($r['first'] ?? $now));
	return ['pct' => $r['n'] ? round(100 * $r['up'] / $r['n'], 2) : null, 'samples' => (int)$r['total'],
		'coverage' => $span > 0 ? min(100, round(100 * $r['total'] * 300 / ($now - $from), 1)) : 0];
}

$a = $_GET['a'] ?? 'station';
$now = time();
$db = hdb();
try {
	if($a === 'station') {
		$days = (int)($_GET['days'] ?? 7) === 30 ? 30 : 7;
		$bucket = $days === 30 ? 4 * 3600 : 3600;
		$from = intdiv($now - $days * 86400, $bucket) * $bucket + $bucket; // whole buckets only
		$st = $db->prepare("SELECT (ts / :b) * :b t, ROUND(AVG(temp), 1) temp, MAX(temp) temp_max,
			MIN(registered) reg_min, AVG(registered) reg_avg, MIN(internet) net_min, MAX(links) links,
			MAX(throttle > 0) throttle, COUNT(*) n FROM samples WHERE ts >= :f GROUP BY t ORDER BY t");
		$st->bindValue(':b', $bucket, SQLITE3_INTEGER);
		$st->bindValue(':f', $from, SQLITE3_INTEGER);
		$series = rows($st);
		jsonOut(['ok' => true, 'days' => $days, 'from' => $from, 'now' => $now, 'bucket' => $bucket, 'series' => $series,
			'uptime' => [
				'registered' => ['7' => uptime($db, 'registered', $now - 7 * 86400, $now), '30' => uptime($db, 'registered', $now - 30 * 86400, $now)],
				'internet' => ['7' => uptime($db, 'internet', $now - 7 * 86400, $now), '30' => uptime($db, 'internet', $now - 30 * 86400, $now)],
			]]);
	}
	if($a === 'nets') {
		$st = $db->prepare('SELECT net_id, start, node, looks, min_links, max_links, keyed_seen, verdict FROM net_obs
			WHERE start >= :f ORDER BY start DESC');
		$st->bindValue(':f', $now - 60 * 86400, SQLITE3_INTEGER);
		$nets = [];
		foreach(rows($st) as $r) {
			$id = $r['net_id'];
			$nets[$id] ??= ['recent' => [], 'active' => 0, 'quiet' => 0, 'unknown' => 0];
			if(count($nets[$id]['recent']) < 8)
				$nets[$id]['recent'][] = ['start' => (int)$r['start'], 'verdict' => $r['verdict'] ?: 'unknown',
					'links' => $r['max_links'], 'looks' => (int)$r['looks']];
			$nets[$id][$r['verdict'] ?: 'unknown']++;
		}
		jsonOut(['ok' => true, 'nets' => (object)$nets]);
	}
	jsonErr('Unknown action');
} catch(Exception $e) {
	jsonErr('History error: ' . $e->getMessage(), 500);
}
