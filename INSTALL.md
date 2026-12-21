# Installing JimScan

JimScan installs next to AllScan and Allmon3 and changes neither. It lives at `/jimscan/`, with its own database, logins and favorites.

## Requirements

- **AllStarLink 3** on Debian 12 or 13. It's developed on a Raspberry Pi 5, Debian 13, ASL3 3.19.
- **Apache 2.4 with PHP 8**, including `php-sqlite3` and `php-curl`. Already present if AllScan or Allmon3 runs on the node.
- **Python 3** and **rsync**.
- A working **Asterisk Manager (AMI)** login in `/etc/asterisk/manager.conf`. JimScan finds it the same way AllScan does.
- Optional: **Tailscale**, to reach JimScan from your phone away from home.

HamVOIP and Pi models other than the Pi 5 are untested. Reports are welcome.

## Quick install

As your normal user (not root):

```
curl -fsSL https://raw.githubusercontent.com/sinetec6969/jimscan/main/install.sh | bash
```

[`install.sh`](install.sh):
- checks that this is an AllStarLink 3 node
- checks for Apache, PHP 8 (sqlite3, curl), Python 3, rsync and git, and offers to `apt-get install` anything missing
- clones JimScan into `~/jimscan` (set `JIMSCAN_DIR` to change), or updates it if it's already there
- runs `sudo ./deploy.sh`

It doesn't install or change AllStarLink, Asterisk, AllScan, Allmon3, the radio interface or the network. Prefer to see each step? The manual steps below do the same thing.

## 1. Get the code (manual install)

```
git clone https://github.com/sinetec6969/jimscan.git ~/jimscan
cd ~/jimscan
```

## 2. Station settings

There's nothing to edit before deploying. On the first deploy, JimScan detects:
- your **home network**: the private networks the Pi is on, e.g. `192.168.1.0/24`
- your **time zone**: the Pi's own setting

After deploying, an Admin can change everything on the **Station** page:

