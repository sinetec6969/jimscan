#!/usr/bin/env python3
"""JimScan DMR hotspot status. Read-only: it changes nothing on the hotspot or on BrandMeister.

Two sources, because neither one has the whole picture:
  - the Pi-Star's own dashboard fragments (no login needed), every collector run (30 s), over the LAN or tailnet:
      /mmdvmhost/repeaterinfo.php  modes, network state, radio (Trx, frequencies, firmware), DMR ID, CC, slots, master
      /mmdvmhost/lh.php            gateway activity (network traffic heard)
      /mmdvmhost/localtx.php       local RF activity
  - BrandMeister's public API v2, at most every BM_INTERVAL s: the hotspot's status, last master, when BM last heard
    from it, and its talkgroups (static, dynamic, timed, auto-static). Pi-Star 4.2's own BrandMeister panel reads
    these from an API BM has retired, so it can show "None" when there are talkgroups: BM is the source of truth.
  - talkgroup names from BrandMeister, cached for a day in CACHE_DIR.

collect() returns the "dmr" section of /run/jimscan/status.json. Nothing here may raise: every failure becomes
an "error" field and a problem in the verdict.
"""
import datetime, html.parser, json, os, re, time, urllib.error, urllib.request

try:
    from zoneinfo import ZoneInfo
except ImportError:  # Python < 3.9
    ZoneInfo = None

BM_API = "https://api.brandmeister.network/v2"
BM_INTERVAL = 60
TG_NAMES_MAX_AGE = 86400
CACHE_DIR = "/etc/jimscan/cache/dmr"
PISTAR_TIMEOUT = 4
BM_TIMEOUT = 8
BM_STALE_S = 15 * 60  # BM hears from a connected hotspot about once a minute
HEARD_MAX = 5
LOCAL_MAX = 3
STUCK_TX_S = 300  # a "TX" row older than this is a transmission whose end never got logged (e.g. MMDVMHost died)
UA = "JimScan-collector/0.7"
MONTHS = {m: i + 1 for i, m in enumerate(("Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"))}
# Pi-Star's default location; BM shows a hotspot there until its location is set in Pi-Star's configuration
DEFAULT_LATLNG = (50.0, -3.0)


def fetch_url(url, timeout):
    req = urllib.request.Request(url, headers={"User-Agent": UA, "Accept": "application/json, text/html"})
    with urllib.request.urlopen(req, timeout=timeout) as r:
        return r.read(2_000_000).decode("utf-8", "replace")


# ---- Pi-Star dashboard fragments ----

def colour(style):
    """Pi-Star shows state as a cell's background colour: on (green), off (grey), alert (red/other), or plain."""
    m = re.search(r"background(?:-color)?\s*:\s*(#[0-9a-fA-F]{3,6})", style or "")
    if not m:
        return "plain"
    c = m.group(1).lower()
    if len(c) == 4:
        c = "#" + "".join(ch * 2 for ch in c[1:])
    if c in ("#ffffff", "#fff"):
        return "plain"
    if c == "#606060":
        return "off"
    r, g, b = int(c[1:3], 16), int(c[3:5], 16), int(c[5:7], 16)
    return "on" if g > 120 and r < 100 and b < 100 else "alert"


class _Rows(html.parser.HTMLParser):
    """Flattens every <tr> into a list of cells {tag, text, state, colspan}. Tooltip text (a <span> inside a
    header cell) is skipped, so "Time (EST)" doesn't pick up "Time in EST time zone"."""

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.rows, self.row, self.cell, self.span = [], None, None, 0

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "tr":
            self._end_row()
            self.row = []
        elif tag in ("td", "th"):
            self._end_cell()
            if self.row is None:
                self.row = []
            try:
                span = int(str(a.get("colspan") or "1").strip())
            except ValueError:
                span = 1
            self.cell = {"tag": tag, "text": "", "state": colour(a.get("style")), "colspan": span}
        elif tag == "span" and self.cell is not None:
            self.span += 1
        elif tag == "br" and self.cell is not None:
            self.cell["text"] += " "

    def handle_endtag(self, tag):
        if tag in ("td", "th"):
            self._end_cell()
        elif tag == "tr":
            self._end_row()
        elif tag == "table":
            self._end_row()
        elif tag == "span" and self.span:
            self.span -= 1

    def handle_data(self, data):
        if self.cell is not None and not (self.span and self.cell["tag"] == "th"):
            self.cell["text"] += data

    def _end_cell(self):
        if self.cell is not None:
            self.cell["text"] = re.sub(r"\s+", " ", self.cell["text"].replace("\xa0", " ")).strip()
            self.row.append(self.cell)
            self.cell, self.span = None, 0

    def _end_row(self):
        self._end_cell()
        if self.row:
            self.rows.append(self.row)
        self.row = None

    def close(self):
        super().close()
        self._end_row()


