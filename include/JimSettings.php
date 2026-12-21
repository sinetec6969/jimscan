<?php
// JimScan station settings (Station page): display time zone, radio interface USB IDs, services shown on the
// Status page, and the home LAN ranges allowed to reach /jimscan/.
// Saved to /etc/jimscan/settings.json; missing keys come from data/settings-default.json.
// tools/jimscan_settings.py reads the same file (collector, deploy.sh) and validates it again, so a bad
// value here can never widen the Apache access rule.

define('JIM_SETTINGSFILE', JIM_DATADIR . '/settings.json');
define('JIM_APACHECONF', '/etc/apache2/conf-available/jimscan.conf');
// Always allowed by the access rule, whatever the settings say
define('JIM_FIXED_ACCESS', ['127.0.0.1', '::1', '100.64.0.0/10', 'fd7a:115c:a1e0::/48']);

function jimSettingsDefaults() {
	global $wwwroot, $asdir;
	$d = json_decode((string)@file_get_contents("$wwwroot/$asdir/data/settings-default.json"), true);
	return is_array($d) ? $d : ['display_tz' => '', 'lan_ranges' => [], 'usb_devices' => [], 'services' => [],
		'dmr' => ['enabled' => false, 'pistar_host' => '', 'hotspot_id' => '']];
}

// Effective settings: defaults overlaid with the saved file, each value validated.
function jimSettings($reload=false) {
	static $cache = null;
	if($cache !== null && !$reload)
		return $cache;
	$s = jimSettingsDefaults();
	$saved = json_decode((string)@file_get_contents(JIM_SETTINGSFILE), true);
	if(is_array($saved))
		$s = jimSettingsOverlay($s, $saved);
	$err = [];
	return $cache = jimSettingsClean($s, $err);
}

// Copy known keys from $d into $s; the alerts block (and its triggers) and the dmr block are merged key by key.
function jimSettingsOverlay($s, $d) {
	foreach($d as $k => $v) {
		if(!array_key_exists($k, $s))
			continue;
		if($k === 'dmr' && is_array($v) && is_array($s['dmr'] ?? null)) {
			$s['dmr'] = array_merge($s['dmr'], $v);
		} elseif($k === 'alerts' && is_array($v)) {
			$trig = array_merge((array)($s['alerts']['triggers'] ?? []), is_array($v['triggers'] ?? null) ? $v['triggers'] : []);
			$s['alerts'] = array_merge((array)$s['alerts'], $v, ['triggers' => $trig]);
		} else {
			$s[$k] = $v;
		}
	}
	return $s;
}

define('JIM_ALERT_TRIGGERS', ['registration', 'network', 'temperature', 'power', 'services', 'astdb', 'nets']);

function jimDisplayTz() {
	return jimSettings()['display_tz'] ?: 'America/New_York';
}

