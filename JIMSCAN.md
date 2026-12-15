# JimScan

KR4BPW's fork of [AllScan](https://github.com/davidgsd/AllScan) by David Gleason (NR9V). It keeps all of AllScan's
scanning, favorites and connect features and adds:

- **Nets**: on now, up next and this week, in Eastern Time, calculated from each net's published time zone, so daylight saving is handled automatically.
- **Status**: Pi health (temperature, undervoltage/throttling, memory, disk), the SHARI USB chips, services, Tailscale, AllStarLink registration and public stats, and favorites health.
- **Logbook**: contacts with QRZ/HamDB lookup, duplicate warnings, ADIF/CSV import and export, and a one-click **Log** link from the live connection table.
- **Modern UI**: dark and light themes, a phone-friendly layout, and an iPhone home-screen icon.

License: GPLv3, same as AllScan. If you share JimScan, keep the license and the credit to AllScan.

## Where things are

| What | Where |
|---|---|
| Source (git) | `~/projects/jimscan` (branch `main`; AllScan tracked as remote `upstream`) |
| Web app | `/var/www/html/jimscan/` → `http://<pi-name>.<your-tailnet>.ts.net/jimscan/` (tailnet) or `http://10.132.28.28/jimscan/` (LAN) |
| Data | `/etc/jimscan/`: `jimscan.db` (users, settings, **logbook**, lookup cache), `secrets.ini` (QRZ login), `cache/` (`asl/` node stats, `lookup/` callsigns), schedules |
| Status snapshot | `/run/jimscan/status.json`, written every 30 s by `jimscan-collect.timer` (`/usr/local/lib/jimscan/jimscan-collect.py`) |
| Access rule | `/etc/apache2/conf-available/jimscan.conf`: tailnet, home LAN (10.132.28.0/22) and localhost only |
| Net schedule | `data/nets.json` |

AllScan at `/allscan/` is untouched and keeps its own database, login and favorites.

## Deploy / update

```
cd ~/projects/jimscan
node tests/netsched.test.js && php tests/logbook.test.php     # optional; add --online to test HamDB
sudo ./deploy.sh
```

`deploy.sh` lint-checks all PHP and JSON first and copies nothing if anything fails. It then:
- rsyncs the app (keeping `favorites*.ini` and `astdb.txt`)
- sets root:www-data ownership
- installs the Apache rule and reloads Apache (a reload, not a restart)
- installs and refreshes the collector timer

It never touches Asterisk, AMI, the SHARI or the network.

**First run:** open `/jimscan/` and create the admin account (it's separate from AllScan's). Then install the favorites lists:
```
cd ~/projects/allscan-favorites && sudo ./install.sh /var/www/html/jimscan
```

## Merging AllScan updates

When the header shows a ⚡, AllScan has a new release:
```
cd ~/projects/jimscan
git fetch upstream
git merge upstream/main          # conflicts, if any, will be at "// JimScan:" lines
php tests/logbook.test.php && node tests/netsched.test.js
sudo ./deploy.sh
```
Upstream files JimScan changes, all marked `// JimScan:`:
- `include/common.php`: data dir, brand, nav, head hook
- `include/scheduleUtils.php` and `include/CfgModel.php`: `/etc/jimscan` paths
- `index.php`: update message

Everything else is in new files. `AllScanInstallUpdate.php` was removed on purpose: it would install upstream AllScan.

## Editing nets