def rows(text):
    p = _Rows()
    p.feed(text or "")
    p.close()
    return p.rows


def mhz(text):
    m = re.search(r"([0-9]{2,4}\.[0-9]+)\s*MHz", text or "")
    return round(float(m.group(1)), 6) if m else None


def parse_repeaterinfo(text):
    """Pi-Star's repeaterinfo.php: section-title rows (one <th colspan=2>) followed by name/value rows."""
    out = {"modes": {}, "networks": {}}
    section = ""
    for r in rows(text):
        if len(r) == 1 and r[0]["tag"] == "th":
            section = r[0]["text"].lower()
            continue
        if section.startswith("modes"):
            for c in r:
                if c["text"]:
                    out["modes"][c["text"]] = c["state"]
        elif section.startswith("network"):
            for c in r:
                if c["text"]:
                    out["networks"][c["text"]] = c["state"]
        elif section == "dmr master":
            if r and r[0]["text"]:
                out.setdefault("masters", []).append(r[0]["text"])
        elif len(r) >= 2 and r[0]["tag"] == "th":
            k, v = r[0]["text"].lower(), r[1]
            if k == "trx":
                out["trx"], out["trx_state"] = v["text"], v["state"]
            elif k == "tx":
                out["tx_mhz"] = mhz(v["text"])
            elif k == "rx":
                out["rx_mhz"] = mhz(v["text"])
            elif k == "fw":
                out["fw"] = v["text"]
            elif k == "tcxo":
                out["tcxo"] = v["text"]
            elif k == "dmr id":
                out["dmr_id"] = v["text"]
            elif k == "dmr cc":
                out["cc"] = int(v["text"]) if v["text"].isdigit() else None
            elif re.match(r"^ts[12]$", k):
                out.setdefault("slots", {})[k.upper()] = v["text"].lower() == "enabled"
    if "masters" in out:
        out["master"] = out["masters"][0]
    out["parsed"] = bool(out["modes"] or out["networks"] or out.get("trx"))
    return out


HEAD = (("time", "time"), ("mode", "mode"), ("callsign", "call"), ("target", "target"), ("src", "src"),
        ("dur", "dur"), ("loss", "loss"), ("ber", "ber"), ("rssi", "rssi"))


def parse_activity(text, tz, now, limit):
    """lh.php / localtx.php: a header row, then one row per transmission, newest first. The row of a
    transmission still in progress has one red cell spanning Dur/Loss/BER ("TX 9+ sec")."""
    rs = rows(text)
    if not rs:
        return {"rows": [], "tz_abbr": None}
    cols, abbr = [], None
    for c in rs[0]:
        key = next((k for p, k in HEAD if c["text"].lower().startswith(p)), None)
        for _ in range(c["colspan"]):
            cols.append(key)
        m = re.search(r"\(([A-Za-z+0-9:-]{2,8})\)", c["text"]) if key == "time" else None
        if m:
            abbr = m.group(1)
    out = []
    for r in rs[1:]:
        if not any(c["tag"] == "td" for c in r):
            continue
        d, i = {}, 0
        for c in r:
            key = cols[i] if i < len(cols) else None
            if c["colspan"] > 1 and c["state"] == "alert" and key in ("dur", "ber", "loss"):
                d["active"] = True
                d["active_text"] = c["text"]
            elif key:
                d[key] = c["text"]
            i += c["colspan"]
        call = (d.get("call") or "").split(" ")[0]
        tgt = d.get("target") or ""
        m_tg = re.match(r"^TG\s*([0-9]{1,8})$", tgt)
        m_ts = re.search(r"TS\s*([12])", d.get("mode") or "")
        row = {
            "time_raw": d.get("time", ""),
            "at": local_epoch(d.get("time", ""), tz, now),
            "mode": d.get("mode", ""),
            "slot": int(m_ts.group(1)) if m_ts else None,
            "call": call,
            "target": tgt,
            "tg": int(m_tg.group(1)) if m_tg else None,
            "src": d.get("src", ""),
            "dur": num(d.get("dur")),
            "loss": d.get("loss"),
            "ber": d.get("ber"),
            "rssi": d.get("rssi"),
            "active": bool(d.get("active")),
        }
        if row["active"]:
            row["active_text"] = d.get("active_text", "")
            if row["at"] is not None and now - row["at"] > STUCK_TX_S:
                row["active"] = False
                row["stuck"] = True
        if not row["call"] and not row["target"]:
            continue
        out.append(row)
        if len(out) >= limit:
            break
    return {"rows": out, "tz_abbr": abbr}


