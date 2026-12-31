#!/bin/bash
# SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
# SPDX-License-Identifier: AGPL-3.0-or-later
# Installs the AV1 worker as a systemd service on the machine with the graphics card.
set -euo pipefail
cd "$(dirname "$0")"
[ "$(id -u)" = 0 ] || { echo "Please run as root: sudo bash install.sh"; exit 1; }
command -v python3 >/dev/null || { echo "python3 is missing"; exit 1; }
command -v systemctl >/dev/null || { echo "systemd is needed"; exit 1; }

ff=""
for d in /usr/lib/jellyfin-ffmpeg "$(dirname "$(command -v ffmpeg || echo /none/x)")"; do
	[ -x "$d/ffmpeg" ] && [ -x "$d/ffprobe" ] && { ff=$d; break; }
done
[ -n "$ff" ] || { echo "ffmpeg is missing. Recommended: jellyfin-ffmpeg7 from https://jellyfin.org (see README)"; exit 1; }

occ=""; host=""; cont=""
if [ -f /etc/av1worker.json ]; then
	echo "Keeping your /etc/av1worker.json"
else
	if command -v docker >/dev/null; then
		for c in $(docker ps --format '{{.Names}}'); do
			if docker exec "$c" test -f /var/www/html/occ 2>/dev/null; then
				cont=$(docker exec -u 33 "$c" php occ config:system:get datadirectory 2>/dev/null | tr -d '\r') || continue
				host=$(docker inspect "$c" --format '{{range .Mounts}}{{.Destination}}|{{.Source}}{{"\n"}}{{end}}' | python3 -c '
import sys
want = sys.argv[1]; best = ""
for line in sys.stdin:
    if "|" in line:
        d, s = line.strip().split("|", 1)
        if (want == d or want.startswith(d.rstrip("/") + "/")) and len(d) > len(best): best, out = d, s + want[len(d):]
print(out if best else "")' "$cont")
				occ="[\"docker\", \"exec\", \"-u\", \"33\", \"$c\", \"php\", \"occ\"]"
				echo "Found Nextcloud in the Docker container: $c"; break
			fi
		done
	fi
	if [ -z "$occ" ]; then
		for p in /var/www/nextcloud /var/www/html/nextcloud /var/www/html /srv/www/nextcloud; do
			[ -f "$p/occ" ] || continue
			u=$(stat -c %U "$p/config/config.php")
			occ="[\"runuser\", \"-u\", \"$u\", \"--\", \"php\", \"$p/occ\"]"
			cont=$(runuser -u "$u" -- php "$p/occ" config:system:get datadirectory); host=$cont
			echo "Found Nextcloud in $p"; break
		done
	fi
	if [ -z "$occ" ] || [ -z "$host" ] || [ ! -d "$host" ]; then
		echo "Nextcloud or its data folder was not found."
		echo "Copy av1worker.example.json to /etc/av1worker.json, adapt it and run this script again."
		exit 1
	fi
	printf '{\n  "occ": %s,\n  "data_host": "%s",\n  "data_container": "%s",\n  "ffmpeg_dir": "%s",\n  "encoder": "auto",\n  "allow_cpu": false\n}\n' "$occ" "$host" "$cont" "$ff" > /etc/av1worker.json
	chmod 600 /etc/av1worker.json
	echo "Wrote /etc/av1worker.json"
fi
install -d /opt/av1worker
install -m 644 av1worker.py check_estimate.py /opt/av1worker/
install -m 644 av1worker.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable av1worker
systemctl restart av1worker
sleep 8
journalctl -u av1worker -n 5 --no-pager -o cat
echo "Done. Status: Nextcloud > Administration settings > AV1 Compress"
