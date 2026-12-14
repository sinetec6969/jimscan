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
	foreach(['css/jimscan.css', 'js/jimscan.js', 'css/main.css'] as $f)
		$t = max($t, (int)@filemtime("$wwwroot/$asdir/$f"));
	return dechex($t ?: 1);
}

// Page navigation shown in the header on every page.
function jimNavLinks() {
	global $html, $urlbase;
	$pages = ['Scan' => "$urlbase/", 'Nets' => "$urlbase/nets.php", 'Status' => "$urlbase/status.php"];
	if(logbookOk())
		$pages['Logbook'] = "$urlbase/logbook.php";
	$cur = getScriptName();
	$lnk = [];
	foreach($pages as $title => $url) {
		$active = ($url === $cur || ($title === 'Scan' && $cur === "$urlbase/index.php"));
		$lnk[] = $active ? "<span class=\"nav-cur\">$title</span>" : $html->a($url, null, $title, 'nav');
	}
	return $lnk;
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

// Public node stats from stats.allstarlink.org with a per-node file cache.
// Returns [node => stats|null]. At most $maxFetch network requests per call (300 ms apart);
// nodes that could not be refreshed return their last cached value, if any.
function jimNodeStats($nodes, $ttl=120, $maxFetch=4) {
	$dir = JIM_DATADIR . '/cache/nodestats';
	if(!is_dir($dir))
		@mkdir($dir, 02775, true);
	$out = [];
	$fetched = 0;
	foreach($nodes as $n) {
		$n = (string)$n;
		if(!ctype_digit($n))
			continue;
		$f = "$dir/$n.json";
		$c = is_file($f) ? json_decode(file_get_contents($f), true) : null;
		if((!$c || time() - ($c['fetched'] ?? 0) > $ttl) && $fetched < $maxFetch) {
			if($fetched)
				usleep(300000);
			$fetched++;
			$fresh = jimFetchNodeStats($n);
			if($fresh) {
				$c = $fresh;
				@file_put_contents("$f.tmp", json_encode($c));
				@rename("$f.tmp", $f);
			}
		}
		$out[$n] = $c;
	}
	return $out;
}

function jimFetchNodeStats($n) {
	$ctx = stream_context_create(['http' => ['timeout' => 8, 'user_agent' => 'JimScan/0.1 (AllScan fork)',
		'ignore_errors' => true]]);
	$raw = @file_get_contents("https://stats.allstarlink.org/api/stats/$n", false, $ctx);
	$d = $raw ? json_decode($raw, true) : null;
	if(!is_array($d) || empty($d['stats']))
		return null;
	$s = $d['stats'];
	$data = $s['data'] ?? [];
	$up = (float)($data['apprptuptime'] ?? 0);
	$tx = (float)($data['totaltxtime'] ?? 0);
	return [
		'fetched' => time(),
		'updated' => isset($s['updated_at']) ? strtotime($s['updated_at']) : 0,
		'linked' => is_array($data['linkedNodes'] ?? null) ? count($data['linkedNodes']) : 0,
		'keyed' => !empty($data['keyed']),
		'tx_pct' => $up ? round(100 * $tx / $up, 1) : null,
	];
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