Edit `data/nets.json`. Each entry looks like this:
```json
{"id": "ecr-tech", "name": "ECR Tech Net", "nodes": [27339, 45192, 45225], "days": ["Tue"],
 "time": "20:00", "tz": "America/New_York", "duration_min": 120, "duration_known": true,
 "status": "organizer", "source": "https://...", "verified": "2026-12-13", "notes": "..."}
```
- Enter `time`/`days` **exactly as the net publishes them**, with `tz` set to the published zone (`UTC`, `America/Los_Angeles`, `America/Anchorage`…). The page converts to Eastern, including across DST.
- `status`: `organizer` (net's own site), `directory` (allstarnets/qso1/dvnets), `unverified`.
- Optional `starts: "YYYY-MM-DD"` hides a net until its first session.

Then run `node tests/netsched.test.js` (it also validates every entry) and `sudo ./deploy.sh`.

On the Nets page, **Monitor** (listen only) and **Connect** (transceive) both ask for confirmation first, and need Read/Modify permission.

## Logbook

- **Access:** requires a login with Read/Modify or higher, even if Public Permission is opened up. Visitors who aren't logged in never see it.
- **Times** are UTC (ADIF convention). **Now** fills in the current UTC date and time.
- **Lookup:** typing a call looks it up (QRZ first if a login is saved, then HamDB) and fills only empty fields. Results are cached for 30 days.
- **QRZ:** Logbook → Settings (admin) → QRZ username/password. Full records need a QRZ XML subscription; without one, QRZ returns a partial record and HamDB fills in the rest. The password is stored in `/etc/jimscan/secrets.ini` and is never sent back to the browser.
- **Duplicates:** you get a warning for the same call, UTC day and band. Imports skip exact duplicates (call, date, HH:MM, band, mode).
- **Export:** ADIF 3.1.4. The AllStar node and "via" are saved as `APP_JIMSCAN_ASL_NODE` / `APP_JIMSCAN_VIA`; other programs ignore app fields. CSV export guards against spreadsheet formulas.
- **Log link:** on the Scan page, each connected node gets **✎ Log**, which opens the logbook with the node number and the first word of the node info (usually the owner's call) filled in. On a hub, that's the hub's call, not necessarily the person you talked to, so check it before saving.

**Backups:** download an ADIF export now and then, and/or `sudo cp /etc/jimscan/jimscan.db ~/jimscan-$(date +%F).db`.

## Commands page

`/jimscan/commands.php` runs Asterisk CLI commands on your node, like Allmon3's command dialog. It needs a logged-in user with **Full** permission (AllScan's level for Restart Asterisk), and never works for anonymous visitors, whatever Public Permission is set to.

- **Templates** use Allmon3's format: `command text = Label` under `[syscmds]`, with `@` = your node and `%` = the target node. A `[syscmds-NODE]` section shows only for that node. JimScan reads `/etc/allmon3/web.ini` directly, so your Allmon3 templates appear as they are. Once an Admin saves them with **Edit templates**, JimScan uses its own copy in `/etc/jimscan/commands.ini`, and keeps the previous one as `commands.ini.bak`.
- **Target node:** the list offers the nodes connected right now. The **⌘ Cmd** link on each connected node on the Scan page opens Commands with that node filled in.
- **Safety:** commands that only show information (`rpt stats`, `… show …`, `database show`) run straight away. Anything else asks for confirmation first. Shell escapes (`!`), line breaks and unfilled `@` / `%` are refused. Each command is logged with the user and address in `/etc/jimscan/commands.log`, and the page shows the last 30.

## Status page

Cards turn yellow (needs a look) or red (problem):

| Card | Yellow | Red |
|---|---|---|
| Pi | ≥70 °C, throttling since boot, disk <10%, memory <10%, load > CPUs | ≥80 °C, throttling **now** (e.g. undervoltage), disk <5% |
| SHARI | | a USB chip missing |
| Services | | any of asterisk, apache2, allmon3, tailscaled, asl3-update-astdb.timer, avahi-daemon not active |
| AllStarLink | registration unknown, node not seen by the stats server for 15+ min, node database 2+ days old | not registered |
| Tailscale / Internet | | not running / DNS or stats.allstarlink.org unreachable |

The collector is read-only and runs as root under systemd hardening (`ProtectSystem=strict`), so the web server needs no extra rights. It checks the internet and the public stats at most every 5 minutes.

### Node stats cache (why the Scan page fills in at once)

Every stats.allstarlink.org lookup goes through one shared cache, `/etc/jimscan/cache/asl/<node>.json`:

- **Scan page:** at page load, `api/favstats.php` fills the Keyed / Rx% / LCnt columns for every favorite already in the cache (up to 30 min old) in one request. AllScan's one-node-at-a-time loop (`stats/stats.php`) then keeps refreshing them, and it reuses any copy under 60 s old.
- **Collector:** each 30 s run refreshes up to 3 cache entries older than 10 minutes, for the nodes in the favorites lists (not the sample) and `nets.json`. It skips the run while a page is fetching stats itself, and stops on a 429. That's at most 6 requests a minute; ASL allows about 30 per address.
- **Status / Nets:** favorites health and the nets' live state read the same cache (up to 30 min and 2 min old) and fetch at most 3 or 4 missing nodes per request.

## Rollback / removal

```
sudo a2disconf jimscan && sudo systemctl reload apache2
sudo systemctl disable --now jimscan-collect.timer
sudo rm -rf /var/www/html/jimscan /usr/local/lib/jimscan /etc/systemd/system/jimscan-collect.*
sudo rm /etc/apache2/conf-available/jimscan.conf
# Only if you also want to delete the logbook and settings:
sudo rm -rf /etc/jimscan
```
AllScan is unaffected.

## Tests

- `node tests/netsched.test.js`: UTC, Pacific and Alaska nets across DST, weekday crossing, start dates, "on now" at a mocked time, `nets.json` validation.
- `php tests/logbook.test.php [--online]`: validation, CRUD, search escaping, duplicate detection, ADIF/CSV round trips, imports, lookup (live HamDB with `--online`).
- `php tests/syscmds.test.php`: Commands page template parsing (including your Allmon3 file), refused commands and the read-only list.
- `node tests/favstats.smoke.js http://127.0.0.1/jimscan [cookie-jar] [favorites.ini]`: runs the real Scan page script and checks that the favorites table fills from the cache in one request.
- `node tests/pages.smoke.js http://127.0.0.1/jimscan`: runs the real Nets and Status page scripts against a running JimScan and checks that they render (anonymous access, so Public Permission must be at least Read-Only).
