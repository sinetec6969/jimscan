# Installing JimScan

JimScan installs next to AllScan and Allmon3 and changes neither. It lives at `/jimscan/`, with its own database, logins and favorites.

## Requirements

- **AllStarLink 3** on Debian 12 or 13. It's developed on a Raspberry Pi 5, Debian 13, ASL3 3.19.
- **Apache 2.4 with PHP 8**, including `php-sqlite3` and `php-curl`. Already present if AllScan or Allmon3 runs on the node.
- **Python 3** and **rsync**.
- A working **Asterisk Manager (AMI)** login in `/etc/asterisk/manager.conf`. JimScan finds it the same way AllScan does.
- Optional: **Tailscale**, to reach JimScan from your phone away from home.

HamVOIP and Pi models other than the Pi 5 are untested. Reports are welcome.

## 1. Get the code

```
git clone https://github.com/sinetec6969/jimscan.git ~/projects/jimscan
cd ~/projects/jimscan
```

## 2. Set three things for your station

A Settings page for these is planned in [v0.3](ROADMAP.md#v03-easy-setup). Until then, edit these files:

| File | Setting | Why |
|---|---|---|
| `conf/jimscan-apache.conf` | `Require ip 10.132.28.0/22` → your home LAN, e.g. `192.168.1.0/24` | JimScan answers only on your LAN, your tailnet (`100.64.0.0/10`) and the Pi itself. The logbook and QRZ login live behind it. |
| `tools/jimscan-collect.py` | `USB_DEVICES`: the IDs of your radio interface, from `lsusb` | The Status page checks that these chips are attached. The defaults are a SHARI's CM108B (`0d8c:0012`) and CH340 (`1a86:7523`). |
| `js/nets.js` | `TZ = 'America/New_York'` → your [time zone](https://en.wikipedia.org/wiki/List_of_tz_database_time_zones) | The Nets page shows times in this zone. |

## 3. Deploy

```
sudo ./deploy.sh
```

`deploy.sh` checks every PHP and JSON file first and copies nothing if one fails. It then:
- copies the app to `/var/www/html/jimscan`, keeping any `favorites*.ini` already there
- creates `/etc/jimscan` (root:www-data) for the database, cache and settings
- installs the Apache access rule and **reloads** Apache. It never restarts it.
- installs the status collector `/usr/local/lib/jimscan/jimscan-collect.py`, run every 30 s by `jimscan-collect.timer`. It's read-only, apart from its status file and the stats cache.

It never touches Asterisk, the radio interface, AMI or the network configuration. Run it again any time to update. Your database, favorites and settings are kept.

An Apache message like `AH00558: Could not reliably determine the server's fully qualified domain name` is harmless. To silence it, add `ServerName <your-pi-name>` to the Apache configuration.

## 4. First run

1. Open `http://<your-pi>/jimscan/` and create the admin account. It is separate from AllScan's.
2. Add favorites from the Scan page, or copy `favorites*.ini` files into `/var/www/html/jimscan/`. The format is AllScan's: see [ALLSCAN-README.md](ALLSCAN-README.md).
3. Optional: in **Logbook → Settings** (Admin), enter a QRZ login for QRZ lookups (HamDB is used otherwise). The password is stored only on the Pi, in `/etc/jimscan/secrets.ini`, and is never sent to the browser.
4. Optional: on the **Commands** page, an Admin can edit the command templates. Until then, your Allmon3 templates (`/etc/allmon3/web.ini`) or the bundled defaults are used.

## Permissions

JimScan uses AllScan's users and permission levels (Cfgs → Users), with two stricter rules:

| Page | Who can use it |
|---|---|
| Scan, Nets, Status | As in AllScan: viewing needs Read-Only and connect buttons need Read/Modify, from the user's level or Public Permission. |
| Logbook | A logged-in user with Read/Modify or higher. |
| Commands | A logged-in user with Full or higher. Only an Admin can edit templates. |

The Logbook and Commands pages never work for logged-out visitors, whatever Public Permission is set to.

## Updating

```
cd ~/projects/jimscan
git pull
sudo ./deploy.sh
```

**From AllScan:** JimScan tracks AllScan as a second remote, `upstream`:

```
git remote add upstream https://github.com/davidgsd/AllScan   # once
git fetch upstream && git merge upstream/main
sudo ./deploy.sh
```

Do **not** use AllScan's web updater on a JimScan install. It has been removed from JimScan because it would replace JimScan with plain AllScan.

## Where things are

| What | Where |
|---|---|
| Web app | `/var/www/html/jimscan/` |
| Database (users, settings, logbook) | `/etc/jimscan/jimscan.db` |
| QRZ login | `/etc/jimscan/secrets.ini` |
| Command templates / command log | `/etc/jimscan/commands.ini`, `/etc/jimscan/commands.log` |
| Stats and lookup cache | `/etc/jimscan/cache/` |
| Status snapshot | `/run/jimscan/status.json` |
| Collector | `/usr/local/lib/jimscan/jimscan-collect.py`, `jimscan-collect.{service,timer}` |
| Access rule | `/etc/apache2/conf-available/jimscan.conf` |

**Backups:** copy `/etc/jimscan/` (the logbook is in `jimscan.db`), or use **Logbook → Export ADIF**.

## Removing JimScan

```
sudo a2disconf jimscan && sudo systemctl reload apache2
sudo systemctl disable --now jimscan-collect.timer
sudo rm -rf /var/www/html/jimscan /usr/local/lib/jimscan /etc/systemd/system/jimscan-collect.*
sudo rm /etc/apache2/conf-available/jimscan.conf
# Only if you also want to delete the logbook and settings:
sudo rm -rf /etc/jimscan
```

AllScan and Allmon3 are not affected.
