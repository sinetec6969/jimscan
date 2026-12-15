#!/bin/bash
# Remove JimScan from this Pi: the web app, its Apache access rule and the status collector.
# Run: sudo ./uninstall.sh
# The logbook, users and settings in /etc/jimscan are kept unless you answer yes (default no).
# AllScan, Allmon3, Asterisk and the radio interface are not touched. This git folder is left as it is.
set -euo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Run with sudo: sudo ./uninstall.sh"; exit 1; }

echo "This removes JimScan: /var/www/html/jimscan, its Apache rule and the jimscan-collect timer."
read -r -p "Continue? [y/N] " a
[[ "${a:-N}" =~ ^[Yy] ]] || { echo "Nothing removed."; exit 0; }

if [ -f /etc/apache2/conf-enabled/jimscan.conf ] || [ -f /etc/apache2/conf-available/jimscan.conf ]; then
  a2disconf -q jimscan 2>/dev/null || true
  rm -f /etc/apache2/conf-available/jimscan.conf /etc/apache2/conf-available/jimscan.conf.prev
  apache2ctl configtest && systemctl reload apache2
fi
systemctl disable --now jimscan-collect.timer 2>/dev/null || true
systemctl stop jimscan-collect.service 2>/dev/null || true
rm -f /etc/systemd/system/jimscan-collect.service /etc/systemd/system/jimscan-collect.timer
systemctl daemon-reload
rm -rf /usr/local/lib/jimscan /run/jimscan /var/www/html/jimscan
echo "Removed the JimScan web app, Apache rule and collector."

if [ -d /etc/jimscan ]; then
  echo
  echo "/etc/jimscan holds the logbook, JimScan users, settings, command templates and caches."
  read -r -p "Delete it too? This cannot be undone. [y/N] " a
  if [[ "${a:-N}" =~ ^[Yy] ]]; then
    rm -rf /etc/jimscan
    echo "Deleted /etc/jimscan."
  else
    echo "Kept /etc/jimscan (a later install will reuse it)."
  fi
fi
