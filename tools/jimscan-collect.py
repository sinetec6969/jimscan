#!/usr/bin/env python3
"""JimScan status collector. Read-only: gathers Pi, radio-interface, Tailscale and AllStarLink status
and writes /run/jimscan/status.json for the web page (which then needs no extra privileges).

Run by jimscan-collect.timer every 30 s. Network checks (internet reachability, this node's public stats)
run at most every NET_INTERVAL seconds and are carried forward between runs.

It also keeps the shared stats.allstarlink.org cache (/etc/jimscan/cache/asl) warm for the nodes in the
favorites lists and nets.json, so the Scan, Nets and Status pages open with their stats already filled in.
That is gentle: at most WARM_PER_RUN requests a run (6 a minute), only for entries older than WARM_MAX_AGE,
and none while a JimScan page is itself fetching stats (ASL allows about 30 requests a minute per address).

  jimscan-collect.py            write the status file
  jimscan-collect.py --print    print JSON to stdout instead (for testing; some checks need root; sends no alerts)

It also keeps a 30-day history (tools/jimscan_history.py, /etc/jimscan/history/history.db), including how
active each net's hub was during the net.

If alerts are turned on (Station page), it also sends push notifications through ntfy (tools/jimscan_alerts.py).

If a DMR hotspot is set up (Station page), it also reads the Pi-Star's status and its BrandMeister talkgroups
(tools/jimscan_dmr.py). That is read-only too.
"""
import glob, json, os, re, shutil, socket, subprocess, sys, time, urllib.error, urllib.request

sys.path.insert(0, os.path.dirname(os.path.realpath(__file__)))
import jimscan_settings  # noqa: E402  (installed next to this script)
import jimscan_alerts  # noqa: E402
import jimscan_dmr  # noqa: E402
import jimscan_history  # noqa: E402
import jimscan_nets  # noqa: E402

OUT = "/run/jimscan/status.json"
NET_INTERVAL = 300
SETTINGS = "/etc/jimscan/settings.json"  # Station page; defaults in data/settings-default.json
ASTDB = "/var/lib/asterisk/astdb.txt"
UA = "JimScan-collector/0.4"
WEB_DIR = "/var/www/html/jimscan"
DEFAULTS = WEB_DIR + "/data/settings-default.json"
ASL_CACHE = "/etc/jimscan/cache/asl"
WARM_PER_RUN = 3
WARM_MAX_AGE = 600
NET_MAX_AGE = 240  # hubs of nets on the air now are refreshed sooner, for the net activity history


def run(cmd, timeout=5):
    try:
        r = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
        return r.returncode, r.stdout.strip()
    except Exception as e:
        return -1, str(e)


def read(path, default=""):
    try:
        with open(path) as f:
            return f.read().strip()
    except OSError:
        return default


def system():
    s = {}
    t = read("/sys/class/thermal/thermal_zone0/temp")
    s["cpu_temp_c"] = round(int(t) / 1000, 1) if t.isdigit() else None
    s["load"] = [round(x, 2) for x in os.getloadavg()]
    s["cpus"] = os.cpu_count()
    mi = {}
    for line in read("/proc/meminfo").splitlines():
        k, v = line.split(":", 1)
        mi[k] = int(v.split()[0]) * 1024
    s["mem_total"], s["mem_avail"] = mi.get("MemTotal"), mi.get("MemAvailable")
    du = shutil.disk_usage("/")
    s["disk_total"], s["disk_free"] = du.total, du.free
    s["uptime_s"] = int(float(read("/proc/uptime", "0").split()[0]))
    s["hostname"] = socket.gethostname()
    s["kernel"] = os.uname().release
    # Raspberry Pi firmware throttling flags. Bits 0-3 = now, 16-19 = since boot.
    rc, out = run(["vcgencmd", "get_throttled"])
    m = re.search(r"0x[0-9a-fA-F]+", out) if rc == 0 else None
    if m:
        v = int(m.group(0), 16)
        names = ["undervoltage", "freq_capped", "throttled", "soft_temp_limit"]
        s["throttled_raw"] = m.group(0)
        s["throttle_now"] = [n for i, n in enumerate(names) if v & (1 << i)]
        s["throttle_since_boot"] = [n for i, n in enumerate(names) if v & (1 << (16 + i))]
    return s


def services(cfg):
    out = {}
    for svc in cfg["services"]:
        rc, st = run(["systemctl", "is-active", svc])
        out[svc] = st or "unknown"
    return out


def usb(cfg):
    want = {d["id"]: d["name"] for d in cfg["usb_devices"]}
    found = {}
    base = "/sys/bus/usb/devices"
    for d in os.listdir(base) if os.path.isdir(base) else []:
        vid, pid = read(f"{base}/{d}/idVendor"), read(f"{base}/{d}/idProduct")
        if vid and f"{vid}:{pid}" in want:
            found[f"{vid}:{pid}"] = True
    return [{"id": k, "name": v, "present": k in found} for k, v in want.items()]


