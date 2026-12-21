<?php
// JimScan additions: shared helpers kept out of upstream AllScan files to ease upstream merges.
// JimScan is a fork of AllScan (https://github.com/davidgsd/AllScan) by David Gleason, GPLv3.

define('JIM_DATADIR', '/etc/jimscan');
define('JIM_STATUSFILE', '/run/jimscan/status.json');

// Extra <head> content: modern stylesheet layered over main.css, phone viewport, home-screen manifest.
function jimHead() {
	global $urlbase;
	$v = jimAssetVer();
	return "<link href=\"$urlbase/css/jimscan.css?v=$v\" rel=\"stylesheet\" type=\"text/css\">" . NL
		. '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">' . NL
		. '<meta name="color-scheme" content="dark light">' . NL
		. '<meta name="theme-color" content="#14162b">' . NL
		. "<link rel=\"manifest\" href=\"$urlbase/manifest.webmanifest\">" . NL
		. "<link rel=\"apple-touch-icon\" href=\"$urlbase/img/jimscan-180.png\">" . NL
		. '<meta name="apple-mobile-web-app-capable" content="yes">' . NL
		. "<script src=\"$urlbase/js/jimscan.js?v=$v\" defer></script>" . NL;
}

// Cache-busting token for CSS/JS: changes whenever the files change on deploy.
function jimAssetVer() {
	global $wwwroot, $asdir;
	$t = 0;
	foreach(['css/jimscan.css', 'js/jimscan.js', 'css/main.css', 'js/main.js', 'js/dmr.js'] as $f)
		$t = max($t, (int)@filemtime("$wwwroot/$asdir/$f"));
	return dechex($t ?: 1);
}

// Page navigation shown in the header on every page.
function jimNavLinks() {
	global $html, $urlbase;
	$pages = ['Scan' => "$urlbase/", 'Nets' => "$urlbase/nets.php", 'Status' => "$urlbase/status.php"];
	if(logbookOk())
		$pages['Logbook'] = "$urlbase/logbook.php";
	if(jimCmdOk())
		$pages['Commands'] = "$urlbase/commands.php";
	if(adminUser())
		$pages['Station'] = "$urlbase/station.php";
	$cur = getScriptName();
	$lnk = [];
	foreach($pages as $title => $url) {
		$active = ($url === $cur || ($title === 'Scan' && $cur === "$urlbase/index.php"));
		$lnk[] = $active ? "<span class=\"nav-cur\">$title</span>" : $html->a($url, null, $title, 'nav');
	}
	return $lnk;
}

