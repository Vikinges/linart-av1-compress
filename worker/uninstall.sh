#!/bin/bash
# SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
# SPDX-License-Identifier: AGPL-3.0-or-later
set -eu
[ "$(id -u)" = 0 ] || { echo "Please run as root"; exit 1; }
systemctl disable --now av1worker || true
work=$(python3 -c 'import json; print(json.load(open("/etc/av1worker.json"))["data_host"].rstrip("/") + "/.av1work")' 2>/dev/null || true)
[ -n "$work" ] && [ -d "$work" ] && rm -rf -- "$work"
rm -f /etc/systemd/system/av1worker.service /etc/av1worker.json
rm -rf /opt/av1worker
systemctl daemon-reload
echo "Worker removed. Your videos were not touched."
