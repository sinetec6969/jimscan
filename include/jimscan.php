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
	$t = @filemtime("$wwwroot/$asdir/css/jimscan.css") ^ @filemtime("$wwwroot/$asdir/js/jimscan.js");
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