// Color key shown on each page. $page: scan | status | nets. Open by default; jimscan.js remembers if closed.
// The Scan-page swatches use the exact colors AllScan's main.js / main.css paint.
function jimColorKey($page) {
	$sw = function($bg, $txt, $fg='') {
		$st = "background:$bg" . ($fg ? ";color:$fg" : '');
		return "<li><span class=\"swatch\" style=\"$st\"></span><span>$txt</span></li>";
	};
	$pill = fn($cls, $label, $txt) => "<li><span class=\"pill $cls\">$label</span><span>$txt</span></li>";
	$out = "<details class=\"colorkey\" id=\"key-$page\" open><summary>Color key</summary><div class=\"keycols\">";
	if($page === 'scan') {
		$out .= '<div><h4>Connection Status: your node (top row)</h4><ul>'
			. $sw('hsl(150,50%,15%)', 'Idle: nothing being heard or sent')
			. $sw('green', '<b>COS Keyed</b>: your radio is receiving a signal (you are talking)')
			. $sw('maroon', '<b>PTT Keyed</b>: your radio is transmitting audio from the network')
			. $sw('#660', 'Both at once')
			. '</ul><h4>Connection Status: connected nodes</h4><ul>'
			. $sw('maroon', 'That node is keyed: someone is talking through it', 'yellow')
			. $sw('purple', 'Link still connecting', 'yellow')
			. $sw('transparent', 'Connected and quiet')
			. '</ul></div>';
		$out .= '<div><h4>Favorites: # column</h4><ul>'
			. $sw('hsl(150,50%,15%)', 'Node online (reporting to AllStarLink)')
			. $sw('hsl(150,50%,20%)', 'Online and has a web transceiver')
			. $sw('hsl(0,100%,24%)', 'Transmitting now or keyed in the last 5 min; brighter red = busier')
			. $sw('transparent', 'Not reporting, or not checked yet')
			. '</ul><h4>Favorites: Node column</h4><ul>'
			. $sw('#003377', 'Your own node')
			. $sw('#005010', 'Connected to your node right now')
			. '</ul></div>';
		$out .= '<div><h4>Favorites: stats columns</h4><ul>'
			. $sw('hsl(0,100%,20%)', '<b>Keyed</b>: time since that node last keyed up; brighter red = more recent')
			. $sw('hsl(125,40%,22%)', '<b>Rx%</b>: share of the time the node is busy (shown above 2%); brighter = busier')
			. $sw('hsl(240,40%,24%)', '<b>LCnt</b>: how many nodes are linked to it (3 or more); brighter = more')
			. '</ul><p class="muted">Stats come from stats.allstarlink.org and refresh one node every few seconds. '
			. 'Click a column heading to sort by it.</p></div>';
	} elseif($page === 'status') {
		$out .= '<div><h4>Cards and checks</h4><ul>'
			. $pill('good', 'OK', 'working normally')
			. $pill('warn', 'Check', 'worth a look, not an outage (e.g. old data, throttling since boot, unknown)')
			. $pill('bad', 'Problem', 'something is down or missing')
			. '</ul></div><div><h4>Favorites health</h4><ul>'
			. $pill('good', 'active', 'reporting in the last 24 h with 1% or more airtime')
			. $pill('warn', 'quiet', 'online but under 1% airtime')
			. $pill('warn', 'registered', 'in the node list but not reporting for 24 h')
			. $pill('bad', 'retired', 'no longer in the node database')
			. $pill('good', 'keyed', 'someone is talking on it now')
			. '</ul></div>';
	} elseif($page === 'nets') {
		$out .= '<div><h4>Schedule source</h4><ul>'
			. $pill('good', 'organizer', 'time taken from the net operator\'s own site')
			. $pill('warn', 'directory', 'from a net directory; confirm on air')
			. $pill('bad', 'unverified', 'partial or conflicting information')
			. '<li><span class="swatch dimmed"></span><span>Faded: unverified net, or a net that has already ended this week</span></li>'
			. '</ul></div><div><h4>Live node state</h4><ul>'
			. $pill('good', 'keyed now', 'someone is talking on the net node')
			. $pill('', 'idle', 'node up, nobody talking')
			. $pill('warn', 'stats N min old', 'the node has not reported recently')
			. '</ul></div><div><h4>Recent (history)</h4><ul>'
			. $pill('good', '✓ active', 'the hub keyed or its counters moved during the net')
			. $pill('warn', '– quiet', 'seen at least twice during the net and nothing moved')
			. $pill('', '? unknown', 'not enough looks (JimScan wasn\'t running, or no fresh stats)')
			. '<li><span>On a busy hub, active means the hub was in use, not always the net itself.</span></li>'
			. '</ul></div>';
	}
	return $out . '</div></details>' . NL;
}

// Logbook access always requires a logged-in user with Read/Modify or higher,
// regardless of the Public Permission setting (unlike AllScan's modifyOk()).
function logbookOk() {
	global $user;
	return isset($user->user_id) && validDbID($user->user_id) && userPermission() >= PERMISSION_READ_MODIFY;
}

// JSON API helpers
function jsonOut($data, $code=200) {
	http_response_code($code);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	exit();
}
function jsonErr($msg, $code=400) {
	jsonOut(['ok' => false, 'error' => $msg], $code);
}

// Secrets (QRZ login) live in /etc/jimscan/secrets.ini, mode 640, never sent to the browser.
function jimSecrets() {
	$f = JIM_DATADIR . '/secrets.ini';
	if(!is_readable($f))
		return [];
	$s = parse_ini_file($f, false, INI_SCANNER_RAW);
	return is_array($s) ? $s : [];
}
function jimSaveSecrets($s) {
	$f = JIM_DATADIR . '/secrets.ini';
	$out = "; JimScan secrets - keep mode 640, owner root or www-data, group www-data\n";
	foreach($s as $k => $v) {
		if(!preg_match('/^[a-z_]+$/', $k))
			continue;
		$out .= "$k = \"" . str_replace(['"', "\n", "\r"], '', $v) . "\"\n";
	}
	$tmp = "$f.tmp";
	if(file_put_contents($tmp, $out) === false)
		return false;
	chmod($tmp, 0640);
	return rename($tmp, $f);
}

