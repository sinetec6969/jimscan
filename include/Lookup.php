<?php
// JimScan callsign lookup: QRZ XML (if credentials are set) then HamDB, with a 30-day cache.
// All requests happen server-side; credentials never reach the browser.

class Lookup {
	const TTL = 2592000;       // 30 days
	const NEG_TTL = 86400;     // "not found" cached 1 day
	const UA = 'JimScan/0.1 (AllScan fork)';
	private $log;              // LogModel (for cache table)
	private $secrets;
	private $cacheDir;

	function __construct($logModel, $secrets, $cacheDir) {
		$this->log = $logModel;
		$this->secrets = $secrets;
		$this->cacheDir = $cacheDir;
		if(!is_dir($cacheDir))
			@mkdir($cacheDir, 02775, true);
	}

	// "VE3/W1AW/P" -> "W1AW" for lookups; returns '' if nothing usable.
	static function baseCall($call) {
		$call = strtoupper(trim($call));
		if(!preg_match('#^[A-Z0-9/]{3,15}$#', $call))
			return '';
		$best = '';
		foreach(explode('/', $call) as $p)
			if(preg_match('/^[A-Z0-9]{1,3}\d[A-Z0-9]{0,4}$/', $p) && preg_match('/[A-Z]/', $p) && strlen($p) > strlen($best))
				$best = $p;
		return $best;
	}

	function qrzConfigured() {
		return !empty($this->secrets['qrz_user']) && !empty($this->secrets['qrz_pass']);
	}

	function lookup($call, $noCache=false) {
		$base = self::baseCall($call);
		if($base === '')
			return ['ok' => false, 'error' => 'Not a valid callsign'];
		if(!$noCache && ($c = $this->cacheGet($base)))
			return $c + ['cached' => true];
		$res = null;
		$notes = [];
		if($this->qrzConfigured()) {
			$res = $this->qrz($base, $notes);
		}
		if(!$res || empty($res['grid'])) {
			$h = $this->hamdb($base, $notes);
			$res = $res ? $res + array_filter($h ?? []) : $h;
			if($res && $h)
				$res['provider'] = isset($res['provider']) && $res['provider'] !== $h['provider'] ? "{$res['provider']}+hamdb" : $h['provider'];
		}
		if(!$res) {
			$out = ['ok' => false, 'error' => 'Not found', 'call' => $base, 'notes' => $notes];
			$this->cachePut($base, 'none', $out);
			return $out;
		}
		$out = ['ok' => true, 'call' => $base] + $res + ['notes' => $notes];
		$this->cachePut($base, $res['provider'], $out);
		return $out;
	}

	// ---- providers ----
	private function http($url) {
		// Be polite: at most one outbound lookup per second across all requests
		$stamp = "$this->cacheDir/last_request";
		$last = (float)@file_get_contents($stamp);
		$wait = $last + 1.0 - microtime(true);
		if($wait > 0)
			usleep((int)($wait * 1e6));
		@file_put_contents($stamp, (string)microtime(true));
		$ctx = stream_context_create(['http' => ['timeout' => 8, 'user_agent' => self::UA, 'ignore_errors' => true]]);
		return @file_get_contents($url, false, $ctx);
	}

	function hamdb($call, &$notes) {
		$raw = $this->http('https://api.hamdb.org/v1/' . rawurlencode($call) . '/json/JimScan');
		$d = $raw ? json_decode($raw, true) : null;
		$c = $d['hamdb']['callsign'] ?? null;
		$st = $d['hamdb']['messages']['status'] ?? '';
		if(!$c || $st !== 'OK') {
			$notes[] = 'hamdb: ' . ($st ?: 'no response');
			return null;
		}
		$name = trim(implode(' ', array_filter([$c['fname'] ?? '', $c['mi'] ?? '', $c['name'] ?? '', $c['suffix'] ?? ''])));
		return ['provider' => 'hamdb', 'name' => self::title($name), 'fname' => self::title($c['fname'] ?? ''),
			'qth' => self::title($c['addr2'] ?? ''), 'state' => $c['state'] ?? '', 'country' => $c['country'] ?? '',
			'grid' => $c['grid'] ?? '', 'lat' => $c['lat'] ?? '', 'lon' => $c['lon'] ?? '',
			'class' => $c['class'] ?? '', 'expires' => $c['expires'] ?? ''];
	}

