#!/usr/bin/env python3
"""JimScan station settings: shared by deploy.sh (as root) and jimscan-collect.py.

Settings live in /etc/jimscan/settings.json and are edited by an Admin on the Station page. Missing keys
come from data/settings-default.json. The file is written by the web server, so everything read here is
validated again before use. In particular, the Apache access rule only ever allows private LAN ranges.

  jimscan_settings.py ensure  SETTINGS DEFAULTS            create/complete settings.json (LAN, time zone)
  jimscan_settings.py apache  SETTINGS DEFAULTS TEMPLATE   print the Apache rule with the LAN ranges filled in
  jimscan_settings.py show    SETTINGS DEFAULTS            print the effective settings
"""
import ipaddress, json, os, re, subprocess, sys

LAN_MARKER = "# @LAN_RANGES@"
SKIP_IFACES = ("tailscale", "docker", "veth", "br-", "virbr", "lo")
SERVICE_RE = re.compile(r"^[A-Za-z0-9@_.:-]{1,64}$")
USB_RE = re.compile(r"^[0-9a-f]{4}:[0-9a-f]{4}$")
NET_ID_RE = re.compile(r"^[a-z0-9][a-z0-9-]{0,39}$")
NTFY_URL_RE = re.compile(r"^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~/-]*)?$")
TOPIC_RE = re.compile(r"^[A-Za-z0-9_-]{1,64}$")
TOKEN_RE = re.compile(r"^[A-Za-z0-9_.-]{1,128}$")
TRIGGERS = ("registration", "network", "temperature", "power", "services", "astdb", "nets")
HOSTNAME_RE = re.compile(r"^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$")
HOTSPOT_ID_RE = re.compile(r"^[0-9]{6,9}$")
# Where the DMR hotspot may be: home LAN or tailnet only, so the collector can never be aimed at the internet
DMR_NETS = ("10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16", "100.64.0.0/10")
# Used only if data/settings-default.json can't be read (keep in step with that file)
BUILTIN = {
    "display_tz": "",
    "lan_ranges": [],
    "usb_devices": [{"id": "0d8c:0012", "name": "SHARI audio (CM108B)"}, {"id": "1a86:7523", "name": "SHARI serial (CH340)"}],
    "services": ["asterisk", "apache2", "allmon3", "tailscaled", "asl3-update-astdb.timer", "avahi-daemon"],
    "followed_nets": [],
    "alerts": {"enabled": False, "ntfy_url": "https://ntfy.sh", "ntfy_topic": "", "ntfy_token": "", "temp_c": 75,
               "net_minutes": 10, "triggers": {t: True for t in TRIGGERS}},
    "dmr": {"enabled": False, "pistar_host": "", "hotspot_id": ""},
}


def load(settings_path, defaults_path):
    """Effective settings: defaults overlaid with the saved file, each value validated."""
    s = json.loads(json.dumps(BUILTIN))
    try:
        with open(defaults_path) as f:
            d = json.load(f)
        if isinstance(d, dict):
            overlay(s, d)
    except (OSError, ValueError):
        pass
    try:
        with open(settings_path) as f:
            saved = json.load(f)
        if isinstance(saved, dict):
            overlay(s, saved)
    except (OSError, ValueError):
        pass
    s["lan_ranges"] = [str(n) for n in (lan_network(r) for r in s.get("lan_ranges") or []) if n]
    s["usb_devices"] = [{"id": d["id"].lower(), "name": str(d.get("name") or d["id"])[:60]}
                        for d in s.get("usb_devices") or []
                        if isinstance(d, dict) and USB_RE.match(str(d.get("id", "")).lower())]
    s["services"] = [x for x in s.get("services") or [] if isinstance(x, str) and SERVICE_RE.match(x)]
    if not isinstance(s.get("display_tz"), str) or not valid_tz(s["display_tz"]):
        s["display_tz"] = ""
    s["followed_nets"] = [x for x in s.get("followed_nets") or [] if isinstance(x, str) and NET_ID_RE.match(x)]
    s["alerts"] = clean_alerts(s.get("alerts"))
    s["dmr"] = clean_dmr(s.get("dmr"))
    return s