// ---- stats.allstarlink.org: one shared per-node cache ----
// Raw API responses are kept in /etc/jimscan/cache/asl/<node>.json as {fetched, by, raw}. The Scan page
// (stats/stats.php, api/favstats.php), Nets, Status and the background warmer in jimscan-collect.py all
// read and write the same files, so a node is fetched once no matter how many pages or tabs want it.
define('JIM_ASLCACHE', JIM_DATADIR . '/cache/asl');

function jimAslCacheRead($n) {
	$f = JIM_ASLCACHE . "/$n.json";
	$c = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
	return (is_array($c) && isset($c['raw'], $c['fetched'])) ? $c : null;
}

// Returns ['raw' => string|null, 'fetched' => unix time, 'code' => HTTP code, 'error' => string,
// 'net' => true if a network request was made]. A cached copy no older than $ttl is used as is.
// With $allowFetch false the cache is never refreshed and its copy is returned whatever its age.
// On a failed fetch, 'stale' holds the old cached raw response if there is one.
function jimAslStats($n, $ttl, $allowFetch=true) {
	$n = (string)$n;
	if(!ctype_digit($n))
		return ['raw' => null, 'fetched' => 0, 'code' => 0, 'error' => 'Invalid node', 'net' => false];
	$c = jimAslCacheRead($n);
	if($c && (!$allowFetch || time() - (int)$c['fetched'] <= $ttl))
		return ['raw' => $c['raw'], 'fetched' => (int)$c['fetched'], 'code' => 200, 'error' => '', 'net' => false];
	if(!$allowFetch)
		return ['raw' => null, 'fetched' => 0, 'code' => 0, 'error' => 'Not cached', 'net' => false];
	$code = 0;
	$error = '';
	$raw = jimHttpGet("https://stats.allstarlink.org/api/stats/$n", $code, $error);
	$d = $raw ? json_decode($raw) : null;
	if($code == 200 && is_object($d)) {
		$now = time();
		if(!is_dir(JIM_ASLCACHE))
			@mkdir(JIM_ASLCACHE, 02775, true);
		$f = JIM_ASLCACHE . "/$n.json";
		$tmp = "$f." . getmypid() . '.tmp';
		if(@file_put_contents($tmp, json_encode(['fetched' => $now, 'by' => 'web', 'raw' => $raw])) !== false) {
			@chmod($tmp, 0664);
			@rename($tmp, $f);
		}
		return ['raw' => $raw, 'fetched' => $now, 'code' => 200, 'error' => '', 'net' => true];
	}
	if(!$error)
		$error = $code == 200 ? 'Unexpected response' : "HTTP return code $code";
	return ['raw' => null, 'fetched' => 0, 'code' => $code, 'error' => $error, 'net' => true,
		'stale' => $c ? $c['raw'] : null, 'stale_fetched' => $c ? (int)$c['fetched'] : 0];
}

function jimHttpGet($url, &$code, &$error, $timeout=8) {
	$code = 0;
	$error = '';
	if(function_exists('curl_init')) {
		$ch = curl_init($url);
		curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => $timeout,
			CURLOPT_TIMEOUT => $timeout, CURLOPT_USERAGENT => 'JimScan/0.1.1 (AllScan fork)']);
		$raw = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if($raw === false)
			$error = curl_errno($ch) == 28 ? 'Network response timeout' : 'HTTP Error: ' . curl_error($ch);
		curl_close($ch);
		return $raw === false ? null : $raw;
	}
	$ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => 'JimScan/0.1.1 (AllScan fork)',
		'ignore_errors' => true]]);
	$raw = @file_get_contents($url, false, $ctx);
	if(isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m))
		$code = (int)$m[1];
	if($raw === false)
		$error = 'Network error';
	return $raw === false ? null : $raw;
}