	function qrz($call, &$notes, $retry=true) {
		$key = $this->qrzKey($notes);
		if(!$key)
			return null;
		$raw = $this->http('https://xmldata.qrz.com/xml/current/?s=' . rawurlencode($key) . ';callsign=' . rawurlencode($call));
		$x = $raw ? @simplexml_load_string($raw) : null;
		if(!$x) {
			$notes[] = 'qrz: no response';
			return null;
		}
		$err = (string)($x->Session->Error ?? '');
		if($err && stripos($err, 'session') !== false && $retry) {
			@unlink("$this->cacheDir/qrz_session");
			return $this->qrz($call, $notes, false);
		}
		if(!isset($x->Callsign)) {
			$notes[] = 'qrz: ' . ($err ?: 'not found');
			return null;
		}
		if($err)
			$notes[] = "qrz: $err"; // eg. subscription required -> partial record
		$c = $x->Callsign;
		$fname = (string)$c->fname;
		$name = trim("$fname " . (string)$c->name);
		return ['provider' => 'qrz', 'name' => $name, 'fname' => $fname, 'qth' => (string)$c->addr2,
			'state' => (string)$c->state, 'country' => (string)$c->country, 'grid' => (string)$c->grid,
			'lat' => (string)$c->lat, 'lon' => (string)$c->lon, 'class' => (string)$c->class,
			'expires' => (string)$c->expdate, 'partial' => (bool)$err];
	}

	private function qrzKey(&$notes) {
		$f = "$this->cacheDir/qrz_session";
		$k = @file_get_contents($f);
		if($k && time() - filemtime($f) < 3600)
			return trim($k);
		$u = rawurlencode($this->secrets['qrz_user']);
		$p = rawurlencode($this->secrets['qrz_pass']);
		$raw = $this->http("https://xmldata.qrz.com/xml/current/?username=$u;password=$p;agent=JimScan0.1");
		$x = $raw ? @simplexml_load_string($raw) : null;
		$key = $x ? (string)($x->Session->Key ?? '') : '';
		if(!$key) {
			$notes[] = 'qrz login: ' . ($x ? (string)($x->Session->Error ?? 'failed') : 'no response');
			return null;
		}
		@file_put_contents($f, $key);
		@chmod($f, 0600);
		return $key;
	}

	// ---- cache ----
	private function cacheGet($call) {
		$st = $this->log->db->prepare('SELECT data, fetched, provider FROM lookup_cache WHERE call = :c');
		$st->bindValue(':c', $call);
		$r = $st->execute()->fetchArray(SQLITE3_ASSOC);
		if(!$r)
			return null;
		$ttl = $r['provider'] === 'none' ? self::NEG_TTL : self::TTL;
		return (time() - $r['fetched'] < $ttl) ? json_decode($r['data'], true) : null;
	}
	private function cachePut($call, $provider, $data) {
		$st = $this->log->db->prepare('INSERT INTO lookup_cache (call, provider, data, fetched) VALUES (:c, :p, :d, :t)
			ON CONFLICT(call) DO UPDATE SET provider = excluded.provider, data = excluded.data, fetched = excluded.fetched');
		$st->bindValue(':c', $call);
		$st->bindValue(':p', $provider);
		$st->bindValue(':d', json_encode($data));
		$st->bindValue(':t', time(), SQLITE3_INTEGER);
		$st->execute();
	}

	static function title($s) {
		$s = trim($s);
		return ($s !== '' && strtoupper($s) === $s) ? ucwords(strtolower($s)) : $s;
	}
}
