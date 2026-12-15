<?php
// JimScan logbook: QSO storage (SQLite, prepared statements), ADIF 3.1 and CSV import/export.
// Uses its own connection to the JimScan DB file; tables are created on first use.

class LogModel {
	const FIELDS = ['call', 'qso_date', 'time_on', 'band', 'freq', 'mode', 'submode', 'rst_sent', 'rst_rcvd',
		'name', 'qth', 'state', 'country', 'gridsquare', 'station_callsign', 'my_gridsquare', 'via', 'asl_node', 'comment', 'net_id'];
	// ADIF field name => column. App-defined fields carry the AllStar-specific data.
	const ADIF = ['CALL' => 'call', 'QSO_DATE' => 'qso_date', 'TIME_ON' => 'time_on', 'BAND' => 'band', 'FREQ' => 'freq',
		'MODE' => 'mode', 'SUBMODE' => 'submode', 'RST_SENT' => 'rst_sent', 'RST_RCVD' => 'rst_rcvd', 'NAME' => 'name',
		'QTH' => 'qth', 'STATE' => 'state', 'COUNTRY' => 'country', 'GRIDSQUARE' => 'gridsquare',
		'STATION_CALLSIGN' => 'station_callsign', 'MY_GRIDSQUARE' => 'my_gridsquare', 'COMMENT' => 'comment',
		'APP_JIMSCAN_VIA' => 'via', 'APP_JIMSCAN_ASL_NODE' => 'asl_node', 'APP_JIMSCAN_NET' => 'net_id'];
	// Ways of working a station that LoTW accepts (direct RF). Internet-linked contacts are left out of LoTW exports.
	const LOTW_VIA = ['RF', ''];
	const VIA = ['AllStar', 'RF', 'EchoLink', 'DMR', 'D-STAR', 'YSF', 'Other'];
	// Amateur bands, MHz
	const BANDS = [['2190m', .1357, .1378], ['630m', .472, .479], ['160m', 1.8, 2.0], ['80m', 3.5, 4.0], ['60m', 5.06, 5.45],
		['40m', 7.0, 7.3], ['30m', 10.1, 10.15], ['20m', 14.0, 14.35], ['17m', 18.068, 18.168], ['15m', 21.0, 21.45],
		['12m', 24.89, 24.99], ['10m', 28.0, 29.7], ['6m', 50, 54], ['2m', 144, 148], ['1.25m', 222, 225],
		['70cm', 420, 450], ['33cm', 902, 928], ['23cm', 1240, 1300]];

	public $db;

