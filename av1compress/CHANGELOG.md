# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- New interface with overview, folders, queue and settings
- Folder picker that shows how many videos a folder holds, and progress for every watched folder
- Statistics: space saved in total and per day, time left, the videos that saved the most
- Automation: working hours, waiting time for new videos, smallest size, notification when everything is done
- Button to look for new videos right away
- Language switch in the app: English, German, Russian

### Changed

- Settings are saved as soon as you change them; replacing the originals asks first
- Failed videos disappear from the list when the file is gone

## 0.14.0-beta.1 - 2026-12-31

### Added

- Sound check of every compressed file: no sound track, silent, damaged, or in a format that web browsers cannot play
- Optional second sound track in AAC stereo for web browsers, also for files that are already compressed

### Fixed

- Disabling the app no longer deletes its queue. Nextcloud runs uninstall steps on disabling too, so the app stopped working when it was enabled again

## 0.13.0-beta.1 - 2026-12-31

First public beta.

### Added

- "Compress to AV1" in the Files menu for videos and folders
- Watched folders, queue with progress, pause, cancel and retry
- Sample test that skips videos with little or no saving
- Checks of every result: length, tracks, sync, clean decoding and picture
- Optional replacement of originals, which move to the trash bin
- Worker with automatic choice between Intel Quick Sync, NVIDIA NVENC, VA-API and, if allowed, the processor
- English, German and Russian