def overlay(s, d):
    """Copy known keys from d into s; the alerts block (and its triggers) and the dmr block are merged key by key."""
    for k, v in d.items():
        if k not in s:
            continue
        if k == "dmr" and isinstance(v, dict) and isinstance(s.get("dmr"), dict):
            s["dmr"] = {**s["dmr"], **v}
        elif k == "alerts" and isinstance(v, dict):
            trig = dict(s["alerts"].get("triggers") or {})
            if isinstance(v.get("triggers"), dict):
                trig.update(v["triggers"])
            s["alerts"] = {**s["alerts"], **v, "triggers": trig}
        else:
            s[k] = v


def clean_alerts(a):
    """Validated alert settings. Same rules as jimSettingsClean() in include/JimSettings.php."""
    d = BUILTIN["alerts"]
    a = a if isinstance(a, dict) else {}
    out = {
        "enabled": a.get("enabled") is True,
        "ntfy_url": a.get("ntfy_url") if isinstance(a.get("ntfy_url"), str) and NTFY_URL_RE.match(a["ntfy_url"]) else d["ntfy_url"],
        "ntfy_topic": a.get("ntfy_topic") if isinstance(a.get("ntfy_topic"), str) and TOPIC_RE.match(a["ntfy_topic"]) else "",
        "ntfy_token": a.get("ntfy_token") if isinstance(a.get("ntfy_token"), str) and TOKEN_RE.match(a["ntfy_token"]) else "",
        "temp_c": a["temp_c"] if isinstance(a.get("temp_c"), int) and 50 <= a["temp_c"] <= 95 else d["temp_c"],
        "net_minutes": a["net_minutes"] if isinstance(a.get("net_minutes"), int) and 1 <= a["net_minutes"] <= 120 else d["net_minutes"],
        "triggers": {t: (a.get("triggers") or {}).get(t, True) is not False for t in TRIGGERS},
    }
    out["ntfy_url"] = out["ntfy_url"].rstrip("/")
    if not out["ntfy_topic"]:
        out["enabled"] = False
    return out


def dmr_host(text):
    """The Pi-Star's address, normalized, or "" if not allowed. Allowed: a private or tailnet IPv4 address, or a
    host name that stays on the home network or the tailnet (one label like "pi-star", *.local, *.ts.net).
    Same rules as jimDmrHost() in include/JimSettings.php."""
    h = str(text).strip().lower().rstrip(".") if isinstance(text, str) else ""
    if not h or len(h) > 253:
        return ""
    try:
        ip = ipaddress.ip_address(h)
    except ValueError:
        ip = None
    if ip is not None:
        ok = ip.version == 4 and any(ip in ipaddress.ip_network(n) for n in DMR_NETS)
        return str(ip) if ok else ""
    if not HOSTNAME_RE.match(h) or re.match(r"^[0-9.]+$", h):
        return ""
    return h if ("." not in h or h.endswith(".local") or h.endswith(".ts.net")) else ""


def clean_dmr(d):
    """Validated DMR hotspot settings. Same rules as jimDmrClean() in include/JimSettings.php."""
    d = d if isinstance(d, dict) else {}
    hid = d.get("hotspot_id")
    hid = str(hid) if isinstance(hid, (str, int)) and not isinstance(hid, bool) else ""
    out = {
        "enabled": d.get("enabled") is True,
        "pistar_host": dmr_host(d.get("pistar_host")),
        "hotspot_id": hid if HOTSPOT_ID_RE.match(hid) else "",
    }
    if not out["pistar_host"]:
        out["enabled"] = False
    return out