def tailscale():
    rc, out = run(["tailscale", "status", "--json"])
    if rc != 0:
        return {"ok": False, "error": out[:200]}
    try:
        d = json.loads(out)
    except ValueError:
        return {"ok": False, "error": "bad JSON from tailscale"}
    peers = d.get("Peer") or {}
    return {
        "ok": d.get("BackendState") == "Running",
        "state": d.get("BackendState"),
        "dns_name": (d.get("Self") or {}).get("DNSName", "").rstrip("."),
        "ips": (d.get("Self") or {}).get("TailscaleIPs", []),
        "peers_total": len(peers),
        "peers_online": sum(1 for p in peers.values() if p.get("Online")),
    }


def node_number():
    for line in read("/etc/asterisk/rpt.conf").splitlines():
        m = re.match(r"^\[(\d{4,7})\]\(node-main\)", line)
        if m:
            return m.group(1)
    return None


def asterisk(node):
    a = {"node": node}
    # ASL3 can register over HTTP (app_rpt) or legacy IAX2. Try both; keep the raw lines for the page.
    raw, errors = [], []
    for cmd in ("rpt show registrations", "iax2 show registry"):
        rc, out = run(["asterisk", "-rx", cmd])
        if rc != 0:
            errors.append(f"{cmd}: {out[:120] or 'exit %d' % rc}")
            continue
        lines = [l for l in out.splitlines() if l.strip() and not re.match(r"^\s*(Host|-+)\b", l)]
        raw += [f"[{cmd}] {l.strip()}"[:160] for l in lines[:6]]
    a["registration_raw"] = raw
    if errors and not raw:
        a["registry_error"] = "; ".join(errors)[:300]
    else:
        txt = " ".join(raw)
        a["registered"] = bool(re.search(r"\bRegistered\b", txt)) and not re.search(r"\b(Rejected|Unregistered|Timeout|Auth\.? Sent)\b", txt)
    rc, out = run(["asterisk", "-rx", "core show uptime seconds"])
    m = re.search(r"System uptime:\s*(\d+)", out) if rc == 0 else None
    a["asterisk_uptime_s"] = int(m.group(1)) if m else None
    try:
        st = os.stat(ASTDB)
        a["astdb_age_s"] = int(time.time() - st.st_mtime)
        a["astdb_nodes"] = sum(1 for _ in open(ASTDB, errors="replace"))
    except OSError:
        a["astdb_age_s"] = None
    return a


def network(node, prev):
    """Internet and AllStarLink reachability + this node's public stats, at most every NET_INTERVAL s."""
    if prev and time.time() - prev.get("checked", 0) < NET_INTERVAL:
        return prev
    n = {"checked": int(time.time())}
    try:
        socket.getaddrinfo("register.allstarlink.org", 443)
        n["dns"] = True
    except OSError:
        n["dns"] = False
    t0 = time.time()
    try:
        req = urllib.request.Request(f"https://stats.allstarlink.org/api/stats/{node or 2000}", headers={"User-Agent": UA})
        with urllib.request.urlopen(req, timeout=10) as r:
            d = json.load(r)
        n["stats_api"] = True
        n["stats_ms"] = int((time.time() - t0) * 1000)
        s = d.get("stats") or {}
        data = s.get("data") or {}
        if node:
            up, tx = float(data.get("apprptuptime") or 0), float(data.get("totaltxtime") or 0)
            n["my_node"] = {
                "updated_at": s.get("updated_at"),
                "linked": len(data.get("linkedNodes") or []),
                "keyed": bool(data.get("keyed")),
                "tx_pct": round(100 * tx / up, 1) if up else None,
                "registered_ip": (d.get("node") or {}).get("ipaddr") is not None,
                "status": (d.get("node") or {}).get("Status"),
            }
    except Exception as e:
        n["stats_api"] = False
        n["stats_error"] = str(e)[:200]
    return n


def warm_nodes():
    """Unique public node numbers from the favorites lists (not the upstream sample) and nets.json."""
    nodes = []
    for f in sorted(glob.glob(WEB_DIR + "/favorites*.ini")):
        if f.endswith("favorites-Sample.ini"):
            continue
        for line in read(f).splitlines():
            if line.lstrip().startswith("cmd"):
                m = re.search(r"[0-9]{4,8}", line)  # same rule as api/favhealth.php
                if m:
                    nodes.append(m.group(0))
    try:
        with open(WEB_DIR + "/data/nets.json") as fh:
            nets = json.load(fh)
        for net in (nets.get("nets") if isinstance(nets, dict) else nets) or []:
            nodes += [str(x) for x in net.get("nodes", [])]
    except (OSError, ValueError, AttributeError):
        pass
    seen, out = set(), []
    for n in nodes:
        if n.isdigit() and 2000 <= int(n) < 2000000 and n not in seen:
            seen.add(n)
            out.append(n)
    return out


