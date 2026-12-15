<?php
// JimScan: upload contacts to QRZ Logbook (https://logbook.qrz.com/docs). Needs the logbook's API key
// (QRZ Logbook -> Settings -> API), stored in /etc/jimscan/secrets.ini as qrz_logbook_key and never sent
// to the browser. A QRZ Logbook API key needs a QRZ subscription that includes it.
//
// API: POST KEY=..&ACTION=INSERT&ADIF=<one record> (OPTION=REPLACE to update a contact sent before).
// Replies are form-encoded: RESULT=OK|FAIL|AUTH|REPLACE, LOGID, COUNT, REASON.

class QrzLogbook {
	const URL = 'https://logbook.qrz.com/api';
	const UA = 'JimScan/0.5 (AllScan fork; logbook upload)';
	private $key;
	public $transport; // fn($postFields) => [httpCode, body]; replaced in tests

	function __construct($key) {
		$this->key = $key;
		$this->transport = [$this, 'post'];
	}

	static function validKey($k) {
		return (bool)preg_match('/^[A-Za-z0-9-]{8,40}$/', $k);
	}

	private function post($fields) {
		$ch = curl_init(self::URL);
		curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields),
			CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_USERAGENT => self::UA]);
		$body = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$err = curl_error($ch);
		curl_close($ch);
		return $body === false ? [0, $err] : [$code, $body];
	}

	static function parse($body) {
		$out = [];
		parse_str(trim((string)$body), $out);
		return array_change_key_case($out, CASE_UPPER);
	}

	private function call($fields) {
		[$code, $body] = call_user_func($this->transport, ['KEY' => $this->key] + $fields);
		if($code === 0)
			return ['RESULT' => 'NET', 'REASON' => "Could not reach QRZ: $body"];
		if($code !== 200)
			return ['RESULT' => 'NET', 'REASON' => "QRZ answered HTTP $code"];
		$r = self::parse($body);
		return $r ?: ['RESULT' => 'FAIL', 'REASON' => 'Unexpected reply from QRZ'];
	}

	// Check the key: returns ['ok' => bool, 'callsign' =>, 'count' =>, 'error' =>]
	function status() {
		$r = $this->call(['ACTION' => 'STATUS']);
		if(($r['RESULT'] ?? '') !== 'OK')
			return ['ok' => false, 'error' => self::reason($r)];
		$d = $r['DATA'] ?? '';
		$info = [];
		if($d !== '')
			parse_str(str_replace('&amp;', '&', $d), $info);
		$info = array_change_key_case($info + $r, CASE_UPPER);
		return ['ok' => true, 'callsign' => $info['CALLSIGN'] ?? '', 'book' => $info['BOOK_NAME'] ?? '',
			'count' => isset($info['COUNT']) ? (int)$info['COUNT'] : null];
	}

	// Upload one contact. Returns [status, logid, error]: status 'ok' (on QRZ now), 'dupe' (QRZ already had it),
	// or 'fail' (with QRZ's reason). 'auth' and 'net' problems stop a batch: retrying other contacts won't help.
	function upload($row) {
		$f = ['ACTION' => 'INSERT', 'ADIF' => LogModel::adifRecord($row)];
		if(($row['qrz_status'] ?? '') === 'changed')
			$f['OPTION'] = 'REPLACE';
		$r = $this->call($f);
		$res = strtoupper($r['RESULT'] ?? '');
		if($res === 'OK' || $res === 'REPLACE')
			return ['ok', $r['LOGID'] ?? null, null];
		$why = self::reason($r);
		if($res === 'AUTH')
			return ['auth', null, $why];
		if($res === 'NET')
			return ['net', null, $why];
		if(stripos($why, 'duplicate') !== false)
			return ['dupe', null, null];
		return ['fail', null, $why];
	}

	static function reason($r) {
		$res = strtoupper($r['RESULT'] ?? '');
		$why = trim((string)($r['REASON'] ?? ''));
		if($res === 'AUTH')
			return 'QRZ refused the API key' . ($why ? ": $why" : '') . '. Check it in Logbook settings';
		return substr(preg_replace('/[\x00-\x1F]/', ' ', $why ?: "QRZ answered RESULT=$res"), 0, 200);
	}
}
