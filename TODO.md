# Roadmap

This page lists what Cidarr can do today and what is planned. The work is grouped into releases, and each release can be used on its own. Checked items are done. Plans can change, and there are no dates.

Pages and settings that also exist in Sonarr and Radarr keep the same name, place and behaviour in Cidarr.

Is something missing? [Open an issue](https://github.com/Cidarr/Cidarr/issues).

## Foundation

- [x] A new app on current versions of Laravel and Vue.
- [x] A Docker image in the linuxserver.io style on port 5656. `/config` holds only the database, app key, logs and backups.
- [x] A development container that is separate from any live setup.
- [x] The classic Radarr look, with a green accent and Cidarr's own logo.
- [x] Login that works like Radarr's, with a first-run setup screen, the same "Authentication Required" options and a command to reset it.
- [x] A General settings page.
- [x] A log file at `/config/log/cidarr.log`.

## Release 1: convert new imports

**Goal:** Sonarr or Radarr imports a file. Cidarr makes it direct-play, then tells Sonarr or Radarr to rescan. This release replaces Cdarr v1 (`jbreuer95/cdarr`) and fixes the cases where v1 could lose a file.

### Groundwork

- [x] Test clips and samples from real libraries to test against.
- [x] A fixed ffmpeg version in the image (`jellyfin-ffmpeg=8.1.3_p1-r1`).
- [x] Automated checks and tests for every change.

### Converting files

- [x] Check whether each file plays everywhere, and explain every failed check in plain language.
- [x] Leave files alone when they already play everywhere. Cdarr v1 re-encoded everything.
- [x] Convert other files to H.264 in MP4. Cidarr deinterlaces, corrects stretched pixels, converts HDR to SDR, and limits video to 1080p and 30 fps.
- [x] Add a default AAC stereo track for each language, made from the main track and never from the commentary. Keep other AAC, AC3 and EAC3 tracks. Convert DTS, TrueHD, FLAC and PCM.
- [x] Keep text subtitles inside the MP4. Drop image subtitles.
- [x] Encode at constant quality (CRF 22), with a maximum bitrate for each resolution.
- [x] Command-line tools to inspect or convert a single file (`cidarr:probe`, `cidarr:check`, `cidarr:plan` and `cidarr:convert`).

### Protecting your files

- [x] Check for enough disk space before a conversion starts.
- [x] Check that the original did not change during the conversion.
- [x] Verify the new file before it replaces the original. If a check fails, the original stays as it was.
- [x] Replace the original in one step. An optional recycle bin keeps the original.
- [x] Recover after a crash or a container restart (`cidarr:recover-conversions`).

### Running in the background

- [x] A queue that converts one file at a time. You can cancel a conversion.
- [x] Background jobs and scheduled tasks inside the same container.
- [x] A log for each conversion with the plan, the command and the last 64 KB of ffmpeg output. You can read it in History.

### Sonarr and Radarr

- [x] Settings pages for Sonarr and Radarr with a Test button. You can add any number of instances, and the browser never receives their API keys.
- [x] Support for Sonarr v4, Sonarr v5 and Radarr v7. Cidarr detects the API version.
- [x] Webhooks for imports, upgrades, renames and deletes, protected by Cidarr's API key.
- [x] An API key that you can view and regenerate in General settings, and a webhook URL to copy for each connection.
- [x] Remote Path Mappings for setups where Cidarr sees the media at a different path, with a check that the mapping works.
- [x] A rescan in Sonarr or Radarr after Cidarr replaces a file.

### Web interface

- [x] Queue with progress, speed and time left.
- [x] History with the result and the reason for every file.
- [x] Restore an original from History.
- [x] Status page with the Cidarr and ffmpeg versions, paths and disk space.
- [x] No "Log out" button when you did not have to log in.

### Publishing

- [x] Images for amd64 and arm64 on Docker Hub and the GitHub Container Registry. Cdarr v1 supported only amd64.
- [x] An automated check that the published image starts.
- [x] A README with instructions for moving from Cdarr v1 and for finding files that v1 left hidden.
- [x] A final `jbreuer95/cdarr:latest` image that points to Cidarr.
- [x] Release notes.

## Release 2: know your library

**Goal:** Cidarr knows your whole library, explains every decision and makes the smallest change that works.

### Library

- [x] Sync the full library from Sonarr and Radarr on a schedule, including upgrades and deletes.
- [x] Import an existing library when you first connect, and show the progress.
- [x] Movies and Series pages with table and poster views, sorting, filters, search and a choice of columns.
- [x] Detail pages that show the status of each file, what Cidarr will do and why.
- [x] File details with the video, audio and subtitle tracks, and what Cidarr did to that file before.
- [x] A managed toggle for each series or movie, like the monitored toggle in Sonarr and Radarr.
- [x] A Needs Work page where you can convert or ignore files.
- [x] Edit many movies or series at once.

### Smallest change that works

- [x] Fix only the metadata when nothing else is wrong.
- [x] Move the streams to MP4 without re-encoding when only the container is wrong.
- [x] Convert only the audio when the video is fine.
- [x] Repair broken timestamps and remove embedded captions without re-encoding.

### Explain before acting

- [x] A dry-run report that shows what Cidarr would do to your library and how long it would take. It changes nothing.
- [x] An optional setting that makes new imports wait for your approval.

### System

- [x] Events page.
- [x] Log files that you can view and download.
- [x] Tasks page with scheduled and queued tasks, and a button to run a task now.
- [x] Health checks for unreachable Sonarr or Radarr instances, broken path mappings, missing webhooks, low disk space and a stopped encoder.
- [x] Log level setting.
- [x] Media Management settings for file permissions and the recycle bin. The recycle bin is off by default.
- [x] Automatic update proposals for the packages Cidarr depends on.

## Release 3: profiles and tracks

**Goal:** choose which formats your devices need, and keep more of each file.

### Profiles and quality

- [x] Profiles that you can edit, with "Universal", "Modern TV", "Space Saver" and "YIFY" built in.
- [x] Choose MP4 or MKV per profile.
- [x] A different profile for a series or movie, set by hand or through Sonarr and Radarr tags.
- [x] Check the library again when a profile changes.
- [x] Keep 4K and 50 or 60 fps.
- [x] Quality settings for the CRF value, the encoding speed and the maximum bitrate for each resolution. You can turn the maximum bitrate off. A slower x264 preset such as `slow` makes files about 10% smaller.
- [x] Optional smart quality. Cidarr encodes short samples, measures perceptual quality with XPSNR and picks the CRF value that reaches your target quality.
- [x] Support for Dolby Vision sources.

### Audio

- [x] Optionally leave audio untouched (100% passthrough in MKV; converts only codecs MP4 cannot hold).
- [x] Optionally drop surround tracks, and keep stereo tracks.
- [x] Optionally remove commentary tracks and accessibility tracks (audio description / impaired).
- [x] Optionally keep or remove specific audio languages, keeping the original audio if no tracks match.

### Subtitles, chapters and languages

- [x] Keep chapters.
- [x] Fix missing and inconsistent language tags.
- [x] Optionally keep one subtitle track per language and drop SDH, commentary and duplicate tracks. Forced subtitles stay.
- [x] Optionally save subtitles as separate files, named the way Bazarr and Jellyfin expect.
- [x] Optionally burn forced image subtitles into the video when Cidarr re-encodes it, so translations of foreign dialogue are not lost.
- [x] Stop players from turning on the first subtitle when no subtitle is marked as default. ffmpeg marks it in MP4 files ([ffmpeg #9867](https://trac.ffmpeg.org/ticket/9867)). A possible fix is to clear the "enabled" bit in the track header after converting.

### Other

- [x] Warn about Sonarr and Radarr settings that conflict with Cidarr, such as media info in file names.

## Release 4: speed and control

**Goal:** convert faster with your graphics hardware, choose when Cidarr works, and keep your media server up to date.

- [ ] Watch folders that Sonarr and Radarr do not manage.
- [ ] Hardware encoding on Intel, AMD and NVIDIA. Cidarr uses the processor when hardware encoding fails. ARM boards may follow.
- [ ] Convert several files at once.
- [ ] Convert only during the hours you set.
- [ ] Pause and resume the queue.
- [ ] Convert the newest imports first, and move any file to the top of the queue.
- [ ] Refresh Jellyfin, Emby and Plex after Cidarr replaces a file.
- [ ] Wait to replace a file while someone is watching it.
- [ ] Find and report corrupt files.
- [ ] Statistics for space saved, files per status and conversions over time.
- [ ] For developers, test copies of Sonarr, Radarr and Jellyfin, and graphics hardware access in the development container.

## Release 5: more from Sonarr and Radarr

**Goal:** add the remaining settings and tools that Sonarr and Radarr users expect.

- [ ] Notifications through Discord, Telegram, ntfy, Gotify, Pushover, Apprise, email and webhooks.
- [x] Scheduled and manual backups that you can download and restore.
- [x] Updates page with a changelog.
- [x] General settings for the instance name, application URL, proxy, certificate validation and trusted networks.
- [x] A settings overview page, a warning about unsaved changes and a choice of page size for tables.
- [ ] A URL base, for reverse proxies that serve Cidarr from a subfolder.
- [ ] Login through OIDC.
- [x] Theme, date and time settings.
- [ ] Colour-impaired mode.
- [ ] Tags.
- [ ] A list of keyboard shortcuts in the header menu.
- [ ] A documented public API for status, health, queue and history. Dashboards and monitoring tools such as Homepage, Homarr, Organizr and Uptime Kuma can then read from Cidarr.
- [ ] Live updates over WebSockets. Cidarr falls back to polling when a reverse proxy blocks them.
- [ ] Translations.

## Release 6: further ideas

**Goal:** go further than converting files on one machine.

- [ ] Add a compatible version next to a 4K original instead of replacing it.
- [ ] Convert on other machines.
- [ ] Turn image subtitles into text subtitles with OCR instead of dropping them.
- [ ] Show what your media server transcoded recently.

## Maintenance

- [ ] Move to jellyfin-ffmpeg 9.x when it is available. In ffmpeg 7.0 to 8.1, a subtitle track with few lines stops the progress from updating. Cidarr counts frames to work around this, and ffmpeg 9.0 fixes it.

## Not planned

- Downloading subtitles. Bazarr does this.
- An editor for building your own conversion flows or plugins.
- Choosing files based on what was watched. Cidarr converts files before anyone plays them.
