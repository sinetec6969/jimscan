#!/usr/bin/env python3
"""JimScan net schedule math in Python: the same rules as js/netsched.js and include/NetSched.php.
Used by the collector for "net starts soon" alerts. tests/netsched.parity.test.php checks all three agree.

  jimscan_nets.py NETS_JSON FROM TO     print occurrences (unix seconds) as JSON, for the parity test
"""
import calendar, datetime, json, sys
from zoneinfo import ZoneInfo

WD = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"]


def load(path):
    try:
        with open(path) as f:
            d = json.load(f)
    except (OSError, ValueError):
        return {}
    return {n["id"]: n for n in d.get("nets", []) if all(k in n for k in ("id", "time", "tz", "days"))}


def zoned_to_utc(y, m, d, h, mi, tz):
    """Wall-clock time in tz -> unix seconds, settling the offset like zonedToUtc() in netsched.js."""
    want = calendar.timegm((y, m, d, h, mi, 0))
    guess = want
    for _ in range(3):
        p = datetime.datetime.fromtimestamp(guess, tz)
        diff = calendar.timegm((p.year, p.month, p.day, p.hour, p.minute, 0)) - want
        if diff == 0:
            break
        guess -= diff
    return guess


def occurrences(net, frm, to):
    """Occurrences of one net overlapping [frm, to) as [(start, end), ...] in unix seconds."""
    try:
        tz = ZoneInfo(net["tz"])
    except Exception:
        return []
    hh, mm = (int(x) for x in net["time"].split(":"))
    dur = int(net.get("duration_min") or 60) * 60
    p = datetime.datetime.fromtimestamp(frm, tz)
    base = datetime.date(p.year, p.month, p.day)
    ndays = -(-(to - frm) // 86400) + 2
    out = []
    for k in range(-1, ndays + 1):
        day = base + datetime.timedelta(days=k)
        if WD[(day.weekday() + 1) % 7] not in net["days"]:
            continue
        if net.get("starts") and day.isoformat() < net["starts"]:
            continue
        start = zoned_to_utc(day.year, day.month, day.day, hh, mm, tz)
        end = start + dur
        if end > frm and start < to:
            out.append((start, end))
    return out


if __name__ == "__main__":
    nets = load(sys.argv[1])
    frm, to = int(sys.argv[2]), int(sys.argv[3])
    print(json.dumps({i: [list(o) for o in occurrences(n, frm, to)] for i, n in nets.items()}, sort_keys=True))
