# Cdarr: findings (v1 + v2) and a plan for v3

*Investigation date: 2026-11-29. Covers `master` (v1), `feature/v2`, `feature/handrake`, `feature/hls`, `unrelated`, the GitHub issues/PRs, and hands-on tests of the v2 pipeline against generated test clips on ffmpeg 6.0.1 and 8.0.1.*

Each claim below is tagged with how it was established:
- **[verified]**: I ran it and saw the result.
- **[code]**: I read it in the source but didn't run it.
- **[web]**: from a web source (listed at the end). Treat these as indicative.

## Status: AI-generated proposal, not a decided plan

**This document was written almost entirely by an AI assistant (Claude).** The investigation, the competitor research, the design and the recommendations are its work. The owner reviewed only the parts listed below. The confident tone ("cdarr does X", "the planner must Y") is a writing style, not a record of decisions.

**Confirmed by the owner so far:**
- Stack: PHP + Laravel + Vue (Inertia), several processes under s6-overlay (§10.3.1).
- Container: mirrors the linuxserver.io Sonarr/Radarr images (`abc` user, PUID/PGID, `/config`). `/config` holds only what a user would migrate: `app.key`, `database.sqlite` and `log/`.
- Proactive, not reactive: decide from the file and a profile, never from playback or transcode history (§9.8).
- v3 lives on a `v3` branch in this repo (D2).
- The development environment as built: devcontainer, bind-mounted checkout, no `.env` (§10.10.1).
- Authentication and logging should match Sonarr/Radarr (details in `TODO.md`).
- Auth: keep Fortify, trimmed to what Sonarr-style login needs.
- Settings live in a `settings` table in `database.sqlite`, read with explicit queries where needed, never autoloaded.
- Auth model (Radarr-style): one user with username + password, first-run setup instead of registration, "authentication required": Enabled, Disabled for local addresses (Radarr's address list, no bypass when `X-Forwarded-For` is present) or External (a reverse proxy handles auth; no user is stored, requests get an in-memory `GenericUser`, like Radarr's anonymous identity), recovery via an artisan command. Settings → General does not ask for the current password, matching Radarr (so a request let in as a local address can change the auth settings).
- License stays MIT: the arr look is re-created, no Sonarr/Radarr files are copied. Logo: a new v3 logo replaces v2's Sonarr-shaped mark. The mark is a C-shaped loop arrow around a green play triangle; the full logo adds DARR in our own lettering. Files: `public/favicon.svg`, `public/logo-on-dark.svg`, `public/logo-on-light.svg`, `AppLogoIcon.vue` and `AppLogo.vue`.
- Default "plays everywhere" profile (§10.4): MP4 with faststart; H.264 capped at 1080p and 30 fps by default (a later profile or setting can lift both caps); every language gets an AAC stereo default track, kept if present, otherwise converted in place from a stereo main track or made next to a surround one; other AAC/AC3/EAC3 tracks (surround, commentary) stay, DTS/TrueHD/FLAC/PCM are converted (surround → AC3 5.1), nothing is dropped ("main track only" is a later opt-in); text subtitles stay inside the MP4 as `mov_text` (ASS loses its styling), image subtitles (PGS, VobSub, DVB) are dropped (OCR is a later nice-to-have), extracting subtitles to sidecars is a later opt-in.
- Encoding (§10.4): x264 preset `medium` with capped CRF: `-crf 22`, with v1's per-resolution ladder (12000/6000/3000/1500 kb/s by output size) as the `-maxrate` ceiling and `-bufsize` twice that. It replaces v1's CRF 1 Melton rate control, which filled every file to its budget: in a test on three real sources CRF 22 was 25–61% smaller at an SSIM within 0.002 of CRF 1, and PlexCleaner (CRF 22) and transcodarr (CRF 23) use the same setting. Video is copied when it already passes. HDR and Dolby Vision are tonemapped with jellyfin-ffmpeg's `tonemapx` (BT.2390), no zscale fallback. D9: every converted file is MP4, so an MKV becomes an `.mp4` with the same name.
- Converting a single file (§10.5): `cdarr:convert` writes to a hidden `.<name>.partial` file next to the output, then probes the result and checks that it plays everywhere, is the same length as the source (within 1 second) and has the planned tracks. Only then is it renamed into place. On failure or interruption the partial file is deleted. The source is never changed, and an existing output is only overwritten with `--force`.
- D3: replace the original by default; keeping the original in a recycle bin is opt-in (like the arrs' own Recycling Bin), and adding the converted file alongside as a second version is a later opt-in (release 6).
- Recycle bin: `.cdarr-recycle/<date>/<relative path>` inside the root folder, hidden from Jellyfin (`**/.*`) and the arrs (they skip dot-folders). Moving the original there must be a rename within one mount: Docker bind mounts from the same disk share a device ID but can't rename into each other, and PHP's `rename()` silently falls back to copy + delete across mounts, so cdarr checks the mount points itself (`/proc/self/mountinfo`) and fails the job rather than copy. The bin sits on the mount that holds the file until arr root folders are known. Retention 7 days when enabled.
- Arr connections (§10.6): any number of Sonarr and Radarr instances (e.g. a 1080p and a 4K Radarr), stored in their own `arr_connections` table with the API key encrypted and never sent to the browser. The API version is read from the arr's `/api` (`current`), accepting v3 and up. Outbound APIs use Saloon (v4) with the Laravel plugin, connectors in `app/Http/Integrations`, and Lawman architecture tests keep every connector consistent (timeouts, throw on errors, header auth); cdarr doubles as the owner's test bed for Saloon.
- API key & webhooks (§10.6, §10.9.1): cdarr generates a 32-char hex API key stored in `settings` (`api_key`), shown in Settings → General → Security with Copy and Regenerate buttons (matching Radarr) and accepted via `X-Api-Key` header or `?apikey=` query parameter. Webhooks use per-connection URLs (`POST /api/v1/webhook/{arrConnection}`), configured inside each connection under Settings → Sonarr / Radarr with a saved `cdarr_url`, automatic webhook setup on Add (checked by default), one-click "Set up / Update in Radarr/Sonarr" via the arr's `/api/{version}/notification` API (`SandboxSeeder` registers them for the dev sandbox with `forceSave=true`), and live deferred status checks (`Inertia::defer()` via `CheckArrWebhook`) that detect configured, outdated (stale API key, mismatched URL, missing triggers), missing, or unreachable webhooks directly from the arr without caching stale DB state. Handles `Test`, `Download` (including upgrades, `deletedFiles`, and Sonarr multi-episode `episodeFiles`), `Rename` (updates queued paths) and `MovieFileDelete`/`EpisodeFileDelete` (cancels queued or running conversions), and stores `arr_connection_id` and `arr_entity_id` on `conversions` for Step 4 rescans. Prior art compared: v1 `WebhookController`, Sonarr/Radarr webhook payloads, `NotificationController` and `SecuritySettings`, codarr per-instance webhooks, converterr, transcodarr.
- Remote Path Mappings (§10.6): stored per arr connection in `arr_path_mappings` (`remote_path`, `local_path`), matching Radarr/Sonarr's `Remote Path Mappings` section directly below the cards on Settings → Sonarr / Radarr with their info notice & Servarr wiki link. `Local Path` is validated on save to be an existing non-root directory inside cdarr; `MapArrPath` applies longest-prefix directory-boundary mapping in `HandleArrWebhook` (`Download`, `Rename`, `MovieFileDelete`/`EpisodeFileDelete`), and `TestArrConnectionController` reports each root folder's mapped `localPath` and `existsInCdarr` status. Prior art compared: Radarr/Sonarr `RemotePathMappingService` & `RemotePathMappings.js`, codarr `pathmap`, converterr, transcodarr.
- Post-conversion rescan (§10.6): right after `ProcessConversion` marks a conversion `Done`, `RescanArrItem` calls `POST /api/{version}/command` inline (`RescanMovie` with singular `movieId` for Radarr, `RescanSeries` with `seriesId` for Sonarr) via Saloon `TriggerCommand`. If the arr is unreachable or errors, a warning is logged and the completed conversion is untouched. Prior art compared: Radarr `RescanMovieCommand`, Sonarr `RescanSeriesCommand` (v3 & v5), codarr `rescan.go`, converterr `arr.rs`.
- Background conversions (§10.3.1): a dedicated `svc-cdarr-encoder` s6 service runs `cdarr:encoder`, a small supervisor loop built on Laravel's `Process` facade that polls the `conversions` table and spawns a fresh `cdarr:process-conversion <id>` child process per slot (one at a time for now, 24 h timeout; ready for runtime concurrency, priorities, schedule windows and deferrals without two-table `jobs` sync). Light jobs stay on Laravel's queue, and Laravel's `Concurrency` facade is kept in mind for parallel library probing later. Before the encoder starts, `cdarr:recover-conversions` requeues conversions a crash interrupted while converting or verifying (deleting the partial file, as converterr does; cancelling ones that already had `cancel_requested`) and marks one interrupted while replacing as failed with the state of each file, never guessing. The record is a `Conversion` with eight states (Queued, Converting, Verifying, Replacing, Done, Skipped, Failed, Cancelled), keeping its log on the record (steps, ffmpeg command, error, timestamps) until History adds events. Cancel stops ffmpeg through the progress check, and `SIGTERM` stops child processes cleanly and requeues. Prior art compared: v1 `transcodes`, v2 `encodes`, Sonarr commands, codarr jobs, converterr tasks.
- Code layout: Laravel's default folders grouped by type (`Actions`, `Data`, `Enums`, `Exceptions`, `Models`, …), no `Domain` layer or modules (§10.3.1).
- **UI/UX comes first:** there is no clear de facto conversion tool in the *arr ecosystem yet; cdarr wins by delivering the smoothest, clearest, most familiar user experience, matching Radarr/Sonarr UI patterns, terminology, and flows wherever possible. UX takes priority over internal technical implementation.
- UI: the classic arr look, mixing Sonarr v4 and Radarr freely to get the best of both (not Sonarr v5's redesign), re-created with Tailwind v4 on shadcn-vue + reka-ui. Icons: Font Awesome Free. cdarr's own accent is v2's green (Tailwind `green-400`, `#4ade80`), in place of Radarr's yellow; everything else (palette, fonts, sizes, layout) matches classic Radarr as closely as possible. No separate Dashboard for now — `/` redirects directly to Activity → Queue (matching Radarr, Sonarr, and cdarr v1/v2), with a PageToolbar, live sidebar queue count badge, active conversion card with plain-language plan preview, profile checks and details modal, queued items table, Activity → History with status filters, details modal, and retry for failed/cancelled jobs, and hiding Log out when authentication is bypassed (External or local address).
- System → Status (Radarr's layout: Health, Disk Space, About) with a sidebar **System** section whose Status badge counts health issues, coloured by the worst one. Health checks follow Radarr's: no enabled Sonarr/Radarr connection (`DownloadClientCheck`), a connection Cdarr can't reach, a root folder missing inside Cdarr or a mapping's local path missing (`RemotePathMappingCheck`), a root folder Cdarr can't write to (`MountCheck`), a missing or outdated webhook, ffmpeg/ffprobe missing, and files from Sonarr/Radarr that weren't found (the import-failed case of `RemotePathMappingCheck`). A new `svc-cdarr-scheduler` s6 service runs Laravel's `schedule:work`; health checks run at its start and every 6 hours like Radarr's `CheckHealthCommand`, and fresh on the Status page. Checks that need the arr are cached per connection for the sidebar badge and kept until that connection is checked again, never dropped to an empty "no issues" state; Settings → Sonarr / Radarr re-checks its connections live on every load (so right after each save), and local checks run live. The Remote Path Mappings Status column uses the same live check: OK only when every arr root folder inside the remote path exists inside Cdarr after mapping, otherwise Not working (names the root folder), Not found (local path gone), Not used (no root folder inside the remote path) or Unknown (arr unreachable). Disk Space shows the mounts holding `/config`, mapped local paths and arr root folders with Radarr's 80%/90% colours. Prior art compared: Radarr `HealthCheck/Checks`, `HealthCheckService`, `DiskSpaceService` and `System/Status`, v1/v2 (`/system/status` placeholders only).
- System tool health checks: ffmpeg and ffprobe must be the jellyfin-ffmpeg build (`-Jellyfin` in the version) with the same major.minor as the Dockerfile pin (`cdarr.ffmpeg_version`, currently 7.1, any patch release; a test keeps it equal to the pin), and must have what Cdarr uses: the `tonemapx` filter, the `libx264` encoder and ffprobe's `-only_first_vframe`. `findmnt` must be installed. They run with the scheduled/Status health run and are cached for the sidebar badge, like Radarr's startup-only `SqliteVersionCheck`. Running outside Docker is not officially supported, but these checks should make an attempt easier. Prior art: Radarr `SqliteVersionCheck` (minimum version), codarr (reports the ffmpeg version, no check).
- Webhook files Cdarr can't find: instead of only logging a warning, the webhook records a **Failed** conversion in History with Radarr-style wording ("does not exist or is not accessible by Cdarr") and a hint to Remote Path Mappings. `conversions.arr_path` keeps the path as the arr sent it, and Retry applies the current mappings to it, so adding the missing mapping and pressing Retry works. Prior art: Radarr's `DownloadedMovieImportService` "Import failed, path does not exist" and `RemotePathMappingCheck` on `MovieImportFailedEvent`.
- System → Log Files & Log Level (§10.8): sidebar **Log Files** under **System** at `/system/logs/files` with Radarr's Refresh and Clear toolbar buttons, info banner showing `{config_folder}/log` with a link to Settings → General, and a table of `*.log` files (filename, size, last write time) with both an inline **View** modal (tailing the last 256 KB safely for large log files) and streaming **Download** (strict basename validation). **Settings → General → Logging** exposes a `LogLevel` setting (`Debug` default, `Info`, `Warning`) stored in `settings` (`log_level`) and applied at boot to both `daily` and `stderr` log channels. Status health banner links "log files" directly to `/system/logs/files`. Prior art compared: Radarr/Sonarr `System/Logs/LogFiles`, `LogFileControllerBase`, `DeleteLogFilesService`, and `LoggingSettings`.
- Settings → Media Management, free disk space check, recycle bin cleanup, and Restore original (§10.5): **Settings → Media Management** (`/settings/mediamanagement`) exposes **Recycling Bin** (`recycle_bin`, off by default), **Recycling Bin Cleanup** (`recycle_bin_cleanup_days`, default `7` days, `0` disables cleanup), **Skip Free Space Check** (`skip_free_space_check`, off by default), and **Minimum Free Space** (`minimum_free_space_mb`, default `100` MB). Before starting ffmpeg, `ProcessConversion` verifies free disk space on the target directory is at least `source size + minimum free space` (matching Radarr's `FreeSpaceSpecification`), failing cleanly when short. `cdarr:clean-recycle-bin` runs daily via the scheduler to remove `.cdarr-recycle/YYYY-MM-DD` folders older than the retention window and prune empty directories. **Activity → History** offers **Restore Original** (`POST /activity/history/{conversion}/restore`) on `Done` items whose `recycled_path` still exists on disk, moving the original back on the same mount, deleting the converted output when extensions differ, clearing `recycled_path`, and triggering `RescanArrItem`. Prior art compared: Radarr/Sonarr `MediaManagement.tsx`, `FreeSpaceSpecification`, `RecycleBinProvider`, and codarr `promote.go`.
- Settings → General (Host, Security, Logging), Settings → UI, and Show Advanced: **Settings → General** and **Settings → Media Management** include a Radarr-style **Show Advanced** / **Hide Advanced** toolbar toggle (persisted in `localStorage`) with orange labels on advanced fields. **Settings → General** adds **Host** (`Instance Name` reflected in the browser title, optional `Application URL` prefilled as default `Cdarr URL`, under Advanced), **Certificate Validation** (`Enabled`, `Disabled for Local Addresses`, `Disabled` wired into `ArrConnector`), **Trusted Networks** (wired into `TrustConfiguredProxies`, under Advanced), and **Log Retention** (`1–365` days wired into `daily.max_files`, under Advanced). **Settings → Media Management** adds **Preserve File Date** and **Set Permissions** (`chmod` file mode + optional `chown` group) under Advanced, applied non-fatally after `ReplaceOriginal`. **Settings → UI** (`/settings/ui`) configures `Short Date Format`, `Long Date Format`, `Time Format`, `Show Relative Dates` (shared via Inertia and `useDateFormat`), and `Theme`. Prior art compared: Radarr `SettingsToolbar`, `HostSettings`, `SecuritySettings`, `MediaManagement`, and `UISettings`.
- System → Events (§10.8): `/system/events` backed by a `system_events` table (`level`, `component`, `message`, `context`, `exception`, `created_at`) automatically populated for `Info` and above (never `Debug`) via a Monolog `DatabaseLogHandler` on the `stack` channel, with daily pruning (`cdarr:prune-events`, 30 days / max 2,000 rows). UI matches Radarr's `LogsTable` with **Refresh**, **Clear**, level filters (`All`, `Info`, `Warning`, `Error`), pagination, formatted timestamps via `useDateFormat`, and a click-to-inspect Details dialog showing message, context, and exception trace. Prior art compared: Radarr `DatabaseTarget`, `LogService`, `LogsTable`, and `LogsTableDetailsModal`.
- System → Tasks (§10.8): `/system/tasks` backed by `ScheduledTask` enum (single source of truth for **Check Health**, **Clean Up Recycle Bin**, and **Housekeeping**, scheduled via `routes/console.php` using `cdarr:run-task`) and a `task_runs` table recording scheduled and manual executions (`trigger`, `status`, `started_at`, `finished_at`, `duration_ms`, `message`). UI matches Radarr's `Tasks` page with a **Scheduled** table (`Name`, `Interval`, `Last Execution`, `Last Duration`, `Next Execution`, and a spinning **Run** button via `POST /system/tasks/{task}/run`) plus a **Recent Runs** table below. Prior art compared: Radarr `TaskManager`, `ScheduledTasks`, `ScheduledTaskRow`, and `QueuedTasks`.
- System → Updates (§10.8): `/system/updates` fetches releases from GitHub Releases (`wake-up-jelle/cdarr`) via a Saloon `GitHubConnector` + `GetReleases` request with `ETag` / `If-None-Match` (`304 Not Modified`) support, caching releases in `settings` (`cached_releases`, `cached_releases_etag`, `cached_releases_checked_at`). Wired into `ScheduledTask::CheckUpdates` (**Application Update Check**, `cdarr:check-updates`, every 6 hours) and manually refreshable via `POST /system/updates/check`. UI matches Radarr's `Updates` page with top status banner (up to date, Docker update instructions, or development build) and release changelog cards with `Currently Installed`, `Latest`, and `Pre-release` badges. Prior art compared: Radarr `Updates.tsx` / `UpdatePackageProvider.cs` and Docker-first *arr companions using GitHub Releases.
- System → Backup (§10.8): `/system/backup` stores `.zip` backups (`cdarr_backup_v{version}_{YYYY.MM.DD_HH.mm.ss}.zip`) under `{config_folder}/backups/{manual,scheduled}/` containing a WAL-safe `VACUUM INTO` snapshot of `database.sqlite` plus `app.key`. Supports manual **Backup Now**, scheduled backups via `ScheduledTask::Backup` (`cdarr:backup --scheduled`, respecting `backup_interval_days` 1–7 default 7 and pruning scheduled backups older than `backup_retention_days` 1–90 default 28, configured under **Settings → General → Backups** in Advanced), downloading, deleting, and restoring from either an existing backup or an uploaded `.zip` (validating SQLite header + `app.key`, atomic swap with rollback, clearing config cache, and running `migrate --force`). Prior art compared: Radarr `BackupService`, `Backups`, `BackupRow`, and `BackupSettings`.
- System & Settings polish (§10.8): Added **low disk space** (`Error` below `minimum_free_space_mb` when check enabled, `Warning` > 90% used, cached for the sidebar badge) and **encoder down** (`RunEncoder` 30s cache heartbeat refreshed every 10s; `Error` when a queued conversion waits > 60s without a heartbeat) health checks in `CheckSystemHealth` (no global top banner, matching Radarr/Sonarr). Added **Settings → General → Proxy** (`ProxyType` HTTP(S)/Socks4/Socks5, `ProxySettings` with encrypted password never sent to the browser, local-address bypass and wildcard/CIDR `Ignored Addresses`, wired into `ArrConnector` and `GitHubConnector`). Polished `AppHeader` user menu with signed-in username and tooltips. Color-Impaired Mode, Keyboard Shortcuts, and URL Base remain in `TODO.md` for later; Restart/Shutdown skipped for Docker/s6. Prior art compared: Radarr `HealthCheck`, `ProxySettings`, `HttpProxySettings`, `PageHeaderActionsMenu`, `UISettings`, Sonarr `ApplyTheme`, codarr, converterr.
- Settings UX polish: Replaced the `/settings` redirect with a Radarr-style **Settings overview page** (`SettingsIndexController` → `settings/Index.vue`) listing each section with a one-line summary. Added a reusable **Unsaved Changes** guard (`usePendingChanges` + `PendingChangesModal`) on `General`, `Media Management`, and `UI` settings pages intercepting Inertia navigation and tab close when dirty. Added **Table Options** (`TableOptionsModal` + `useTablePageSize`) on `Activity → History` and `System → Events` with configurable page size (`5–250`, persisted in `localStorage` and clamped server-side via `?perPage=`). Prior art compared: Radarr `Settings.tsx`, `PendingChangesModal.tsx`, and `TableOptionsModal.js`.
- Release 1 hardening & README (§10.5, §10.9.1): Moved `sqlite` into the `base` stage of `Dockerfile` so `prod` includes `/usr/bin/sqlite3` for backup restores. Added per-job `ffmpeg_output` capture (`RunFfmpeg` at `-loglevel warning`, capped to the last 64 KiB on a line boundary, persisted on succeeded/failed conversions and shown in the History details modal) and a pre-replace source-unchanged check (`size + mtime + inode` fingerprint in `ConvertMediaFile::replace`, aborting without touching the original if modified mid-encode). Dropped metadata conversion markers (redundant with `VerifyConversion` + `CheckPlaybackCompatibility`) and folder-recursive CLI commands (single-file CLI kept for debugging). Added linuxserver.io-style `README.md` with Docker Compose/CLI setup, reverse proxy guidance, auth reset, and v1 migration / hidden-file rescue.
- Rename to **Cidarr** (`cidarr/cidarr`): v3 rebrands from Cdarr (`jbreuer95/cdarr`) to **Cidarr**, published primarily on GHCR (`ghcr.io/cidarr/cidarr`) and mirrored to Docker Hub (`cidarr/cidarr`), avoiding silent breaking upgrades for existing `jbreuer95/cdarr:latest` v1 users. Renamed config (`config/cidarr.php`), CLI commands (`cidarr:*`), schema (`arr_connections.cidarr_url`), `.cidarr-recycle`, `cidarr_backup_*`, s6 services (`init-cidarr-*`, `svc-cidarr-*`), devcontainer (`cidarr`, `~/cidarr-sandbox`), and wordmark SVGs (`CIDARR`). Personal donate link stays `github.com/sponsors/wake-up-jelle`.
- Docker releases & CI (§10.9.1, §10.10): CI runs `composer ci:check` and `composer test:ffmpeg` inside the `dev` Docker stage so tests run against the pinned `jellyfin-ffmpeg` and Alpine PHP 8.5 environment. Pushing to `main` updates a draft GitHub Release via `.github/workflows/pre-release.yml` + `.github/changelog/` (Conventional Commits enforced by `.githooks/commit-msg` and PR CI, single-line commits only; only `New`, `Fixed`, and `Changed` appear in public release notes for GitHub Releases and in-app **System → Updates**, starting at `v3.0.0`). Publishing that release triggers `ci.yml` (`release: [published]`) to run `test` → `smoke-test` (`/ping`, all 5 s6 services `up`, baked `CIDARR_VERSION`) → multi-arch (`linux/amd64`, `linux/arm64`, `provenance: false`) publish to GHCR (`ghcr.io/cidarr/cidarr`) and Docker Hub (`cidarr/cidarr`) with README sync (`:latest`, `:3.0.0`, `:3.0`, `:3`; pushes to `main` publish `:develop`). Retired `jbreuer95/cdarr:latest` with a tiny multi-arch sunset image directing users to `ghcr.io/cidarr/cidarr` / `cidarr/cidarr`. Prior art compared: v1 `docker-publish.yml`, `printenbind/secure-relay`, `printenbind/app`, LinuxServer.io (`lscr.io`, `lsiodev/ci`), Hotio, Seerr, Maintainerr, Recyclarr, and Profilarr.

**Everything else is a proposal.** That includes the milestones, the planner rules and default profile, the safe-swap protocol, the media-server order, the data model, and all recommendations in §10.11. In particular, D3–D9 are open.

**Rule for building:** every step is confirmed with the owner before it is built. A section of this document is not approval. Propose the next step and wait for a yes before writing the code.

---

## 0. TL;DR

- **What cdarr is:** a companion service for Sonarr and Radarr. After they import a file, cdarr re-encodes it once to a "plays everywhere" format (H.264/AAC-stereo/MP4). Plex, Emby and Jellyfin can then direct-play it instead of transcoding on the fly for every viewer. Same mission as Tdarr or Unmanic, but arr-native and zero-config.
- **v1 (`master`, 2020, touched 2022):** Laravel 8 + Livewire + HandBrakeCLI. It's driven by Sonarr/Radarr webhooks, works end to end, and is published as `jbreuer95/cdarr` (43 stars, 4 forks).
  - It re-encodes **every** imported file, including ones that already direct-play.
  - **It has a data-loss bug:** it deletes the original without checking HandBrake's exit code.
  - The Docker image **can't be rebuilt today** (the HandBrake package from Alpine edge/testing no longer resolves) **[verified]**.
- **v2 (`feature/v2`, Nov–Dec 2023, unfinished):** a near-rewrite on Laravel 10 + Inertia/Vue 3 + plain ffmpeg. The ideas were much better:
  - It analyses first and only encodes non-compliant files.
  - It handles HDR tonemapping, deinterlacing, anamorphic video and downscaling.
  - It syncs the library from the arr APIs and has an event log.

  It stalled before it became shippable. The Docker image runs no queue worker and no scheduler, so nothing would ever encode. There's no webhook, no rescan back to the arrs, and no auth.
- **The v2 encode logic is tightly coupled to ffmpeg 6.** On the current ffmpeg 8 **[verified]**:
  - analysis of normal progressive files throws;
  - every SDR encode loses its colour tags and so fails v2's own "playable" check;
  - anamorphic encodes crash;
  - the audio picker keeps the director's commentary and drops the main 5.1 mix.

  On ffmpeg 6.0.1, the version the v2 image ships, the first two problems don't happen **[verified]**.
- **The world moved:** in late 2026 there are several cdarr-like projects, mostly small and very young: codarr, converterr, transcodarr, transcoderr, remuXcode. **codarr** (Go, Sep 2026) is the closest: per-stream minimal operations and Plex integration, verified on a live system, but hard-coded to one owner's clients with no undo (§8.1). **PlexCleaner** (C#, since 2020) is the mature rule-based direct-play fixer, without arr integration. Sonarr v5 (beta, Oct 2026) adds an `/api/v5`, and Radarr is on v6 **[web]**. H.264/AAC/MP4 is still the only truly universal direct-play baseline. Firefox still has no HEVC, Chrome's HEVC depends on hardware, and Plex's AV1 support is inconsistent **[web]**.
- **v3 recommendation:** a fresh build, not a v2 continuation. It reuses v2's *knowledge* (analysis fields, compliance checklist, tonemap chain, UI layout) but not its plumbing. The core pieces:
  1. **A pure decision engine.** It turns ffprobe JSON plus a target profile into the *smallest* operation that will do: retag, remux, audio-only, or full encode.
  2. **A paranoid safe-replace protocol.** Encode next to the source, verify the output against the same compliance check, swap atomically, keep the original in a recycle bin, then tell the arr to rescan.
  3. **Laravel 13 + Inertia/Vue in a multi-arch s6 image**, built on linuxserver.io's maintained `baseimage-alpine` (s6 + PUID/PGID, amd64/arm64) with nginx + PHP 8.5-fpm on top. Every process is declared as an s6 service: web, light queue worker, encoder daemon, scheduler.
  4. **Proactive and client-agnostic:** every file is brought to a profile *before* anyone presses play. It doesn't depend on the media server running for a while, on transcoding problems already happening, or on which devices you own today. A client added next year still direct-plays.

---

## 1. What cdarr is for

From the v1 README and code:

> When you set up Sonarr and Radarr with Plex or Emby, most of your videos end up transcoded on the fly. That puts a massive load on your server and limits even good servers to 2–3 viewers at once. Transcoding everything once, ahead of time, to a generic format lets the media server direct-play or direct-stream.

What it does, in order:

1. Sonarr or Radarr finishes an import and fires a webhook at cdarr (`/api/sonarr`, `/api/radarr`).
2. cdarr **hides** the file immediately by renaming it to `.filename.mkv`, so Plex/Emby don't pick up the unoptimised version.
3. It queues one encode at a time. The target:
   - subtitles removed;
   - every audio track converted to stereo AAC;
   - MP4 container;
   - x264 at the lowest suitable level for the resolution;
   - Don Melton's "special" ratecontrol, which v1 ported: CRF-like quality capped by VBV, with a bitrate target that depends on resolution and on the source's own bitrate.
4. It replaces the original with the `.mp4` and un-hides it.

The repo description (*"Convert videos from Radarr and Sonarr for Plex/Emby/Jellyfin"*) and the roadmap show where it was meant to go:
- direct Sonarr/Radarr/Plex/Emby integration;
- a setup wizard and auth;
- configurable A/V settings;
- notifications and scheduling;
- status and update pages.

The personal scripts on the `unrelated` branch make the philosophy explicit. One sets `EnableVideoPlaybackTranscoding=false` for every Emby user, so the server is never allowed to transcode at all.

---

## 2. Timeline

| When | What | Commits |
|---|---|---|
| 2020-11-05 → 2020-12-06 | v1 built: webhooks → HandBrake queue, Livewire UI with live progress over laravel-websockets, Docker (s6-overlay, PUID/PGID) | ~67 |
| 2020-12-22 | `unrelated` branch: personal Emby and Enpass scripts, nothing to do with cdarr | 1 |
| 2022-06-11 → 06-25 | Maintenance sprint: PHP 8, Alpine 3.16, s6-overlay 3.1, AWS MediaConvert option, GitHub Actions → Docker Hub `latest` | 24 |
| 2023-02-11 | Community PR #2 (README fix) | 1 |
| 2023-11-06 → 11-26 | **v2 sprint**: separate repo merged in, Inertia/Vue rewrite, Radarr+Sonarr sync, analysis, compliance, encode, events. HLS and HandBrake POCs on side branches | 86 |
| 2023-12-25 | Last commit on v2 ("remove handbrake dep") | 1 |
| 2023-11-06 | PR #5 "v2" opened, still open | n/a |

Size: v1 is about 2.0k lines of app/view/js code, and v2 about 4.2k.

---

## 3. v1 (`master`) in detail

### 3.1 Stack and runtime

- **Backend:** PHP 8.0, Laravel 8, Livewire 2, Alpine.js 3, Tailwind 1.9, Laravel Mix.
- **Live updates:** `beyondcode/laravel-websockets` + pusher-js/Echo, proxied by nginx on `:5656`.
- **Container:** Alpine 3.16 + s6-overlay v3 running four services: nginx, php-fpm, `queue:work`, `websockets:serve`. Init scripts create the `abc` user from PUID/PGID, generate `/config/app.key`, create `/config/database.sqlite`, then run migrate and config/route/view caches.
- **Database:** SQLite with tables `transcodes(path, service, status, progress, cmd, webhook_data)` and `logs(transcode_id, body)`, using the database queue driver.
- **Volumes:** `/config`, `/tv`, `/movies`. These have to match the paths Sonarr/Radarr see, because the webhook path is used as-is.
- **CI:** GitHub Actions builds on push to master → `docker.io/jbreuer95/cdarr:latest`. **amd64 only** (see issue #4).

### 3.2 Flow

```
Sonarr/Radarr webhook ─► WebhookController
  eventType ∈ {Download, Upgrade} and file exists?
    ├─ Transcode::create(...)
    ├─ rename file → .file            (hide from Plex/Emby)
    └─ dispatch TranscodeVideo        (or TranscodeVideoAWS if AWS_ACCOUNT_ID set)

TranscodeVideo (HandBrakeCLI)
  ffprobe → encoder level + VBV bitrate (Melton ladder)
  HandBrakeCLI --format av_mp4 --encoder x264 --quality=1 --encopts vbv-maxrate=… crf-max=25:qpmax=34
              --all-audio --aencoder av_aac --mixdown stereo
  progress parsed from "Encoding: task 1 of 1, NN.NN %"
  delete original → move "-transcoding.mp4" → un-hidden final .mp4
```

The UI has Queue and History tables updated live through websocket events. The Series, Movies, Settings and System pages are "Coming soon!" placeholders.

### 3.3 v1's ratecontrol (worth keeping)

`TranscodeVideo::getEncoderBitrate()` and `getEncoderLevel()` **[code]**:

| Source resolution | x264 level | VBV max bitrate |
|---|---|---|
| > 1920×1080 | 5.1 | 12000 kbps |
| > 1280×720 | 4.0 | 6000 kbps |
| > 720×576 (by area) | 3.1 | 3000 kbps |
| otherwise | 3.0 | 1500 kbps |

If the source's overall bitrate is lower than the target, the target drops to the source bitrate, but never below half the ladder value. Combined with `--quality=1 … crf-max=25:qpmax=34`, this is Don Melton's "special ratecontrol". It's a sensible, space-saving scheme that v2 replaced with a flat `crf 23 / maxrate 5000k` for everything.

### 3.4 v1 problems

| # | Severity | Problem | Basis |
|---|---|---|---|
| 1 | **Critical** | `TranscodeVideo` never checks HandBrake's exit status. After `$process->run()` it `File::delete()`s the original and then moves the output. If HandBrake crashes, the disk fills, or the file is corrupt, **the original is gone**. `failed()` is a `// TODO`. | [code] |
| 2 | High | Re-encodes **every** import, including files that would already direct-play. That's generation loss and wasted CPU, and there's no compliance check at all. | [code] |
| 3 | High | Unauthenticated webhook that renames, transcodes and deletes **any path the container can see** that's sent in the JSON (`series.path` + `relativePath`). On an exposed port, that's a destructive endpoint. | [code] |
| 4 | High | Docker image is **amd64 only**: s6-overlay `x86_64` tarball, and buildx without `platforms`. Raspberry Pi users get `exec /init: exec format error` (issue #4, labelled "Cannot reproduce", but this is the cause). | [code] + issue text |
| 5 | High | Image **can't be rebuilt**: `apk add handbrake --repository=…/edge/testing` fails on Alpine 3.16 ("unable to select packages"). | [verified] |
| 6 | Medium | Hiding the file makes Sonarr/Radarr see it as missing until the encode finishes. If the queue is lost or cdarr is removed, files stay hidden forever. The final file has a new extension and the arr is never told. | [code] |
| 7 | Medium | AWS MediaConvert path: forces 1920×1080 output (stretches non-16:9 content), forces 30 fps, hard-codes `eu-west-1`, and its polling loop exits only on `COMPLETE`. A job that ends in `ERROR` makes it **loop forever**. | [code] |
| 8 | Low | Webhook URL UX: two of the three user issues (#1, #3) were people entering `/sonarr` instead of `/api/sonarr`. | issues |
| 9 | Low | Everything is EOL: PHP 8.0, Laravel 8, Alpine 3.16, Tailwind 1. | — |

---

## 4. Side branches

- **`feature/handrake`** (sic), commit "handbrake poc" (2023-11-26). A v2-era `EncodeVideoHandBrake` job: ffmpeg stream-copy remux to drop subs/data/chapters and pick audio, then HandBrakeCLI for the encode. It was abandoned, and v2's final commit removed HandBrake from the images, so v2 went pure ffmpeg.
- **`feature/hls`**, commit "HLS POC" (2023-11-11). A `debug` command that analyses a folder and produces **separate per-language AAC `.m4a` files** plus a **bitrate ladder of H.264 renditions** (2160p/20 Mbps, 1080p/6 Mbps, 720p/3 Mbps, 432p/1.1 Mbps). This explored pre-generating an adaptive-streaming package instead of a single file. It's an interesting idea (see "multi-version mode" in v3) but a different product.
- **`unrelated`**: personal Emby-policy and Enpass-dedupe scripts committed into this repo in 2020. No real secrets in them (placeholder URL/token), but they don't belong here; delete or move the branch.

---

## 5. v2 (`feature/v2`) in detail

### 5.1 What changed (PR #5 description plus what I found)

- **Stack:** Alpine 3.18, s6-overlay 3.1.5 (s6-rc style), PHP 8.2, Laravel 10, Inertia + Vue 3 + Pinia + Ziggy, Vite, Tailwind 3 + forms, FontAwesome, Headless UI. Tooling: ESLint, Prettier, Pint, Pest. The only tests are the default examples.
- **Dropped:** Livewire, websockets (the queue page now polls every 1 s), HandBrake, AWS.
- **Dev setup:** Laravel Sail plus a compose file running v1, v2, Sonarr, Radarr, SABnzbd and Jellyfin side by side. **Jellyfin** had become the target media server.
- **Settings:** stored in a `settings` table (key → JSON) and loaded into `config()` at boot. App key and SQLite are auto-created in `/config` (or `storage/` outside Docker), with migrations and seeding on first boot.

### 5.2 Data model

```
series(sonarr_serie_id, title, year, network) 1─* episodes(sonarr_episode_id, sonarr_file_id, season, episode, quality)
movies(radarr_movie_id, radarr_file_id, title, year, studio, quality)
video_files(path, analysed, encoded, index, nb_streams, duration, width, height, container_format,
            codec, codec_id, profile, level, video_range, pixel_format, color_range, color_space,
            color_transfer, color_primaries, chroma_location, bit_depth, frame_rate, bit_rate,
            interlaced, anamorphic, faststart, movie_id?, episode_id?)
audio_streams(video_file_id, index, codec, codec_id, profile, lang, channels, sample_rate, bit_rate)
encodes(video_file_id, event_id, status WAITING|TRANSCODING|FINISHED|FAILED, progress 0..10000)
events(type, payload longtext, video_file_id?)      ← per-job log, appended line by line
settings(key, value json)
```

### 5.3 Flow

1. **Settings → Radarr/Sonarr:** URL + API key, with a two-step "Test" (`/ping`, then an authenticated call). Nice UX.
2. **Movies/Series page → "Sync" button:** `SyncRadarr`/`SyncSonarr` run **synchronously inside the HTTP request** (`dispatch_sync`). They create Movie/Episode + VideoFile rows for **new** items only, and queue `AnalyzeFile` for each.
3. **`AnalyzeFile`** (queue `encoding`):
   - runs ffprobe JSON;
   - picks the primary video stream, skipping mjpeg/png cover art;
   - stores all the fields above;
   - detects HDR (bt2020 primaries or PQ/HLG transfer), interlacing (`field_order`, then the `idet` filter), anamorphic (SAR/DAR) and faststart (`moov` before `mdat` in `ffprobe -v trace`);
   - checks whether the file was already encoded by cdarr (`comment` tag contains "cdarr").

   If the file is neither encoded nor playable, it creates an `Encode` and queues `EncodeVideo`.
4. **`EncodeVideo`:** builds one ffmpeg command, encodes into `storage/tmp/<uuid>/`, deletes the original, moves the output next to it as `.mp4`, then re-queues `AnalyzeFile` on the result.
5. **Queue/History pages:** 1 s polling with infinite scroll. **System → Events:** per-job logs.

### 5.4 The "playable" profile (v2's direct-play definition)

`VideoFile::playable`. Every condition must hold **[code]**:

- **Container and video:**
  - `.mp4` extension, MP4 container, faststart;
  - video is stream index 0;
  - `nb_streams == audio + 1`, so no subtitles or data streams;
  - H.264 `avc1`, profile baseline/main/high, level ≤ 4.1, ≤ 1920×1080, ≤ 30 fps;
  - SDR, not interlaced, not anamorphic;
  - pix_fmt `yuv420p`, range `tv`, and **colorspace, transfer and primaries all explicitly `bt709`**, chroma location `left`.
- **Each audio stream:** AAC-LC `mp4a`, ≤ 2 channels, exactly 48 kHz, ≤ 160 kbps.

This is a good, strict "universal" profile and a solid starting point for v3's default. Its weak spots are covered in §7.

### 5.5 The encode command (simplified)

```
ffmpeg -i IN -map 0:<video> -map 0:<chosen audio…> -sn -dn -map_chapters -1
  -c:a aac -ac 2 -b:a 128k -ar 48000
  -c:v libx264 -preset faster -profile:v high -crf 23 -maxrate 5000k -bufsize 10000k
  -vsync cfr [-r 30 if >30fps]
  -vf [yadif,] [scale=iw*sar:ih,] [scale 1080p,] [HDR: zscale→linear→tonemap hable→bt709 | SDR non-709: scale→bt709] [,setsar=1]
  [SDR: -pix_fmt yuv420p -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv -chroma_sample_location left]
  -movflags +faststart -metadata comment='Encoded by cdarr on …' -progress - OUT.mp4
```

### 5.6 Done vs not done

Done in v2 (GitHub issues #10–#21 closed):
- HDR, interlace and anamorphic detection;
- downscaling, tonemapping, deinterlacing and anamorphic correction;
- the stream-count check;
- Radarr + Sonarr sync and settings;
- queue/history/events UI;
- infinite scroll.

Open GitHub issues (the actual blockers):

| Issue | Title |
|---|---|
| #6 | Refresh Radarr after encode |
| #7 | Rename episode after refresh Radarr |
| #8 | Detect and deal with a file lock after encoding |
| #22 | Update moviefile info on Radarr sync |
| #23 / #24 | Sync Radarr / Sonarr cronjob |
| #25 | Add cronjobs to docker image |
| #26 | Add queues to docker image |

Never started: webhooks (v1 had them, v2 has an empty `routes/api.php`), auth, video/audio/subtitle settings (all `TodoPage`), Plex/Emby/Jellyfin integration, notifications, scheduling, the README (it's still Laravel's default).

---

## 6. Verification lab: what I actually ran

### Setup

- Exported `feature/v2` into a scratch worktree and ran `composer install`. Ran the real jobs with `QUEUE_CONNECTION=sync`, so that analyse → encode → re-analyse runs inline.
- Wrote a small harness that creates a `VideoFile` and calls `AnalyzeFile::dispatchSync()`.
- Generated test clips with ffmpeg lavfi (recipes in Appendix A): 720p SDR H.264 MKV; 1080i interlaced; 720×576 anamorphic (SAR 16:11); 4K HDR10 HEVC 10-bit; 12-bit HEVC; MPEG-4 AVI with no `field_order`; and a film with main 5.1 English plus a stereo English "Director commentary".
- Built and ran the actual v2 Docker image. Tried to build the v1 image.

### Results

| Test | Result | |
|---|---|---|
| Any progressive file, v2 as-is, ffmpeg 8.0.1 | **Analysis throws** "ffmpeg cannot determine interlacing". `field_order=progressive` doesn't short-circuit (only interlaced does), so idet always runs. ffmpeg 8 prints 4 `TFF:` lines and v2 requires exactly 2. | [verified] |
| Same, ffmpeg 6.0.1 (Alpine 3.18, the v2 image) | idet prints 2 lines, so v2 proceeds. Any TFF count > 0 then means "interlaced", which is a hair-trigger. | [verified] |
| 720p SDR H.264 MKV (idet patched in scratch) | Encodes, but **the output is not playable by v2's own check**. ffmpeg 8 drops the `-color_primaries`/`-color_trc` tags (they come out null), so `isColorSpaceBT709()` fails and the file ends as "Not playable (Encoded)". | [verified] |
| Same command on ffmpeg 6.0.1 | Tags are written correctly. | [verified] |
| Fix for ffmpeg 8 | Appending `setparams=color_primaries=bt709:color_trc=bt709:colorspace=bt709:range=tv` to the filter chain restores the tags. | [verified] |
| 1080i interlaced | `field_order=tb` → yadif → encodes. Same tag problem, so not playable. Re-analysing the progressive output would hit the idet throw on the as-is code. | [verified] |
| 720×576 anamorphic | **Encode fails.** `scale=iw*sar:ih` gives width 1047.27, which is odd, and libx264 rejects it for yuv420p. `scale=trunc(iw*sar/2)*2:ih` fixes it. | [verified] |
| 4K HDR10 HEVC | Downscaled to 1080p, tonemapped with zscale/hable, tagged bt709, and **passes the playable check**. The most complex path is the one that works. | [verified] |
| 12-bit HEVC | `getBitDepth()` returns **10** for `yuv420p12le` (copy-paste bug). Cosmetic, because bit depth isn't used in decisions. | [code] |
| Main 5.1 + stereo commentary (both `eng`) | **Keeps the commentary and drops the main mix.** The rule "per language keep the stream with the fewest channels" ignores disposition and title, and the log message describing it is misleading. | [verified] |
| Already-H.264 MKV whose only problems are container and colour tags | v2 does a **full lossy re-encode**. A stream-copy remux with `-bsf:v h264_metadata=colour_primaries=1:transfer_characteristics=1:matrix_coefficients=1:chroma_sample_loc_type=0` gives a file that passes every check in 0.05 s, losslessly. | [verified] |
| `comment` metadata | Stored with literal quotes (`'Encoded by cdarr…'`) because no shell is involved. Harmless, since detection uses `contains('cdarr')`. | [verified] |
| v2 Docker image | Builds: 380 MB, amd64, ffmpeg 6.0.1, PHP 8.2.16, **node/npm/composer left in**. Runs **only nginx and php-fpm, no queue worker, no scheduler**. `/php` and `/debug` routes are reachable, and there's no auth. | [verified] |
| v1 Docker image rebuild | **Fails** at `apk add handbrake` (edge/testing). | [verified] |

**The meta-lesson:** v2's correctness depended on the exact behaviour of one ffmpeg version, and nothing would have noticed when that changed. v2 did re-analyse its own output, which was the right instinct, but a non-playable result was just logged, not treated as a failure.

---

## 7. v2 design problems (beyond the bugs above)

1. **No automation path.** No webhook, no cron, no worker in the image. Everything depends on a human pressing "Sync".
2. **Sync only adds.** Existing movies/episodes are never updated (#22). After an upgrade the arr's file id changes and cdarr's row goes stale. Sync runs inside the HTTP request, so on a big library it hits PHP/nginx timeouts. Sonarr sync makes 2 API calls per series.
3. **The arrs are never told.** After `.mkv → .mp4`, Radarr/Sonarr think the file is missing until their periodic refresh (#6/#7).
4. **Unsafe swap.** The temp output goes to `storage/tmp` **inside the container's writable layer**, not next to the media. So:
   - the final `File::move` is a cross-filesystem copy;
   - a 4K remux temporarily needs disk space in the Docker root;
   - the original is **deleted before** the copy, so a failed copy (disk full) means data loss;
   - there's no verification step and no recycle bin;
   - nothing checks for locks or in-use files (#8).
5. **All or nothing.** Any deviation means a full video re-encode at `crf 23 / maxrate 5000k`, with no remux-only, audio-only or tag-fix paths, and v1's resolution-aware ladder is gone. Subtitles are always dropped, **including forced subs** for foreign-language dialogue. Chapters are dropped. 50/60 fps is cut to 30 fps.
6. **Status is expensive.** `VideoFile::status` scans the `jobs` table and **unserializes every queued job payload** for every row on the page (100 rows × N jobs).
7. **The event log is O(n²).** Every `info()` line, including a progress line on each ffmpeg tick, re-saves the whole growing `payload` text.
8. **Version gates are already outdated.** The Sonarr test requires `version startsWith '3'`, so **Sonarr v4 (2024) and v5 fail** with "Invalid token". The Radarr test expects `/api` → `current: "v3"`; Radarr v6 probably still passes, but I haven't verified it.
9. **No auth anywhere,** and `GET /settings/radarr` returns the Radarr/Sonarr API key in page props. Anyone on the LAN can read the arr keys.
10. **The migration order only works on SQLite.** `video_files` declares a foreign key to `episodes` before that table is created.
11. **Container hygiene:** amd64-only s6 tarball (same ARM bug as v1), dev toolchains left in the image, debug routes, a Laravel default README.

### What's worth salvaging (knowledge, not code)

- v2's analysis field set, primary-stream selection (skip cover art) and HDR detection rules.
- The `playable` checklist as the starting "Universal" profile.
- The **verified** HDR→SDR zscale/tonemap chain.
- The `cdarr` metadata marker to prevent loops.
- v1's Melton-style VBV ladder.
- The two-step "test connection" UX, the arr-style sidebar layout, and the queue/history/events information architecture.

---

## 8. What changed in the world since 2023 [web]

- **The competition is crowded but immature.** Tdarr (mature, distributed, closed source/freemium), Unmanic (GPL, single host) and FileFlows (.NET flow editor, paid tiers) are the incumbents. Several arr-specific newcomers appeared, all with 0–31 stars and no visible releases (stats from the GitHub API, 2026-11-30):
  - **codarr** (Go + React, 0 stars, created Sep 2026, pushed daily). Watches Radarr/Sonarr output, decides per stream whether Plex will direct-play, and rewrites only what needs it. A 2,300-line spec plus a decisions log and a live-system verification log. **The closest thing to cdarr v3 that exists**; see §8.1.
  - **converterr** (Rust, 1 star, quiet since Oct 2026): single binary, arr-style UI, webhook + scan, ffprobe verify + atomic rename, RescanSeries/RescanMovie.
  - **transcodarr** (Python/Postgres, 31 stars, quiet since Jul 2026): fixed direct-play target, subtitle fetching, arr path update + Jellyfin refresh.
  - **transcoderr** (Rust, 2 stars, quiet since Aug 2026): push-only, YAML flows, remote workers, HW probing.
  - **remuXcode** (Python/Svelte, 6 stars, active): HEVC/AV1 + DV handling, language-based track stripping.

  Adjacent tools that compete for the same users without being arr-native:
  - **PlexCleaner** (C#, 343 stars, since 2020, active): a CLI/Docker tool with configurable rules that remuxes to MKV, re-encodes listed codecs, fixes timestamps and language tags, and repairs broken files so they direct-play. No arr integration, no UI. The most battle-tested rule set around; see §8.1.
  - **jellyfin-plugin-pre-transcode** (C#, 19 stars): pre-transcodes inside Jellyfin to an admin-defined baseline with a daily sweep. Jellyfin only.
  - **trawlarr** (TypeScript, MIT): runs Tdarr flow plugins. A Tdarr alternative, not a cdarr one.
  - **histv-universal** ("Honey I shrunk the vids", Rust, 129 stars): a desktop ffmpeg front end. Not arr-integrated.

  Apart from codarr, none of them plans the *minimal* operation per stream (most re-encode whatever matches a codec rule) or covers **Plex** refresh. None of them, codarr included, has a rollback path: codarr deliberately has no undo and treats the arrs as the recovery mechanism.
- **Arr APIs:** Sonarr v4 is current stable, and Sonarr **v5** entered beta in Oct 2026 with a parallel `/api/v5` (v3 still routable, deprecation planned) and OIDC auth. Radarr is on **v6**; reportedly 6.0 removed Basic auth. Other clients are already adding v5 support (e.g. `golift.io/starr`), so v3's own arr client should negotiate v3/v5 from the start.
- **Direct-play reality in 2026:** H.264 8-bit SDR + AAC in MP4 is still the only format that plays everywhere.
  - Firefox: no HEVC.
  - Chrome: HEVC only with hardware decode (and on Windows only with the HEVC extension).
  - AV1: good in browsers, inconsistent across Plex clients (e.g. no Apple TV hardware decode).
  - Plex has had client regressions forcing HEVC/AV1 transcodes.

  So the mission still holds. Support for newer codecs varies by client, version and even app update, so the only future-proof target is the universal baseline.
- **ffmpeg builds:** jellyfin-ffmpeg (with the `tonemapx`/libplacebo patches) is packaged for Alpine, Arch and FreeBSD on x86_64, aarch64 and armv7. It's a good candidate to **pin** as the encoder instead of "whatever the distro ships".

### 8.1 Lessons from codarr and PlexCleaner (read from source)

Both are cloned into the gitignored `reference/` folder, alongside Sonarr, Radarr, converterr and transcodarr. Claims marked **[codarr: live]** were verified by codarr's author on a real Plex server and Intel iGPU (their `VERIFY.md`, `decisions.md`); I haven't re-verified them.

**Where codarr and cdarr v3 differ.** Same core idea, different target:

| | codarr | cdarr v3 |
|---|---|---|
| Target | the owner's own four clients, which all play HEVC | any client, including ones not bought yet (§9.8) |
| Policy | hard-coded Go constants, not configurable | profiles (`universal` default, `modern-tv` opt-in) |
| Output | keeps MKV/MP4 so the path never changes; encodes to HEVC; AC3 for surround | MP4 + H.264 + AAC (D9 revisits the container) |
| Safety | verify, then atomic rename. **No undo**; the arrs re-download a ruined file | verify, atomic rename, recycle bin with restore |
| Media servers | Plex only, one instance | Jellyfin first, Plex, Emby |
| Platform | amd64 + Intel QSV only, Kubernetes, no auth (cluster SSO) | multi-arch, linuxserver-style container, built-in auth |

So codarr shrinks the "minimal operations" and "Plex" differentiators in §10.1. Safety, the universal target, configurable profiles and the familiar container stay unique.

**Worth adopting from codarr** (applied in the sections named):

1. **Level rewrite instead of re-encode** (§10.4). H.264 that fails *only* the level check, with ≤1920×1088, ≤60 fps and **refs ≤ 4**, gets `-bsf:v h264_metadata=level=…` and a stream copy. The refs guard matters: at 1080p, level 4.2's DPB holds exactly 4 reference frames, so an encode using more really does need the higher level.
2. **`field_order` unknown counts as progressive for h264/hevc** (§10.4). ffprobe omits it for a large share of progressive files. Run `idet` only for legacy encode-path codecs (mpeg2video, vc1), where baked-in combing actually happens.
3. **Profile strings and chroma.** Match ffprobe's exact profile strings ("Constrained Baseline" ≠ "Baseline"). Test chroma by subsampling, not by `pix_fmt` string, so `p010le` and `yuv420p10le` aren't misread.
4. **Attached pictures.** Cover art is a video stream with `disposition.attached_pic=1`. Drop it, and pick the primary video as the first stream *without* that flag, never blindly `0:v:0`.
5. **The output stream index trap** (§10.10). `-c:a:N`, `-metadata:s:a:N`, `-disposition:a:N` and `-bsf:v:N` index the *output* position. Once a track is dropped, source and output positions differ. Build the map list first, then assign options from it. This is the most valuable thing to cover with golden tests.
6. **A tag alone must never mark a file as done** (§10.5). Bazarr embedding a subtitle with mkvmerge keeps global tags, so a rewritten file still carries the cdarr tag. Skip only if the tag is present, *and* the policy hash matches, *and* a cheap fingerprint of the file equals the one recorded at the swap. Their fingerprint is xxh3-128 over the first MiB, the last MiB and the byte size: two small reads, regardless of file size.
7. **MP4 custom tags need `-movflags use_metadata_tags`**, otherwise they don't survive. Verify the round trip on the pinned ffmpeg, or fall back to a structured `comment` field.
8. **Dolby Vision in MP4 is tagged `dvh1` with `-strict unofficial`, not `hvc1`.** `-tag:v hvc1` silently drops the `dvcC` record **[codarr: live]**. This only matters for the `modern-tv` profile.
9. **Verification details** (§10.5): when the plan said copy, the output's video codec, profile, level and resolution must be unchanged. Never accept zero audio streams. For legacy containers (VOB, AVI…), whose headers lie about duration, fall back to ffmpeg's own `out_time`. Only check "output not larger than source" when video was re-encoded, since an audio fix can legitimately grow a file.
10. **Plex: a partial refresh does not re-read a changed file at a known path; `PUT /library/metadata/{ratingKey}/analyze` does** **[codarr: live]** (§10.7). Never delete and rescan, which loses watch state. Their active-stream guard maps `/status/sessions` → `ratingKey` → `Media[].Part[].file`, because transcoding sessions don't expose the file path. Plex auth through the plex.tv PIN flow, with the long-lived token.
11. **Hardlinks** (§10.5): a file with `st_nlink > 1` is usually also a torrent client's seeding copy. codarr refuses those. For cdarr, the swap renames, so the seeding copy survives, but the space isn't freed until the torrent is removed. Detect it and say so in the UI.
12. **Arr settings that interact with replacement** (§10.6): naming formats with `{MediaInfo …}` tokens make a rename pass churn every file cdarr changes. Upgrade searches can be triggered by refreshed media info. Surface both as warnings on the arr settings page rather than assuming them.
13. **Crash recovery is three-way.** Running/verifying jobs are requeued. Jobs that were mid-swap are left untouched and checked against the filesystem (did the rename land?), never guessed.

**Worth adopting from PlexCleaner** (its rules come from years of issue reports):

- **More reasons to re-encode than codec alone:** H.264 `Constrained Baseline@30`, MPEG-4 ASP variants (`dx50`, `div3`, `mp42`), `indeo5`, `msrle`, `rawvideo`, `wmv3`. Audio: `adpcm_ms`, `mp2`, `pcm_u8`, `wmapro`, `wmav2` alongside the usual FLAC/Opus/Vorbis/PCM.
- **Repairs that need no re-encode:** non-monotonic DTS timestamps are fixed losslessly with the `setts` bitstream filter. EIA-608/CTA-708 captions embedded in the H.264 stream are removed with `filter_units`, because players can't turn them off. An MKV with an unusable seek index (SeekHead/Cues) is re-muxed even when the stream checks pass.
- **Language hygiene:** set missing language tags to a configurable default, normalise to IETF/BCP-47, and set track flags (commentary, hearing impaired…) from title keywords. This feeds straight into §10.4's main-audio-track picker.
- **A state cache that keeps working when timestamps don't:** sidecar files keyed on a hash of small parts of the media file, which is the same idea as codarr's fingerprint. Files that failed are skipped until the file changes or the tool version changes.
- **A testing aid:** `--testsnippets` processes only short clips cut from real files. That's a cheap way to build §10.10's fixture corpus from a real library.

---

## 9. Lessons → v3 design principles

1. **Never lose a file.** Nothing is deleted until a new file exists **on the same filesystem**, has been verified, and has been atomically renamed into place. The original goes to a recycle bin with a retention period. Every step is a resumable state.
2. **The check that decides "needs work" is the check that accepts the output.** If the output fails it, that's a hard failure with rollback, not a log line.
3. **Do the least destructive thing that works:** retag (bitstream filter) < remux < audio-only < video re-encode. Never re-encode a stream that already complies.
4. **Pin and test the toolchain.** Pin the ffmpeg build, test decisions as pure functions over recorded ffprobe JSON, and run golden integration tests that encode tiny generated clips in CI. Today's lab is the seed of that suite.
5. **Run with no clicks, safe by default.** Webhook-driven, with scheduled reconciliation as a safety net. Auth on, and dry-run/report mode available from day one.
6. **Every process declared, supervised and tested, on every arch.** s6 multi-process is fine; v1 ran nginx, fpm, worker and websockets that way for years. The packaging bugs came from *forgetting* services (v2 had no worker or scheduler) and from hard-coding x86_64. v3's image must have a smoke test in CI: boot the container and assert that every service is running and a tiny clip gets encoded end to end.
7. **Be a good arr citizen.** Path mapping, API version negotiation (v3/v5), rescan after swap, and tracking arr file ids across upgrades.
8. **Be proactive, not reactive.** Decide from the file and a profile, never from playback history. Playback history needs a server that has been running for a while and problems that have already happened, and it says nothing about clients you add later. The default profile targets the universal baseline so that any future client direct-plays.

---

## 10. The v3 plan (proposal, see Status at the top)

### 10.1 Vision and positioning

> **cdarr v3:** make every file in your arr library direct-play on any client, today's and tomorrow's, with the smallest possible change to each file, and never lose one.

Five things set it apart from converterr, transcodarr and the rest. codarr shares the minimal-operation approach, but it is hard-coded to one owner's clients, Plex-only and has no undo (§8.1):
1. **Best-in-class, familiar *arr UX (primary differentiator):** matching classic Radarr/Sonarr layouts, terminology, and flows so *arr users feel at home from minute one, with guided setup, sensible defaults, and clear feedback — prioritizing user experience over internal technical cleverness.
2. **Minimal-operation planner:** retag, remux and audio-only paths before any full encode, toward a *universal* target and configurable profiles. Most libraries need far less re-encoding than most other tools do.
3. **Provable safety:** a verified swap, a recycle bin with one-click restore, and a per-file audit trail of the exact plan, command and before/after probe.
4. **Explainable decisions:** every file shows *why* it does or doesn't need work, in plain language, and a dry-run report shows the whole library's plan before anything changes.
5. **Arr-native, zero babysitting:** webhook + reconciliation, path mapping, rescan after swap, and it works the moment it's installed. No media-server history needed.

### 10.2 Scope by milestone

The roadmap lives in [TODO.md](TODO.md): features grouped into releases, each one publishable, starting with v1 parity. This document keeps the technical design those features are built on.

### 10.3 Architecture

```mermaid
flowchart LR
  subgraph Sources
    SW[Sonarr webhook] --> IN
    RW[Radarr webhook] --> IN
    SYNC[Scheduled arr sync] --> IN
    UI[Manual / report] --> IN
  end
  IN[Intake & dedupe] --> PROBE[Probe<br/>ffprobe JSON → MediaInfo]
  PROBE --> PLAN[Planner<br/>MediaInfo + Profile → Plan]
  PLAN -->|no-op| DONE[(Done: compliant)]
  PLAN --> Q[(Job queue<br/>SQLite)]
  Q --> EXEC[Executor<br/>ffmpeg supervisor, HW/SW]
  EXEC --> VERIFY[Verify<br/>re-probe + same compliance check + duration/stream sanity + optional decode test]
  VERIFY -->|fail| ROLLBACK[Rollback: delete temp, mark failed]
  VERIFY -->|ok| SWAP[Safe swap<br/>same-FS temp → atomic rename → original to recycle bin]
  SWAP --> NOTIFY[Notify<br/>arr rescan/rename · media-server refresh · notifications]
```

Components:

- **Probe:** runs ffprobe and normalises its output into a typed `MediaInfo` (streams, dispositions, titles, colour, HDR/DV, field order, SAR/DAR, faststart). Faststart is read from the MP4 box headers directly; no `-v trace` scan is needed. Like Jellyfin, ffprobe also decodes the first video frame (`-show_frames -only_first_vframe`, a jellyfin-ffmpeg option), which costs milliseconds and gives three things the headers can't: HDR10+ metadata, a decoder-level interlaced flag, and the real reference-frame count. Without a decoded frame ffprobe reports `refs: 1` for every H.264 stream, which would fool the level-rewrite rule's refs ≤ 4 guard **[verified]**. Further rules taken from Jellyfin's `ProbeResultNormalizer`: a SAR within 1% of square counts as square, "Frame Cropping" side data means not anamorphic, "Display Matrix" gives rotation, MP4 track names come from the `name`/`handler_name` tags, and PNG/BMP/GIF/WebP (or MJPEG without a codec tag) video streams are embedded images.
- **Profiles:** declarative YAML/JSON, versioned, and editable in the UI later. Built-ins:
  - `universal`: v2's checklist, corrected.
  - `modern-tv`: HEVC/HDR10 allowed, EAC3 5.1 allowed.
  - `custom`.
- **Planner:** a *pure function* `Plan(MediaInfo, Profile) → Plan`.
  - Each stream gets an action: `copy`, `copy+bsf` (retag), `transcode(params)` or `drop`.
  - Each container gets `keep` or `remux`.
  - Every decision is recorded with a human-readable reason ("audio #1 EAC3 5.1 → AAC 2.0: profile requires ≤2ch"). That reason feeds the UI and the event log.
- **Executor:**
  - builds argv from the plan and supervises ffmpeg with `-progress pipe:`;
  - throttles progress writes, cancels by signalling the ffmpeg process, and limits concurrency;
  - picks an encoder (HW probe at boot via a 1-second test encode, with software fallback on failure).
- **Verify:** re-probe the output and run `Profile.Accepts(MediaInfo)`, the **same code** the planner uses. Also check:
  - duration within ±0.5 s or 0.1%;
  - expected stream count and languages;
  - size above a minimum;
  - optionally, `ffmpeg -v error -i out -f null -` on a few seeks.
- **Swap:** see §10.5.
- **Integrations:** arr client (v3/v5), media-server clients. All have **path mapping** (arr path ↔ cdarr path).
- **Store:** SQLite with tables:
  - `items` (arr ids, path, last probe hash);
  - `probes` (JSON blob plus extracted columns);
  - `jobs` (state machine);
  - `job_events` (append-only rows, not a rewritten text blob);
  - `settings`;
  - `users` / `api_keys`.

### 10.3.1 Laravel implementation

**Stack**
- Laravel 13 on PHP 8.5, Inertia v3 + Vue 3 + TypeScript + Tailwind, started from the **official Vue starter kit**. It brings auth (and passkeys) for free, so "auth on by default" costs nothing; strip the teams screens.
- Pest for tests and Pint for formatting, carried over from v2.
- SQLite in `/config` with WAL mode and `busy_timeout` set. Several processes write to it at once: web, worker, encoder and scheduler.
- Postgres/MySQL stay possible (keep migrations portable, unlike v2's FK ordering), but SQLite is the default.

**Container: s6 services on `ghcr.io/linuxserver/baseimage-alpine:3.24`**

The base image handles PUID/PGID (`abc` user, `lsiown`) and is multi-arch; it is the same base the Sonarr and Radarr images use. cdarr installs nginx and php-fpm 8.5 itself and keeps their config inside the image, so `/config` only holds what a user would migrate: `app.key`, `database.sqlite` and `log/`. (The `baseimage-alpine-nginx` variant was dropped because it copies nginx/php config, TLS keys and a webroot into `/config`, which suits a user-facing web server, not an app.) cdarr adds:

| s6 service | Type | Command | Purpose |
|---|---|---|---|
| `init-cdarr` | oneshot | create `/config/{database.sqlite,app.key,logs}`, symlink storage into `/config`, `artisan migrate --force`, `optimize` | first boot and upgrades |
| `svc-cdarr-worker` | longrun | `artisan queue:work --queue=default,probe --tries=3` | light jobs: webhook intake, probe, arr sync, notifications, media-server refresh |
| `svc-cdarr-encoder` | longrun | `artisan cdarr:encoder` | the encode daemon (see below) |
| `svc-cdarr-scheduler` | longrun | `artisan schedule:work` | reconciliation sync, recycle-bin cleanup, recovery checks |
| `svc-cdarr-reverb` | longrun (optional, release 5) | `artisan reverb:start` | push updates; nginx proxies `/app` to it |

All of them depend on `init-cdarr`. Building with `docker buildx --platform linux/amd64,linux/arm64` on the linuxserver base fixes v1/v2's ARM bug.

ffmpeg: install **jellyfin-ffmpeg** from Alpine community (packaged for x86_64, aarch64 and armv7; confirm it's in 3.24) and use its fixed paths in `config/cdarr.php` (no environment variables; the image is the only supported runtime). Pin the version in the Dockerfile, and only bump it through a PR that runs the golden tests.

**Why encodes don't go through `queue:work`**

Encodes are hours long, and they need to be pausable, cancellable, limited to schedule windows, prioritised and recoverable. `queue:work` is a poor fit for that:
- The database queue's `retry_after` (default 90 s) re-dispatches a job that is *still running*. A second worker then runs it in parallel, or with `tries=1` it's marked failed with `MaxAttemptsExceededException` while ffmpeg is still busy **[web]**. Raising `retry_after` to hours works, but then a genuinely crashed job waits hours before it's retried.
- Schedule windows and pause turn into "release the job back with a delay" hacks.
- Cancel requires out-of-band signalling anyway.

So encodes get their own table and a small daemon:
- `encode_jobs` holds the state machine: `queued → preflight → encoding → verifying → swapping → notifying → done | failed | cancelled`. It also stores `claimed_by`, `heartbeat_at`, `pid`, `priority` and the plan JSON.
- `artisan cdarr:encoder` loops:
  1. if it's outside the schedule window or paused, sleep;
  2. otherwise atomically claim the next job (`UPDATE … WHERE state='queued' ORDER BY priority, id LIMIT 1 RETURNING`);
  3. run it, heartbeating every few seconds.

  Concurrency N (setting, default 1) is N running `Process::start()` handles in the same loop. One daemon, so no s6 instance templating is needed.
- **Progress:** ffmpeg `-progress pipe:1`, parsed in the loop. Write `progress`, `fps`, `speed` and `eta` to the job row at most once per second (no growing log blob). Meaningful lines go to `job_events` rows.
- **Cancel / pause:** the UI sets `cancel_requested`. The loop sees it on its next tick and calls `$process->signal(SIGTERM)` on the `InvokedProcess`, then cleans up the temp file. Pause stops claiming new jobs; optionally it also SIGSTOPs/SIGCONTs the running ffmpeg.
- **Crash recovery:** on daemon start, any job in a non-terminal state whose heartbeat is stale gets reconciled with the files on disk:
  - `encoding`/`verifying` → delete `.cdarr-tmp-*` and requeue;
  - `swapping` → finish or roll back the swap, based on what exists (§10.5 step 6).

  This also covers s6 sending SIGTERM/SIGKILL on container stop, so no graceful-shutdown heroics are needed.
- Light jobs (probe, sync, notify) stay ordinary Laravel queued jobs. They're short, so the default `retry_after` is fine. Give them `ShouldBeUnique` keyed by file to avoid duplicate probes.

**Live updates**
- **Release 1:** Inertia v3 polling with partial reloads on the Queue page. It's cheap because the encoder already writes progress once per second.
- **Release 5 (optional):** Reverb + Echo for push. That brings back v1's websocket feel, using first-party tooling instead of `beyondcode/laravel-websockets`.

**Code layout** (confirmed: Laravel's default folders, grouped by type)
```
app/
  Actions/             one class per operation, verb names, a single handle(): AnalyseMediaFile, RunFfprobe, ParseFfprobeOutput, DetectFaststart; later e.g. PlanEncode, BuildFfmpegCommand, VerifyOutput, SwapFile
  Data/                readonly value objects: MediaInfo, VideoStream, AudioStream, SubtitleStream, Disposition, Ratio; later Plan, Profile
  Enums/               FieldOrder, DynamicRange, ChromaSubsampling, AuthenticationRequired, …
  Exceptions/          ProbeFailed, InvalidFfprobeOutput, …
  Models/              Eloquent models (Setting, User; later items, jobs, …)
  Http/Controllers/    Webhook (api, token auth), Inertia pages
  Jobs/                queued work: ProbeFile, SyncSonarr, SyncRadarr, NotifyArr, RefreshMediaServer
  Console/Commands/    cdarr:probe|check|plan|run|report|encoder|rescue-v1|make-test-clips
resources/js/          Vue pages/components
docker/root/etc/s6-overlay/s6-rc.d/…   init-cdarr, svc-cdarr-*
tests/Fixtures/        media/clips/ (made by `cdarr:make-test-clips`), probes/{generated,synthetic,library}/*.json
```
- For the arr clients, either keep v2's small hand-rolled SDK pattern (Laravel HTTP client + resources) or use **Saloon**. Both are fine; a hand-rolled client keeps dependencies down.
- The decision logic (parsing, profiles, planning) stays free of Eloquent, the filesystem and processes, so it's testable as pure PHP; that's where most of the correctness lives. Actions that run ffprobe/ffmpeg or touch files are kept separate from the ones that decide.

**What to reuse from v2**

Port v2's code selectively into the new skeleton rather than upgrading the v2 branch from Laravel 10 to 13:
- **Vue:** layout and components (`MasterLayout`, `SideMenu*`, `PageToolbar*`, `NavBar`, `FormInputText`), the infinite-scroll composable, and the settings test-connection flow.
- **PHP:** the analysis logic from `AnalyzeFile`, corrected and moved into `ProbeParser`; the `playable` rules, which become `UniversalProfile`; the arr SDK structure; and the HDR filter chain.

### 10.4 Planner rules: the corrected `universal` profile

**Video**
- Accept H.264 (High, Main, Baseline or Constrained Baseline) ≤ L4.1, 8-bit 4:2:0, ≤ 1920×1080, ≤ 30 fps, SDR, progressive, square pixels (SAR within 1%). **[confirmed]** 1080p and 30 fps are the default caps; a later profile or setting can lift them (4K needs level 5.1, 50/60 fps needs level 4.2).
- If everything is fine except colour tags → `copy+bsf` (h264_metadata) **[verified works]**.
- If everything is fine except the level flag → rewrite it with `h264_metadata=level=` instead of re-encoding, but only when the content fits: ≤1920×1088, ≤60 fps, refs ≤ 4 (§8.1).
- Match ffprobe's exact profile strings ("Constrained Baseline" is its own value), and test chroma by subsampling rather than comparing `pix_fmt` strings.
- The primary video stream is the first one with `disposition.attached_pic=0`. Cover-art streams are dropped.
- **Unspecified colour** doesn't block direct play: Jellyfin and browsers ignore missing tags. Only colour tagged as something incompatible (BT.2020, PQ, HLG) counts as a problem. Tagging untagged files is a cosmetic fix for the release 2 "smallest change" work.
- Re-encode only when the codec, profile, level, bit depth, resolution, HDR, interlacing or SAR actually require it.
- **[confirmed]** Capped CRF: constant quality (CRF 22) with v1's VBV ladder by output resolution as the ceiling for peaks, not a flat 5 Mbps and not CRF 1.
- The frame-rate cap is profile-driven. **[confirmed]** Default 30 fps; keeping 50/60 fps (level 4.2) is a later option.

**Interlace**
- `field_order` `progressive` → not interlaced; `tt/bb/tb/bt` → interlaced.
- Missing or `unknown` on h264/hevc → treat as progressive. ffprobe omits it for many progressive files, and running idet on all of them is slow for no gain (§8.1).
- Missing on legacy codecs (mpeg2video, vc1, mpeg4) → run idet over N frames spread through the file. Parse the **last "Multi frame detection" line** and decide by ratio, e.g. (TFF+BFF) / (TFF+BFF+Prog) > 0.5. Deinterlace with `bwdif`.

**Anamorphic**
- `scale=trunc(iw*sar/2)*2:ih,setsar=1` **[verified]**.

**HDR**
- **[confirmed]** HDR10, HDR10+, HLG and Dolby Vision → `tonemapx=tonemap=bt2390` (jellyfin-ffmpeg's SIMD tonemapper, the one Jellyfin itself uses on the CPU). It applies Dolby Vision reshaping, so profile 5 comes out with correct colours without libplacebo, and it is about 5× faster than v2's zscale chain on 4K **[verified]**. No zscale fallback: the pinned jellyfin-ffmpeg always has it.
- For `modern-tv`, keep HDR10 and strip DV RPU only if the profile asks for it.

**Audio** **[confirmed]**
- Every language has an AAC-LC stereo track, and the default track is AAC-LC stereo. An existing one is kept as is. Otherwise the language's **main** track is used: a stereo or mono main track is converted to AAC in place (no duplicate stereo track next to it), a surround main track gets an AAC stereo track made from it and stays itself. The main track is chosen in order:
  1. skip `disposition.comment` / `visual_impaired` / `hearing_impaired`, and titles containing a commentary or audio-description word in any of the common languages (comment, Kommentar, comentario, комментарий, コメンタリー, description, Audiodeskription, Hörfilm, syntolkning and so on; the full list is in `AudioStream`);
  2. prefer `disposition.default`;
  3. prefer the most channels.
- Other tracks in AAC, AC3 or EAC3 (surround, commentary, other languages) stay untouched. DTS, TrueHD, FLAC, PCM and other codecs are converted: surround to AC3 5.1, stereo to AAC. Nothing is dropped. This follows codarr and PlexCleaner (keep every track) and the common Tdarr recipe (add an AAC stereo default next to the surround track).
- "Main track only" (one AAC stereo track per language, everything else dropped) is a later opt-in.

**Subtitles** **[confirmed]**
- Text subs stay inside the MP4 as `mov_text`: SRT, WebVTT and ASS are converted (ASS loses its styling, the words stay). Embedded subs come with the release and are almost always in sync, unlike downloaded ones, and Bazarr counts them as present.
- Image subs (PGS, VobSub, DVB) are dropped: MP4 can't hold them and they force a burn-in transcode when shown, automatically so for forced tracks. OCR to text is a later nice-to-have.
- Font attachments are dropped.
- Extracting subtitles to sidecars (`.en.srt`, `.en.forced.srt`, `.en.sdh.srt`, never overwriting existing ones) is a later opt-in.

**Chapters**
- Keep them (MP4 supports chapters). v2 dropped them for no strong reason.

**Container**
- MP4 + faststart.
- `+cdarr` metadata, using a structured tag such as `cdarr=<version>;<profile>;<plan-hash>`, which makes re-evaluation possible when the profile changes. In MP4 it needs `-movflags use_metadata_tags` to survive; verify the round trip on the pinned ffmpeg.
- Whether an MKV source becomes MP4 (a changed path) or stays MKV (a stable path) is open decision D9.

**Repairs without re-encoding** (from PlexCleaner, §8.1)
- Non-monotonic DTS → `setts` bitstream filter.
- EIA-608/CTA-708 captions inside the H.264 stream → remove with `filter_units`.
- Missing language tags → configurable default language; normalise to BCP-47.

### 10.5 Safe-swap protocol (the thing v1 and v2 got wrong)

1. **Pre-flight:**
   - the source still exists and its size/mtime match the probe;
   - free space on the *target filesystem* ≥ estimated output size × 1.2;
   - the source isn't being written to (size stable across two checks a few seconds apart);
   - optionally, ask the media server whether the item is currently playing and defer if so;
   - the original, the temp file and the recycle bin are on the same mount (from `/proc/self/mountinfo`, not `stat` device IDs: two bind mounts of one disk share a device ID). PHP's `rename()` copies silently across mounts, so this check is the only guard;
  - `st_nlink > 1` (a hardlinked seeding copy): proceed, since the rename leaves the other link intact, but record it, because no space is freed until the torrent is removed.
2. Write the output to `<same dir>/.cdarr-tmp-<jobid>.<ext>`: same filesystem, hidden from scanners, and rename is atomic.
3. **Verify** (see above). On failure: delete the temp file, mark the job failed, leave the original untouched. Beyond the profile check:
   - streams the plan copied must come out with identical codec, profile, level and resolution, except a recorded level rewrite;
   - at least one audio stream, and every expected audio language;
   - duration within 1%, falling back to ffmpeg's own `out_time` for legacy containers whose headers lie;
   - "not larger than source" only when video was re-encoded.
4. Move the original to the recycle bin with `rename` on the same filesystem (`<library root>/.cdarr-recycle/<date>/…`). Use a configurable location, a retention period, and an optional "delete immediately".
5. Atomically rename temp → final name. If the extension changed and a file with the final name already exists, abort with a conflict.
6. Record everything in `jobs` (original path, recycle path, final path, before/after probe, and a fingerprint of the output) so the swap can be resumed or reversed after a crash. On boot, scan for `.cdarr-tmp-*` and run the recovery logic. Jobs that were encoding are requeued. Jobs that were mid-swap are checked against the filesystem, never guessed.
   - **Skip rule:** a file counts as done only if the `cdarr` tag is present, *and* its plan hash matches, *and* its fingerprint equals the one recorded at the swap. A tag alone is not enough, because tools like Bazarr/mkvmerge rewrite files and keep global tags (§8.1).
7. **Notify:**
   - arr `RescanMovie`/`RescanSeries`; optionally `RenameFiles` if the user's naming includes codec tokens;
   - re-fetch the arr's file id for this item;
   - media server: refresh that specific path.
8. A **"restore original"** button in History for anything still in the recycle bin.

There's no "hide the file while it waits" step like v1's. The original stays visible and playable until the atomic swap, which avoids the arr-thinks-it's-missing problem completely.

### 10.6 Arr integration

- **Webhooks:**
  - `POST /api/v1/webhook/{sonarr|radarr}?apikey=…`, or the header variant.
  - Handle `Test` (reply OK), `Download` (including `isUpgrade`), `Rename`, and `MovieFileDelete`/`EpisodeFileDelete`.
  - Show the exact URL with a copy button in the settings UI; a wrong path was the #1 support issue for v1.
- **Reconciliation sync:** scheduled (default every 6 h), paged, and running in the background, never inside a request. It **upserts** items, detects changed file ids and paths after upgrades, and removes items deleted from the arr.
- **API negotiation:** read `/api` and `system/status`, then choose v5 when offered and v3 otherwise. Accept any major version ≥ 3 instead of v2's `startsWith('3')`.
- **Path mapping:** a table of `arr path prefix → cdarr path prefix`. Validate on save by checking that a sample file from the arr exists locally. This alone would have explained many "not working" reports.
- **Never fight the arr:** if an item is being imported or upgraded (it's in the arr's queue), defer it.
- **Check the arr's settings and warn:** naming formats with `{MediaInfo …}` tokens make every changed file a rename candidate, and upgrade searches can react to refreshed media info. Show both on the arr settings page instead of assuming them (§8.1).

### 10.7 Media-server integration

- **Release 3:** "refresh this path" for Jellyfin/Emby (`/Library/Media/Updated`) and Plex, so the new file shows up immediately.
  - Plex needs two calls: a partial scan of the folder (`/library/sections/{id}/refresh?path=…`), which picks up a *new* filename, and `PUT /library/metadata/{ratingKey}/analyze`. The partial scan does not re-read a changed file at a path Plex already knows **[codarr: live]**. Never delete and rescan, which loses watch state.
  - Plex auth via the plex.tv PIN flow, storing the long-lived token.
- **Optionally,** ask the media server whether an item is currently playing before swapping it (§10.5, pre-flight).
- **Deliberately not a decision input:** session and transcode-reason data (Jellyfin `/Sessions`, Plex `/status/sessions`). It's reactive (the server must have run for a while and problems must already have happened) and blind to clients added later. It may appear in release 6 as an informational panel, nothing more.

### 10.8 UI

Keep the arr look from v2: left sidebar, toolbar, tables. Pages:
- **Activity:** queue with live progress (Inertia polling in release 1, Reverb push optional in release 5), and history with restore.
- **Library:** movies and series, each item showing compliance status, the planned action and its *reasons*.
- **Report:** dry-run compatibility summary, e.g. "412 files: 300 OK, 80 remux-only, 25 audio-only, 7 full encode; est. 3h20m".
- **Settings:** General/Auth, Sonarr, Radarr, Media servers, Profiles, Paths, Schedule, Hardware, Notifications.
- **System:** Status, Events, Logs, Backup, Updates.

Add a first-run wizard: create the admin user → connect arrs (test) → path mapping check → choose a profile → run a report.

### 10.9 Security and ops

- **Auth on by default:** a local admin created in the first-run wizard, plus an API key for webhooks and automation. Optionally trust a reverse-proxy header and support OIDC later, matching the arrs' direction.
- Secrets are never sent back to the browser (masked fields). No debug routes in release builds. CSRF protection.
- Health endpoint and Prometheus metrics (optional).
- **Release flow:** semver tags → multi-arch images on Docker Hub (`jbreuer95/cdarr`, keeping the existing name) and GHCR → GitHub Releases with a changelog.

### 10.9.1 Container interface: mirror linuxserver.io Sonarr/Radarr

v1 deliberately copied the linuxserver.io arr images so cdarr would feel familiar to anyone running Sonarr or Radarr. v3 keeps that as a hard requirement: *internally different, externally the same.* Building on `ghcr.io/linuxserver/baseimage-alpine` gives most of it for free, with the same init banner, `abc` user and `lsiown` behaviour as the arr containers.

| Aspect | linuxserver Sonarr/Radarr | cdarr v3 |
|---|---|---|
| User/group | `PUID`, `PGID` | same (from the base image) |
| Timezone | `TZ` | same |
| Umask | `UMASK` (optional) | same (from the base image). This matters because cdarr *creates* media files. |
| Secrets from files | `FILE__VAR=/run/secrets/...` | same (from the base image) |
| Docker mods | `DOCKER_MODS` | same (from the base image) |
| App state | `/config` | `/config`: `database.sqlite`, `app.key`, `logs/` |
| Media | `/tv` (Sonarr), `/movies` (Radarr), `/downloads`, or a TRaSH-style `/data` | **No fixed paths.** Docs say "mount your media at the same container path as Sonarr/Radarr do". Then no path mapping is needed, and the path-mapping setting is only for setups that differ. Examples show `/tv` + `/movies` (like v1) and a `/data` variant. |
| Port | 8989 / 7878 | **5656** (kept from v1) |
| Logs | stdout + `/config/logs/*.txt` | stdout + `/config/logs/cdarr.log` (rotating) |
| Health | `GET /ping` → `{"status":"OK"}` | the same `/ping` contract, so the arr tooling and health checks people already use just work |
| Auth | forms login required since v4, API key in Settings → General | same model: first-run login setup, API key and copyable webhook URLs shown in Settings → General |
| GPU | `--device /dev/dri` (like the linuxserver Jellyfin image) | same for VAAPI/QSV; NVIDIA via `runtime: nvidia` + `NVIDIA_VISIBLE_DEVICES` |
| Tags | `latest`, version tags, `develop` | same scheme |
| README | Application Setup / Usage (compose + cli) / Parameters table / Env from files / Umask / User-Group IDs / Updating | same section structure |

The README example should read exactly like the linuxserver ones:

```yaml
services:
  cdarr:
    image: jbreuer95/cdarr:latest
    container_name: cdarr
    environment:
      - PUID=1000
      - PGID=1000
      - TZ=Etc/UTC
    volumes:
      - /path/to/cdarr/config:/config
      - /path/to/tv:/tv          # same container path as in Sonarr
      - /path/to/movies:/movies  # same container path as in Radarr
    # devices:
    #   - /dev/dri:/dev/dri      # optional: Intel/AMD hardware encoding
    ports:
      - 5656:5656
    restart: unless-stopped
```

The UI follows the same principle: v2 already copied the arr layout (left sidebar, toolbar, Settings and System sections), and v3 keeps those page names and their order.

### 10.10 Testing strategy

- **Tooling:** Pest throughout. `Http::fake()` for arr and media-server clients, `Process::fake()` for command-building tests, and real ffmpeg for golden tests.
- **Container smoke test (CI, both arches):** build the image, boot it, wait for `/ping`, and assert that every s6 service is up (web, worker, encoder, scheduler). Then drop a generated clip in a mounted folder, trigger `cdarr:run` or a fake webhook, and assert the output passes. This one test would have caught v2's missing worker and v1's ARM bug.
- **Planner unit tests:** table-driven over a corpus of ffprobe JSON fixtures (synthetic, plus anonymised samples from your library). Each fixture has the expected plan and reasons. This is where 90% of correctness lives.
- **Golden encode tests:** a script generates tiny clips (Appendix A) covering SDR, untagged colour, interlaced, anamorphic, HDR10, 12-bit, 60 fps, commentary track, forced subs, cover-art stream, VFR, and odd dimensions. CI runs plan → execute → verify and asserts that **every output passes the profile's own `Accepts()`**. v2 would have been caught on day one.
- **Command-builder golden files:** per-stream options (`-c:a:N`, `-disposition:s:N`, `-bsf:v:N`) index *output* positions, which shift once a track is dropped. Golden-file tests of the built argv for files with dropped tracks are the cheapest way to catch a setting landing on the wrong track (§8.1).
- **ffmpeg matrix:** run the golden tests against the pinned build plus the latest release, so upgrades can't break things silently.
- **Contract tests for the arrs:** recorded webhook payloads and API responses for Sonarr v4/v5 and Radarr v5/v6. An optional nightly job runs real containers (like v2's compose file) for an end-to-end import → encode → rescan loop.
- **Chaos tests for swap:** kill the process at every state, fill the disk, lock the file, and assert there's no data loss and recovery completes.

### 10.10.1 Development environment

How dev worked before: v1 committed no dev tooling. v2 used Laravel Sail plus one compose file with Sonarr, Radarr, SABnzbd, Jellyfin and both cdarr versions on a shared `/home/jelle/data` (§5.1). Sail's Ubuntu ffmpeg differed from the production image's.

v3 rules:
- **Everything runs inside the dev container:** artisan, Pest, composer, npm/Vite, ffmpeg, git. Nothing runs on the host's PHP or node.
- **Dev is separate from the live homelab.** No joining the live arr networks, no live webhooks. The one exception, by the owner's choice: the live `/data` library is mounted read-only, so real files can be probed and checked; samples taken from it are anonymised before they enter the repo. Live use happens later by installing a real release into the live stack.
- **One source of truth:** the checkout is bind-mounted into the container. Only the dependency folders (`vendor/`, `node_modules/`) live in named volumes. That's the pattern VS Code recommends for macOS performance, and it means host PHP/node can't easily run the project. A copy-in-a-volume setup was tried and dropped: with a single repo it only adds a second `.git` and a sync step.

**One repo: the image is part of the product**

The Docker image is part of what cdarr ships, so it lives with the code, and dev is just another stage of the same `Dockerfile`:

```
Dockerfile
  base  ─ linuxserver baseimage-alpine + nginx + php-fpm + PHP extensions + pinned jellyfin-ffmpeg + s6 services
  ├─ prod ─ COPY code, composer install --no-dev, npm build → the released image
  └─ dev  ─ + node, PCOV, ssh, sqlite; dev variants of the s6 services
.devcontainer/
  devcontainer.json   (dockerComposeFile, service: cdarr, workspaceFolder: /app, extensions)
  compose.yaml        (the sandbox stack below)
docker/dev/root/…/init-cdarr-dev-deps/run   (s6 oneshot, every start: composer install, npm install, boost:install)
```

- Dev and prod share the same OS, PHP, ffmpeg and s6 tree by construction, so any drift shows up in CI.
- **Opening it:** open the checkout in VS Code and choose "Reopen in Container". A dev-only s6 oneshot (`init-cdarr-dev-deps`) runs `composer install`, `npm install` and `boost:install` on every start, before the regular app init migrates. Doing it in s6 rather than a devcontainer hook keeps the container self-contained: a plain `docker compose up` or another editor works the same.
- **On macOS:** prefer OrbStack (fastest bind mounts in independent benchmarks) or Docker Desktop with VirtioFS. Docker Desktop's synchronized file shares are faster still but need a paid subscription.
- VS Code forwards the SSH agent and git config, so commits and pushes happen from inside.
- **Dev variants of the s6 services:** `queue:listen` instead of `queue:work`, the encoder daemon restarted on code changes, and Vite as an extra dev-only longrun.

**Sandbox stack (compose project `cdarr-dev`, its own network)**

| Service | Purpose | Port (127.0.0.1 only) |
|---|---|---|
| `cdarr` | dev container (VS Code attaches here) | 5656, Vite 5173 |
| `sonarr-dev` | linuxserver Sonarr | 18989 |
| `radarr-dev` | linuxserver Radarr | 17878 |
| `jellyfin-dev` (release 3) | refresh-path testing | 18096 |

The ports are offset so they never collide with the live 8989/7878/8096.

- **Volumes:** apart from the bind-mounted checkout, everything is a named volume: `cdarr-vendor`, `cdarr-node-modules`, `cdarr-config`, `sonarr-config`, `radarr-config`, plus one shared sandbox folder: a bind mount of `~/cdarr-sandbox` on the host at `/sandbox` in every container (created by `initializeCommand`, so it is owned by the user and reachable from the PC), with `downloads/` and `media/{tv,movies}`. The arrs get a fixed dev API key through `SONARR__AUTH__APIKEY` / `RADARR__AUTH__APIKEY`. Only cdarr mounts the live library (`/data`, read-only); the sandbox arrs never see it.
- **Seeding:**
  - Generate clips with `php artisan cdarr:make-test-clips` and copy them into `sandbox/downloads`.
  - Pre-seed the arrs' `config.xml` with a known dev API key and "auth disabled for local addresses", so no clicking is needed.
  - Add series and movies via their APIs.
- **Real webhook flow, scripted:** drop a clip in `downloads/` and call the arr's import command over the API. The arr fires a real `Download` webhook at cdarr. Then watch encode → swap → rescan happen end to end.
- **GPU:** `/dev/dri` is passed through with the `render` group, because VAAPI H.264/HEVC encoding works on this machine's AMD RX 6700 XT.
- **Hygiene:** label every dev container `com.centurylinklabs.watchtower.enable=false`. Keep the compose file out of Dockge's `/opt/stacks`. Expose nothing via the reverse proxy or the tunnel. A `reset` script wipes and reseeds the sandbox volumes.
### 10.11 Open decisions (need your call)

| # | Decision | Options | My recommendation |
|---|---|---|---|
| D1 | **Language/stack** | *Decided:* PHP + Laravel + Vue, s6 multi-process | **Laravel 13 / PHP 8.5 / Inertia v3 + Vue 3 (TS) on `linuxserver/baseimage-alpine` + nginx/php-fpm**, with the services in §10.3.1. If you want something different within PHP, the one alternative worth a look is FrankenPHP (Caddy + PHP in one process) replacing nginx + fpm. It's optional and doesn't change the rest of the plan; the linuxserver base is the better fit for the "looks like the arr containers" goal (§10.9.1). |
| D2 | **Fresh repo or a new branch here** | *Decided:* `v3` branch in this repo | **Same repo, `v3` branch, later the default.** Keeps the stars and Docker Hub name, and the history tells the story. |
| D3 | **Default action** | replace (with recycle bin) vs. add alongside as a second version | **Replace + recycle bin** by default (the original cdarr behaviour, arr-friendly). Alongside as an opt-in in release 6. |
| D4 | **Default profile** | `universal` (H.264 SDR 1080p AAC 2.0) vs. `modern-tv` | **`universal`**, because it's the only target that's safe for clients you don't own yet. `modern-tv` stays an explicit opt-in for people who knowingly trade compatibility for quality or space. |
| D5 | **Subtitles default** | sidecar `.srt` vs. embedded `mov_text` vs. drop | **Sidecar** (most compatible), and forced subs always kept. |
| D6 | **Scope of media servers** | Jellyfin only first vs. Jellyfin + Plex + Emby | **Jellyfin first** (your v2 compose used it; open API), Plex second, Emby comes cheaply with Jellyfin. |
| D7 | **What to do about v1 now** | hotfix the delete bug (requires fixing the Dockerfile's HandBrake install) vs. a README warning plus a deprecation notice | **README warning now** ("may delete originals if an encode fails; v3 coming") plus pin the Docker Hub description. A hotfix only if people still use it. |
| D8 | **Personal tool or community project** | Affects docs, telemetry, issue templates, release cadence | Your call. The plan works either way, but "community" makes release 1's polish (docs, multi-arch, v1 migration) mandatory. |
| D9 | **Container for MKV sources** | always MP4 (path and extension change) vs. keep MKV (path stays stable, which codarr chose) | **Always MP4 for `universal`**: browsers and some TVs only direct-play MP4, and the arr rescan handles an extension change. Keep the container in `modern-tv`. Revisit if the arr contract tests show rescans losing history. |

### 10.12 Risks

- **Crowded space:** differentiate on safety, minimal operations and explainability, and ship the dry-run report early because it's useful on its own.
- **Media edge cases** (DV P5, VFR anime, broken timestamps, 4K→1080p subtitle positioning): the fixture corpus plus "failed safely, original untouched" makes these annoying rather than catastrophic.
- **Hardware encoding variance:** always keep the software path, and probe at boot.
- **Arr API churn** (v3 → v5): isolate it behind one client interface and negotiate the version.
- **Your time:** every release in TODO.md ends in something publishable, and release 1 alone replaces v1.

### 10.13 Proposed next steps

1. Decide D2–D9 (D7 matters most; D1 is settled).
2. Add a warning to the v1 README and Docker Hub description about the delete-on-failure bug.
3. Close or retarget the stale issues: #4 (cause found: ARM), PR #5 (v2 superseded by v3).
4. Delete the `unrelated` branch (personal scripts).
5. Release 1 groundwork: the clip generator from Appendix A as `php artisan cdarr:make-test-clips`. Collect ~50 anonymised ffprobe JSONs from your real library: `ffprobe -v error -print_format json -show_format -show_streams FILE`, with paths and titles stripped.
6. Then build release 1, starting with the planner and its tests, before any UI.

---

## Appendix A: test-clip recipes (ffmpeg lavfi)

```bash
# 720p SDR H.264 + AAC in MKV (untagged colour)
ffmpeg -f lavfi -i testsrc2=size=1280x720:rate=25 -f lavfi -i sine=frequency=440:sample_rate=48000 \
  -t 4 -c:v libx264 -pix_fmt yuv420p -c:a aac -ac 2 sdr.mkv
# 1080i interlaced (field_order=tb)
ffmpeg -f lavfi -i testsrc2=size=1920x1080:rate=25 -t 4 -vf "tinterlace=mode=interleave_top,setfield=tff" \
  -c:v libx264 -flags +ilme+ildct -x264opts tff=1 interlaced.mkv
# PAL anamorphic (SAR 16:11 → odd width when squared)
ffmpeg -f lavfi -i testsrc2=size=720x576:rate=25 -t 4 -vf setsar=16/11 -c:v libx264 anamorphic.mkv
# 4K HDR10 HEVC 10-bit
ffmpeg -f lavfi -i testsrc2=size=3840x2160:rate=24 -t 2 -c:v libx265 -pix_fmt yuv420p10le \
  -x265-params "colorprim=bt2020:transfer=smpte2084:colormatrix=bt2020nc" hdr10.mkv
# 12-bit HEVC
ffmpeg -f lavfi -i testsrc2=size=1280x720:rate=25 -t 2 -c:v libx265 -pix_fmt yuv420p12le 12bit.mkv
# No field_order at all (MPEG-4 Part 2 in AVI)
ffmpeg -f lavfi -i testsrc=size=1280x720:rate=25 -t 4 -c:v mpeg4 -q:v 3 nofield.avi
# Main 5.1 + stereo commentary, both English
ffmpeg -f lavfi -i testsrc2=size=1280x720:rate=25 -f lavfi -i "sine=440:sample_rate=48000" -f lavfi -i "sine=880:sample_rate=48000" \
  -t 3 -map 0 -map 1 -map 2 -c:v libx264 -c:a:0 ac3 -ac:a:0 6 -c:a:1 aac -ac:a:1 2 \
  -metadata:s:a:0 language=eng -metadata:s:a:0 title="Main 5.1" \
  -metadata:s:a:1 language=eng -metadata:s:a:1 title="Director commentary" -disposition:a:0 default film.mkv
```

Still to add: forced subtitle track, PGS track, cover-art (mjpeg attached_pic) stream, 60 fps, VFR, DV profile 5/8 sample (needs a real file), and a truncated/corrupt file.

## Appendix B: key file references

**v1 (`master`)**
- `app/Http/Controllers/WebhookController.php`: webhook intake, hide-by-dot, AWS/local dispatch.
- `app/Jobs/TranscodeVideo.php`: HandBrake command, Melton ladder (`getEncoderLevel`, `getEncoderBitrate`), unchecked delete (lines ~82–97).
- `app/Jobs/TranscodeVideoAWS.php`: S3 upload → MediaConvert → download; infinite poll loop (~264–276).
- `Dockerfile`, `docker/root/etc/services.d/*`: s6 services; amd64-only s6 tarball; HandBrake from edge/testing.

**v2 (`origin/feature/v2`)**
- `app/Jobs/AnalyzeFile.php`: probe and detection (`detectInterlaced`, `getAnamorphic`, `getVideoRange`, `getBitDepth`, `detectFastStart`).
- `app/Jobs/EncodeVideo.php`: `buildCommand`, `filterAudioStreams`, tmp + delete + move.
- `app/Models/VideoFile.php`: `playable`, `isColorSpaceBT709`, `status` (jobs-table scan).
- `app/SDK/{Radarr,Sonarr}`, `app/Jobs/Sync{Radarr,Sonarr}.php`: arr clients and sync.
- `app/Http/Controllers/{Radarr,Sonarr}Controller.php`: settings and test (Sonarr `startsWith('3')`).
- `docker/etc/s6-overlay/s6-rc.d/*`: only nginx, php and permissions services.

**Side branches**
- `origin/feature/handrake` `a3e2c40`: `EncodeVideoHandBrake.php` (remux + HandBrake POC).
- `origin/feature/hls` `e9c9ac0`: `Debug.php` (HLS ladder POC).

## Sources (web)

- Tdarr / Unmanic / FileFlows comparisons: [sumguy.com: Unmanic vs Tdarr](https://sumguy.com/unmanic-vs-tdarr/), [Big Iron: 2026 homelab media stack](https://www.bigiron.cc/guides/the-2026-homelab-media-stack-every-layer), [AlternativeTo: Tdarr](https://alternativeto.net/software/tdarr), [LibHunt: FileFlows vs Tdarr](https://www.libhunt.com/compare-FileFlows-vs-Tdarr)
- Newer arr-native tools: [codarr](https://github.com/yama6a/codarr), [converterr](https://github.com/teopost/converterr), [transcodarr](https://github.com/reedylab/transcodarr), [transcoderr](https://github.com/seanbarzilay/transcoderr), [remuXcode](https://github.com/sirjmann92/remuXcode), [Radarr-Sonarr-Transcoder](https://github.com/Invertee/Radarr-Sonarr-Transcoder), [h265_converter](https://github.com/vefilippo/h265_converter)
- Adjacent direct-play tools: [PlexCleaner](https://github.com/ptr727/PlexCleaner), [jellyfin-plugin-pre-transcode](https://github.com/mugurc/jellyfin-plugin-pre-transcode), [trawlarr](https://github.com/rgregg/trawlarr), [histv-universal](https://github.com/obelisk-complex/histv-universal), [jellyfin-direct-play-optimizer](https://github.com/danilogmoura/jellyfin-direct-play-optimizer)
- Sonarr: [v5 beta announcement (forums)](https://forums.sonarr.tv/t/sonarr-v5-beta/41099), [ETTAYEB: Sonarr v5 beta and OIDC](https://ettayeb.fr/en/selfhosted/sonarr-v5-beta-oidc-2026/), [golift/starr: Sonarr v5 client PR](https://github.com/golift/starr/pull/213), [Servarr wiki: custom scripts](https://wiki.servarr.com/en/sonarr/custom-scripts), [Sonarr v4 FAQ](https://wiki.servarr.com/sonarr/faq-v4)
- Radarr v6: [claytono/infra PR #3372 (v6 notes)](https://github.com/claytono/infra/pull/3372), [whatsnew.fyi: Radarr](https://whatsnew.fyi/product/radarr)
- Direct-play landscape: [Jellyfin codec support](https://jellyfin.org/docs/general/clients/codec-support/), [jellyfin-web #7651 (Chrome MKV)](https://github.com/jellyfin/jellyfin-web/issues/7651), [Plex forum: AV1 direct stream](https://forums.plex.tv/t/av1-video-direct-stream-support/943462), [Plex forum: Onn 4K Pro HEVC/AV1 regression](https://forums.plex.tv/t/av1-and-hevc-hardware-decoding-no-longer-works-on-onn-4k-pro-after-plex-10-30-6-update/932425)
- ffmpeg builds: [Alpine jellyfin-ffmpeg (aarch64)](https://pkgs.alpinelinux.org/package/v3.22/community/aarch64/jellyfin-ffmpeg), [FreeBSD jellyfin-ffmpeg7 (tonemapx)](https://www.freshports.org/multimedia/jellyfin-ffmpeg7/)
- Laravel / stack: [Laravel 13 release notes](https://laravel.com/docs/13.x/releases.md), [Laravel 13 released (Laravel News)](https://laravel-news.com/laravel-13-released), [Laravel March product updates (starter kits, Inertia v3)](https://laravel.com/blog/laravel-march-product-updates), [linuxserver/docker-baseimage-alpine-nginx](https://github.com/linuxserver/docker-baseimage-alpine-nginx), [linuxserver/docker-speedtest-tracker (Laravel on that base)](https://github.com/linuxserver/docker-speedtest-tracker)
- Queue `retry_after` pitfall: [Laravel 13 queues docs](https://laravel.com/docs/13.x/queues.md), [Hackernoon: A Series of Unfortunate Jobs](https://hackernoon.com/a-series-of-unfortunate-jobs-6-gotchas), [Laracasts: MaxAttemptsExceededException](https://laracasts.com/discuss/channels/laravel/maxattemptsexceededexception-job-has-been-attempted-too-many-times-or-run-too-long-the-job-may-have-previously-timed-out)
