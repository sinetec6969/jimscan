# Contributing to JimScan

Thanks for helping. JimScan is a small project run by hams for hams, and every report helps, from bugs to wrong net times to "this confused me".

## Reporting something

Use the [issue forms](https://github.com/sinetec6969/jimscan/issues/new/choose):

- **Bug:** what you did, what you expected, what happened. Include your hardware (Pi model, radio interface), ASL version, and any lines from `/var/log/apache2/error.log` that mention `jimscan`. Please remove IP addresses, tailnet names and passwords first.
- **Net correction:** the net, its node, the published day, time and time zone, and a **link to the source**, ideally the net's own website or announcement. Net times in `data/nets.json` are only as good as their sources.
- **Idea:** what you want to do at your station, not only the feature. Check [ROADMAP.md](ROADMAP.md) first, because it may already be planned.

## The one rule

**Nothing changes the node, or the DMR hotspot, without the user asking.** Connecting, disconnecting, transmitting, `rpt cmd …`, scheduling and restarting must always be either clicked and confirmed by a logged-in user with enough permission, or set up explicitly by one. Anything automatic only *monitors*, so directed nets are respected. The same goes for the DMR hotspot and its BrandMeister talkgroups. Pull requests that break this won't be merged, however handy they are.

Related:
- keep requests to stats.allstarlink.org gentle (see the shared cache in `include/jimscan.php`)
- never send secrets to the browser
- never widen who can reach `/jimscan/`

## How the code is organized

JimScan is AllScan plus additions, and it stays easy to merge AllScan updates into:

- **AllScan's own files**: change them as little as possible, and mark each change with a `// JimScan` comment. Examples: `include/common.php` (nav, data directory), `js/main.js` (the stats cache fill), `stats/stats.php`.
- **JimScan features live in new files:**

  | Kind | Files |
  |---|---|
  | Shared helpers | `include/jimscan.php`, `include/LogModel.php`, `include/Lookup.php`, `include/SysCmds.php`, `include/JimSettings.php`, `include/NetSched.php`, `include/NetAuto.php`, `include/QrzLogbook.php` |
  | Pages | `nets.php`, `status.php`, `logbook.php`, `commands.php`, `station.php`, each with its `js/*.js` |
  | JSON APIs | `api/*.php` (use `jsonOut()` / `jsonErr()`; POSTs require the `X-JimScan: 1` header) |
  | Styling | `css/jimscan.css`, layered over AllScan's `css/main.css` |
  | Collector | `tools/jimscan-collect.py` (runs as root, hardened in `jimscan-collect.service`, read-only except its own paths) |
  | Station settings | `tools/jimscan_settings.py` (used by `deploy.sh` and the collector; validates `/etc/jimscan/settings.json` again, since the web server writes it). `include/JimSettings.php` must agree with it, and `tests/settings.test.php` checks that it does. |
  | History | `tools/jimscan_history.py` (collector writes; verdicts are decided here and stored), `api/history.php` (read-only), `js/charts.js` (plain SVG charts) |
  | Alerts | `tools/jimscan_alerts.py` (run by the collector; the decisions are in `evaluate()`, which has no side effects) |
  | DMR hotspot | `tools/jimscan_dmr.py` (collector: reads the Pi-Star's dashboard and BrandMeister's API; `verdict()` decides green / yellow / red), `api/dmr.php`, `include/Dmr.php` (Scan-page strip, Station-page probe), `js/dmr.js`. The Pi-Star address rule is in `jimscan_settings.py` and `JimSettings.php`, and `tests/settings.test.php` checks they agree. |
  | Data | `data/nets.json` (net schedule; times in the net's *published* zone). The schedule math exists three times: `js/netsched.js` (pages), `include/NetSched.php` (auto-monitor), `tools/jimscan_nets.py` (reminders). Change all three together; `tests/netsched.parity.test.php` checks they agree. |

- **No build step and no frameworks.** PHP 8, plain JavaScript and CSS, Python 3 standard library only. It has to stay light on a Pi. Don't rely on PHP extensions beyond sqlite3 and curl: `mbstring`, for example, isn't installed on every node.
- **Permissions:** reuse AllScan's checks (`readOk()`, `modifyOk()`, `writeOk()`, `adminUser()`) and JimScan's stricter ones (`logbookOk()`, `jimCmdOk()`).

## Before sending a pull request

```
for f in $(git ls-files '*.php'); do php -l "$f" >/dev/null || echo "lint: $f"; done
for f in js/*.js tests/*.js; do node --check "$f"; done
node tests/netsched.test.js
php tests/logbook.test.php           # add --online to include a live HamDB lookup
php tests/syscmds.test.php
php tests/settings.test.php
php tests/netsched.parity.test.php
php tests/netauto.test.php
python3 tests/alerts.test.py
python3 tests/history.test.py
python3 tests/dmr.test.py
```

GitHub Actions runs all of these on every push and pull request (`.github/workflows/ci.yml`).

Against a running install (`http://127.0.0.1/jimscan` or a test copy):

```
node tests/pages.smoke.js http://127.0.0.1/jimscan
node tests/favstats.smoke.js http://127.0.0.1/jimscan [cookie-jar] [favorites.ini]
```

If you change `data/nets.json`, `tests/netsched.test.js` validates every entry.

If you change how Pi-Star's pages are read, add a fixture to `tests/fixtures/dmr/` copied from the real page, with the callsigns and IDs replaced by made-up ones (N0CALL, 310999901).

## Fixes that belong in AllScan

If your fix would help every AllScan user (not only JimScan's pages), say so in the pull request. We'll offer it upstream to [AllScan](https://github.com/davidgsd/AllScan) as well.

## License

By contributing you agree that your work is licensed under the [GNU GPL v3](LICENSE), the same as JimScan and AllScan.
