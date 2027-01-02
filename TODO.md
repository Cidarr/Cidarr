# Roadmap

This page lists what is planned for Cidarr and what it can already do today. Planned work is ordered roughly from highest priority down, with related items grouped into sub-tasks. Checked items are done. Plans can change, and there are no dates.

Pages and settings that also exist in Sonarr and Radarr keep the same name, place and behaviour in Cidarr.

Is something missing? [Open an issue](https://github.com/Cidarr/Cidarr/issues).

## Planned

- [x] **Replace the "Direct Play" status** with "Matches Profile". Whether a file can direct play depends on the device that plays it.
- [x] **Queue control and scheduling**
  - [x] Pause and resume the queue.
  - [x] Convert only during the hours you set.
  - [x] Convert the newest imports first, and move any file to the top of the queue.
  - [x] Bulk actions to clear all queued items at once and retry all failed conversions.
- [ ] **Encoding speed and resource control**
  - [x] Hardware encoding on Intel, AMD and NVIDIA. Cidarr uses the processor when hardware encoding fails.
  - [x] Limit the processor threads a conversion may use, and run conversions with a lower priority, so they don't slow down the server.
- [x] **Smaller files with the same quality in every scene**
  - [x] AV1 as a video codec, also with per-scene quality. AV1 files are usually smaller than H.265 files, but fewer devices play them.
- [x] **Media server integration (Jellyfin, Emby and Plex)**
  - [x] Update Jellyfin, Emby and Plex after Cidarr replaces or restores a file.
- [ ] **Notifications** through Discord, Telegram, ntfy, Gotify, Pushover, Apprise, email and webhooks (for failed conversions, health warnings and completed work).
- [ ] **Library safety and storage safeguards**
  - [ ] Detect hardlinked files that are still seeding, show an indicator, and optionally defer or skip converting them so disk usage does not double.
  - [ ] Optional per-profile check to skip replacing the original when the converted file ends up larger (especially useful for Space Saver).
  - [ ] Find and report corrupt files.
- [ ] **Watch folders** that Sonarr and Radarr do not manage.
- [ ] **Statistics** for space saved, files per status and conversions over time.
- [ ] **Reverse proxy, auth and integrations**
  - [ ] A documented public API for status, health, queue and history. Dashboards and monitoring tools such as Homepage, Homarr, Organizr and Uptime Kuma can then read from Cidarr.
  - [ ] A URL base, for reverse proxies that serve Cidarr from a subfolder.
  - [ ] Login through OIDC.
- [ ] **UI and *arr parity**
  - [ ] Live updates over WebSockets. Cidarr falls back to polling when a reverse proxy blocks them.
  - [ ] Tags.
  - [ ] Colour-impaired mode.
  - [ ] A list of keyboard shortcuts in the header menu.
  - [ ] Translations.
- [ ] **Further ideas**
  - [ ] Add a compatible version next to a 4K original instead of replacing it.
  - [ ] Turn image subtitles into text subtitles with OCR instead of dropping them.
  - [ ] Convert on other machines.

## Only on request

These help few people, so they are only built when users ask for them. Want one? [Open an issue](https://github.com/Cidarr/Cidarr/issues).

- [ ] Encode several files at once. One encode already uses most of the processor or graphics card, so this saves little or no time on most servers.
- [ ] A scratch folder on a fast local drive (such as an SSD cache) for temporary encode files before moving to the target volume.
- [ ] Hardware encoding on Rockchip ARM boards, and HDR to SDR on the RK3588. This needs the Mali graphics driver in the Docker image, access to the board's video devices, and someone with an RK3588 board to test it.
- [ ] Hardware encoding through AMF, AMD's own encoder, as an alternative to VAAPI on AMD cards. ffmpeg in the Docker image already supports it, but it also needs AMD's closed-source driver, which users would have to add themselves.
- [ ] Optional film grain synthesis for AV1. The encoder removes the film grain and the player draws similar grain back. Parked after tests on The Matrix: at the same real quality, files were only about 10% smaller, and removing grain also softens skin. If we pick it up again: choose the grain level per scene by measuring the grain, draw the same grain on both pictures before scoring so VMAF can compare them, and keep normal AV1 for scenes where that is smaller.
- [ ] Wait to replace a file while someone is watching it in Jellyfin, Emby or Plex.
- [ ] Show what your media server transcoded recently.
- [ ] Optionally choose a file size per hour of video instead of a quality, for per-scene quality. Cidarr tests some of the scenes and picks the highest quality target that fits the size.

## Maintenance

- [ ] Move to jellyfin-ffmpeg 9.x when it is available. In ffmpeg 7.0 to 8.1, a subtitle track with few lines stops the progress from updating. Cidarr counts frames to work around this, and ffmpeg 9.0 fixes it.
- [x] For developers, add test Jellyfin, Emby and Plex servers and graphics hardware passthrough to the development container.

## Not planned

- Downloading subtitles. Bazarr does this.
- An editor for building your own conversion flows or plugins.
- Choosing files based on what was watched. Cidarr converts files before anyone plays them.

## Done

### Converting files, profiles and tracks

- [x] Check whether each file plays everywhere, and explain every failed check in plain language.
- [x] Leave files alone when they already play everywhere. Cdarr v1 re-encoded everything.
- [x] Fix only the metadata when nothing else is wrong.
- [x] Move the streams to MP4 without re-encoding when only the container is wrong.
- [x] Convert only the audio when the video is fine.
- [x] Repair broken timestamps and remove embedded captions without re-encoding.
- [x] Convert other files to H.264 in MP4. Cidarr deinterlaces, corrects stretched pixels, converts HDR to SDR, and limits video to 1080p and 30 fps.
- [x] Profiles that you can edit, with "Universal", "Modern TV", "Space Saver" and "YIFY" built in.
- [x] Choose MP4 or MKV per profile.
- [x] A different profile for a series or movie, set by hand or through Sonarr and Radarr tags.
- [x] Check the library again when a profile changes.
- [x] Keep 4K and 50 or 60 fps.
- [x] Encode at constant quality (CRF 22), with a maximum bitrate for each resolution.
- [x] Quality settings for the CRF value, the encoding speed and the maximum bitrate for each resolution. You can turn the maximum bitrate off. A slower x264 preset such as `slow` makes files about 10% smaller.
- [x] Optional smart quality. Cidarr encodes short samples, measures perceptual quality with VMAF and picks the CRF value that reaches your target quality.
- [x] Experimental per-scene quality. Cidarr finds the CRF value for every scene separately. This is very slow and only shown with advanced settings on.
- [x] Support for Dolby Vision sources.
- [x] Add a default AAC stereo track for each language, made from the main track and never from the commentary. Keep other AAC, AC3 and EAC3 tracks. Convert DTS, TrueHD, FLAC and PCM.
- [x] Optionally leave audio untouched (100% passthrough in MKV; converts only codecs MP4 cannot hold).
- [x] Optionally drop surround tracks, and keep stereo tracks.
- [x] Optionally remove commentary tracks and accessibility tracks (audio description / impaired).
- [x] Optionally keep or remove specific audio languages, keeping the original audio if no tracks match.
- [x] Keep text subtitles inside the MP4. Drop image subtitles.
- [x] Keep chapters.
- [x] Fix missing and inconsistent language tags.
- [x] Optionally keep one subtitle track per language and drop SDH, commentary and duplicate tracks. Forced subtitles stay.
- [x] Optionally save subtitles as separate files, named the way Bazarr and Jellyfin expect.
- [x] Optionally burn forced image subtitles into the video when Cidarr re-encodes it, so translations of foreign dialogue are not lost.
- [x] Stop players from turning on the first subtitle when no subtitle is marked as default. ffmpeg marks it in MP4 files ([ffmpeg #9867](https://trac.ffmpeg.org/ticket/9867)).
- [x] Command-line tools to inspect or convert a single file (`cidarr:probe`, `cidarr:check`, `cidarr:plan` and `cidarr:convert`).

### Protecting your files and running in the background

- [x] Check for enough disk space before a conversion starts.
- [x] Check that the original did not change during the conversion.
- [x] Verify the new file before it replaces the original. If a check fails, the original stays as it was.
- [x] Replace the original in one step. An optional recycle bin keeps the original.
- [x] Recover after a crash or a container restart (`cidarr:recover-conversions`).
- [x] A queue that encodes one video at a time. A file that keeps its video can run next to it, so it doesn't have to wait. You can cancel a conversion.
- [x] Background jobs and scheduled tasks inside the same container.
- [x] A log for each conversion with the plan, the command and the last 64 KB of ffmpeg output. You can read it in History.

### Sonarr, Radarr and library

- [x] Settings pages for Sonarr and Radarr with a Test button. You can add any number of instances, and the browser never receives their API keys.
- [x] Support for Sonarr v4, Sonarr v5 and Radarr v7. Cidarr detects the API version.
- [x] Webhooks for imports, upgrades, renames and deletes, protected by Cidarr's API key.
- [x] An API key that you can view and regenerate in General settings, and a webhook URL to copy for each connection.
- [x] Remote Path Mappings for setups where Cidarr sees the media at a different path, with a check that the mapping works.
- [x] A rescan in Sonarr or Radarr after Cidarr replaces a file.
- [x] Warn about Sonarr and Radarr settings that conflict with Cidarr, such as media info in file names.
- [x] Sync the full library from Sonarr and Radarr on a schedule, including upgrades and deletes.
- [x] Import an existing library when you first connect, and show the progress.
- [x] Movies and Series pages with table and poster views, sorting, filters, search and a choice of columns.
- [x] Detail pages that show the status of each file, what Cidarr will do and why.
- [x] File details with the video, audio and subtitle tracks, and what Cidarr did to that file before.
- [x] A managed toggle for each series or movie, like the monitored toggle in Sonarr and Radarr.
- [x] A Needs Work page where you can convert or ignore files.
- [x] Edit many movies or series at once.
- [x] A dry-run report that shows what Cidarr would do to your library and how long it would take. It changes nothing.
- [x] An optional setting that makes new imports wait for your approval.

### Web interface and system

- [x] The classic Radarr look, with a green accent and Cidarr's own logo.
- [x] Login that works like Radarr's, with a first-run setup screen, the same "Authentication Required" options and a command to reset it.
- [x] No "Log out" button when you did not have to log in.
- [x] Queue with progress, speed and time left.
- [x] History with the result and the reason for every file.
- [x] Restore an original from History.
- [x] Status page with the Cidarr and ffmpeg versions, paths and disk space.
- [x] Events page.
- [x] Log files that you can view and download.
- [x] Tasks page with scheduled and queued tasks, and a button to run a task now.
- [x] Health checks for unreachable Sonarr or Radarr instances, broken path mappings, missing webhooks, low disk space and a stopped encoder.
- [x] Updates page with a changelog.
- [x] Scheduled and manual backups that you can download and restore.
- [x] A settings overview page, a warning about unsaved changes and a choice of page size for tables.
- [x] General settings for the instance name, application URL, proxy, certificate validation, trusted networks and log level.
- [x] Media Management settings for file permissions and the recycle bin. The recycle bin is off by default.
- [x] Theme, date and time settings.

### Foundation and publishing

- [x] A new app on current versions of Laravel and Vue.
- [x] A Docker image in the linuxserver.io style on port 5656. `/config` holds only the database, app key, logs and backups.
- [x] A development container that is separate from any live setup.
- [x] A log file at `/config/log/cidarr.log`.
- [x] Test clips and samples from real libraries to test against.
- [x] A fixed ffmpeg version in the image (Jellyfin's own `jellyfin-ffmpeg` 8.1.3-2 package, with Netflix's `vmaf` 3.2.1 next to it).
- [x] Automated checks and tests for every change.
- [x] Automatic update proposals for the packages Cidarr depends on.
- [x] Images for amd64 and arm64 on Docker Hub and the GitHub Container Registry. Cdarr v1 supported only amd64.
- [x] An automated check that the published image starts.
- [x] A README with instructions for moving from Cdarr v1 and for finding files that v1 left hidden.
- [x] A final `jbreuer95/cdarr:latest` image that points to Cidarr.
- [x] Release notes.