def num(s):
    try:
        return float(s)
    except (TypeError, ValueError):
        return None


def local_epoch(raw, tz, now):
    """Pi-Star prints times like "00:59:44 Dec 18th" in its own time zone, with no year. We read them in `tz`,
    the zone the caller decided Pi-Star is in (see pistar_zone()). A date that would be more than a day in the
    future belongs to last year (around New Year)."""
    m = re.match(r"^(\d{1,2}):(\d{2}):(\d{2})\s+([A-Z][a-z]{2})\s+(\d{1,2})", raw or "")
    if not m or ZoneInfo is None or m.group(4) not in MONTHS:
        return None
    try:
        z = ZoneInfo(tz)
        year = datetime.datetime.fromtimestamp(now, z).year
        for y in (year, year - 1):
            t = datetime.datetime(y, MONTHS[m.group(4)], int(m.group(5)), int(m.group(1)), int(m.group(2)),
                                  int(m.group(3)), tzinfo=z).timestamp()
            if t <= now + 86400:
                return int(t)
    except (ValueError, KeyError, OSError):
        return None
    return None


def pistar_zone(abbr, display_tz, now):
    """Which zone to read Pi-Star's times in. Assumption: Pi-Star is set to the same zone as JimScan's display
    time zone (both are at the same station). Its header shows the abbreviation ("Time (EST)"): UTC/GMT is read as
    UTC; any other abbreviation that doesn't match the display zone right now is reported as a mismatch."""
    if not abbr:
        return display_tz, None
    if abbr.upper() in ("UTC", "GMT", "Z"):
        return "UTC", None
    try:
        mine = datetime.datetime.fromtimestamp(now, ZoneInfo(display_tz)).tzname() if ZoneInfo else None
    except (KeyError, ValueError, OSError):
        mine = None
    if mine and mine != abbr:
        return display_tz, f"Pi-Star shows times in {abbr}, JimScan is set to {display_tz} ({mine}); last-heard times may be off"
    return display_tz, None


def pistar(host, display_tz, now, fetch=fetch_url):
    """Read the three dashboard fragments. Returns (pistar, heard, local)."""
    base = f"http://{host}/mmdvmhost"
    p = {"host": host, "reachable": False}
    t0 = time.time()
    try:
        info = parse_repeaterinfo(fetch(base + "/repeaterinfo.php", PISTAR_TIMEOUT))
    except Exception as e:
        p["error"] = err_text(e)
        return p, [], []
    p["reachable"] = True
    p["ms"] = int((time.time() - t0) * 1000)
    p.update({k: v for k, v in info.items() if k != "masters"})
    if not info["parsed"]:
        p["error"] = "The Pi-Star answered, but its status page didn't look like Pi-Star's (is this the right address?)"
        return p, [], []
    dmr_net = info["networks"].get("DMR Net")
    p["dmr_enabled"] = info["modes"].get("DMR") not in (None, "off")
    p["dmr_net"] = dmr_net  # on / off / alert / None (not shown)
    heard, local, notes = [], [], []
    for name, limit, dest in (("lh", HEARD_MAX, heard), ("localtx", LOCAL_MAX, local)):
        try:
            raw = fetch(f"{base}/{name}.php", PISTAR_TIMEOUT)
            act = parse_activity(raw, display_tz, now, limit)
            zone, note = pistar_zone(act["tz_abbr"], display_tz, now)  # the header says which zone times are in
            if zone != display_tz:
                act = parse_activity(raw, zone, now, limit)
            if note and note not in notes:
                notes.append(note)
            dest += act["rows"]
        except Exception as e:
            p.setdefault("partial", []).append(f"{name}: {err_text(e)}")
    if notes:
        p["tz_note"] = notes[0]
    return p, heard, local


# ---- BrandMeister ----

def bm_time(s):
    """BM's "2026-12-18 05:59:46" is UTC."""
    try:
        return int(datetime.datetime.strptime(s, "%Y-%m-%d %H:%M:%S").replace(tzinfo=datetime.timezone.utc).timestamp())
    except (TypeError, ValueError):
        return None


def subs(lst):
    out = []
    for x in lst if isinstance(lst, list) else []:
        if not isinstance(x, dict):
            continue
        try:
            tg, slot = int(x.get("talkgroup")), int(x.get("slot") or 0)
        except (TypeError, ValueError):
            continue
        item = {"tg": tg, "slot": slot}
        if x.get("timeout"):
            item["until"] = bm_time(x.get("timeout")) or x.get("timeout")
        out.append(item)
    return sorted(out, key=lambda s: (s["slot"], s["tg"]))