// Validate and normalize. Bad entries are dropped and described in $err.
function jimSettingsClean($in, &$err) {
	$out = ['display_tz' => '', 'lan_ranges' => [], 'usb_devices' => [], 'services' => [], 'followed_nets' => [],
		'alerts' => [], 'dmr' => []];
	$tz = trim((string)($in['display_tz'] ?? ''));
	if($tz !== '') {
		if(in_array($tz, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true))
			$out['display_tz'] = $tz;
		else
			$err[] = "Unknown time zone \"$tz\"";
	}
	foreach((array)($in['lan_ranges'] ?? []) as $r) {
		$r = trim((string)$r);
		if($r === '')
			continue;
		$n = jimLanNetwork($r);
		if($n === null)
			$err[] = "\"$r\" is not a private LAN range (allowed: 10.x, 172.16-31.x, 192.168.x, or IPv6 fd00::/8)";
		elseif(!in_array($n, $out['lan_ranges'], true))
			$out['lan_ranges'][] = $n;
	}
	foreach((array)($in['usb_devices'] ?? []) as $d) {
		$id = strtolower(trim((string)($d['id'] ?? '')));
		if(!preg_match('/^[0-9a-f]{4}:[0-9a-f]{4}$/', $id)) {
			$err[] = "\"$id\" is not a USB ID (format vvvv:pppp, as lsusb shows)";
			continue;
		}
		$name = trim(preg_replace('/[\x00-\x1F\x7F]/', '', (string)($d['name'] ?? ''))) ?: $id;
		$out['usb_devices'][$id] = ['id' => $id, 'name' => jimCut($name, 60)];
	}
	$out['usb_devices'] = array_values($out['usb_devices']);
	foreach((array)($in['services'] ?? []) as $svc) {
		$svc = trim((string)$svc);
		if($svc === '')
			continue;
		if(!preg_match('/^[A-Za-z0-9@_.:-]{1,64}$/', $svc))
			$err[] = "\"$svc\" is not a systemd unit name";
		elseif(!in_array($svc, $out['services'], true))
			$out['services'][] = $svc;
	}
	foreach((array)($in['followed_nets'] ?? []) as $id)
		if(is_string($id) && preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $id) && !in_array($id, $out['followed_nets'], true))
			$out['followed_nets'][] = $id;
	$out['alerts'] = jimAlertsClean((array)($in['alerts'] ?? []), $err);
	$out['dmr'] = jimDmrClean((array)($in['dmr'] ?? []), $err);
	return $out;
}

// DMR hotspot settings. Same rules as clean_dmr() in tools/jimscan_settings.py; problems are added to $err.
function jimDmrClean($d, &$err) {
	$out = ['enabled' => ($d['enabled'] ?? false) === true, 'pistar_host' => '', 'hotspot_id' => ''];
	$h = $d['pistar_host'] ?? '';
	if(is_string($h) && trim($h) !== '') {
		$out['pistar_host'] = jimDmrHost($h) ?? '';
		if($out['pistar_host'] === '')
			$err[] = "\"" . jimCut(trim($h), 60) . "\" is not allowed as the Pi-Star address: use its name on your network or tailnet "
				. '(e.g. pi-star, pi-star.local, pi-star.your-tailnet.ts.net) or a private or Tailscale IP address';
	}
	$id = $d['hotspot_id'] ?? '';
	$id = (is_string($id) || is_int($id)) ? trim((string)$id) : '';
	if($id !== '') {
		if(preg_match('/^[0-9]{6,9}$/', $id))
			$out['hotspot_id'] = $id;
		else
			$err[] = 'The hotspot ID is the 6 to 9 digit ID BrandMeister knows it by (often your DMR ID plus 2 digits)';
	}
	if($out['enabled'] && $out['pistar_host'] === '') {
		$out['enabled'] = false;
		$err[] = 'Enter the Pi-Star address before turning the DMR hotspot on';
	}
	return $out;
}