// Short summary used by Nets and Status. Returns [node => summary|null]. At most $maxFetch network
// requests per call (300 ms apart); a node that could not be refreshed returns its last cached value.
function jimNodeStats($nodes, $ttl=120, $maxFetch=4) {
	$out = [];
	$fetched = 0;
	foreach($nodes as $n) {
		$n = (string)$n;
		if(!ctype_digit($n))
			continue;
		$allow = $fetched < $maxFetch;
		if($allow && $fetched) {
			$c = jimAslCacheRead($n);
			if(!$c || time() - (int)$c['fetched'] > $ttl)
				usleep(300000);
		}
		$r = jimAslStats($n, $ttl, $allow);
		if($r['net'])
			$fetched++;
		if($r['raw'])
			$out[$n] = jimSummarizeStats($r['raw'], $r['fetched']);
		elseif(!empty($r['stale']))
			$out[$n] = jimSummarizeStats($r['stale'], $r['stale_fetched']);
		elseif(!$allow && ($c = jimAslCacheRead($n)))
			$out[$n] = jimSummarizeStats($c['raw'], (int)$c['fetched']);
		else
			$out[$n] = null;
	}
	return $out;
}

function jimSummarizeStats($raw, $fetched) {
	$d = json_decode($raw, true);
	if(!is_array($d) || empty($d['stats']))
		return null;
	$s = $d['stats'];
	$data = $s['data'] ?? [];
	$up = (float)($data['apprptuptime'] ?? 0);
	$tx = (float)($data['totaltxtime'] ?? 0);
	return [
		'fetched' => $fetched,
		'updated' => isset($s['updated_at']) ? strtotime($s['updated_at']) : 0,
		'linked' => is_array($data['linkedNodes'] ?? null) ? count($data['linkedNodes']) : 0,
		'keyed' => !empty($data['keyed']),
		'tx_pct' => $up ? round(100 * $tx / $up, 1) : null,
	];
}

// AllScan's stats parser, moved here from stats/stats.php so api/favstats.php can share it.
function parseStats($resp, $time) {
	$s = new stdClass();
	if(isset($resp->stats)) {
		$stats = $resp->stats;
		$s->node = $stats->node;
		$data = $stats->data;
		$s->uptime = $data->apprptuptime;
		$s->keyups = $data->totalkeyups;
		$s->txtime = $data->totaltxtime;
		$s->kerchunks = $data->totalkerchunks;
		$s->avgTx = ($s->txtime && $s->keyups) ? round($s->txtime/$s->keyups) : '-';
		$s->txperday = ($s->uptime > 60 && $s->keyups) ? round($s->keyups/($s->uptime/86400)) : '-';
		$s->busyPct = ($s->uptime > 60 && $s->txtime > 10) ? round(100 * $s->txtime / $s->uptime) : '-';
		$s->linkCnt = _count($data->links);
		$s->keyed = $data->keyed ? '1' : '0';
		$s->keytime = $data->keytime ?? null; // JimScan: absent for some nodes
		$s->time = $data->time;
		$s->timeAgo = max($time - $data->time, 0);
		unset($data->linkedNodes);
		$s->updated = strtotime($stats->updated_at);
		unset($stats->user_node);
	}
	if(isset($resp->node)) {
		$node = $resp->node;
		$s->regtime = $node->regseconds;
		$s->status = $node->Status;
		$s->active = ($s->status === 'Active') ? '1' : '0';
		$s->wt = $node->access_webtransceiver;
	}
	return $s;
}

// Same classification as allscan-favorites/check_nodes.py
function jimClassify($s, $inAstdb=true) {
	if(!$inAstdb)
		return 'RETIRED';
	if(!$s)
		return 'UNKNOWN';
	if(!$s['updated'] || time() - $s['updated'] > 86400)
		return 'REGISTERED';
	return ($s['tx_pct'] !== null && $s['tx_pct'] >= 1.0) ? 'ACTIVE' : 'QUIET';
}

// Logbook API bootstrap: logged-in user with Read/Modify+, CSRF header on POST. Returns LogModel.
function jimLogInit() {
	global $asdbfile;
	if(!logbookOk())
		jsonErr('Log in to use the logbook', 401);
	if($_SERVER['REQUEST_METHOD'] === 'POST' && ($_SERVER['HTTP_X_JIMSCAN'] ?? '') !== '1')
		jsonErr('Missing request header', 400);
	require_once(__DIR__ . '/LogModel.php');
	try {
		return new LogModel($asdbfile);
	} catch(Exception $e) {
		jsonErr('Logbook DB error: ' . $e->getMessage(), 500);
	}
}

require_once(__DIR__ . '/SysCmds.php'); // Commands page helpers (jimCmdOk etc.)
require_once(__DIR__ . '/JimSettings.php'); // Station settings (jimSettings, jimDisplayTz)
require_once(__DIR__ . '/Dmr.php'); // DMR hotspot strip and probe