def brandmeister(hid, now, fetch=fetch_url):
    b = {"checked": int(now), "hotspot_id": hid}
    try:
        dev = json.loads(fetch(f"{BM_API}/device/{hid}", BM_TIMEOUT))
    except urllib.error.HTTPError as e:
        b["error"] = "BrandMeister doesn't know this hotspot ID" if e.code == 404 else f"BrandMeister API: HTTP {e.code}"
        return b
    except Exception as e:
        b["error"] = "BrandMeister API: " + err_text(e)
        return b
    if not isinstance(dev, dict) or not dev.get("id"):
        b["error"] = "BrandMeister doesn't know this hotspot ID"
        return b
    try:
        lat, lng = float(dev.get("lat")), float(dev.get("lng"))
    except (TypeError, ValueError):
        lat = lng = None
    b.update({
        "callsign": str(dev.get("callsign") or ""),
        "status_text": str(dev.get("statusText") or ""),
        "master": dev.get("lastKnownMaster"),
        "last_seen": bm_time(dev.get("last_seen")),
        "hardware": str(dev.get("hardware") or ""),
        "firmware": str(dev.get("firmware") or ""),
        "location_default": (lat, lng) == DEFAULT_LATLNG,
    })
    try:
        prof = json.loads(fetch(f"{BM_API}/device/{hid}/profile", BM_TIMEOUT))
        if not isinstance(prof, dict):
            raise ValueError("unexpected answer")
    except Exception as e:
        b["profile_error"] = "BrandMeister talkgroups: " + err_text(e)
        return b
    auto = prof.get("autoStatic")
    try:
        b["auto_static"] = int(auto.get("talkgroup")) if isinstance(auto, dict) and auto.get("talkgroup") else None
    except (TypeError, ValueError):
        b["auto_static"] = None
    b["static"] = subs(prof.get("staticSubscriptions"))
    b["dynamic"] = subs(prof.get("dynamicSubscriptions"))
    b["timed"] = subs(prof.get("timedSubscriptions"))
    b["blocked"] = subs(prof.get("blockedGroups"))
    return b


def tg_names(now, fetch=fetch_url, cache_dir=CACHE_DIR):
    """{"3100": "USA Bridge", ...} from BM, fetched at most once a day. An old copy is used if a refresh fails."""
    path = os.path.join(cache_dir, "talkgroups.json")
    old = {}
    try:
        with open(path) as f:
            c = json.load(f)
        old = c.get("names") or {}
        if now - c.get("fetched", 0) < TG_NAMES_MAX_AGE and old:
            return old
    except (OSError, ValueError, AttributeError):
        pass
    if not os.path.isdir(cache_dir):
        return old
    try:
        d = json.loads(fetch(f"{BM_API}/talkgroup", 15))
        names = {str(k): str(v)[:60] for k, v in d.items() if str(k).isdigit()} if isinstance(d, dict) else {}
    except Exception:
        names = {}
    if not names:
        # Don't ask again for an hour
        names, fetched = old, now - TG_NAMES_MAX_AGE + 3600
    else:
        fetched = now
    tmp = f"{path}.{os.getpid()}.tmp"
    try:
        with open(tmp, "w") as f:
            json.dump({"fetched": int(fetched), "names": names}, f)
        os.chmod(tmp, 0o644)
        os.replace(tmp, path)
    except OSError:
        pass
    return names


# ---- Verdict ----

def verdict(d, now):
    """(level, problems): level is good / warn / bad, like the Status page cards."""
    bad, warn = [], []
    p, b = d.get("pistar") or {}, d.get("bm") or {}
    if not p.get("reachable"):
        bad.append(f"Pi-Star unreachable ({p.get('error') or 'no answer'})")
    elif p.get("error"):
        warn.append(p["error"])
    else:
        if not p.get("dmr_enabled"):
            bad.append("DMR mode is off on the Pi-Star")
        elif p.get("dmr_net") != "on":
            bad.append("DMR network is down on the Pi-Star (not connected to the master)")
        if p.get("partial"):
            warn.append("Couldn't read the activity lists: " + "; ".join(p["partial"]))
        if p.get("tz_note"):
            warn.append(p["tz_note"])
    if not d.get("hotspot_id"):
        warn.append("No hotspot ID set, so BrandMeister isn't checked (Station page)")
    elif b.get("error"):
        warn.append(b["error"])
    else:
        if b.get("profile_error"):
            warn.append(b["profile_error"])
        seen = b.get("last_seen")
        if seen is None:
            warn.append("BrandMeister hasn't reported when it last heard from the hotspot")
        elif now - seen > BM_STALE_S:
            bad.append(f"BrandMeister hasn't heard from the hotspot for {int((now - seen) // 60)} min")
        if now - b.get("checked", 0) > 5 * BM_INTERVAL:
            warn.append("BrandMeister status is out of date")
    level = "bad" if bad else "warn" if warn else "good"
    return level, bad + warn