| Setting | What it does |
|---|---|
| Radio interface | The USB chips the Status page checks for. Devices attached now are listed, and likely radio chips (C-Media CM1xx audio, CH340 / FTDI / CP210x serial, AIOC) are marked, so you pick them with **Add**. The default is a SHARI (`0d8c:0012`, `1a86:7523`). |
| Time zone | The zone the Nets page shows times in. Nets keep their own published zones. |
| Services | The systemd units shown on the Status page. |
| DMR hotspot | Optional. Turn it on, enter your Pi-Star's address (`pi-star`, `pi-star.local`, its tailnet name or a private IP; hotspots on your tailnet are suggested) and press **Test**: it finds the DMR ID and BrandMeister hotspot ID and checks that BrandMeister knows the hotspot. JimScan only reads the Pi-Star's dashboard and BrandMeister's public API, and nothing is installed or changed on the hotspot. |
| Alerts | Push notifications through [ntfy](https://ntfy.sh): the server (ntfy.sh or your own), a topic name that's hard to guess (the **Random** button makes one), an optional access token, and which problems to report. **Send a test alert** checks it before you save. The token is never sent back to the browser. |
| Home network access | The private LAN ranges allowed to reach `/jimscan/`. Your tailnet (`100.64.0.0/10`) and the Pi itself are always allowed, and public ranges are refused. Changing who can reach JimScan needs root, so a LAN change takes effect at the next `sudo ./deploy.sh`. The page shows when one is pending. |

Settings are stored in `/etc/jimscan/settings.json`, with the previous version kept as `settings.json.bak`.

## 3. Deploy

```
sudo ./deploy.sh
```

`deploy.sh` checks every PHP and JSON file first and copies nothing if one fails. It then:
- copies the app to `/var/www/html/jimscan`, keeping any `favorites*.ini` already there
- creates `/etc/jimscan` (root:www-data) for the database, cache and settings
- on the first deploy, creates `/etc/jimscan/settings.json` with your detected home network and time zone
- writes the Apache access rule from those settings and **reloads** Apache. It never restarts it.
- installs the status collector `/usr/local/lib/jimscan/jimscan-collect.py`, run every 30 s by `jimscan-collect.timer`. It's read-only, apart from its status file and the stats cache.

It never touches Asterisk, the radio interface, AMI or the network configuration. Run it again any time to update. Your database, favorites and settings are kept. If Apache rejects the new access rule, the previous rule is put back and Apache isn't reloaded.

An Apache message like `AH00558: Could not reliably determine the server's fully qualified domain name` is harmless. To silence it, add `ServerName <your-pi-name>` to the Apache configuration.

## 4. First run

1. Open `http://<your-pi>/jimscan/` and create the admin account. It is separate from AllScan's.
2. On the **Station** page, add your radio interface's USB chips, and check the time zone and home network. Then **Save**.
3. Add favorites from the Scan page, or copy `favorites*.ini` files into `/var/www/html/jimscan/`. The format is AllScan's: see [ALLSCAN-README.md](ALLSCAN-README.md).
4. Optional: in **Logbook → Settings** (Admin), enter a QRZ login for QRZ lookups (HamDB is used otherwise). To upload to **QRZ Logbook**, also enter its API key (QRZ.com: My Logbook → Settings → API) and click **Test the key**. QRZ Logbook needs a band on each contact, and AllStar contacts don't have one, so set a **Default band** (for example your node radio's band) to fill it in on new contacts. The password and key are stored only on the Pi, in `/etc/jimscan/secrets.ini`, and are never sent to the browser.
5. Optional: on the **Commands** page, an Admin can edit the command templates. Until then, your Allmon3 templates (`/etc/allmon3/web.ini`) or the bundled defaults are used.
6. Optional: turn on **Alerts** on the Station page, and ☆ **Follow** your nets on the Nets page to get reminders.
7. Optional: to **auto-monitor** nets, an Admin turns on **Scheduled Connects** on the Cfgs page (AllScan's scheduler, which JimScan uses). Then click ⟳ **Auto-monitor** on a net. The entries show up in the Schedule list on the Scan page, where you can pause or delete them.

### How auto-monitor behaves

- At the net's start, your node **monitors** (receives only) the net's node. If you're already linked to it, that link is left as it is.
- At the net's published end, it disconnects **only that link**, and only if auto-monitor started it and it is still monitor-only. If you switched to transceive to check in, you stay connected. Your other links are never touched.
- The entries are re-timed every minute from the net schedule, so nets published in UTC or another zone stay at the right local time across daylight-saving changes. Entries you paused stay paused.

## Permissions

JimScan uses AllScan's users and permission levels (Cfgs → Users), with two stricter rules:

| Page | Who can use it |
|---|---|
| Scan, Nets, Status | As in AllScan: viewing needs Read-Only and connect buttons need Read/Modify, from the user's level or Public Permission. |
| Logbook | A logged-in user with Read/Modify or higher. |
| Commands | A logged-in user with Full or higher. Only an Admin can edit templates. |
| Follow a net | A logged-in user with Full or higher. |
| Auto-monitor a net | Read/Modify or higher (the same as AllScan's Schedule button), with Scheduled Connects turned on. |
| Station | Admin only. |

The Logbook and Commands pages never work for logged-out visitors, whatever Public Permission is set to.

## Updating

```
cd ~/jimscan && git pull && sudo ./deploy.sh
```

Or run the one-line installer again: it updates an existing clone.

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
| Station settings (incl. alerts, followed nets) | `/etc/jimscan/settings.json` (mode 660: it may hold the ntfy token) |
| Schedule (AllScan's, with auto-monitor entries) | `/etc/jimscan/schedule.json`; links auto-monitor started: `/etc/jimscan/netauto.json` |
| Alert state | `/run/jimscan/alerts.json` (cleared at reboot) |
| History (30 days of samples, net activity) | `/etc/jimscan/history/history.db` (written only by the collector) |
| QRZ login and QRZ Logbook API key | `/etc/jimscan/secrets.ini` |
| Command templates / command log | `/etc/jimscan/commands.ini`, `/etc/jimscan/commands.log` |
| Stats and lookup cache | `/etc/jimscan/cache/` |
| Status snapshot | `/run/jimscan/status.json` |
| Collector | `/usr/local/lib/jimscan/jimscan-collect.py`, `jimscan-collect.{service,timer}` |
| Access rule | `/etc/apache2/conf-available/jimscan.conf` |

**Backups:** copy `/etc/jimscan/` (the logbook is in `jimscan.db`), or use **Logbook → Export ADIF**.

## Removing JimScan

```
cd ~/jimscan && sudo ./uninstall.sh
```

It removes the web app, the Apache rule and the collector. Then it asks, defaulting to **no**, before deleting `/etc/jimscan`, which holds the logbook, users and settings. AllScan and Allmon3 are not affected, and the `~/jimscan` folder is left for you to delete.
