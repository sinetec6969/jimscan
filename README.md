# JimScan

**An AllStarLink node dashboard for the Raspberry Pi: scanning, net times, station status, a logbook and node commands in one phone-friendly page.**

[![License: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg)](LICENSE)
![Version](https://img.shields.io/badge/version-0.6-informational)
[![CI](https://github.com/sinetec6969/jimscan/actions/workflows/ci.yml/badge.svg)](https://github.com/sinetec6969/jimscan/actions/workflows/ci.yml)
![Built on AllScan](https://img.shields.io/badge/built%20on-AllScan-green)

![JimScan Scan page: live connection, favorites with stats, and the color key](docs/screenshots/jimscan-scan.png)

## Why we forked AllScan

[AllScan](https://github.com/davidgsd/AllScan) by David Gleason (NR9V) is a great way to manage favorites and scan AllStar nodes, and JimScan keeps all of it. What we wanted was the *rest* of a station's day in the same place:
- when the nets are, in our own time zone
- whether the Pi, the radio interface and the node registration are healthy
- a log of who we talked to
- the Asterisk commands we used to open Allmon3 for

All of it should work from a phone over Tailscale.

JimScan started on one station (KR4BPW, a Pi 5 with a SHARI on ASL3). We're sharing it because other hams may want the same thing. It runs **alongside** AllScan at `/jimscan/`, with its own database and logins, so trying it doesn't disturb an existing AllScan or Allmon3 install. Thank you to NR9V for AllScan: JimScan wouldn't exist without it.

## What JimScan adds

**Scan.** AllScan's favorites and connect controls work as before. The stats columns (Keyed, Rx%, LCnt) fill in the moment the page opens, from a shared cache that a background job keeps fresh, instead of one node at a time. A color key explains every highlight. Each connected node gets **✎ Log** and **⌘ Cmd** links.

**Nets** ([screenshot](docs/screenshots/jimscan-nets.png)). "On now", "Up next" and a week view. Every net keeps its *published* time zone (UTC, Pacific, Alaska…) and is converted in your browser, so daylight-saving changes just work. Each net's hub shows its live link count, and Monitor/Connect buttons ask before doing anything. **☆ Follow** a net to get a reminder on your phone before it starts. **⟳ Auto-monitor** has your node listen in (receive only) when the net starts and drop the link when it ends, every week, at the right local time even after a daylight-saving change. It never touches a connection you made yourself.

**Status** ([screenshot](docs/screenshots/jimscan-status.png)). Cards for:
- the Pi: temperature, undervoltage, memory and disk
- the radio interface's USB chips
- services
- Tailscale
- your node's AllStarLink registration and public stats
- internet reachability

Below them, a health check of your favorites list (active, quiet, registered or retired).

**History.** The Pi keeps 30 days of history: CPU temperature, registration, internet reachability and links, shown as charts on the Status page (7 or 30 days, with a per-day table), sparklines on the cards, and uptime figures for the last week and month. While each net is on the air, JimScan watches its hub, so the Nets page shows which recent nets were active and flags a net that was quiet the last two times (its schedule may have changed).

**Logbook.** Log contacts with callsign lookup from HamDB (free) or QRZ (with your login). It warns about duplicates, and imports and exports ADIF and CSV. The **✎ Log** link on a connected node asks who you actually worked, because on a hub that's rarely the node's owner (who's offered as a one-click hint). **✎ Log check-in** on a net that's on now fills in the net for you. **Upload to QRZ Logbook** in one click, with each contact's upload status shown and failures easy to retry. **Export for LoTW** gives your direct RF contacts, ready to sign with TQSL. **Stats** shows contacts by band, mode, state, grid and year, and which nets you've checked into.

**Commands** ([screenshot](docs/screenshots/jimscan-commands.png)). Allmon3-style command templates. Your existing `/etc/allmon3/web.ini` templates show up as they are, `@` is your node and `%` is a connected node. Commands that only show information run straight away; anything that changes the node asks first. Every command is logged.

**Station** (Admin). Set the radio interface (attached USB chips are listed, so you pick instead of typing IDs), the time zone, the services shown on Status, and which home networks may reach JimScan. Only private ranges are accepted.

**Alerts.** Push notifications through [ntfy](https://ntfy.sh) (free, no account) when the node drops its registration, the Pi runs hot or is short on power, the radio interface is unplugged, a service stops, or a followed net is about to start. One message when a problem starts and one when it clears, sent from the Pi, so no browser needs to be open.

**Look.** Dark and light themes, a layout that works on a phone, and an icon for your home screen.

## Project status

**Early: v0.6.** It runs every day on one station, and its main features have automated tests. It hasn't been tried on other hardware yet: a Pi 4, other radio interfaces, or HamVOIP. Expect rough edges, and please tell us about them.

## Quick start

On an AllStarLink 3 node, as your normal user:

```
curl -fsSL https://raw.githubusercontent.com/sinetec6969/jimscan/main/install.sh | bash
```

The installer checks for what JimScan needs (and offers to install missing packages), downloads it to `~/jimscan`, and deploys it. It works out your home network and time zone by itself. Then open `http://<your-pi>/jimscan/`, create the admin account, and pick your radio interface on the **Station** page. See **[INSTALL.md](INSTALL.md)** for the details, permissions, updates and removal.

## Where we're headed

Details for each milestone are in **[ROADMAP.md](ROADMAP.md)**.

| Milestone | What it brings |
|---|---|
| **v0.3: Easy setup** ✅ | The Station page instead of editing files, a one-line installer and an uninstaller, and automatic tests on GitHub |
| **v0.4: Alerts and net auto-tune** ✅ | Phone notifications (node down, Pi too hot, "your net starts in 10 minutes"), and one click to monitor a net automatically when it starts |
| **v0.5: Logbook upgrades** ✅ | Logging the actual station's call on hubs, upload to QRZ Logbook, LoTW export, and contact stats |
| **v0.6: History and graphs** ✅ | Trends for temperature, links and registration, and which nets were busiest |
| **Ongoing: giving back** | Offering general fixes to AllScan as small pull requests |

## Get involved

- **Try it and tell us what breaks.** [Open an issue](https://github.com/sinetec6969/jimscan/issues/new/choose), especially if you're on different hardware.
- **Fix a net time.** Net schedules change, and corrections with a source link are the most useful thing anyone can send. There's an issue form for it.
- **Suggest features** or comment on the roadmap. There is an issue form for ideas too.
- **Send code.** See [CONTRIBUTING.md](CONTRIBUTING.md) for how the code is organized and the one rule that matters most: nothing changes your node without asking.

## JimScan and AllScan

JimScan follows AllScan closely. We merge AllScan's updates regularly, and JimScan's changes to AllScan's own files are kept small and marked `// JimScan`. When we fix something that would help every AllScan user, we offer it to NR9V as a pull request rather than keeping it in the fork. AllScan's original README, with its favorites, configuration and FAQ documentation, is in [ALLSCAN-README.md](ALLSCAN-README.md).

## Credits and license

JimScan is a fork of [AllScan](https://github.com/davidgsd/AllScan), © David Gleason (NR9V). Like AllScan, it is licensed under the [GNU GPL v3](LICENSE). If you share or modify it, please keep the license and the credit to AllScan.

Command templates follow [Allmon3](https://github.com/AllStarLink/Allmon3)'s format. Callsign data comes from [HamDB](https://hamdb.org) and [QRZ](https://www.qrz.com), and node statistics from [stats.allstarlink.org](https://stats.allstarlink.org).

73 de KR4BPW
