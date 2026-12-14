#!/usr/bin/env python3
"""JimScan status collector. Read-only: gathers Pi, radio-interface, Tailscale and AllStarLink status
and writes /run/jimscan/status.json for the web page (which then needs no extra privileges).

Run by jimscan-collect.timer every 30 s. Network checks (internet reachability, this node's public stats)
run at most every NET_INTERVAL seconds and are carried forward between runs.

  jimscan-collect.py            write the status file
  jimscan-collect.py --print    print JSON to stdout instead (for testing; some checks need root)
"""
import json, os, re, shutil, socket, subprocess, sys, time, urllib.request

OUT = "/run/jimscan/status.json"
NET_INTERVAL = 300
SERVICES = ["asterisk", "apache2", "allmon3", "tailscaled", "asl3-update-astdb.timer", "avahi-daemon"]
USB_DEVICES = {"0d8c:0012": "SHARI audio (CM108B)", "1a86:7523": "SHARI serial (CH340)"}
ASTDB = "/var/lib/asterisk/astdb.txt"
UA = "JimScan-collector/0.1"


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


def services():
    out = {}
    for svc in SERVICES:
        rc, st = run(["systemctl", "is-active", svc])
        out[svc] = st or "unknown"
    return out


def usb():
    found = {}
    base = "/sys/bus/usb/devices"
    for d in os.listdir(base) if os.path.isdir(base) else []:
        vid, pid = read(f"{base}/{d}/idVendor"), read(f"{base}/{d}/idProduct")
        if vid and f"{vid}:{pid}" in USB_DEVICES:
            found[f"{vid}:{pid}"] = True
    return [{"id": k, "name": v, "present": k in found} for k, v in USB_DEVICES.items()]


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
    status = {
        "generated": int(time.time()),
        "system": system(),
        "services": services(),
        "usb": usb(),
        "tailscale": tailscale(),
        "asterisk": asterisk(node),
    }
    status["network"] = network(node, prev.get("network"))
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
