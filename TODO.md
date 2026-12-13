# TODO

What cidarr still needs to reach feature parity with v1, v2, Sonarr/Radarr and the other transcoding tools. It is ordered so that each **release** is a point where cidarr can be published and used on its own.

This list only describes features. How they are built lives in [FINDINGS_AND_V3_PLAN.md](FINDINGS_AND_V3_PLAN.md) (§ points there). Like the plan, it is a proposal: each step is confirmed with the owner before it is built (see [AGENTS.md](AGENTS.md)).

Where a page or setting exists in Sonarr/Radarr, cidarr uses the same name, place and behaviour.

## Done

- [x] New v3 app on the current Laravel and Vue stack.
- [x] Docker image in the linuxserver style, on port 5656, with only the database, app key and logs in `/config`.
- [x] Dev container, isolated from the live homelab.
- [x] The classic Radarr look: header, sidebar, toolbar, forms and colours, with cidarr's green accent and new logo.
- [x] Authentication like Radarr: first-run setup, login, "Authentication Required" (Enabled, Disabled for Local Addresses, External) and a command to reset it.
- [x] Settings → General.
- [x] Logging to `/config/log/cidarr.log`.

## Release 1: v1 parity, safely

**Goal:** everything v1 did, without v1's data loss. Sonarr or Radarr imports a file, cidarr makes it direct-play everywhere and tells the arr. Published as the first v3 release (`ghcr.io/cidarr/cidarr` & `cidarr/cidarr`), succeeding `jbreuer95/cdarr`.

### Groundwork

- [x] Test clips and a set of real-library samples to test against (§10.13, Appendix A).
- [x] A pinned ffmpeg in the image (`jellyfin-ffmpeg=7.1.3_p5-r0`, §10.3.1).
- [x] CI that runs all checks and tests inside the dev image.

### Converting files

- [x] Analyse each file and check it against the "plays everywhere" profile, with a plain-language reason for every check it fails (§10.4).
- [x] Leave files alone that already play everywhere (v1 re-encoded everything).
- [x] Convert files that don't: H.264, MP4, with deinterlacing, anamorphic correction, downscaling to 1080p and 30 fps and HDR to SDR (§10.4).
- [x] Audio: an AAC stereo default track per language (made from the main track, never the commentary), other AAC/AC3/EAC3 tracks kept, DTS/TrueHD/FLAC/PCM converted.
- [x] Subtitles: text subtitles kept inside the MP4, image subtitles dropped.
- [x] Quality that follows the content: constant quality (CRF 22) with v1's per-resolution bitrate cap for peaks (§10.4).
- [x] Single-file CLI tools (`cidarr:probe`, `cidarr:check`, `cidarr:plan`, `cidarr:convert`) kept for debugging.

### Never lose a file (§10.5)

- [x] Check there's enough disk space before starting, and verify the source file is unchanged before replacing.
- [x] Verify the result before it replaces anything; on failure the original stays untouched.
- [x] Replace in one atomic step, optionally keeping the original in a recycle bin (opt-in).
- [x] Recover cleanly after a crash or container restart (`cidarr:recover-conversions`).
- [x] Decide D3 (replace by default, recycle bin opt-in) and D9 (always MP4).

### Running in the background (§10.3.1)