// The Pi-Star's address, normalized, or null if not allowed: a private or tailnet IPv4 address, or a host name that
// stays on the home network or tailnet (one label, *.local, *.ts.net). Same rules as dmr_host() in jimscan_settings.py.
function jimDmrHost($text) {
	if(!is_string($text))
		return null;
	$h = rtrim(strtolower(trim((string)$text)), '.');
	if($h === '' || strlen($h) > 253)
		return null;
	if(filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
		$ip = ip2long($h);
		foreach([['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16], ['100.64.0.0', 10]] as [$net, $len])
			if(($ip & (-1 << (32 - $len))) === (ip2long($net) & (-1 << (32 - $len))))
				return long2ip($ip);
		return null;
	}
	if(!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D', $h) || preg_match('/^[0-9.]+$/', $h))
		return null;
	return (strpos($h, '.') === false || str_ends_with($h, '.local') || str_ends_with($h, '.ts.net')) ? $h : null;
}

// Alert settings. Same rules as clean_alerts() in tools/jimscan_settings.py; problems are added to $err.
function jimAlertsClean($a, &$err) {
	$url = rtrim(trim((string)($a['ntfy_url'] ?? '')), '/');
	$topic = trim((string)($a['ntfy_topic'] ?? ''));
	$token = trim((string)($a['ntfy_token'] ?? ''));
	$out = ['enabled' => ($a['enabled'] ?? false) === true, 'ntfy_url' => 'https://ntfy.sh', 'ntfy_topic' => '',
		'ntfy_token' => '', 'temp_c' => 75, 'net_minutes' => 10, 'triggers' => []];
	if($url !== '') {
		if(preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~/-]*)?$#', $url))
			$out['ntfy_url'] = $url;
		else
			$err[] = "\"$url\" is not a valid ntfy server address (e.g. https://ntfy.sh)";
	}
	if($topic !== '') {
		if(preg_match('/^[A-Za-z0-9_-]{1,64}$/', $topic))
			$out['ntfy_topic'] = $topic;
		else
			$err[] = 'An ntfy topic may contain only letters, digits, - and _ (up to 64)';
	}
	if($token !== '') {
		if(preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $token))
			$out['ntfy_token'] = $token;
		else
			$err[] = 'The ntfy access token has unexpected characters';
	}
	$t = $a['temp_c'] ?? 75;
	if(is_int($t) && $t >= 50 && $t <= 95)
		$out['temp_c'] = $t;
	else
		$err[] = 'Temperature alert must be 50-95 °C';
	$m = $a['net_minutes'] ?? 10;
	if(is_int($m) && $m >= 1 && $m <= 120)
		$out['net_minutes'] = $m;
	else
		$err[] = 'Net reminder must be 1-120 minutes before';
	foreach(JIM_ALERT_TRIGGERS as $k)
		$out['triggers'][$k] = ($a['triggers'][$k] ?? true) !== false;
	if($out['enabled'] && $out['ntfy_topic'] === '') {
		$out['enabled'] = false;
		$err[] = 'Choose an ntfy topic before turning alerts on';
	}
	return $out;
}

// Private LAN range as a normalized CIDR string (e.g. "192.168.1.5/24" -> "192.168.1.0/24"), or null.
// Same rules as lan_network() in tools/jimscan_settings.py: RFC 1918 IPv4 or IPv6 ULA, never the tailnet.
function jimLanNetwork($text) {
	if(!preg_match('#^([0-9a-fA-F:.]+)(?:/(\d{1,3}))?$#', trim($text), $m))
		return null;
	$bin = @inet_pton($m[1]);
	if($bin === false)
		return null;
	$bits = strlen($bin) * 8;
	$len = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : $bits;
	if($len > $bits)
		return null;
	$net = jimMask($bin, $len);
	if($bits === 32) {
		$ok = false;
		foreach([['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16]] as [$p, $pl])
			$ok = $ok || ($len >= $pl && jimMask($net, $pl) === inet_pton($p));
		if(!$ok || $len < 8)
			return null;
	} else {
		if($len < 7 || jimMask($net, 7) !== inet_pton('fc00::'))
			return null;
		if($len >= 48 && jimMask($net, 48) === inet_pton('fd7a:115c:a1e0::'))
			return null; // Tailscale's own range is always allowed separately
	}
	return inet_ntop($net) . "/$len";
}

// First $n characters of a UTF-8 string (mbstring is not installed on every node)
function jimCut($s, $n) {
	return preg_match('/^.{0,' . (int)$n . '}/us', $s, $m) ? $m[0] : substr($s, 0, $n);
}

function jimMask($bin, $len) {
	$out = '';
	for($i = 0; $i < strlen($bin); $i++) {
		$b = max(0, min(8, $len - 8 * $i));
		$out .= chr(ord($bin[$i]) & (0xFF << (8 - $b) & 0xFF));
	}
	return $out;
}

function jimSettingsSave($s) {
	$tmp = JIM_SETTINGSFILE . '.' . getmypid() . '.tmp';
	if(@file_put_contents($tmp, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false)
		return false;
	@chmod($tmp, 0660); // may hold the ntfy access token
	if(file_exists(JIM_SETTINGSFILE) && @copy(JIM_SETTINGSFILE, JIM_SETTINGSFILE . '.bak'))
		@chmod(JIM_SETTINGSFILE . '.bak', 0660);
	$ok = @rename($tmp, JIM_SETTINGSFILE);
	jimSettings(true);
	return $ok;
}

// LAN ranges in the Apache rule now in effect (installed by the last deploy.sh), excluding the fixed ones.
function jimLanApplied() {
	$c = @file_get_contents(JIM_APACHECONF);
	if($c === false)
		return null;
	$out = [];
	if(preg_match_all('/^\s*Require ip\s+(.+)$/m', $c, $m))
		foreach($m[1] as $line)
			foreach(preg_split('/\s+/', trim($line)) as $r)
				if(!in_array($r, JIM_FIXED_ACCESS, true) && ($n = jimLanNetwork($r)) !== null)
					$out[] = $n;
	return array_values(array_unique($out));
}

// USB devices attached now, from sysfs (no shell commands). Hubs are skipped. 'radio' marks chips
// commonly used in AllStar radio interfaces (C-Media CM1xx audio, CH340 / FTDI / CP210x / PL2303 serial, AIOC).
function jimUsbScan() {
	$serial = ['1a86:7523' => 'CH340 serial', '0403:6001' => 'FTDI serial', '0403:6015' => 'FTDI serial',
		'10c4:ea60' => 'CP210x serial', '067b:2303' => 'PL2303 serial', '1209:7388' => 'AIOC (all-in-one cable)'];
	$out = [];
	foreach(glob('/sys/bus/usb/devices/*', GLOB_NOSORT) ?: [] as $d) {
		$vid = trim((string)@file_get_contents("$d/idVendor"));
		$pid = trim((string)@file_get_contents("$d/idProduct"));
		if(!preg_match('/^[0-9a-f]{4}$/', $vid) || !preg_match('/^[0-9a-f]{4}$/', $pid))
			continue;
		if(trim((string)@file_get_contents("$d/bDeviceClass")) === '09' || $vid === '1d6b')
			continue; // hubs, root hubs
		$id = "$vid:$pid";
		$product = trim((string)@file_get_contents("$d/product"));
		$maker = trim((string)@file_get_contents("$d/manufacturer"));
		$kind = $vid === '0d8c' ? 'C-Media USB audio (CM1xx)' : ($serial[$id] ?? '');
		$out[$id] = ['id' => $id, 'product' => jimCut(trim("$maker $product"), 80), 'kind' => $kind,
			'radio' => $kind !== ''];
	}
	ksort($out);
	return array_values($out);
}

// Send one notification through ntfy (https://ntfy.sh or a self-hosted server). Returns '' or an error.
// The collector sends the real alerts (tools/jimscan-collect.py); this is for the Station page's test button.
function jimNtfySend($alerts, $title, $message, $tags='', $priority=3) {
	if(empty($alerts['ntfy_topic']))
		return 'No ntfy topic set';
	$title = str_replace(["\r", "\n"], ' ', $title);
	if(preg_match('/[^\x20-\x7E]/', $title)) // headers are ASCII; ntfy decodes RFC 2047 encoded-words
		$title = '=?UTF-8?B?' . base64_encode($title) . '?=';
	$h = ["Title: $title", "Priority: $priority", 'Content-Type: text/plain; charset=utf-8'];
	if($tags !== '')
		$h[] = "Tags: $tags";
	if(!empty($alerts['ntfy_token']))
		$h[] = "Authorization: Bearer {$alerts['ntfy_token']}";
	$ch = curl_init("{$alerts['ntfy_url']}/{$alerts['ntfy_topic']}");
	curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $message, CURLOPT_HTTPHEADER => $h,
		CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 6,
		CURLOPT_USERAGENT => 'JimScan/0.4']);
	$r = curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$e = curl_error($ch);
	curl_close($ch);
	if($r === false)
		return "Could not reach {$alerts['ntfy_url']}: $e";
	return $code >= 200 && $code < 300 ? '' : "ntfy answered HTTP $code" . ($code == 401 || $code == 403 ? ' (check the access token)' : '');
}
