#!/usr/bin/env python3
"""History (tools/jimscan_history.py): samples every 5 min, 30-day pruning, net observations from the shared
stats cache and the active / quiet / unknown verdicts. Uses a temp DB and fake cache files; no network.
Usage: python3 tests/history.test.py"""
import json, os, shutil, sqlite3, sys, tempfile
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(ROOT, "tools"))
import jimscan_history as H  # noqa: E402
import jimscan_nets as N  # noqa: E402

n = 0
def ok(cond, msg):
    global n
    if not cond:
        print("FAIL", msg); sys.exit(1)
    n += 1; print("ok", msg)

tmp = tempfile.mkdtemp()
DB, CACHE = f"{tmp}/h/history.db", f"{tmp}/asl"
os.makedirs(CACHE)
STATUS = {"system": {"cpu_temp_c": 51.2, "throttle_now": [], "load": [0.4, 0.3, 0.2]},
          "asterisk": {"registered": True}, "network": {"dns": True, "stats_api": True, "my_node": {"linked": 2, "keyed": False}}}
nets = N.load(os.path.join(ROOT, "data", "nets.json"))
net = nets["psrg-nine-am"]  # 1600Z daily, 60 min, node 2462
T0 = N.occurrences(net, 1_800_000_000, 1_800_000_000 + 2 * 86400)[0][0] - 3600  # an hour before a net

r = H.record(STATUS, nets, CACHE, T0, DB)
ok(r["sampled"] and r["samples"] == 1, "first run writes a sample")
r = H.record(STATUS, nets, CACHE, T0 + 30, DB)
ok(not r["sampled"] and r["samples"] == 1, "30 s later: no new sample")
r = H.record(STATUS, nets, CACHE, T0 + 300, DB)
ok(r["sampled"] and r["samples"] == 2, "5 min later: a new sample")
db = sqlite3.connect(DB)
row = db.execute("SELECT temp, throttle, registered, internet, links, keyed, load1 FROM samples ORDER BY ts DESC").fetchone()
ok(row == (51.2, 0, 1, 1, 2, 0, 0.4), f"sample values {row}")
bad = {"system": {"cpu_temp_c": 80.0, "throttle_now": ["undervoltage", "throttled"]},
       "asterisk": {"registry_error": "Unable to connect"}, "network": {"dns": False, "stats_api": False}}
H.record(bad, nets, CACHE, T0 + 600, DB)
row = db.execute("SELECT temp, throttle, registered, internet, links, keyed FROM samples ORDER BY ts DESC").fetchone()
ok(row == (80.0, 5, 0, 0, None, None), f"problem sample: undervoltage+throttled=5, Asterisk down=not registered {row}")
ok(H.sample_row({}, 1)[1:] == (None,) * 7, "missing data stored as unknown (NULL), not as bad")

# Pruning: a sample 31 days later drops the old ones
H.record(STATUS, nets, CACHE, T0 + 31 * 86400, DB)
ok(db.execute("SELECT COUNT(*) FROM samples").fetchone()[0] == 1, "samples older than 30 days pruned")
os.unlink(DB)

def hub(fetched, links, keyed, keyups, tx):
    with open(f"{CACHE}/2462.json", "w") as f:
        json.dump({"fetched": fetched, "by": "warm", "raw": json.dumps({"stats": {"data": {
            "linkedNodes": [{"name": str(i)} for i in range(links)], "keyed": keyed,
            "totalkeyups": str(keyups), "totaltxtime": str(tx)}}})}, f)

start = T0 + 3600
ok("2462" in H.on_air_nodes(nets, start + 60) and "2462" not in H.on_air_nodes(nets, start - 60),
   "net hub is a priority node only while the net is on the air")
hub(start - 30, 10, False, 500, 9000.0)
H.record(STATUS, nets, CACHE, start - 20, DB)
db = sqlite3.connect(DB)
db.row_factory = sqlite3.Row
ok(db.execute("SELECT COUNT(*) FROM net_obs").fetchone()[0] == 0, "nothing recorded before the net starts")
hub(start + 60, 12, False, 500, 9000.0)
H.record(STATUS, nets, CACHE, start + 90, DB)
H.record(STATUS, nets, CACHE, start + 120, DB)  # same cache reading: not a new look
o = dict(db.execute("SELECT * FROM net_obs WHERE net_id = 'psrg-nine-am'").fetchone())
ok(o["looks"] == 1 and o["max_links"] == 12 and o["start"] == start, "one look per new cache reading")
ok(H.verdict(o) == "unknown", "one look: unknown")
hub(start + 400, 14, False, 500, 9000.0)
H.record(STATUS, nets, CACHE, start + 420, DB)
o = dict(db.execute("SELECT * FROM net_obs WHERE net_id = 'psrg-nine-am'").fetchone())
ok(o["looks"] == 2 and o["min_links"] == 12 and o["max_links"] == 14 and H.verdict(o) == "quiet", "two looks, nothing moved: quiet")
hub(start + 700, 15, False, 512, 9100.5)
H.record(STATUS, nets, CACHE, start + 720, DB)
o = dict(db.execute("SELECT * FROM net_obs WHERE net_id = 'psrg-nine-am'").fetchone())
ok(o["verdict"] == "active", "verdict stored for the pages")
ok(H.verdict(o) == "active" and o["last_keyups"] == 512 and o["first_keyups"] == 500, "keyups moved: active")
ok(H.verdict(dict(o, first_keyups=None, last_keyups=None, first_tx=None, last_tx=None, keyed_seen=1)) == "active", "keyed seen: active")
ok(H.verdict(dict(o, first_keyups=900, last_keyups=3, first_tx=1, last_tx=1, keyed_seen=0)) == "active", "counter reset (hub restarted): active")
hub(start + 3000, 15, True, 600, 9500.0)
H.record(STATUS, nets, CACHE, start + 3700, DB)  # net over, and the reading is stale anyway
o2 = dict(db.execute("SELECT * FROM net_obs WHERE net_id = 'psrg-nine-am'").fetchone())
ok(o2["looks"] == o["looks"], "nothing recorded after the net ends")
hub(start - 10000, 15, True, 600, 9500.0)
ok(H.hub_reading(CACHE, "2462", start) is None, "stale cache reading ignored")
with open(f"{CACHE}/9999.json", "w") as f:
    f.write("not json")
ok(H.hub_reading(CACHE, "9999", start) is None and H.hub_reading(CACHE, "1234", start) is None, "broken or missing cache: ignored")
ok(oct(os.stat(DB).st_mode & 0o777) == "0o644", "database readable by the web pages (644)")
ok(db.execute("PRAGMA journal_mode").fetchone()[0] == "delete", "rollback journal, so read-only readers work")

shutil.rmtree(tmp)
print(f"{n} tests passed")
