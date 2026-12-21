# JimScan roadmap

Where JimScan is headed, roughly in order. Each milestone ends with a **Done when** line, so it's clear when it ships. Plans change with what users run into, so ideas and pushback are welcome in [issues](https://github.com/sinetec6969/jimscan/issues).

**Ground rules for every milestone:**
- Nothing connects, transmits, disconnects or changes the node unless a person sets it up and confirms it.
- Directed nets are respected: anything automatic only *monitors*.
- Polling stays gentle. stats.allstarlink.org allows about 30 requests a minute per address, and we stay well under that.
- No build step and no heavy dependencies: PHP, plain JavaScript and CSS, and a small Python collector. It has to stay light on a Pi.
- AllScan stays mergeable. New features go in new files.

---

## v0.3: Easy setup ✅ (built; waiting on a fresh-Pi install test)

*Goal: another ham can install JimScan without editing code.*

**Status:** all items below are built and tested on the development station, and CI runs on every push. The last step, an install on a fresh ASL3 Pi, hasn't been done yet. If you try it, please report how it went.

- ✅ **Station page** (Admin only) for what used to be hard-coded:
  - radio interface USB IDs (`USB_DEVICES` in `tools/jimscan-collect.py`)
  - display time zone (`TZ` in `js/nets.js`)
  - home LAN ranges allowed to reach `/jimscan/` (`conf/jimscan-apache.conf`)
  - which services appear on the Status page

  The settings are saved to `/etc/jimscan/settings.json`, which the collector and pages read. The Apache access rule is still written by `deploy.sh` (it needs root), but from the saved settings, so nobody edits the conf file by hand. The first deploy fills in the home network and time zone by itself.
- ✅ **USB autodetect**: offer the radio interfaces found by `lsusb` (CM108/CM119 audio, CH340/FTDI serial) as one-click choices.
- ✅ **One-line installer** (`install.sh`): checks for ASL3, Apache, PHP modules, Python 3, rsync and git, clones the repo and runs `deploy.sh`. It asks no settings questions, because they're detected or set on the Station page.
- ✅ **Uninstaller** that removes the app, the Apache rule and the collector, and asks before deleting `/etc/jimscan` (it holds the logbook).
- ✅ **GitHub Actions CI** on every push and pull request: `php -l` on every PHP file, `node --check` on every script, Python and shell syntax checks, JSON checks, and the test suites `tests/netsched.test.js`, `tests/logbook.test.php`, `tests/syscmds.test.php` and `tests/settings.test.php`.

**Done when:** a fresh ASL3 Pi goes from `curl … | bash` to a working JimScan without opening an editor, and CI is green.

## v0.4: Alerts and net auto-tune ✅ (built; waiting on a real net and a real DST change)

*Goal: the station tells you when something matters, and catches your nets for you.*

**Status:** built and tested with simulated clocks, a fake ntfy server and a fake Asterisk, including the March 2027 change. Not yet seen on air: a real auto-monitored net, and a real daylight-saving change (the next US one is March 14, 2027). Pushover isn't done; ntfy covers it for now.

