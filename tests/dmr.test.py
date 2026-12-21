#!/usr/bin/env python3
"""DMR hotspot (tools/jimscan_dmr.py): parsing Pi-Star 4.2's dashboard fragments, BrandMeister's API, the
good / warn / bad verdict, BM's 60 s carry-forward, time zones and the talkgroup-name cache.
Fixtures (tests/fixtures/dmr) copy Pi-Star's real markup with made-up callsigns and IDs. No network.
Usage: python3 tests/dmr.test.py"""
import datetime, json, os, shutil, sys, tempfile, urllib.error
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(ROOT, "tools"))
import jimscan_dmr as D  # noqa: E402
import jimscan_settings as S  # noqa: E402

FX = os.path.join(ROOT, "tests", "fixtures", "dmr")
n = 0


def ok(cond, msg):
    global n
    if not cond:
        print("FAIL", msg)
        sys.exit(1)
    n += 1
    print("ok", msg)


def fx(name):
    with open(os.path.join(FX, name)) as f:
        return f.read()


class Fake:
    """fetch() stand-in: URL suffix -> fixture text, or an exception to raise. Records every URL asked for."""
    def __init__(self, **over):
        self.map = {"/repeaterinfo.php": fx("repeaterinfo.html"), "/lh.php": fx("lh.html"),
                    "/localtx.php": fx("localtx.html"), "/bm_links.php": fx("bm_links.html"),
                    "/device/310999901": fx("bm-device.json"), "/device/310999901/profile": fx("bm-profile.json"),
                    "/talkgroup": fx("talkgroups.json")}
        self.map.update({k.replace("_", "/").replace("SLASH", "_"): v for k, v in over.items()})
        self.urls = []

    def __call__(self, url, timeout):
        self.urls.append(url)
        for suffix in sorted(self.map, key=len, reverse=True):
            if url.endswith(suffix):
                v = self.map[suffix]
                if isinstance(v, Exception):
                    raise v
                return v
        raise urllib.error.HTTPError(url, 404, "Not Found", {}, None)


TZ = "America/New_York"
NOW = datetime.datetime(2026, 12, 18, 6, 0, 0, tzinfo=datetime.timezone.utc).timestamp()  # 01:00 EST
CFG = {"enabled": True, "pistar_host": "pi-star.local", "hotspot_id": "310999901"}
tmp = tempfile.mkdtemp()
CACHE = os.path.join(tmp, "dmr")
os.makedirs(CACHE)

# ---- All green ----
f = Fake()
d = D.collect(CFG, None, TZ, NOW, f, CACHE)
p, b = d["pistar"], d["bm"]
ok(p["reachable"] and p["dmr_enabled"] and p["dmr_net"] == "on", "Pi-Star reachable, DMR mode on, DMR network up")
ok(p["modes"]["DMR"] == "on" and p["modes"]["YSF"] == "off" and len(p["modes"]) == 10, "modes read from cell colours")
ok((p["tx_mhz"], p["rx_mhz"], p["cc"], p["fw"]) == (438.8, 438.8, 1, "HS_Hat:v1.5.2"), "radio info")
ok(p["slots"] == {"TS1": False, "TS2": True} and p["dmr_id"] == "3109999", "slots and DMR ID")
ok(p["trx"] == "Listening" and p["trx_state"] == "on", "modem listening")
ok(p["master"].startswith("BM 3103"), "master from Pi-Star")
ok(b["master"] == 3103 and b["status_text"] == "DMO" and b["callsign"] == "N0CALL", "BrandMeister device")
ok(b["auto_static"] == 3100 and [s["tg"] for s in b["static"]] == [3137], "auto-static 3100 and static 3137 from BM")
ok(b["dynamic"][0]["tg"] == 91 and b["dynamic"][0]["until"] == NOW + 15 * 60, "dynamic TG 91 with its timeout")
ok(b["location_default"], "Pi-Star's default location (Wales) flagged")
ok(d["level"] == "good" and d["problems"] == [], f"verdict good {d['problems']}")
ok(d["summary"] == "BM 3103 · TG 3100 (auto) · TG 91 (dynamic) · static 3137", d["summary"])
ok(d["tg_names"] == {"91": "World-wide", "3100": "USA Bridge", "3137": "North Carolina - 10 Minute Limit"},
   "names only for talkgroups in use")
ok(not any(u.endswith("/bm_links.php") for u in f.urls),
   "talkgroups come from BrandMeister, never Pi-Star's BM panel (which says None in the fixture)")

# Last heard
h = d["heard"]
ok(len(h) == D.HEARD_MAX, "last heard limited to 5")
ok(h[0]["call"] == "N0CALL" and h[0]["active"] and h[0]["active_text"] == "TX 9+ sec" and h[0]["dur"] is None,
   "transmission in progress (red cell spanning 3 columns)")
ok(h[1]["call"] == "N1CALL" and not h[1]["active"] and h[1]["dur"] == 51.8 and h[1]["loss"] == "0%" and h[1]["ber"] == "0.0%",
   "finished transmission")
