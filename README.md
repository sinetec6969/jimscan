# JimScan

An AllStarLink node dashboard for the Raspberry Pi, built on [AllScan](https://github.com/davidgsd/AllScan) by David Gleason (NR9V).

JimScan keeps everything AllScan does: favorites, scanning, one-click connect and monitor, and the live connection table. It adds a net schedule, a status page for the Pi and the AllStarLink network, a contact logbook with callsign lookup, Allmon3-style command templates, and a more modern look. It runs alongside AllScan at `/jimscan/`, with its own database and logins, so an existing AllScan install isn't touched.

Built by KR4BPW for a Pi 5 with a SHARI interface on ASL3, and shared in case it's useful to other hams.

## Features

**Scan** (AllScan's main page)
- AllScan's favorites table and connection controls, unchanged in how they work.
- The Keyed / Rx% / LCnt columns fill in as soon as the page opens, from a shared stats cache that a background job keeps fresh. In AllScan they fill one node at a time, starting over on every reload.
- A color key that explains every highlight in the connection and favorites tables.
- **✎ Log** and **⌘ Cmd** links on each connected node.

**Nets**
- "On now", "Up next" and a weekly grid, built from `data/nets.json`.
- Each net keeps its published time zone (UTC, Pacific, etc.) and is converted in the browser, so daylight-saving changes are handled automatically.
- Live linked/keyed state of each net's hub, and Monitor / Connect buttons that ask before connecting.

**Status**
- Pi health: CPU temperature, undervoltage and throttling, memory, disk and uptime.
- Whether the radio interface's USB chips are attached.
- Services (Asterisk, Apache, Allmon3, Tailscale, the astdb update timer).
- Tailscale state.
- The node's AllStarLink registration, its public stats and the node database's age.
- Internet and ASL reachability.
- A health check of the active favorites list: active, quiet, registered or retired.

**Logbook**
- Log contacts with QRZ XML lookup (optional, needs your QRZ login) or HamDB (free, the default). The lookup fills in empty fields only.
- Duplicate warnings, search, and edit.
- ADIF 3.1 and CSV import and export.
- The **✎ Log** link on the Scan page pre-fills the node and call.

**Commands**
- Run Asterisk CLI commands from templates in Allmon3's `[syscmds]` format. Your existing `/etc/allmon3/web.ini` templates show up as they are.
- `@` becomes your node, and `%` becomes a target node picked from what's connected.
- Commands that only show information run straight away; anything that changes the node asks first.
- Shell escapes and AMI line injection are refused, and every command is logged.

**Look**
- Dark and light themes and a phone-friendly layout.
- Can be added to an iPhone's home screen.

## Requirements

- AllStarLink 3 on Debian 12 or 13. It's developed on a Raspberry Pi 5 running Debian 13 with ASL3 3.19.
- Apache 2.4 with PHP 8 (`php-sqlite3`, `php-curl`), Python 3, and rsync. The first two are already present on ASL3 with AllScan or Allmon3.
- A working Asterisk Manager (AMI) login in `/etc/asterisk/manager.conf`, as AllScan uses.
- Optional: Tailscale, for reaching it from your phone away from home.

## Install

```
git clone https://github.com/sinetec6969/jimscan.git ~/projects/jimscan
cd ~/projects/jimscan
```

Before the first deploy, edit these three things for your station:

| File | What to change |
|---|---|
| `conf/jimscan-apache.conf` | `Require ip 10.132.28.0/22` → your home LAN range. JimScan answers only on your LAN, your tailnet and the Pi itself. |
| `tools/jimscan-collect.py` | `USB_DEVICES`: the USB IDs of your radio interface (`lsusb`). The defaults are a SHARI's CM108B and CH340. |
| `js/nets.js` | `TZ = 'America/New_York'`: the time zone the Nets page shows times in. |

Then deploy:

```
sudo ./deploy.sh
```

`deploy.sh` checks every PHP and JSON file first and copies nothing if one fails. It then:
- copies the app to `/var/www/html/jimscan`
- creates `/etc/jimscan` for the database, cache and settings
- installs the Apache access rule and reloads Apache (it doesn't restart it)
- installs the status collector, a systemd timer that runs every 30 s

It doesn't touch Asterisk, the radio interface, AMI or network settings. Running it again later updates the app and keeps your favorites, database and settings.

Then open `http://<your-pi>/jimscan/` and create the admin account. It's separate from AllScan's. Favorites files work exactly as in AllScan: put `favorites*.ini` files in `/var/www/html/jimscan/`, or add favorites from the Scan page.

## Permissions

JimScan uses AllScan's users and permission levels, with two stricter rules:

- **Logbook:** needs a logged-in user with Read/Modify or higher.
- **Commands:** needs a logged-in user with Full or higher. Only an Admin can edit the templates.

Neither works for logged-out visitors, whatever AllScan's Public Permission is set to. QRZ credentials stay on the server in `/etc/jimscan/secrets.ini` and are never sent to the browser.

## Updating from AllScan

AllScan is tracked as the `upstream` remote. JimScan's changes to AllScan's own files are small and marked `// JimScan`, and its new features live in separate files, so merges are usually clean:

```
git remote add upstream https://github.com/davidgsd/AllScan   # once
git fetch upstream && git merge upstream/main
sudo ./deploy.sh
```

AllScan's built-in updater (`AllScanInstallUpdate.php`) has been removed, because it would replace JimScan with plain AllScan.

## Tests

```
node tests/netsched.test.js          # net times across DST, "on now", nets.json checks
php tests/logbook.test.php [--online] # logbook, ADIF/CSV round trips, lookups (live HamDB with --online)
php tests/syscmds.test.php           # command templates and safety checks
node tests/pages.smoke.js http://127.0.0.1/jimscan
node tests/favstats.smoke.js http://127.0.0.1/jimscan [cookie-jar] [favorites.ini]
```

## More

- [JIMSCAN.md](JIMSCAN.md): operating notes, covering file locations, editing nets, the stats cache, backups and removal.
- [ALLSCAN-README.md](ALLSCAN-README.md): AllScan's original README, which covers favorites files, configuration and the FAQ.

## Credits and license

JimScan is a fork of [AllScan](https://github.com/davidgsd/AllScan), © David Gleason (NR9V), and like AllScan is licensed under the [GNU GPL v3](LICENSE). If you share or modify it, keep the license and the credit to AllScan. Command templates follow [Allmon3](https://github.com/AllStarLink/Allmon3)'s format. Callsign data comes from [HamDB](https://hamdb.org) and [QRZ](https://www.qrz.com), and node statistics from [stats.allstarlink.org](https://stats.allstarlink.org).
