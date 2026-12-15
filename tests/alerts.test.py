#!/usr/bin/env python3
"""Alert decisions (tools/jimscan_alerts.py evaluate()), driven with fake status snapshots and a fake clock.
Sends nothing. Usage: python3 tests/alerts.test.py"""
import copy, json, os, sys
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(ROOT, "tools"))
import jimscan_alerts as A  # noqa: E402
import jimscan_nets as N  # noqa: E402
import jimscan_settings as S  # noqa: E402

n = 0
def ok(cond, msg):
    global n
    if not cond:
        print("FAIL", msg); sys.exit(1)
    n += 1; print("ok", msg)

ALERTS = S.clean_alerts({"enabled": True, "ntfy_topic": "test-topic"})
GOOD = {"system": {"hostname": "pi", "cpu_temp_c": 50.0, "throttle_now": []},
        "asterisk": {"node": "1999", "registered": True, "astdb_age_s": 3600},
        "network": {"dns": True, "stats_api": True},
        "usb": [{"id": "0d8c:0012", "name": "SHARI audio", "present": True}],
        "services": {"asterisk": "active", "apache2": "active"}}

def step(status, state, t, alerts=ALERTS, **kw):
    msgs, st = A.evaluate(status, alerts, state, t, **kw)
    for m in msgs:
        A.mark_sent(st, m, t)  # pretend delivery worked
    return msgs, st

def bad(**changes):
    s = copy.deepcopy(GOOD)
    for path, v in changes.items():
        a, b = path.split("__")
        s[a][b] = v
    return s

T = 1_800_000_000
m, st = step(GOOD, {}, T)
ok(m == [] and st["checks"] == {}, "healthy node: no alerts")

# Registration lost: hold 120 s, alert once, repeat after 6 h, then recover
lost = bad(asterisk__registered=False)
m, st = step(lost, st, T + 30)
ok(m == [], "unregistered 0 s: held back")
m, st = step(lost, st, T + 120)
ok(m == [], "unregistered 90 s: held back")
m, st = step(lost, st, T + 150)
ok(len(m) == 1 and "not registered" in m[0]["title"] and m[0]["priority"] == 4, "unregistered 120 s: one alert")
m, st = step(lost, st, T + 180)
ok(m == [], "no repeat 30 s later")
m, st = step(lost, st, T + 150 + A.REPEAT_S)
ok(len(m) == 1 and "for 6 h" in m[0]["body"], "repeats after 6 h with the duration")
m, st = step(GOOD, st, T + 200 + A.REPEAT_S)
ok(len(m) == 1 and m[0]["title"] == "pi: OK again" and "Cleared after 6 h" in m[0]["body"], "recovery message")
ok("registration" not in st["checks"], "state cleared")

# A blip shorter than the hold sends nothing, not even a recovery
m, st = step(lost, st, T + 100000)
m, st = step(GOOD, st, T + 100060)
ok(m == [] and st["checks"] == {}, "60 s blip: silent")

# Undelivered alert (internet down): the recovery says how long it lasted
net = bad(network__dns=False)
m, st0 = A.evaluate(net, ALERTS, {}, T)
m, st0 = A.evaluate(net, ALERTS, st0, T + 600)
ok(len(m) == 1 and "internet" in m[0]["title"].lower(), "internet down 10 min: alert due")
m, st0 = A.evaluate(GOOD, ALERTS, st0, T + 1500)  # previous one never marked sent
ok(len(m) == 1 and "couldn't be sent" in m[0]["body"] and "25 min" in m[0]["body"], "late recovery explains the outage")

# Each trigger switch
for status, trig, word in [(bad(system__cpu_temp_c=80.0), "temperature", "80.0"),
                           (bad(system__throttle_now=["undervoltage"]), "power", "Undervoltage"),
                           (bad(services__apache2="failed"), "services", "apache2 (failed)"),
                           (bad(asterisk__astdb_age_s=3 * 86400), "astdb", "72 hours")]:
    m1, st = step(status, {}, T)
    m, st = step(status, st, T + 200)
    m = m1 + m
    ok(len(m) == 1 and word in m[0]["title"], f"{trig}: alerts once ({word})")
    off = copy.deepcopy(ALERTS); off["triggers"][trig] = False
    m2, st2 = step(status, {}, T, alerts=off)
    m2, st2 = step(status, st2, T + 200, alerts=off)
    ok(m2 == [], f"{trig}: silent when switched off")
m, st = step({**GOOD, "usb": [{"id": "x", "name": "SHARI audio", "present": False}]}, {}, T)
m, st = step({**GOOD, "usb": [{"id": "x", "name": "SHARI audio", "present": False}]}, st, T + 100)
ok(len(m) == 1 and "SHARI audio" in m[0]["title"], "radio interface unplugged")
m, st = step(bad(asterisk__registry_error="Unable to connect to remote asterisk"), {}, T)
m, st = step(bad(asterisk__registry_error="Unable to connect to remote asterisk"), st, T + 130)
ok(len(m) == 1 and "not answering" in m[0]["title"], "Asterisk down")
ok(A.checks({}, ALERTS) == {"asterisk": None}, "missing data is unknown, not bad")

# Net reminders: once, net_minutes ahead, in the display zone
nets = N.load(os.path.join(ROOT, "data", "nets.json"))
nid = "psrg-nine-am"  # 1600Z daily
start = N.occurrences(nets[nid], T, T + 2 * 86400)[0][0]
kw = {"nets": nets, "followed": [nid], "tz": "America/Chicago"}
m, st = step(GOOD, {}, start - 11 * 60, **kw)
ok(m == [], "11 min before: nothing yet")
m, st = step(GOOD, st, start - 9 * 60 - 50, **kw)
ok(len(m) == 1 and m[0]["title"].endswith("10:00 AM CST") and "In 10 min on node 2462" in m[0]["body"], "reminder at 10 min: " + (m[0]["title"] if m else ""))
m, st = step(GOOD, st, start - 9 * 60 - 20, **kw)
ok(m == [], "reminder sent once")
m, st = step(GOOD, st, start - 5 * 60, nets=nets, followed=[], tz=None)
ok(m == [], "unfollowed: no reminder")
off = copy.deepcopy(ALERTS); off["triggers"]["nets"] = False
m, _ = step(GOOD, {}, start - 9 * 60, alerts=off, **kw)
ok(m == [], "net reminders switched off")
m, st = step(GOOD, st, start + 2 * 86400, **kw)
ok(all(k.split("@")[1] != str(start) for k in st["nets"]), "old reminder keys pruned")

ok(json.dumps(st) and True, "state is JSON-serializable")
print(f"{n} tests passed")
