#!/usr/bin/env python3
"""JimScan alerts: push notifications through ntfy (https://ntfy.sh or a self-hosted server).

The collector calls run() every 30 s with the status it just gathered. Each check must stay bad for a while
before it alerts (so a blip doesn't page anyone), sends one message when it starts and one when it clears,
and repeats at most every REPEAT_S while it lasts. If an alert couldn't be delivered (no internet, for
example), the recovery message says how long the problem lasted. Never more than MAX_PER_HOUR messages.
Reminders for followed nets go out net_minutes before each start.

All decisions are in evaluate(), which has no side effects, so tests/alerts.test.py can drive it.
"""
import base64, datetime, json, os, time, urllib.request
from zoneinfo import ZoneInfo

import jimscan_nets

STATE = "/run/jimscan/alerts.json"
MAX_PER_HOUR = 10
REPEAT_S = 6 * 3600
UA = "JimScan-alerts/0.4"
# check -> (trigger setting, seconds it must stay bad before alerting)
HOLD = {"registration": 120, "asterisk": 120, "internet": 540, "temperature": 120, "undervoltage": 60,
        "usb": 90, "services": 90, "astdb": 0}
TRIGGER = {"registration": "registration", "asterisk": "registration", "internet": "network",
           "temperature": "temperature", "undervoltage": "power", "usb": "power", "services": "services",
           "astdb": "astdb"}


def checks(status, cfg):
    """{check: problem text or None} for the checks that apply. A check missing from the result is unknown."""
    a = status.get("asterisk") or {}
    s = status.get("system") or {}
    n = status.get("network") or {}
    out = {}
    if a.get("registry_error"):
        out["asterisk"] = "Asterisk is not answering: " + a["registry_error"][:120]
    else:
        out["asterisk"] = None
        if "registered" in a:
            out["registration"] = None if a["registered"] else f"Node {a.get('node') or '?'} is not registered with AllStarLink"
    if "dns" in n:
        out["internet"] = None if n.get("dns") and n.get("stats_api") else \
            ("No DNS: the internet looks down" if not n.get("dns") else "Can't reach stats.allstarlink.org")
    t = s.get("cpu_temp_c")
    if t is not None:
        out["temperature"] = f"CPU is {t} °C (alert at {cfg['temp_c']} °C)" if t >= cfg["temp_c"] else None
    if "throttle_now" in s:
        out["undervoltage"] = "Undervoltage: check the Pi's power supply" if "undervoltage" in s["throttle_now"] else None
    if status.get("usb") is not None:
        miss = [u["name"] for u in status["usb"] if not u.get("present")]
        out["usb"] = "Radio interface missing: " + ", ".join(miss) if miss else None
    if status.get("services") is not None:
        down = [k for k, v in status["services"].items() if v not in ("active", "unknown")]
        out["services"] = "Not running: " + ", ".join(f"{k} ({status['services'][k]})" for k in down) if down else None
    age = a.get("astdb_age_s")
    if age is not None:
        out["astdb"] = f"Node database (astdb) last updated {age // 3600} hours ago" if age > 2 * 86400 else None
    return out


def _dur(sec):
    sec = int(sec)
    return f"{sec // 3600} h {sec % 3600 // 60} min" if sec >= 3600 else f"{max(1, sec // 60)} min"