ok(h[1]["tg"] == 3100 and h[1]["slot"] == 2 and h[1]["src"] == "Net", "TG, slot, source")
ok(h[3]["call"] == "N3CALL" and h[3]["tg"] is None and h[3]["target"] == "4000", "private call / non-TG target")
ok(h[0]["at"] == NOW - 16, f"time read in Eastern: 00:59:44 EST is 16 s before 06:00:00Z ({h[0]['at'] - NOW})")
late = D.collect(CFG, None, TZ, NOW + 600, Fake(), CACHE)
ok(not late["heard"][0]["active"] and late["heard"][0]["stuck"], "a TX row 10 min old is a stuck log line, not on air")
l = d["local"]
ok(len(l) == 1 and l[0]["call"] == "N9CALL" and l[0]["src"] == "RF" and l[0]["rssi"] == "S9+10dB (-63 dBm)"
   and l[0]["ber"] == "0.2%", "local RF row with BER and RSSI")
d0 = D.collect(CFG, None, TZ, NOW, Fake(**{"_localtx.php": fx("localtx-empty.html")}), CACHE)
ok(d0["local"] == [] and d0["level"] == "good", "empty local RF list is fine")

# ---- BrandMeister carry-forward ----
f2 = Fake()
d2 = D.collect(CFG, d, TZ, NOW + 30, f2, CACHE)
ok(not any("brandmeister" in u for u in f2.urls) and d2["bm"] is d["bm"], "30 s later: BM not asked again")
f3 = Fake()
D.collect(CFG, d, TZ, NOW + D.BM_INTERVAL, f3, CACHE)
ok(sum("brandmeister" in u for u in f3.urls) == 2, "60 s later: BM device and profile asked again")
f4 = Fake(**{"_device_310999901": urllib.error.URLError("timed out"),
             "_device_310999901_profile": urllib.error.URLError("timed out")})
d4 = D.collect(CFG, d, TZ, NOW + 61, f4, CACHE)
ok(d4["bm"]["auto_static"] == 3100 and d4["bm"]["error"] and d4["level"] == "warn",
   f"BM down: last good talkgroups kept, marked with the error ({d4['problems']})")
d5 = D.collect(CFG, d4, TZ, NOW + 61 + 5 * D.BM_INTERVAL, f4, CACHE)
ok(any("out of date" in x or "BrandMeister API" in x for x in d5["problems"]), "BM down for minutes: still warned")
dother = D.collect({**CFG, "hotspot_id": "310999902"}, d, TZ, NOW + 5, Fake(), CACHE)
ok(dother["bm"].get("error") == "BrandMeister doesn't know this hotspot ID" and dother["level"] == "warn",
   "changed hotspot ID: not carried forward; unknown ID warned")

# ---- Problems ----
dn = D.collect(CFG, None, TZ, NOW, Fake(**{"_repeaterinfo.php": urllib.error.URLError(OSError("No route to host"))}), CACHE)
ok(dn["level"] == "bad" and not dn["pistar"]["reachable"] and dn["heard"] == [], "Pi-Star unreachable: bad")
ok(dn["problems"][0] == "Pi-Star unreachable (no route to host)", dn["problems"][0])
ok(dn["bm"]["auto_static"] == 3100, "Pi-Star unreachable: BrandMeister still checked")
dd = D.collect(CFG, None, TZ, NOW, Fake(**{"_repeaterinfo.php": fx("repeaterinfo-netdown.html")}), CACHE)
ok(dd["pistar"]["dmr_net"] == "alert" and dd["level"] == "bad" and "DMR network is down" in dd["problems"][0],
   "DMR Net red: bad")
stale = json.loads(fx("bm-device.json"))
stale["last_seen"] = "2026-12-18 05:40:00"
ds = D.collect(CFG, None, TZ, NOW, Fake(**{"_device_310999901": json.dumps(stale)}), CACHE)
ok(ds["level"] == "bad" and "hasn't heard from the hotspot for 20 min" in " ".join(ds["problems"]), "BM silent 20 min: bad")
stale["last_seen"] = "2026-12-18 05:50:00"
ok(D.collect(CFG, None, TZ, NOW, Fake(**{"_device_310999901": json.dumps(stale)}), CACHE)["level"] == "good",
   "BM silent 10 min: still fine")
dx = D.collect(CFG, None, TZ, NOW, Fake(**{"_repeaterinfo.php": fx("not-pistar.html")}), CACHE)
ok(dx["level"] == "warn" and "didn't look like Pi-Star" in dx["problems"][0], "a web server that isn't Pi-Star: warned")
dl = D.collect(CFG, None, TZ, NOW, Fake(**{"_lh.php": urllib.error.URLError("timed out")}), CACHE)
ok(dl["level"] == "warn" and dl["heard"] == [] and dl["local"], "last-heard list failed: warn, the rest still shown")
dnoid = D.collect({**CFG, "hotspot_id": ""}, None, TZ, NOW, Fake(), CACHE)
ok(dnoid["bm"] == {} and dnoid["level"] == "warn" and "No hotspot ID" in dnoid["problems"][0], "no hotspot ID: warn, BM skipped")
off = Fake(**{"_repeaterinfo.php": fx("repeaterinfo.html").replace(
    '<td style="background:#0b0; color:#030; width:50%;">DMR</td>', '<td style="background:#606060; color:#b0b0b0;">DMR</td>')})