def warm_cache(priority=()):
    if not os.path.isdir(ASL_CACHE):
        return {"error": f"{ASL_CACHE} missing"}
    now = time.time()
    cache = {}
    for f in glob.glob(ASL_CACHE + "/*.json"):
        try:
            with open(f) as fh:
                c = json.load(fh)
            cache[os.path.basename(f)[:-5]] = c
        except (OSError, ValueError):
            pass
    nodes = warm_nodes()
    res = {"nodes": len(nodes), "fresh": sum(1 for n in nodes if n in cache and now - cache[n].get("fetched", 0) <= WARM_MAX_AGE),
           "refreshed": 0}
    # A page fetched something in the last 20 s: it is using the request budget, so stay out of its way
    if any(c.get("by") != "warm" and now - c.get("fetched", 0) < 20 for c in cache.values()):
        res["skipped"] = "page active"
        return res
    age = lambda n: now - cache.get(n, {}).get("fetched", 0)  # noqa: E731
    first = [n for n in priority if age(n) > NET_MAX_AGE]
    stale = first + sorted((n for n in nodes if n not in first and age(n) > WARM_MAX_AGE),
                           key=lambda n: cache.get(n, {}).get("fetched", 0))
    stale = stale[:WARM_PER_RUN]
    for i, n in enumerate(stale):
        if i:
            time.sleep(1)
        try:
            req = urllib.request.Request(f"https://stats.allstarlink.org/api/stats/{n}", headers={"User-Agent": UA})
            with urllib.request.urlopen(req, timeout=6) as r:
                raw = r.read().decode("utf-8", "replace")
            if not isinstance(json.loads(raw), dict):
                continue
        except urllib.error.HTTPError as e:
            res["error"] = f"HTTP {e.code} for {n}"
            if e.code == 429:
                break
            continue
        except Exception as e:
            res["error"] = f"{n}: {str(e)[:100]}"
            continue
        path = f"{ASL_CACHE}/{n}.json"
        tmp = f"{path}.{os.getpid()}.tmp"
        with open(tmp, "w") as fh:
            json.dump({"fetched": int(time.time()), "by": "warm", "raw": raw}, fh)
        os.chmod(tmp, 0o664)
        os.replace(tmp, path)
        res["refreshed"] += 1
        res["fresh"] += 1
    return res


def main():
    to_stdout = "--print" in sys.argv
    prev = {}
    if not to_stdout:
        try:
            with open(OUT) as f:
                prev = json.load(f)
        except (OSError, ValueError):
            prev = {}
    node = node_number()
    cfg = jimscan_settings.load(SETTINGS, DEFAULTS)
    status = {
        "generated": int(time.time()),
        "system": system(),
        "services": services(cfg),
        "usb": usb(cfg),
        "lan_detected": jimscan_settings.detect_lan(),  # suggestions for the Station page
        "tailscale": tailscale(),
        "asterisk": asterisk(node),
    }
    status["network"] = network(node, prev.get("network"))
    if cfg["dmr"]["enabled"]:
        try:
            status["dmr"] = jimscan_dmr.collect(cfg["dmr"], prev.get("dmr"), cfg["display_tz"])
        except Exception as e:  # the hotspot must never stop the status file
            status["dmr"] = {"enabled": True, "level": "warn", "problems": [f"DMR check failed: {e}"[:200]],
                             "error": f"DMR check failed: {e}"[:200]}
    else:
        try:
            status["dmr_detected"] = jimscan_dmr.detect()  # suggestions for the Station page
        except Exception:
            status["dmr_detected"] = []
    nets = jimscan_nets.load(WEB_DIR + "/data/nets.json")
    if not to_stdout:
        status["stats_cache"] = warm_cache(jimscan_history.on_air_nodes(nets))
        try:
            status["history"] = jimscan_history.record(status, nets, ASL_CACHE)
        except Exception as e:  # history must never stop the status file
            status["history"] = {"error": f"history failed: {e}"[:200]}
        try:
            status["alerts"] = jimscan_alerts.run(status, cfg, WEB_DIR)
        except Exception as e:  # alerts must never stop the status file
            status["alerts"] = {"enabled": cfg["alerts"]["enabled"], "error": f"alerts failed: {e}"[:200]}
    js = json.dumps(status, indent=1)
    if to_stdout:
        print(js)
        return
    os.makedirs(os.path.dirname(OUT), exist_ok=True)
    tmp = OUT + ".tmp"
    with open(tmp, "w") as f:
        f.write(js)
    os.chmod(tmp, 0o644)
    os.replace(tmp, OUT)


if __name__ == "__main__":
    main()
