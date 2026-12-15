#!/bin/bash
# Deploy JimScan from this repo to /var/www/html/jimscan. Run: sudo ./deploy.sh
#  - lint-checks every PHP file first; nothing is copied if any fails
#  - keeps favorites*.ini, astdb.txt and anything in /etc/jimscan (DB, secrets, schedules)
#  - sets ownership/permissions the way AllScan's installer does (root:www-data, 775/664)
#  - installs the Apache access rule for /jimscan/ (tailnet + LAN + localhost) and reloads Apache
#  - installs/refreshes the status collector (systemd timer)
# Does not touch /var/www/html/allscan, Asterisk, AMI, the radio interface or the network.
set -euo pipefail
SRC="$(cd "$(dirname "$0")" && pwd)"
DEST=/var/www/html/jimscan
DATA=/etc/jimscan
[ "$(id -u)" = 0 ] || { echo "Run with sudo"; exit 1; }

echo "== Lint"
fail=0
while IFS= read -r -d '' f; do
  php -l "$f" >/dev/null 2>&1 || { php -l "$f"; fail=1; }
done < <(find "$SRC" -name '*.php' -not -path '*/.git/*' -print0)
[ $fail = 0 ] || { echo "PHP lint failed; nothing deployed"; exit 1; }
for f in "$SRC"/data/*.json "$SRC"/manifest.webmanifest; do
  [ -e "$f" ] && { python3 -I -m json.tool "$f" >/dev/null || { echo "Bad JSON: $f"; exit 1; }; }
done

echo "== Data dir $DATA"
install -d -o root -g www-data -m 2775 "$DATA" "$DATA/cache" "$DATA/cache/asl"
# Shared stats.allstarlink.org cache: written by the web pages and by the collector (as root)
rm -rf "$DATA/cache/nodestats"   # replaced by cache/asl in v0.1.1
[ -f "$DATA/secrets.ini" ] && chgrp www-data "$DATA/secrets.ini" && chmod 660 "$DATA/secrets.ini"

echo "== Files -> $DEST"
install -d -o root -g www-data -m 775 "$DEST"
rsync -rlt --delete \
  --exclude='.git/' --exclude='.github/' --exclude='.gitignore' --exclude='docs/' --exclude='tools/' --exclude='conf/' \
  --exclude='deploy.sh' --exclude='*.md' --exclude='tests/' \
  --filter='P favorites*.ini' --filter='P astdb.txt' \
  "$SRC"/ "$DEST"/
chown -R root:www-data "$DEST"
find "$DEST" -type d -exec chmod 775 {} +
find "$DEST" -type f -exec chmod 664 {} +
chmod 775 "$DEST"/_tools/*.php 2>/dev/null || true

echo "== Apache access rule"
install -o root -g root -m 644 "$SRC/conf/jimscan-apache.conf" /etc/apache2/conf-available/jimscan.conf
a2enconf -q jimscan
apache2ctl configtest
systemctl reload apache2

if [ -f "$SRC/tools/jimscan-collect.py" ]; then
  echo "== Status collector"
  install -d -o root -g root -m 755 /usr/local/lib/jimscan
  install -o root -g root -m 755 "$SRC/tools/jimscan-collect.py" /usr/local/lib/jimscan/jimscan-collect.py
  install -o root -g root -m 644 "$SRC/tools/jimscan-collect.service" "$SRC/tools/jimscan-collect.timer" /etc/systemd/system/
  systemctl daemon-reload
  systemctl enable --now jimscan-collect.timer
  systemctl start jimscan-collect.service || true
fi

echo "== Done. Open http://$(hostname)/jimscan/ (tailnet) or http://localhost/jimscan/"
