#!/usr/bin/env python3
"""JimScan history: a small SQLite record of the station and of net activity, written by the collector.

  samples  every SAMPLE_S (5 min): CPU temperature, throttling, registration, internet, this node's links/keyed.
           Kept KEEP_SAMPLES_DAYS (30 days, about 8,600 rows).
  net_obs  one row per net occurrence: while a net is on the air, its hub's stats from the shared stats cache
           (link count, keyed, and the hub's keyup / transmit counters). Kept KEEP_NETS_DAYS.

A net counts as *active* when its hub keyed or its counters moved during the slot, and as *quiet* when it was
seen at least twice and nothing moved. With fewer than two looks it is *unknown*. On a busy hub "active" means
the hub was in use, not necessarily that the net itself ran.

The database lives in its own directory (/etc/jimscan/history), the only part of /etc/jimscan the collector's
service may write. The web pages open it read-only. Rollback journal (not WAL), so readers need no write access.
"""
import json, os, sqlite3, time

import jimscan_nets

DB = "/etc/jimscan/history/history.db"
SAMPLE_S = 300
KEEP_SAMPLES_DAYS = 30
KEEP_NETS_DAYS = 120
FRESH_S = 360  # a cached hub reading older than this isn't used for a net observation

SCHEMA = """
CREATE TABLE IF NOT EXISTS samples (ts INTEGER PRIMARY KEY, temp REAL, throttle INTEGER, registered INTEGER,
  internet INTEGER, links INTEGER, keyed INTEGER, load1 REAL);
CREATE TABLE IF NOT EXISTS net_obs (net_id TEXT NOT NULL, start INTEGER NOT NULL, node TEXT, end_ts INTEGER,
  looks INTEGER DEFAULT 0, last_fetch INTEGER DEFAULT 0, min_links INTEGER, max_links INTEGER, keyed_seen INTEGER DEFAULT 0,
  first_keyups INTEGER, last_keyups INTEGER, first_tx REAL, last_tx REAL, verdict TEXT, PRIMARY KEY (net_id, start));
"""


def open_db(path=DB):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    new = not os.path.exists(path)
    db = sqlite3.connect(path, timeout=10)
    db.executescript(SCHEMA)
    if new:
        os.chmod(path, 0o644)
    return db


def sample_row(status, now):
    s = status.get("system") or {}
    a = status.get("asterisk") or {}
    n = status.get("network") or {}
    me = n.get("my_node") or {}
    flags = {"undervoltage": 1, "freq_capped": 2, "throttled": 4, "soft_temp_limit": 8}
    thr = sum(flags.get(x, 0) for x in s.get("throttle_now") or []) if "throttle_now" in s else None
    if a.get("registry_error"):
        reg = 0  # Asterisk not answering: not registered as far as anyone can tell
    else:
        reg = None if a.get("registered") is None else int(bool(a["registered"]))
    net = None if "dns" not in n else int(bool(n.get("dns") and n.get("stats_api")))
    load = (s.get("load") or [None])[0]
    return (now, s.get("cpu_temp_c"), thr, reg, net, me.get("linked"),
            None if "keyed" not in me else int(bool(me["keyed"])), load)


def hub_reading(cache_dir, node, now):
    """(fetched, links, keyed, keyups, txtime) from the shared stats cache, or None if missing or too old."""
    try:
        with open(f"{cache_dir}/{node}.json") as f:
            c = json.load(f)
        if now - c.get("fetched", 0) > FRESH_S:
            return None
        d = ((json.loads(c["raw"]).get("stats") or {}).get("data")) or {}
    except (OSError, ValueError, KeyError, AttributeError, TypeError):
        return None
    ln = d.get("linkedNodes")
    keyups = d.get("totalkeyups")
    tx = d.get("totaltxtime")
    return (int(c["fetched"]), len(ln) if isinstance(ln, list) else 0, int(bool(d.get("keyed"))),
            int(keyups) if str(keyups).isdigit() else None,
            float(tx) if isinstance(tx, (int, float, str)) and str(tx).replace(".", "", 1).isdigit() else None)