- [x] An encoder that works through the queue one file at a time, with cancel (`cidarr:queue` adds a file).
- [x] Background jobs and scheduled tasks running in the image (`svc-cidarr-worker`, `svc-cidarr-encoder`, `svc-cidarr-scheduler`).
- [x] A log per job: what was planned, the command, and its ffmpeg output (capped to 64 KB tail, shown in History details).
- [x] Decide whether encodes run through Laravel's queue or a dedicated encoder: dedicated `cidarr:encoder` supervisor built on Laravel's `Process` facade, reading directly from `conversions` (light jobs stay on Laravel's queue).

### Sonarr and Radarr (§10.6)

- [x] Settings → Sonarr and Settings → Radarr with a Test button, API keys never shown to the browser; any number of instances of each (`cidarr:arr-test` checks them from the CLI).
- [x] Works with every current arr version: the API version is read from the arr (Sonarr v4 on API v3, Sonarr v5 on API v5, Radarr v7 on API v3).
- [x] Webhooks for imports, upgrades, renames and deletes, protected by cidarr's API key (`POST /api/v1/webhook/{arrConnection}`).
- [x] API key in Settings → General → Security, shown and regenerable, with per-connection webhook URLs ready to copy in Settings → Sonarr / Radarr.
- [x] Path mapping for setups where cidarr sees the media at a different path, with a check that it works.
- [x] Tell the arr to rescan after a file is replaced.

### UI

- [x] Activity → Queue with live progress, speed and ETA.
- [x] Activity → History with the result and reason for every file.
- [x] Restore the original from History.
- [x] System → Status: version, ffmpeg, paths and disk space.
- [x] Hide "Log out" when the request was let in without logging in.

### Publish

- [x] Image for amd64 and arm64 (v1 was amd64 only) on Docker Hub and GHCR.
- [x] Automated check that the published image boots cleanly (all s6 services up and `/ping` OK).
- [x] README in the linuxserver layout (§10.9.1) including v1 migration and hidden-file rescue guide.
- [ ] Warning on v1's README and Docker Hub page about its data-loss bug (D7).
- [ ] Release notes; close the stale v2 PR and issues.

## Release 2: v2 parity, know your library

**Goal:** what v2 set out to do: cidarr knows the whole library, explains every decision and makes the smallest change that works.

### Library

- [ ] Sync the full library from Sonarr and Radarr on a schedule, following upgrades and deletes.
- [ ] Import an existing library on first connect, with progress.
- [ ] Series and Movies pages like the arrs': table and poster views, sort, filter, search, column chooser.
- [ ] Detail pages showing each file's status, what cidarr will do and why.
- [ ] File details: video, audio and subtitle tracks, and cidarr's history for that file.
- [ ] A "managed" toggle per series or movie, like the arrs' monitored.
- [ ] A "Needs work" page (cidarr's Wanted) with "Convert now" and "Ignore".
- [ ] Mass editor.

### Smallest change that works (§10.4)

- [ ] Fix only the metadata when that's all that's wrong.
- [ ] Remux without re-encoding when only the container is wrong.
- [ ] Convert only the audio when the video is fine.
- [ ] Repair broken timestamps and embedded captions without re-encoding.

### Explain before acting

- [ ] Dry-run report: what cidarr would do to the whole library and how long it would take, without changing anything.
- [ ] Optional "approve first" mode, where planned changes wait for approval.

### System (like Sonarr/Radarr)

- [x] System → Events.
- [x] System → Log Files: view and download.
- [x] System → Tasks: scheduled tasks with "run now", plus the queued ones.
- [x] Health checks (sidebar badge and System → Status): arr unreachable, path mapping broken, missing webhook, low disk space, encoder down.
- [x] Log level setting.
- [x] Settings → Media Management: recycle bin on or off (off by default), its location and retention, file permissions.
- [ ] Dependabot config (`.github/dependabot.yml`) for Composer, npm, GitHub Actions, and Docker.

## Release 3: speed and control

**Goal:** catch up with Tdarr, Unmanic, FileFlows and the newer arr tools on running encodes well.

- [ ] Hardware encoding on Intel, AMD and NVIDIA, with software fallback; ARM boards as a stretch.
- [ ] Several encodes at once.
- [ ] Encode only during set hours.
- [ ] Pause and resume the queue.
- [ ] Priorities: newest imports first, manual "move to top".
- [ ] Refresh Jellyfin, Emby and Plex after a file is replaced (§10.7, D6).
- [ ] Don't replace a file someone is watching right now.
- [ ] Scan for corrupt files and report them.
- [ ] Stats: space saved, files per status, encodes over time.
- [ ] Dev: sandbox Sonarr, Radarr and Jellyfin, and GPU access in the dev container (§10.10.1).

## Release 4: profiles and tracks

**Goal:** let people choose what "plays everywhere" means for them, and keep more of each file.

- [ ] Settings → Profiles: edit profiles, with built-in "universal" and "modern TV" (D4).
- [ ] Profiles per series or movie, or through arr tags.
- [ ] Re-check the library when a profile changes.
- [ ] Settings → Quality: the quality (CRF) value, the encoding speed (x264 preset, e.g. `slow` for about 10% smaller files) and the bitrate cap per resolution, editable; the cap can be switched off.
- [ ] Keep chapters.
- [ ] Fix missing and inconsistent language tags.
- [ ] Keep 50/60 fps and 4K as a profile or setting (the default caps at 30 fps and 1080p).
- [ ] "Main track only": one AAC stereo track per language, everything else dropped (opt-in).
- [ ] "Strip surround": drop the surround tracks but keep the AAC stereo tracks and stereo extras such as commentary (opt-in).
- [ ] "Save space on surround": convert surround tracks above a chosen bitrate, e.g. 768 kb/s EAC3 to EAC3 448 kb/s (opt-in; warn that Dolby Atmos is lost, since no ffmpeg encoder can write it).
- [ ] Extract subtitles to sidecar files with Bazarr/Jellyfin naming (opt-in).
- [ ] Burn a forced image subtitle (PGS/VobSub) into the video when the video is re-encoded anyway, so foreign-language dialogue isn't lost when image subtitles are dropped (opt-in).
- [ ] Research the MP4 default-subtitle bug (ffmpeg #9867: with no default subtitle, the first one is marked default anyway) and maybe fix it by clearing the "enabled" bit in the track header after converting.
- [ ] Move to jellyfin-ffmpeg 9.x once it's released (or Alpine ships it), and drop the frame-count progress workaround: ffmpeg 7.0–8.1 report progress from the slowest stream, so a sparse subtitle track freezes it (fixed upstream in 9.0).
- [ ] "Smart quality" (opt-in): pick the CRF per file from a VMAF target (around 93–95) measured on sample encodes, so every title gets the same perceived quality. Needs an ffmpeg with libvmaf next to jellyfin-ffmpeg.
- [ ] Predict the converted size before encoding (sample encodes) and show it on the "Needs work" page, so files that would grow a lot can be skipped or flagged.
- [ ] Dolby Vision sources.
- [ ] Watch folders outside Sonarr/Radarr.
- [ ] Warn about arr settings that clash with cidarr, such as media info in file names.

## Release 5: arr parity

**Goal:** everything around the core that Sonarr/Radarr users expect.

- [ ] Settings → Connect: notifications (Discord, Telegram, ntfy, Gotify, Pushover, Apprise, email, webhook) and media-server refreshes.
- [x] System → Backup: scheduled and manual backups, download and restore.
- [x] System → Updates: changelog.
- [x] Settings → General: instance name, application URL, proxy (HTTP/SOCKS4/SOCKS5 with bypass rules), certificate validation, trusted networks.
- [x] Settings UX polish: Settings overview page, Unsaved Changes modal, and Table Options page size chooser.
- [ ] Settings → General: URL base for subfolder reverse proxies.
- [ ] OIDC login.
- [x] Settings → UI: theme, date and time formats.
- [ ] Settings → UI: colour-impaired mode.
- [ ] Settings → Tags.
- [ ] Header user menu: Keyboard Shortcuts modal (Restart/Shutdown skipped for Docker).
- [ ] Public API (`/api/v1/system/status`, `/health`, `/queue`, `/history`) with docs, for Homepage, Homarr, Organizr, Uptime Kuma and scripts.
- [ ] Live updates without polling.
- [ ] Translations.

## Release 6: beyond parity

**Goal:** features the other tools don't have, or only partly.

- [ ] Add a compatible version next to a 4K original instead of replacing it.
- [ ] Remote workers on other machines.
- [ ] Turn image subtitles (PGS, VobSub) into text subtitles with OCR, instead of dropping them.
- [ ] A panel of recent media-server transcodes, for information only.

## Out of scope

- Downloading subtitles: Bazarr does this.
- Flow or plugin editors like Tdarr's: a different product.
- Deciding from playback history: cidarr is proactive (§9.8).