def evaluate(status, alerts, state, now, nets=None, followed=(), tz=None):
    """Decide what to send. Returns (messages, new_state); each message is a dict(key, title, body, tags, priority).
    state: {"checks": {check: {"since", "sent", "last", "text"}}, "nets": {key: ts}, "sent": [ts, ...]}"""
    st = json.loads(json.dumps(state or {}))
    cs = st.setdefault("checks", {})
    msgs = []
    host = (status.get("system") or {}).get("hostname") or "node"
    for name, problem in checks(status, alerts).items():
        on = alerts["triggers"].get(TRIGGER[name], True)
        c = cs.get(name)
        if problem and on:
            if not c:
                c = cs[name] = {"since": now, "sent": False, "last": 0, "text": problem}
            c["text"] = problem
            due = now - c["since"] >= HOLD[name]
            if due and (not c["sent"] or now - c["last"] >= REPEAT_S):
                msgs.append({"key": name, "title": f"{host}: {problem}"[:120],
                             "body": problem + (f" (for {_dur(now - c['since'])})" if c["sent"] else ""),
                             "tags": "warning", "priority": 4})
        elif c:  # cleared (or the trigger was switched off)
            if on and (c["sent"] or now - c["since"] >= HOLD[name] + 60):
                how = "" if c["sent"] else " (the alert couldn't be sent at the time)"
                msgs.append({"key": name, "title": f"{host}: OK again", "priority": 3, "tags": "white_check_mark",
                             "body": f"Cleared after {_dur(now - c['since'])}: {c['text']}{how}"})
            cs.pop(name, None)
    # Followed nets starting within net_minutes
    sentnets = st.setdefault("nets", {})
    for k in [k for k, t in sentnets.items() if t < now - 86400]:
        del sentnets[k]
    if alerts["triggers"].get("nets", True) and nets:
        lead = alerts["net_minutes"] * 60
        zone = ZoneInfo(tz) if tz else None
        for nid in followed:
            n = nets.get(nid)
            if not n:
                continue
            for start, _end in jimscan_nets.occurrences(n, now, now + lead + 60):
                key = f"{nid}@{start}"
                if start < now or start - now > lead or key in sentnets:
                    continue
                when = datetime.datetime.fromtimestamp(start, zone).strftime("%-I:%M %p %Z").strip()
                msgs.append({"key": key, "title": f"{n['name']} starts at {when}",
                             "body": f"In {max(1, round((start - now) / 60))} min on node {n['nodes'][0]}.",
                             "tags": "radio", "priority": 3})
    return msgs, st


def mark_sent(st, msg, now):
    k = msg["key"]
    if k in st.get("checks", {}):
        st["checks"][k]["sent"] = True
        st["checks"][k]["last"] = now
    elif "@" in k:
        st.setdefault("nets", {})[k] = now
    st.setdefault("sent", []).append(now)


def send(alerts, msg):
    """POST one message to ntfy. Returns None or an error string."""
    t = msg["title"]
    if not t.isascii():  # headers are ASCII; ntfy decodes RFC 2047 encoded-words
        t = "=?UTF-8?B?" + base64.b64encode(t.encode()).decode() + "?="
    h = {"Title": t, "Priority": str(msg["priority"]),
         "Tags": msg["tags"], "User-Agent": UA, "Content-Type": "text/plain; charset=utf-8"}
    if alerts.get("ntfy_token"):
        h["Authorization"] = "Bearer " + alerts["ntfy_token"]
    req = urllib.request.Request(f"{alerts['ntfy_url']}/{alerts['ntfy_topic']}", data=msg["body"].encode(),
                                 headers=h, method="POST")
    try:
        with urllib.request.urlopen(req, timeout=8) as r:
            return None if 200 <= r.status < 300 else f"HTTP {r.status}"
    except Exception as e:
        return str(e)[:200]


def run(status, cfg, web_dir, now=None):
    """Called by the collector. Sends what is due; returns a summary for status.json."""
    alerts = cfg["alerts"]
    now = int(now or time.time())
    if not alerts["enabled"]:
        try:
            os.unlink(STATE)
        except OSError:
            pass
        return {"enabled": False}
    try:
        with open(STATE) as f:
            state = json.load(f)
    except (OSError, ValueError):
        state = {}
    nets = jimscan_nets.load(web_dir + "/data/nets.json") if cfg["followed_nets"] else {}
    msgs, st = evaluate(status, alerts, state, now, nets, cfg["followed_nets"], cfg["display_tz"] or None)
    st["sent"] = [t for t in st.get("sent", []) if t > now - 3600]
    for m in msgs:
        if len(st["sent"]) >= MAX_PER_HOUR:
            st["error"] = f"held back: more than {MAX_PER_HOUR} alerts in an hour"
            break
        err = send(alerts, m)
        if err:
            st["error"] = err
            break  # try again next run
        mark_sent(st, m, now)
        st.pop("error", None)
        st["last"] = {"at": now, "title": m["title"]}
    tmp = STATE + ".tmp"
    with open(tmp, "w") as f:
        json.dump(st, f)
    os.chmod(tmp, 0o640)
    os.replace(tmp, STATE)
    return {"enabled": True, "active": {k: v["text"] for k, v in st.get("checks", {}).items()},
            "last": st.get("last"), "error": st.get("error")}