def on_air(nets, now):
    """[(net, start, end)] for nets on the air now."""
    out = []
    for n in nets.values():
        for start, end in jimscan_nets.occurrences(n, now - 1, now + 1):
            if start <= now < end:
                out.append((n, start, end))
    return out


def observe(db, nets, cache_dir, now):
    """Record a look at each on-air net's hub. One look per new cache reading. Returns the number recorded."""
    seen = 0
    for n, start, end in on_air(nets, now):
        node = str(n["nodes"][0])
        r = hub_reading(cache_dir, node, now)
        if not r:
            continue
        fetched, links, keyed, keyups, tx = r
        row = db.execute("SELECT last_fetch FROM net_obs WHERE net_id = ? AND start = ?", (n["id"], start)).fetchone()
        if row is None:
            db.execute("""INSERT INTO net_obs (net_id, start, node, end_ts, looks, last_fetch, min_links, max_links,
                keyed_seen, first_keyups, last_keyups, first_tx, last_tx) VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?)""",
                       (n["id"], start, node, end, fetched, links, links, keyed, keyups, keyups, tx, tx))
        elif fetched > row[0]:
            db.execute("""UPDATE net_obs SET looks = looks + 1, last_fetch = ?, min_links = MIN(min_links, ?),
                max_links = MAX(max_links, ?), keyed_seen = MAX(keyed_seen, ?), last_keyups = ?, last_tx = ?,
                first_keyups = COALESCE(first_keyups, ?), first_tx = COALESCE(first_tx, ?)
                WHERE net_id = ? AND start = ?""", (fetched, links, links, keyed, keyups, tx, keyups, tx, n["id"], start))
        else:
            continue
        cur = db.execute("SELECT * FROM net_obs WHERE net_id = ? AND start = ?", (n["id"], start))
        row = dict(zip([c[0] for c in cur.description], cur.fetchone()))
        db.execute("UPDATE net_obs SET verdict = ? WHERE net_id = ? AND start = ?", (verdict(row), n["id"], start))
        seen += 1
    return seen


def verdict(row):
    """'active', 'quiet' or 'unknown' for a net_obs row (dict)."""
    if row["keyed_seen"]:
        return "active"
    for a, b in (("first_keyups", "last_keyups"), ("first_tx", "last_tx")):
        if row[a] is not None and row[b] is not None and row[b] != row[a]:
            return "active"  # moved (or went down: the hub restarted, so it was running something)
    return "quiet" if row["looks"] >= 2 else "unknown"


def record(status, nets, cache_dir, now=None, path=DB):
    """Called by the collector every run. Returns a summary for status.json."""
    now = int(now or time.time())
    db = open_db(path)
    try:
        last = db.execute("SELECT MAX(ts) FROM samples").fetchone()[0] or 0
        wrote = False
        if now - last >= SAMPLE_S - 10:
            db.execute("INSERT OR REPLACE INTO samples VALUES (?, ?, ?, ?, ?, ?, ?, ?)", sample_row(status, now))
            db.execute("DELETE FROM samples WHERE ts < ?", (now - KEEP_SAMPLES_DAYS * 86400,))
            db.execute("DELETE FROM net_obs WHERE start < ?", (now - KEEP_NETS_DAYS * 86400,))
            wrote = True
        looks = observe(db, nets, cache_dir, now)
        db.commit()
        count = db.execute("SELECT COUNT(*) FROM samples").fetchone()[0]
        return {"samples": count, "sampled": wrote, "net_looks": looks}
    finally:
        db.close()


def on_air_nodes(nets, now=None):
    """Hub nodes of nets on the air now (the collector refreshes these first)."""
    now = int(now or time.time())
    return list(dict.fromkeys(str(n["nodes"][0]) for n, _s, _e in on_air(nets, now)))
