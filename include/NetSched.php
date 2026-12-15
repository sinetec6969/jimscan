<?php
// JimScan net schedule math in PHP: the same rules as js/netsched.js (and tools/jimscan_nets.py).
// Nets are stored in the time zone they are published in; occurrences are real instants (unix seconds),
// so daylight saving in either zone is handled. tests/netsched.parity.test.php checks all three agree.

function jimNetsLoad() {
	global $wwwroot, $asdir;
	$d = json_decode((string)@file_get_contents("$wwwroot/$asdir/data/nets.json"), true);
	$out = [];
	foreach(($d['nets'] ?? []) as $n)
		if(isset($n['id'], $n['time'], $n['tz'], $n['days']))
			$out[$n['id']] = $n;
	return $out;
}

// Occurrences of one net overlapping [$from, $to) as [['start' => ts, 'end' => ts], ...].
function jimNetOccurrences($net, $from, $to) {
	static $WD = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
	try {
		$tz = new DateTimeZone($net['tz']);
	} catch(Exception $e) {
		return [];
	}
	[$hh, $mm] = array_map('intval', explode(':', $net['time']));
	$dur = (int)($net['duration_min'] ?? 60) * 60;
	$base = (new DateTimeImmutable("@$from"))->setTimezone($tz)->setTime(0, 0);
	$ndays = (int)ceil(($to - $from) / 86400) + 2;
	$out = [];
	for($k = -1; $k <= $ndays; $k++) {
		$day = $base->modify(($k >= 0 ? '+' : '') . "$k day");
		if(!in_array($WD[(int)$day->format('w')], $net['days'], true))
			continue;
		if(!empty($net['starts']) && $day->format('Y-m-d') < $net['starts'])
			continue;
		$start = jimZonedToUtc((int)$day->format('Y'), (int)$day->format('n'), (int)$day->format('j'), $hh, $mm, $tz);
		$end = $start + $dur;
		if($end > $from && $start < $to)
			$out[] = ['start' => $start, 'end' => $end];
	}
	return $out;
}

// Wall-clock time in $tz -> unix seconds, settling the offset the same way as zonedToUtc() in netsched.js.
function jimZonedToUtc($y, $m, $d, $h, $mi, DateTimeZone $tz) {
	$want = gmmktime($h, $mi, 0, $m, $d, $y);
	$guess = $want;
	for($i = 0; $i < 3; $i++) {
		$p = (new DateTimeImmutable("@$guess"))->setTimezone($tz);
		$diff = gmmktime((int)$p->format('G'), (int)$p->format('i'), 0, (int)$p->format('n'), (int)$p->format('j'),
			(int)$p->format('Y')) - $want;
		if($diff === 0)
			break;
		$guess -= $diff;
	}
	return $guess;
}
