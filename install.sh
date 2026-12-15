#!/bin/bash
# JimScan installer. Run as your normal user on an AllStarLink 3 node:
#
#   curl -fsSL https://raw.githubusercontent.com/sinetec6969/jimscan/main/install.sh | bash
#
# It checks for what JimScan needs, offers to apt-install missing packages, clones (or updates) JimScan
# into ~/jimscan (set JIMSCAN_DIR to change), then runs sudo ./deploy.sh. It does not install or change
# AllStarLink, Asterisk, AllScan, Allmon3, the radio interface or the network.
# Station settings (radio USB IDs, time zone, home LAN) are set afterwards on the Station page.

main() {
	set -euo pipefail
	local repo="${JIMSCAN_REPO:-https://github.com/sinetec6969/jimscan.git}"
	local dir="${JIMSCAN_DIR:-$HOME/jimscan}"
	local tty=/dev/tty
	say() { printf '\n== %s\n' "$*"; }
	die() { printf '\nJimScan install stopped: %s\n' "$*" >&2; exit 1; }
	ask() { # ask "question" default(Y/N) -> 0 for yes
		local a
		[ -r "$tty" ] || return 1
		read -r -p "$1 [$2] " a < "$tty" || return 1
		a="${a:-$2}"
		[[ "$a" =~ ^[Yy] ]]
	}

	say "Checking this system"
	[ -f /etc/debian_version ] || die "JimScan needs Debian (AllStarLink 3)."
	command -v asterisk >/dev/null || [ -x /usr/sbin/asterisk ] || die "Asterisk not found. Install AllStarLink 3 first: https://allstarlink.github.io"
	[ -f /etc/asterisk/rpt.conf ] || die "/etc/asterisk/rpt.conf not found. Is this an AllStarLink 3 node?"
	command -v sudo >/dev/null || die "sudo is needed to deploy."

	local need=()
	command -v apache2ctl >/dev/null || need+=(apache2)
	command -v php >/dev/null || need+=(php libapache2-mod-php)
	if command -v php >/dev/null; then
		php -r 'exit(PHP_MAJOR_VERSION >= 8 ? 0 : 1);' || die "PHP 8 or newer is needed (found $(php -r 'echo PHP_VERSION;'))."
		php -m | grep -qi '^sqlite3$' || need+=(php-sqlite3)
		php -m | grep -qi '^curl$' || need+=(php-curl)
	else
		need+=(php-sqlite3 php-curl)
	fi
	command -v python3 >/dev/null || need+=(python3)
	command -v rsync >/dev/null || need+=(rsync)
	command -v git >/dev/null || need+=(git)

	if [ ${#need[@]} -gt 0 ]; then
		echo "Missing packages: ${need[*]}"
		if ask "Install them with apt now?" Y; then
			sudo apt-get update
			sudo apt-get install -y "${need[@]}"
		else
			die "install them with: sudo apt-get install ${need[*]}"
		fi
	else
		echo "   Apache, PHP $(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;') (sqlite3, curl), Python 3, rsync and git are present."
	fi

	if [ -d "$dir/.git" ]; then
		say "Updating $dir"
		git -C "$dir" pull --ff-only || die "could not update $dir (local changes?). Update it by hand, then run: cd $dir && sudo ./deploy.sh"
	elif [ -e "$dir" ]; then
		die "$dir exists but is not a JimScan clone. Set JIMSCAN_DIR to another folder."
	else
		say "Downloading JimScan to $dir"
		git clone "$repo" "$dir"
	fi

	say "Deploying (sudo ./deploy.sh)"
	cd "$dir"
	sudo ./deploy.sh

	local host
	host=$(hostname)
	cat <<EOF

JimScan is installed.
  1. Open http://$host/jimscan/ (or http://<this Pi's address>/jimscan/) and create the admin account.
     It is separate from any AllScan login.
  2. On the Station page (Admin), pick your radio interface's USB chips, check the time zone and
     home network, and save. If you change the home network, run: cd $dir && sudo ./deploy.sh
  3. Add favorites on the Scan page, or copy favorites*.ini files into /var/www/html/jimscan/.

Update later with: cd $dir && git pull && sudo ./deploy.sh
Remove with:       cd $dir && sudo ./uninstall.sh
EOF
}

main "$@"