	function __construct($file) {
		$this->db = new SQLite3($file);
		$this->db->busyTimeout(5000);
		$this->db->enableExceptions(true);
		$this->db->exec('CREATE TABLE IF NOT EXISTS qso (
			qso_id INTEGER PRIMARY KEY, call TEXT NOT NULL, qso_date TEXT NOT NULL, time_on TEXT NOT NULL,
			band TEXT, freq REAL, mode TEXT, submode TEXT, rst_sent TEXT, rst_rcvd TEXT, name TEXT, qth TEXT,
			state TEXT, country TEXT, gridsquare TEXT, station_callsign TEXT, my_gridsquare TEXT, via TEXT,
			asl_node TEXT, comment TEXT, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
		$this->db->exec('CREATE INDEX IF NOT EXISTS qso_call ON qso(call)');
		$this->db->exec('CREATE INDEX IF NOT EXISTS qso_date ON qso(qso_date, time_on)');
		$this->db->exec('CREATE TABLE IF NOT EXISTS lookup_cache (call TEXT PRIMARY KEY, provider TEXT, data TEXT, fetched INTEGER)');
		$this->db->exec('CREATE TABLE IF NOT EXISTS jim_cfg (k TEXT PRIMARY KEY, v TEXT)');
		// v0.5 columns, added to older logbooks in place
		$have = [];
		$res = $this->db->query('PRAGMA table_info(qso)');
		while($c = $res->fetchArray(SQLITE3_ASSOC))
			$have[$c['name']] = true;
		foreach(['net_id' => 'TEXT', 'qrz_status' => 'TEXT', 'qrz_logid' => 'TEXT', 'qrz_error' => 'TEXT', 'qrz_at' => 'INTEGER'] as $c => $t)
			if(empty($have[$c]))
				$this->db->exec("ALTER TABLE qso ADD COLUMN $c $t");
	}

	// ---- config ----
	function cfg($k, $def='') {
		$st = $this->db->prepare('SELECT v FROM jim_cfg WHERE k = :k');
		$st->bindValue(':k', $k);
		$r = $st->execute()->fetchArray(SQLITE3_NUM);
		return $r ? $r[0] : $def;
	}
	function setCfg($k, $v) {
		$st = $this->db->prepare('INSERT INTO jim_cfg (k, v) VALUES (:k, :v) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
		$st->bindValue(':k', $k);
		$st->bindValue(':v', $v);
		$st->execute();
	}

	// ---- validation / normalization ----
	static function band($freq) {
		$f = (float)$freq;
		foreach(self::BANDS as [$b, $lo, $hi])
			if($f >= $lo && $f <= $hi)
				return $b;
		return '';
	}

	// Returns [cleanRecord, errors[]]
	function normalize($in) {
		$r = [];
		foreach(self::FIELDS as $f)
			$r[$f] = trim((string)($in[$f] ?? ''));
		$err = [];
		$r['call'] = strtoupper(preg_replace('/\s+/', '', $r['call']));
		if(!preg_match('#^[A-Z0-9/]{3,15}$#', $r['call']))
			$err[] = 'Callsign looks invalid';
		$r['station_callsign'] = strtoupper($r['station_callsign']);
		$r['qso_date'] = str_replace('-', '', $r['qso_date']);
		if(!preg_match('/^\d{8}$/', $r['qso_date']) || !checkdate((int)substr($r['qso_date'], 4, 2), (int)substr($r['qso_date'], 6, 2), (int)substr($r['qso_date'], 0, 4)))
			$err[] = 'Date must be YYYY-MM-DD (UTC)';
		$r['time_on'] = str_replace(':', '', $r['time_on']);
		if(!preg_match('/^([01]\d|2[0-3])[0-5]\d([0-5]\d)?$/', $r['time_on']))
			$err[] = 'Time must be HH:MM (UTC)';
		if($r['freq'] !== '') {
			if(!is_numeric($r['freq']) || $r['freq'] <= 0 || $r['freq'] > 300000)
				$err[] = 'Frequency must be in MHz';
			elseif($r['band'] === '')
				$r['band'] = self::band($r['freq']);
		}
		$r['freq'] = $r['freq'] === '' ? null : round((float)$r['freq'], 6);
		$r['band'] = strtolower($r['band']);
		$r['mode'] = strtoupper($r['mode']);
		$r['gridsquare'] = self::grid($r['gridsquare']);
		$r['my_gridsquare'] = self::grid($r['my_gridsquare']);
		if($r['asl_node'] !== '' && !ctype_digit($r['asl_node']))
			$err[] = 'AllStar node must be a number';
		if($r['via'] !== '' && !in_array($r['via'], self::VIA, true))
			$r['via'] = 'Other';
		if(!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $r['net_id']))
			$r['net_id'] = '';
		foreach($r as $k => $v)
			if(is_string($v) && strlen($v) > 500)
				$r[$k] = substr($v, 0, 500);
		return [$r, $err];
	}
	static function grid($g) {
		$g = trim($g);
		if($g === '' || !preg_match('/^[A-Ra-r]{2}\d{2}([A-Xa-x]{2}(\d{2})?)?$/', $g))
			return '';
		return strtoupper(substr($g, 0, 2)) . substr($g, 2, 2) . strtolower(substr($g, 4));
	}

	// ---- CRUD ----
	function save($r, $id=null) {
		$now = time();
		$cols = self::FIELDS;
		if($id) {
			$set = implode(', ', array_map(fn($c) => "\"$c\" = :$c", $cols));
			// An edited contact that is already on QRZ Logbook needs uploading again
			$st = $this->db->prepare("UPDATE qso SET $set, updated = :now,
				qrz_status = CASE WHEN qrz_status = 'ok' THEN 'changed' ELSE qrz_status END WHERE qso_id = :id");
			$st->bindValue(':id', (int)$id, SQLITE3_INTEGER);
		} else {
			$st = $this->db->prepare('INSERT INTO qso ("' . implode('", "', $cols) . '", created, updated) VALUES (:'
				. implode(', :', $cols) . ', :now, :now)');
		}
		foreach($cols as $c)
			$st->bindValue(":$c", $r[$c] === '' ? null : $r[$c]);
		$st->bindValue(':now', $now, SQLITE3_INTEGER);
		$st->execute();
		return $id ? (int)$id : $this->db->lastInsertRowID();
	}
	function get($id) {
		$st = $this->db->prepare('SELECT * FROM qso WHERE qso_id = :id');
		$st->bindValue(':id', (int)$id, SQLITE3_INTEGER);
		return $st->execute()->fetchArray(SQLITE3_ASSOC) ?: null;
	}
	function delete($id) {
		$st = $this->db->prepare('DELETE FROM qso WHERE qso_id = :id');
		$st->bindValue(':id', (int)$id, SQLITE3_INTEGER);
		$st->execute();
		return $this->db->changes();
	}
	// Search call/name/qth/comment/node; newest first.
	function search($q='', $limit=100, $offset=0, $via='') {
		$where = [];
		$bind = [];
		if($q !== '') {
			$where[] = '(' . implode(' OR ', array_map(fn($c) => "$c LIKE :q ESCAPE '\\'", ['call', 'name', 'qth', 'comment', 'asl_node', 'state'])) . ')';
			$bind[':q'] = '%' . addcslashes($q, '%_') . '%';
		}
		if($via !== '') {
			$where[] = 'via = :via';
			$bind[':via'] = $via;
		}
		$w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
		$st = $this->db->prepare("SELECT * FROM qso $w ORDER BY qso_date DESC, time_on DESC, qso_id DESC LIMIT :lim OFFSET :off");
		foreach($bind as $k => $v)
			$st->bindValue($k, $v);
		$st->bindValue(':lim', max(1, min(1000, (int)$limit)), SQLITE3_INTEGER);
		$st->bindValue(':off', max(0, (int)$offset), SQLITE3_INTEGER);
		$res = $st->execute();
		$rows = [];
		while($r = $res->fetchArray(SQLITE3_ASSOC))
			$rows[] = $r;
		$cnt = $this->db->prepare("SELECT COUNT(*) FROM qso $w");
		foreach($bind as $k => $v)
			$cnt->bindValue($k, $v);
		return ['rows' => $rows, 'total' => $cnt->execute()->fetchArray(SQLITE3_NUM)[0]];
	}
	// Same call, same UTC day, same band (or both blank), optionally excluding one record.
	function dupes($r, $excludeId=0) {
		$st = $this->db->prepare('SELECT qso_id, qso_date, time_on, band, mode, via FROM qso WHERE call = :c AND qso_date = :d
			AND IFNULL(band, \'\') = :b AND qso_id != :x');
		$st->bindValue(':c', $r['call']);
		$st->bindValue(':d', $r['qso_date']);
		$st->bindValue(':b', (string)$r['band']);
		$st->bindValue(':x', (int)$excludeId, SQLITE3_INTEGER);
		$res = $st->execute();
		$out = [];
		while($x = $res->fetchArray(SQLITE3_ASSOC))
			$out[] = $x;
		return $out;
	}
	// Exact duplicate for imports: same call, date, HHMM, band and mode.
	function exactDupe($r) {
		$st = $this->db->prepare('SELECT 1 FROM qso WHERE call = :c AND qso_date = :d AND substr(time_on, 1, 4) = :t
			AND IFNULL(band, \'\') = :b AND IFNULL(mode, \'\') = :m LIMIT 1');
		$st->bindValue(':c', $r['call']);
		$st->bindValue(':d', $r['qso_date']);
		$st->bindValue(':t', substr($r['time_on'], 0, 4));
		$st->bindValue(':b', (string)$r['band']);
		$st->bindValue(':m', (string)$r['mode']);
		return (bool)$st->execute()->fetchArray();
	}
	// ---- QRZ Logbook state ----
	function setQrz($id, $status, $logid=null, $error=null) {
		$st = $this->db->prepare('UPDATE qso SET qrz_status = :s, qrz_logid = COALESCE(:l, qrz_logid), qrz_error = :e, qrz_at = :t WHERE qso_id = :id');
		$st->bindValue(':s', $status);
		$st->bindValue(':l', $logid);
		$st->bindValue(':e', $error);
		$st->bindValue(':t', time(), SQLITE3_INTEGER);
		$st->bindValue(':id', (int)$id, SQLITE3_INTEGER);
		$st->execute();
	}
	// Contacts to send to QRZ Logbook, oldest first: never sent or changed since, or with $failedBefore, the ones
	// that failed before that time (a retry pass handles each failure once).
	function qrzPending($limit=50, $failedBefore=null) {
		$st = $this->db->prepare($failedBefore === null
			? "SELECT * FROM qso WHERE IFNULL(qrz_status, '') IN ('', 'changed') ORDER BY qso_date, time_on, qso_id LIMIT :l"
			: "SELECT * FROM qso WHERE qrz_status = 'fail' AND qrz_at < :b ORDER BY qso_date, time_on, qso_id LIMIT :l");
		$st->bindValue(':l', (int)$limit, SQLITE3_INTEGER);
		if($failedBefore !== null)
			$st->bindValue(':b', (int)$failedBefore, SQLITE3_INTEGER);
		$res = $st->execute();
		$rows = [];
		while($r = $res->fetchArray(SQLITE3_ASSOC))
			$rows[] = $r;
		return $rows;
	}
	function qrzCounts() {
		$res = $this->db->query("SELECT IFNULL(qrz_status, 'new') s, COUNT(*) n FROM qso GROUP BY s");
		$out = [];
		while($r = $res->fetchArray(SQLITE3_NUM))
			$out[$r[0]] = $r[1];
		return $out;
	}

	// ---- Stats ----
	function stats() {
		$q = function($sql) {
			$res = $this->db->query($sql);
			$out = [];
			while($r = $res->fetchArray(SQLITE3_NUM))
				$out[] = ['k' => $r[0], 'n' => $r[1]] + (isset($r[2]) ? ['last' => $r[2]] : []);
			return $out;
		};
		$t = $this->db->querySingle('SELECT COUNT(*), COUNT(DISTINCT call), MIN(qso_date), MAX(qso_date) FROM qso', true);
		return [
			'total' => $t['COUNT(*)'], 'calls' => $t['COUNT(DISTINCT call)'], 'first' => $t['MIN(qso_date)'], 'last' => $t['MAX(qso_date)'],
			'via' => $q("SELECT IFNULL(via, '-') k, COUNT(*) n FROM qso GROUP BY k ORDER BY n DESC"),
			'band' => $q("SELECT IFNULL(band, '-') k, COUNT(*) n FROM qso GROUP BY k ORDER BY n DESC"),
			'mode' => $q("SELECT IFNULL(mode, '-') k, COUNT(*) n FROM qso GROUP BY k ORDER BY n DESC"),
			'state' => $q("SELECT state k, COUNT(*) n FROM qso WHERE IFNULL(state, '') != '' GROUP BY k ORDER BY n DESC, k"),
			'country' => $q("SELECT country k, COUNT(*) n FROM qso WHERE IFNULL(country, '') != '' GROUP BY k ORDER BY n DESC, k"),
			'grid' => $q("SELECT substr(gridsquare, 1, 4) k, COUNT(*) n FROM qso WHERE IFNULL(gridsquare, '') != '' GROUP BY k ORDER BY n DESC, k"),
			'year' => $q("SELECT substr(qso_date, 1, 4) k, COUNT(*) n FROM qso GROUP BY k ORDER BY k DESC"),
			'net' => $q("SELECT net_id k, COUNT(*) n, MAX(qso_date) FROM qso WHERE IFNULL(net_id, '') != '' GROUP BY k ORDER BY n DESC"),
			'top' => $q("SELECT call k, COUNT(*) n FROM qso GROUP BY k HAVING n > 1 ORDER BY n DESC, k LIMIT 10"),
		];
	}

	// Contacts LoTW accepts: direct RF, with a band (or frequency) and a mode. Returns [rows, skipped count].
	function lotwRows() {
		$ok = [];
		$skip = 0;
		foreach($this->all() as $r)
			if(in_array((string)$r['via'], self::LOTW_VIA, true) && ($r['band'] || $r['freq']) && $r['mode'])
				$ok[] = $r;
			else
				$skip++;
		return [$ok, $skip];
	}
	// One contact as ADIF for upload or LoTW: only standard fields (no JimScan app fields)
	static function adifRecord($r) {
		$out = '';
		foreach(self::ADIF as $tag => $col) {
			if(str_starts_with($tag, 'APP_'))
				continue;
			$v = $r[$col] ?? '';
			if($col === 'freq' && $v !== '' && $v !== null)
				$v = rtrim(rtrim(number_format((float)$v, 6, '.', ''), '0'), '.');
			$out .= self::adifField($tag, $v);
		}
		return $out . '<EOR>';
	}

	function all() {
		$res = $this->db->query('SELECT * FROM qso ORDER BY qso_date, time_on, qso_id');
		$rows = [];
		while($r = $res->fetchArray(SQLITE3_ASSOC))
			$rows[] = $r;
		return $rows;
	}

	// ---- ADIF ----
	static function adifField($name, $val) {
		if($val === null || $val === '')
			return '';
		$val = (string)$val;
		return "<$name:" . strlen($val) . ">$val ";
	}
	function exportAdif($rows, $prog='JimScan', $ver='0.1') {
		$out = "Generated by $prog $ver\n" . self::adifField('ADIF_VER', '3.1.4') . self::adifField('PROGRAMID', $prog)
			. self::adifField('PROGRAMVERSION', $ver) . self::adifField('CREATED_TIMESTAMP', gmdate('Ymd His'))
			. "\n<EOH>\n\n";
		foreach($rows as $r) {
			$line = '';
			foreach(self::ADIF as $tag => $col) {
				$v = $r[$col] ?? '';
				if($col === 'freq' && $v !== '' && $v !== null)
					$v = rtrim(rtrim(number_format((float)$v, 6, '.', ''), '0'), '.');
				$line .= self::adifField($tag, $v);
			}
			$out .= $line . "<EOR>\n";
		}
		return $out;
	}
	// Returns list of associative arrays keyed by our column names.
	static function parseAdif($text) {
		$pos = stripos($text, '<EOH>');
		if($pos !== false)
			$text = substr($text, $pos + 5);
		elseif(isset($text[0]) && $text[0] !== '<')
			return []; // header text without <EOH> is not valid ADIF
		$recs = [];
		$cur = [];
		$len = strlen($text);
		$i = 0;
		while(($lt = strpos($text, '<', $i)) !== false) {
			$gt = strpos($text, '>', $lt);
			if($gt === false)
				break;
			$tag = substr($text, $lt + 1, $gt - $lt - 1);
			$p = explode(':', $tag);
			$name = strtoupper(trim($p[0]));
			if($name === 'EOR') {
				if($cur)
					$recs[] = $cur;
				$cur = [];
				$i = $gt + 1;
				continue;
			}
			$n = isset($p[1]) ? (int)$p[1] : 0;
			$val = $n > 0 ? substr($text, $gt + 1, $n) : '';
			$i = $gt + 1 + $n;
			if(isset(self::ADIF[$name]))
				$cur[self::ADIF[$name]] = $val;
			if($i >= $len)
				break;
		}
		return $recs;
	}

	// ---- CSV ----
	function exportCsv($rows) {
		$fh = fopen('php://temp', 'w+');
		fputcsv($fh, self::FIELDS, ',', '"', '');
		foreach($rows as $r) {
			$line = [];
			foreach(self::FIELDS as $f) {
				$v = (string)($r[$f] ?? '');
				// Neutralize spreadsheet formulas
				if($v !== '' && strpos('=+-@', $v[0]) !== false && !is_numeric($v))
					$v = "'" . $v;
				$line[] = $v;
			}
			fputcsv($fh, $line, ',', '"', '');
		}
		rewind($fh);
		return stream_get_contents($fh);
	}
	static function parseCsv($text) {
		$lines = preg_split('/\r\n|\n|\r/', trim($text));
		$hdr = array_map(fn($h) => strtolower(trim($h)), str_getcsv(array_shift($lines), ',', '"', ''));
		$recs = [];
		foreach($lines as $l) {
			if(trim($l) === '')
				continue;
			$v = str_getcsv($l, ',', '"', '');
			$r = [];
			foreach($hdr as $i => $h)
				if(in_array($h, self::FIELDS, true))
					$r[$h] = ltrim($v[$i] ?? '', "'");
			$recs[] = $r;
		}
		return $recs;
	}

	// Import parsed records: validate, skip exact duplicates. Returns counts and first errors.
	function import($recs, $defaults=[]) {
		$ok = $dup = $bad = 0;
		$errors = [];
		$this->db->exec('BEGIN');
		try {
			foreach($recs as $i => $in) {
				foreach($defaults as $k => $v)
					if(($in[$k] ?? '') === '')
						$in[$k] = $v;
				[$r, $err] = $this->normalize($in);
				if($err) {
					$bad++;
					if(count($errors) < 10)
						$errors[] = 'Record ' . ($i + 1) . ' (' . ($in['call'] ?? '?') . '): ' . implode('; ', $err);
					continue;
				}
				if($this->exactDupe($r)) {
					$dup++;
					continue;
				}
				$this->save($r);
				$ok++;
			}
			$this->db->exec('COMMIT');
		} catch(Exception $e) {
			$this->db->exec('ROLLBACK');
			throw $e;
		}
		return ['imported' => $ok, 'duplicates' => $dup, 'invalid' => $bad, 'errors' => $errors];
	}
}