def lan_network(text):
    """A private LAN range (IPv4 RFC 1918 or IPv6 ULA) as a network, or None. Never the tailnet or the internet."""
    try:
        n = ipaddress.ip_network(str(text).strip(), strict=False)
    except ValueError:
        return None
    if n.version == 4:
        ok = any(n.subnet_of(ipaddress.ip_network(p)) for p in ("10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16"))
        return n if ok and n.prefixlen >= 8 else None
    ok = n.subnet_of(ipaddress.ip_network("fc00::/7")) and not n.subnet_of(ipaddress.ip_network("fd7a:115c:a1e0::/48"))
    return n if ok and n.prefixlen >= 7 else None


def valid_tz(name):
    return bool(name) and re.match(r"^[A-Za-z0-9_+\-/]{1,64}$", name) is not None \
        and ".." not in name and os.path.isfile(os.path.join("/usr/share/zoneinfo", name))


def detect_lan():
    """Private IPv4 networks on this machine's own interfaces (e.g. wlan0 10.0.0.5/24 -> 10.0.0.0/24)."""
    try:
        out = subprocess.run(["ip", "-o", "-f", "inet", "addr", "show", "scope", "global"],
                             capture_output=True, text=True, timeout=5).stdout
    except Exception:
        return []
    nets = []
    for line in out.splitlines():
        parts = line.split()
        if len(parts) < 4 or parts[1].startswith(SKIP_IFACES):
            continue
        n = lan_network(parts[3])
        if n and str(n) not in nets:
            nets.append(str(n))
    return nets


def detect_tz():
    try:
        tz = subprocess.run(["timedatectl", "show", "-p", "Timezone", "--value"],
                            capture_output=True, text=True, timeout=5).stdout.strip()
    except Exception:
        tz = ""
    if not valid_tz(tz):
        link = os.path.realpath("/etc/localtime")
        tz = link.split("/zoneinfo/", 1)[1] if "/zoneinfo/" in link else ""
    return tz if valid_tz(tz) else "America/New_York"


def ensure(settings_path, defaults_path):
    """Create settings.json on first deploy, and fill in a missing LAN range or time zone. Returns notes."""
    notes = []
    try:
        with open(settings_path) as f:
            saved = json.load(f)
        if not isinstance(saved, dict):
            saved = {}
    except (OSError, ValueError):
        saved = {}
        notes.append(f"created {settings_path}")
    eff = load(settings_path, defaults_path)
    if not eff["lan_ranges"]:
        saved["lan_ranges"] = detect_lan()
        notes.append("LAN ranges detected: " + (", ".join(saved["lan_ranges"]) or "none (tailnet and localhost only)"))
    if not eff["display_tz"]:
        saved["display_tz"] = detect_tz()
        notes.append(f"time zone: {saved['display_tz']}")
    if notes:
        tmp = settings_path + ".tmp"
        with open(tmp, "w") as f:
            json.dump(saved, f, indent=1)
        os.chmod(tmp, 0o660)  # may hold the ntfy access token
        os.replace(tmp, settings_path)
    return notes


def apache(settings_path, defaults_path, template_path):
    s = load(settings_path, defaults_path)
    with open(template_path) as f:
        tpl = f.read()
    if LAN_MARKER not in tpl:
        raise SystemExit(f"{template_path}: missing {LAN_MARKER}")
    lines = [f"    Require ip {r}" for r in s["lan_ranges"]] or ["    # (no home LAN ranges set: tailnet and localhost only)"]
    return tpl.replace("    " + LAN_MARKER, "\n".join(lines))


def main(argv):
    if len(argv) < 4 or argv[1] not in ("ensure", "apache", "show"):
        print(__doc__, file=sys.stderr)
        return 2
    if argv[1] == "ensure":
        for n in ensure(argv[2], argv[3]):
            print("   " + n)
    elif argv[1] == "apache":
        if len(argv) < 5:
            print(__doc__, file=sys.stderr)
            return 2
        sys.stdout.write(apache(argv[2], argv[3], argv[4]))
    else:
        print(json.dumps(load(argv[2], argv[3]), indent=1))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