ok("DMR mode is off" in D.collect(CFG, None, TZ, NOW, off, CACHE)["problems"][0], "DMR mode off: bad")

# ---- Time zones ----
du = D.collect(CFG, None, TZ, NOW, Fake(**{"_lh.php": fx("lh-utc.html")}), CACHE)
ok(du["heard"][1]["at"] == datetime.datetime(2026, 12, 18, 0, 59, 36, tzinfo=datetime.timezone.utc).timestamp(),
   "Pi-Star set to UTC: times read as UTC")
ok(du["level"] == "good", "UTC Pi-Star is not a mismatch")
dc = D.collect(CFG, None, TZ, NOW, Fake(**{"_lh.php": fx("lh-cet.html")}), CACHE)
ok(dc["level"] == "warn" and "CET" in dc["pistar"]["tz_note"], "Pi-Star in another zone: warned")
ny = datetime.datetime(2027, 1, 1, 5, 1, tzinfo=datetime.timezone.utc).timestamp()  # 00:01 EST on Jan 1
ok(D.local_epoch("23:59:00 Dec 31st", TZ, ny) == ny - 120, "New Year: Dec 31st belongs to last year")
summer = datetime.datetime(2026, 7, 4, 16, 0, tzinfo=datetime.timezone.utc).timestamp()
ok(D.local_epoch("12:00:00 Jul 4th", TZ, summer) == summer, "daylight saving: 12:00 EDT = 16:00Z")
ok(D.pistar_zone("EDT", TZ, summer) == (TZ, None), "EDT matches New York in July")
ok(D.local_epoch("garbage", TZ, NOW) is None and D.local_epoch("10:00:00 Foo 3rd", TZ, NOW) is None, "unparseable time: None")

# ---- Talkgroup names cache ----
tc = os.path.join(tmp, "tg")
os.makedirs(tc)
ft = Fake()
ok(D.tg_names(NOW, ft, tc)["3100"] == "USA Bridge" and len(ft.urls) == 1, "names fetched once")
ft2 = Fake()
ok(D.tg_names(NOW + 3600, ft2, tc)["3137"].startswith("North Carolina") and ft2.urls == [], "within a day: from cache")
ft3 = Fake(**{"_talkgroup": urllib.error.URLError("timed out")})
ok(D.tg_names(NOW + 2 * 86400, ft3, tc)["91"] == "World-wide", "refresh failed: old names kept")
ft4 = Fake()
D.tg_names(NOW + 2 * 86400 + 60, ft4, tc)
ok(ft4.urls == [], "after a failed refresh, no retry for an hour")
ok(D.tg_names(NOW, Fake(), os.path.join(tmp, "missing")) == {}, "no cache dir: no fetch, no crash")

# ---- Parser robustness ----
ok(D.rows("") == [] and D.parse_repeaterinfo("")["parsed"] is False, "empty input")
ok(D.parse_activity("<table><tr><td>x", TZ, NOW, 5)["rows"] == [], "truncated HTML")
ok(D.colour("background:#0b0") == "on" and D.colour("background: #ffffff;") == "plain" and D.colour("background:#606060") == "off"
   and D.colour("background:#f33") == "alert" and D.colour("background:#b00") == "alert" and D.colour(None) == "plain", "cell colours")

# ---- Settings: where the collector may look ----
for host, want in [("pi-star", "pi-star"), ("Pi-Star.local.", "pi-star.local"), ("pi-star.tailabc123.ts.net", "pi-star.tailabc123.ts.net"),
                   ("100.101.102.103", "100.101.102.103"), ("192.168.1.50", "192.168.1.50"), ("10.0.0.9", "10.0.0.9"),
                   ("8.8.8.8", ""), ("example.com", ""), ("pi-star.example.com", ""), ("169.254.1.1", ""), ("127.0.0.1", ""),
                   ("100.128.0.1", ""), ("pi star", ""), ("pi-star/../x", ""), ("1.2.3", ""), ("", ""), (None, ""), ("-bad.local", ""),
                   ("pi-star.local\nHost: x", ""), ("fd7a:115c:a1e0::1", "")]:
    ok(S.dmr_host(host) == want, f"host {host!r} -> {want!r}")
ok(S.clean_dmr({"enabled": True, "pistar_host": "8.8.8.8", "hotspot_id": "310999901"}) ==
   {"enabled": False, "pistar_host": "", "hotspot_id": "310999901"}, "public host refused, so DMR stays off")
ok(S.clean_dmr({"enabled": True, "pistar_host": "pi-star", "hotspot_id": "12ab"})["hotspot_id"] == "", "bad hotspot ID dropped")
ok(S.clean_dmr({"enabled": "yes", "pistar_host": "pi-star"})["enabled"] is False, "enabled must be true, not truthy")

shutil.rmtree(tmp)
print(f"{n} tests passed")
