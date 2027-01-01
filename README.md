<!--
  - SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<p align="center"><img src="docs/linart.png" width="140" alt="LinArt Labs"></p>

# LinArt AV1 Compress

**An app for Nextcloud that makes room on your server: videos are compressed to AV1 on your own graphics card. Nothing leaves your server.**

![Overview with the space saved on a real server](docs/overview.png)

> **Beta.** Tested with an Intel Arc Pro B70 on Nextcloud 35. NVIDIA and AMD are supported but not tested yet. Please [tell us](https://github.com/Vikinges/linart-av1-compress/issues) how it works for you, and keep a backup.

## What it does

- **"Compress to AV1"** in the menu of videos and folders
- **Watched folders**: pick folders in the app, new videos are compressed by themselves
- **Automation**: only at certain hours, after a waiting time, above a size, with a notification when everything is done
- **Statistics**: space saved in total, per day and per folder, and the time left
- **Sample test first**: six short samples predict the saving. Videos that would hardly get smaller are skipped after seconds, not hours
- **Checks every result**: length, audio and subtitle tracks, sound sync, clean decoding, and the picture at three places
- **Sound check**: finds files without sound, with a silent or damaged track, or with sound that web browsers cannot play (AC3, E-AC3, DTS). If you like, a second track in AAC stereo is added; the original sound stays
- **Originals are safe**: they stay where they are until you switch on *Replace the original*. Even then they go to the trash bin
- **Runs without attention**: starts with the server, continues after a crash, gives up on a broken file after three attempts

In our own collection of films and series, videos in H.264 became about half as large. Files that are already H.265 or heavily compressed often gain nothing and are skipped.

## Before you start

- **AV1 does not play everywhere.** Many TVs and phones from before about 2020 cannot show it. Compress one video and try it on your devices first.
- Compression is lossy. The setting *High* is made to look like the original, but it is not bit-identical.
- Space becomes free only when the originals leave the trash bin.

## How it works

The app keeps the queue. A small **worker** service does the encoding and talks to the app through `occ`, so no port is opened and no password is stored. The worker needs:

- Linux with systemd, Python 3 and root rights
- access to the data folder of Nextcloud on a local disk
- a graphics card with AV1 encoding: Intel Arc or Core Ultra, NVIDIA RTX 40 or newer, AMD RX 7000 or newer
- ffmpeg 7 with the matching encoder. We recommend [jellyfin-ffmpeg](https://github.com/jellyfin/jellyfin-ffmpeg/releases), which brings its own drivers for Intel and AMD

Not supported: server-side encryption, external storage, Nextcloud AIO without access to its volume.

## Installation

1. Install the app from the app store, or unpack a release into `custom_apps`, and enable it.
2. On the machine with the graphics card, get the worker and install it:

   ```bash
   git clone https://github.com/Vikinges/linart-av1-compress.git
   cd linart-av1-compress/worker
   sudo bash install.sh
   ```

   The script finds Nextcloud in Docker or in the usual folders. For other setups copy `av1worker.example.json` to `/etc/av1worker.json`, adapt it and run the script again.
3. Open **Administration settings > AV1 Compress**. It should say *Graphics card ready*. Choose a folder there and you are done.

![Folders and automation](docs/folders.png)

### Settings of the worker

| Key in `/etc/av1worker.json` | Meaning |
|---|---|
| `occ` | the command that runs `occ`, as a list |
| `data_host` | the data folder as the worker sees it |
| `data_container` | the same folder as Nextcloud sees it |
| `ffmpeg_dir` | folder with `ffmpeg` and `ffprobe` |
| `encoder` | `auto`, `qsv`, `nvenc`, `vaapi` or `cpu` |
| `allow_cpu` | `true` lets `auto` fall back to the processor. This is slow |
| `min_free_gb` | free space to keep on the disk, default 20 |

**Proxmox:** when the worker runs on the host and Nextcloud in a container, use for example
`"occ": ["pct", "exec", "101", "--", "docker", "exec", "-u", "33", "nextcloud", "php", "occ"]` and add `"owner": 100033` for an unprivileged container.

### Try it without changing anything

```bash
sudo python3 /opt/av1worker/check_estimate.py /path/to/video.mkv
```

prints how much smaller the video would probably become.

### Problems

```bash
journalctl -u av1worker -n 50
```

### Remove

`sudo bash worker/uninstall.sh`, then remove the app in Nextcloud. Videos are not touched.

## Privacy

No telemetry, no external services. Everything stays on your server.

## Development

```bash
npm ci && npm run build   # bundles src/ into av1compress/js/
npm test
```

Parts of this app were written with an AI assistant (Claude) and tested on a real server. Security problems: please write to vladimir@linart.club instead of opening a public issue.

## License

[AGPL-3.0-or-later](av1compress/LICENSE). Made in Bavaria by [LinArt Labs](https://linart.club). The LinArt name and logo are trademarks of LinArt Labs. The licence covers the code and the files, not the use of the name and logo for other products. Nextcloud is a trademark of Nextcloud GmbH, this app is not an official Nextcloud product.
