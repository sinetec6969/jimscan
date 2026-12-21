# JimScan

**An AllStarLink node and DMR hotspot dashboard for the Raspberry Pi: scanning, net times, station status and history, a logbook, node commands and your Pi-Star in one phone-friendly page. Built in one long, slightly unhinged stretch of "okay, just one more feature."**

[![License: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg)](LICENSE)
![Version](https://img.shields.io/badge/version-0.7-informational)
[![CI](https://github.com/sinetec6969/jimscan/actions/workflows/ci.yml/badge.svg)](https://github.com/sinetec6969/jimscan/actions/workflows/ci.yml)
![Built on AllScan](https://img.shields.io/badge/built%20on-AllScan-green)
![Coffee](https://img.shields.io/badge/coffee-yes-brown)

![JimScan Scan page: the DMR hotspot strip showing a live call on TG 3100, the node's connection status, favorites with stats, and the color key](docs/screenshots/jimscan-scan.png)

<sub>Scan page, v0.7. More: [DMR details](docs/screenshots/jimscan-dmr.png) · [Nets](docs/screenshots/jimscan-nets.png) · [Status and history](docs/screenshots/jimscan-status.png) · [On a phone](docs/screenshots/jimscan-phone.png) · [Commands](docs/screenshots/jimscan-commands.png)</sub>

## How this happened

It started innocently. I installed [AllScan](https://github.com/davidgsd/AllScan) by David Gleason (NR9V), which is a great way to manage favorites and scan AllStar nodes, and I built myself a favorites list. That should have been the end of it.

Then I wanted to know when the nets were. In *my* time zone. Then I wanted to know if the Pi was cooking itself. Then whether the SHARI was still plugged in, whether the node was still registered, who I'd just talked to, and why I still had to open Allmon3 just to run a command. And I wanted all of it on my phone, over Tailscale, from the couch.

Somewhere around the third pot of coffee it got a name. Somewhere around the fourth it got a roadmap. Then the roadmap got finished, which I'm told is not how roadmaps are supposed to work. Then I looked over at the Pi-Star DMR hotspot sitting next to the node, and the roadmap got longer.

So here's JimScan. It started on one station (KR4BPW: a Pi 5 with a SHARI on ASL3), and I'm sharing it because if you've read this far, you probably want the same thing. It runs **alongside** AllScan at `/jimscan/`, with its own database and logins, so trying it won't disturb your AllScan or Allmon3 setup. Huge thanks to NR9V: none of this exists without AllScan.

## What's in the box

**Scan.** AllScan's favorites and connect controls, same as you know them. But the stats columns (Keyed, Rx%, LCnt) are filled the moment the page opens, from a shared cache a background job keeps warm, instead of crawling in one node at a time like it's dial-up. A color key explains every highlight, because I kept forgetting what yellow meant. Each connected node gets **✎ Log** and **⌘ Cmd** links.

**Nets** ([screenshot](docs/screenshots/jimscan-nets.png)). "On now", "Up next" and a week view. Every net keeps its *published* time zone (UTC, Pacific, Alaska…) and gets converted for you, so daylight saving just works. I tested it against next March's clock change, at an hour when nobody should be thinking about time zones. Each hub shows its live link count. Monitor and Connect ask before doing anything.
- **☆ Follow** a net and your phone reminds you before it starts.
- **⟳ Auto-monitor** has your node listen in (receive only) when the net starts and drop the link when it ends, every week, at the right local time even after the clocks change. It will **never** touch a connection you made yourself. If you jumped on to check in, it leaves you alone.

**Status** ([screenshot](docs/screenshots/jimscan-status.png)). One glance, everything:
- the Pi: temperature, undervoltage, memory and disk
- the radio interface's USB chips
- services
- Tailscale
- your node's AllStarLink registration and public stats
- the DMR hotspot, if you have one
- internet reachability

Plus a health check of your favorites: which ones are active, quiet, or quietly dead.

**History** ([screenshot](docs/screenshots/jimscan-status.png)). The Pi now keeps a diary. Thirty days of CPU temperature, registration, internet and link counts, as charts on the Status page (7 or 30 days, with a per-day table), little trend lines on the cards, and uptime for the last week and month. It also watches each net's hub while the net is on the air. So the Nets page can tell you which nets actually happened, and point out the one that's been dead air two weeks running (its schedule probably changed and nobody told the internet).

**Logbook.** Callsign lookup from HamDB (free) or QRZ (with your login), duplicate warnings, and ADIF and CSV import and export.
- The **✎ Log** link asks who you *actually* worked, because on a hub it's almost never the node's owner. (I learned this the embarrassing way.) The owner is offered as a one-click hint.
- **✎ Log check-in** on a net that's on now fills in the net for you.
- **Upload to QRZ Logbook** in one click, with each contact's status shown and failures easy to retry.
- **Export for LoTW** gives you your direct RF contacts, ready to sign with TQSL.
- **Stats** shows contacts by band, mode, state, grid and year, and every net you've checked into.

**Commands** ([screenshot](docs/screenshots/jimscan-commands.png)). Allmon3-style command templates. Your existing `/etc/allmon3/web.ini` works as it is: `@` is your node, `%` is a connected node. Commands that only look run straight away; anything that changes the node asks first. Everything is logged, so future-you can figure out what 2 AM-you did.

**Station** (Admin). Pick your radio interface from the USB chips that are actually plugged in (no more squinting at `lsusb`), plus the time zone, the services shown on Status, and which home networks may reach JimScan. Only private ranges are accepted, because exposing your node to the open internet at 3 AM is how stories start.

**DMR hotspot** (new in v0.7, [screenshot](docs/screenshots/jimscan-dmr.png)). Got a Pi-Star on the side? A strip at the top of the Scan page shows it at a glance: connected to BrandMeister or not, which talkgroups are linked (static, dynamic, auto-static, with their names), who was just heard, and a live **▶ CALL on TG** while someone's talking. Tap it for the last-heard list, local RF, the modem and frequency. The Status page gets a DMR card too.
- Talkgroups come straight from BrandMeister, because Pi-Star 4.2's own BrandMeister panel asks an API BM has retired and cheerfully says "None" while you're linked to three talkgroups. (I found this out the confusing way.)
- It's read-only, and nothing is installed on the hotspot: JimScan reads the Pi-Star's dashboard over your LAN or tailnet. Turn it on and press **Test** on the Station page, and it finds the hotspot ID by itself.
- Managing talkgroups and the hotspot from JimScan is next on the roadmap.

**Alerts.** Push notifications through [ntfy](https://ntfy.sh) (free, no account) when:
- the node drops its registration
- the Pi runs hot or is short on power
- the radio interface gets unplugged
- a service stops
- a net you follow is about to start

You get one message when a problem starts and one when it clears, sent from the Pi itself, so no browser needs to be open. It's capped so it can't blow up your phone at night.

**Look.** Dark and light themes, works on a phone ([screenshot](docs/screenshots/jimscan-phone.png)), and has an icon for your home screen.

## Project status

**v0.7, and honest about it.** It runs every day on one station, and every feature has automated tests that run on GitHub with each push (that green badge up top). What hasn't happened yet:
- an install on a brand-new Pi
- a real auto-monitored net through a real daylight-saving change (the next US one is March 14, 2027)
- a real QRZ Logbook upload, instead of one to a fake QRZ I set up to test against
- other hardware: a Pi 4, other radio interfaces, or HamVOIP
- a Pi-Star other than 4.2.3, or WPSD

Expect rough edges, and please tell me about them. I'll probably be up.

## Quick start

On an AllStarLink 3 node, as your normal user:

```
curl -fsSL https://raw.githubusercontent.com/sinetec6969/jimscan/main/install.sh | bash
```

The installer checks for what JimScan needs (and asks before installing anything missing), downloads it to `~/jimscan`, and deploys it. It works out your home network and time zone by itself, so no config files need editing. Then:
1. Open `http://<your-pi>/jimscan/` and create the admin account.
2. Pick your radio interface on the **Station** page.
3. Go make coffee. You've earned it.

See **[INSTALL.md](INSTALL.md)** for the details, permissions, updates and removal (yes, there's an uninstaller, and it asks before deleting your logbook).

## The roadmap (finished, somehow, and then I found the DMR hotspot)

Details for each milestone are in **[ROADMAP.md](ROADMAP.md)**.

| Milestone | What it brings |
|---|---|
| **v0.3: Easy setup** ✅ | The Station page instead of editing files, a one-line installer and an uninstaller, and automatic tests on GitHub |
| **v0.4: Alerts and net auto-tune** ✅ | Phone notifications (node down, Pi too hot, "your net starts in 10 minutes"), and one click to monitor a net automatically when it starts |
| **v0.5: Logbook upgrades** ✅ | Logging the actual station's call on hubs, upload to QRZ Logbook, LoTW export, and contact stats |
| **v0.6: History and graphs** ✅ | Trends for temperature, links and registration, and which nets were busiest |
| **v0.7: DMR hotspot status** ✅ | A Pi-Star strip on the Scan page: BrandMeister connection, talkgroups, last heard |
| **v0.8: Talkgroups** | Add and drop BrandMeister talkgroups from JimScan |
| **v0.9: DMR history, alerts and logbook** | Hotspot trends, "hotspot offline" alerts, log DMR contacts |
| **v0.10: Hotspot control** | Restart the hotspot's services or reboot it, through a locked-down SSH key |
| **v0.11: Hotspot config** | Frequency, color code, master, location, with automatic rollback |
| **Ongoing: giving back** | Offering general fixes to AllScan as small pull requests |

What's next is up to whoever shows up. Ideas are in the roadmap: more than one local node, HTTPS via `tailscale serve`, EchoLink and DMR bridge awareness. Or tell me what you want.

## Get involved

- **Try it and tell me what breaks.** [Open an issue](https://github.com/sinetec6969/jimscan/issues/new/choose), especially if you're on different hardware.
- **Fix a net time.** Net schedules change constantly, and a correction with a source link is the single most useful thing anyone can send. There's an issue form for it.
- **Suggest features** or argue with the roadmap. There's a form for that too.
- **Send code.** See [CONTRIBUTING.md](CONTRIBUTING.md) for how it's put together, and the one rule that survived every late night: **nothing changes your node without asking.**

## JimScan and AllScan

JimScan follows AllScan closely. I merge AllScan's updates, and JimScan's changes to AllScan's own files are kept small and marked `// JimScan`. When a fix would help every AllScan user, it goes back to NR9V as a pull request instead of living only in the fork. AllScan's original README, with its favorites, configuration and FAQ docs, is in [ALLSCAN-README.md](ALLSCAN-README.md).

## Credits and license

JimScan is a fork of [AllScan](https://github.com/davidgsd/AllScan), © David Gleason (NR9V). Like AllScan, it's licensed under the [GNU GPL v3](LICENSE). If you share or modify it, please keep the license and the credit to AllScan.

Command templates follow [Allmon3](https://github.com/AllStarLink/Allmon3)'s format. Callsign data comes from [HamDB](https://hamdb.org) and [QRZ](https://www.qrz.com), node statistics from [stats.allstarlink.org](https://stats.allstarlink.org), and DMR status from your own [Pi-Star](https://www.pistar.uk) dashboard and the [BrandMeister](https://brandmeister.network) API.

73 de KR4BPW. Going to bed now. Probably.