def summary(d):
    """One line for alerts and logs, e.g. "BM 3103 · TG 3100 (auto) · static 3137"."""
    b = d.get("bm") or {}
    parts = []
    if b.get("master"):
        parts.append(f"BM {b['master']}")
    if b.get("auto_static"):
        parts.append(f"TG {b['auto_static']} (auto)")
    for s in b.get("dynamic") or []:
        parts.append(f"TG {s['tg']} (dynamic)")
    if b.get("static"):
        parts.append("static " + ", ".join(str(s["tg"]) for s in b["static"]))
    return " · ".join(parts)


def collect(cfg, prev, display_tz, now=None, fetch=fetch_url, cache_dir=CACHE_DIR):
    """The "dmr" section of status.json. cfg is the settings "dmr" block; prev is the last run's section."""
    now = now or time.time()
    host, hid = cfg.get("pistar_host") or "", cfg.get("hotspot_id") or ""
    d = {"enabled": True, "checked": int(now), "hotspot_id": hid}
    d["pistar"], d["heard"], d["local"] = pistar(host, display_tz or "UTC", now, fetch)
    pb = (prev or {}).get("bm") if isinstance(prev, dict) else None
    if not hid:
        d["bm"] = {}
    elif pb and pb.get("hotspot_id") == hid and now - pb.get("checked", 0) < BM_INTERVAL:
        d["bm"] = pb
    else:
        d["bm"] = brandmeister(hid, now, fetch)
        if d["bm"].get("error") and pb and pb.get("hotspot_id") == hid and not pb.get("error"):
            # Keep showing the last good talkgroups, marked with the error; verdict() sees the old "checked"
            d["bm"] = {**pb, "error": d["bm"]["error"]}
    names = tg_names(now, fetch, cache_dir) if hid or d["heard"] else {}
    want = set()
    b = d["bm"]
    for k in ("static", "dynamic", "timed", "blocked"):
        want |= {s["tg"] for s in b.get(k) or []}
    if b.get("auto_static"):
        want.add(b["auto_static"])
    want |= {h["tg"] for h in d["heard"] + d["local"] if h.get("tg")}
    d["tg_names"] = {str(t): names[str(t)] for t in sorted(want) if str(t) in names}
    d["level"], d["problems"] = verdict(d, now)
    d["summary"] = summary(d)
    return d


def err_text(e):
    if isinstance(e, urllib.error.HTTPError):
        return f"HTTP {e.code}"
    if isinstance(e, urllib.error.URLError):
        e = e.reason
    s = str(e) or e.__class__.__name__
    if "timed out" in s:
        return "timed out"
    if "Name or service not known" in s or "No address associated" in s or "Temporary failure in name resolution" in s:
        return "name not found"
    if "Connection refused" in s:
        return "connection refused"
    if "No route to host" in s:
        return "no route to host"
    return s[:120]


def detect():
    """Likely hotspots on the tailnet, for the Station page: [{"host", "ip", "online"}]. Best effort."""
    import subprocess
    out = []
    try:
        r = subprocess.run(["tailscale", "status", "--json"], capture_output=True, text=True, timeout=5)
        peers = (json.loads(r.stdout).get("Peer") or {}).values() if r.returncode == 0 else []
    except Exception:
        peers = []
    for p in peers:
        name = (p.get("DNSName") or "").rstrip(".").lower()
        host = (p.get("HostName") or "").lower()
        if re.search(r"pi-?star|wpsd|hotspot|mmdvm", name + " " + host):
            ips = [ip for ip in p.get("TailscaleIPs") or [] if ":" not in ip]
            out.append({"host": name or host, "ip": ips[0] if ips else "", "online": bool(p.get("Online"))})
    return out[:5]


if __name__ == "__main__":
    # Manual check: jimscan_dmr.py HOST [HOTSPOT_ID] [TZ]
    import sys
    if len(sys.argv) < 2:
        print(__doc__)
        sys.exit(2)
    print(json.dumps(collect({"pistar_host": sys.argv[1], "hotspot_id": sys.argv[2] if len(sys.argv) > 2 else ""},
                             None, sys.argv[3] if len(sys.argv) > 3 else "America/New_York",
                             cache_dir="/nonexistent"), indent=1))