- ✅ **Notifications** through [ntfy](https://ntfy.sh) (free, no account; self-hosting works too), with Pushover as an option. The collector sends them, so they work with no browser open. Triggers, each of which can be turned on or off:
  - the node is no longer registered, or the network stops seeing it
  - Pi CPU temperature is high, or undervoltage or throttling is happening now
  - a monitored service stops (Asterisk, Tailscale, …)
  - the node database (astdb) is stale
  - "Net starts in 10 minutes" for the nets you follow

  Each alert is rate-limited and sends a single "recovered" message when things are fine again.
- ✅ **Follow a net** with a ☆ on the Nets page. Followed nets get reminders, and a **mine only** switch shows just your nets.
- ✅ **Auto-monitor a net**: one button creates entries in AllScan's existing scheduler (`include/scheduleUtils.php`, `astapi/schedule.php`): **monitor** at the start, **disconnect** at the published end. It never transceives, so you join a directed net deliberately. It also never interrupts your own links: it skips the start if you're already linked, and at the end disconnects only a link it started that is still monitor-only.
- ✅ **Daylight-saving resync**: the scheduler runs on local time, but many nets are published in UTC and move an hour twice a year. JimScan re-times its own schedule entries every minute from the net schedule, and leaves entries you made by hand alone.

**Done when:** a followed net sends a reminder, gets monitored at its start and disconnected at its end, and does the same at the right local time after a daylight-saving change.

## v0.5: Logbook upgrades ✅ (built; waiting on a real QRZ Logbook upload)

*Goal: the logbook works as a real station log.*

**Status:** built and tested against a fake QRZ server. Not yet tried with a real QRZ Logbook key. QRZ Logbook needs a band on each contact, so AllStar contacts need one: a **Default band** setting fills it in on new contacts. The TQSL command-line stretch goal isn't done.

- ✅ **The right callsign on hubs.** The Log link pre-fills the *node owner's* call, which is wrong on a busy hub. The form will ask who you actually worked, and show the node owner as a hint.
- ✅ **QRZ Logbook upload** with your QRZ Logbook API key, stored server-side like the QRZ login. Each contact shows whether it was uploaded, and failures can be retried.
- ✅ **LoTW:** an export ready for TQSL signing, with direct RF contacts only (ARRL awards don't count contacts made through repeaters or internet links such as AllStar and EchoLink, so those are left out). A stretch goal is signing and uploading with the TQSL command line on the Pi.
- ✅ **Stats:** contacts by band, mode, state and grid. Nets checked into, per net, linked to the Nets page.
- ✅ **Quick net check-in logging**: from an "On now" net card, log a check-in with the net's node and name filled in.

**Done when:** a contact made through a hub is logged under the right call and uploads to QRZ Logbook in one click.

## v0.6: History and graphs ✅ (built; filling up from the first deploy)

*Goal: see trends, not just "now".*

**Status:** built and tested with simulated data and the live stats cache. History starts at the first deploy of v0.6, so the charts fill in over the following week. The database is in its own folder, `/etc/jimscan/history/`, because the collector's sandbox may write only there, not to the rest of `/etc/jimscan` (logbook, secrets).

- ✅ The collector keeps a small history in `/etc/jimscan/history/history.db` (SQLite; that folder is added to the unit's `ReadWritePaths`) every 5 minutes:
  - CPU temperature, throttling
  - registration
  - link count and keyed time

  It keeps 30 days.
- ✅ **Sparklines on the Status cards**, drawn as plain SVG with no chart library, plus full 7- and 30-day charts and a per-day table.
- ✅ **Net activity**: during each net's time slot, record the hub's link count and keyed time. This shows which nets are busiest and whether a net was actually held, which also flags schedules that may be out of date. Hubs of nets on the air are refreshed first in the shared stats cache (about every 4 minutes), within the same request budget as before. On a busy hub, "active" means the hub was in use, not always the net itself.
- ✅ **Uptime report**: how much of the last 7 and 30 days the node was registered and reachable.

**Done when:** the Status page shows a week of temperature and registration at a glance, and the Nets page marks nets that didn't run.

## v0.7: DMR hotspot status ✅ (built; tested on one Pi-Star 4.2.3)

*Goal: see the station's Pi-Star DMR hotspot at a glance, next to the AllStar node.*

**Status:** built and tested with fixtures copied from Pi-Star 4.2.3's real markup, and against a live Pi-Star on BrandMeister. Not yet tried: other Pi-Star versions, WPSD, or DMRGateway with several networks.

- ✅ **Station page:** turn the hotspot on, enter the Pi-Star's address (suggested from the tailnet) and press **Test**, which finds the DMR ID and the BrandMeister hotspot ID and checks that BM knows it. The address must be on the home LAN or tailnet, the same rule in PHP and Python (`tests/settings.test.php`).
- ✅ **Collector** (`tools/jimscan_dmr.py`): reads the Pi-Star's dashboard fragments every 30 s (modes, DMR network, modem, frequency, last heard, local RF), BrandMeister's API every 60 s (status, master, last heard, talkgroups), and BM's talkgroup names once a day. Read-only; nothing is installed on the hotspot.
- ✅ **BrandMeister is the source of truth for talkgroups.** Pi-Star 4.2's own BM panel asks a retired API and shows "None" while talkgroups are linked.
- ✅ **Scan page strip** above Connection Status: green / yellow / red, BM master, talkgroups with names, last heard, a live "▶ CALL on TG" while someone is transmitting. Tap for details.
- ✅ **Status page card**, counted in the overall status.

**Done when:** the Scan page shows the hotspot's master, talkgroups and last heard, and turns red within a minute when the Pi-Star or its BM link goes down.

**Ground rule for everything DMR:** like the AllStar node, nothing changes the hotspot or its BrandMeister talkgroups unless a logged-in user with enough permission clicks it and confirms it, and every change is logged.

## v0.8: Talkgroups (BrandMeister)

*Goal: change talkgroups from JimScan instead of BM SelfCare.*

- A BrandMeister API key, stored write-only in `secrets.ini` like the QRZ password.
- A **DMR** page: add and remove static talkgroups (slot 0 on a simplex hotspot), drop dynamic ones, drop the auto-static one. Favorite talkgroups with names.
- Every change asks first, needs Full permission and is logged to `/etc/jimscan/dmr.log`.

**Done when:** a static talkgroup is added and removed from a phone, and the strip shows it within a minute.

## v0.9: DMR history, alerts and logbook

*Goal: the hotspot gets what the node already has. No new access is needed.*

- History: Pi-Star reachable, BM connected and the linked talkgroup, every 5 minutes, plus talkgroup activity.
- Alerts: "hotspot offline" and "lost BrandMeister", with the same once-on, once-off rules as the node's.
- Logbook: **✎ Log** on a last-heard row, saved as ADIF `MODE=DIGITALVOICE SUBMODE=DMR` with the band from the hotspot's frequency.

## v0.10: Hotspot control

*Goal: restart or reboot the hotspot without SSHing in.*

- JimScan makes its own SSH key. On the Pi-Star, `authorized_keys` pins it to one command (`/usr/local/sbin/jimscan-agent`), from JimScan's address only, with no shell, port forwarding or agent forwarding. The agent understands only `status`, `restart mmdvmhost|dmrgateway` and `reboot`.
- The Station page walks through the one-time setup on the Pi-Star (`rpi-rw`, paste the key).
- Pi-Star health on the Status page: temperature, disk, uptime, services, and the MMDVMHost log in UTC.
- Check that `pistar-update` leaves the agent alone.

## v0.11: Hotspot config

*Goal: the few settings that matter, without Pi-Star's long config page. Riskiest, so last.*

- Only a fixed list of fields: frequency, color code, BM master, latitude and longitude, and modes.
- A diff and a confirmation before applying, a backup first, and validation (frequency inside the band and the modem's range).
- After applying: if the DMR network isn't back within 60 s, the old config is restored by itself.

## Maybe: a new name

Once JimScan covers the DMR side too, "scan" undersells it. A rename would change the display name and the repo, and keep `/jimscan/` and `/etc/jimscan` working so bookmarks, home-screen icons and installs don't break.

## Ongoing: giving back to AllScan

JimScan wouldn't exist without AllScan. Fixes that help every AllScan user should live there, not only here. We'll ask NR9V first whether he wants them, then send each as its own small pull request to [davidgsd/AllScan](https://github.com/davidgsd/AllScan):

- **Missing `keytime` warning:** `stats/stats.php` logs a PHP warning for nodes whose stats have no `keytime`.
- **Shared stats cache:** a server-side cache of stats.allstarlink.org responses, plus filling the favorites table in one request at page load. It's faster for users and gentler on the ASL API.
- **Cache-busting `?v=` on `main.js`**, so browsers pick up a new `main.js` after an update.

Features that only make sense in JimScan (the Nets, Status, Logbook and Commands pages) stay in the fork.

## Ideas (not scheduled)

Good ideas waiting for a reason or a volunteer:

- More than one local node on the same Pi.
- HTTPS through `tailscale serve`, for a trusted certificate on the tailnet.
- EchoLink and DMR/BrandMeister bridge awareness, showing which talkgroup a bridged hub carries.
- Other DMR networks (TGIF, FreeDMR) and WPSD, alongside BrandMeister and Pi-Star.
- An in-browser web transceiver, to listen and talk from the phone.
- Importing and updating net schedules from net directories, with a human review step.
- Translations.

Have one? [Open an idea issue](https://github.com/sinetec6969/jimscan/issues/new/choose).
