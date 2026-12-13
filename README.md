# Cidarr

<p align="center">
  <img src="public/logo-on-dark.svg" alt="Cidarr" width="220" />
</p>

**Cidarr** is a companion container for **Sonarr** and **Radarr** that proactively converts imported videos into a "plays everywhere" format so **Jellyfin**, **Plex**, and **Emby** can direct-play them without transcoding on the fly.

Built in the style of the linuxserver.io \*arr stack — same container interface, same familiar UI, zero-config defaults, and safe atomic file replacement.

## Features

- **Only converts what needs work:** analyses each imported file with `ffprobe` and skips files that already direct-play everywhere.
- **"Plays everywhere" baseline:**
  - **Container:** MP4 with `+faststart` (`moov` atom at the front for instant playback).
  - **Video:** 8-bit H.264 (`yuv420p`, `bt709`), capped at 1080p and 30 fps, with automatic deinterlacing, anamorphic scaling, and HDR/Dolby Vision → SDR tonemapping (`tonemapx`). Video is stream-copied when it already complies.
  - **Quality:** constant quality (`CRF 22`) with per-resolution peak bitrate caps (`1500`–`6000 kb/s`) so clean files stay small without wasting bitrate.
  - **Audio:** ensures every language has an AAC stereo default track (built from the main track, never commentary), preserves compatible AAC/AC3/EAC3 surround and commentary tracks, and converts incompatible codecs (DTS, TrueHD, FLAC, PCM).
  - **Subtitles:** converts text subtitles to `mov_text` inside the MP4 and drops image subtitles (PGS, VobSub) that MP4 cannot hold.
- **Safe by default:** encodes to a hidden `.partial` file, probes and verifies duration, track count, and compliance, checks that the source file wasn't modified mid-encode, and replaces atomically — with an optional **Recycle Bin** (and one-click **Restore Original** in History).
- **Native Sonarr & Radarr integration:** supports multiple instances (e.g. 1080p + 4K), automatic one-click webhook setup, Remote Path Mappings, and automatic post-conversion rescanning.
- **Full \*arr System & Settings UI:** Queue with live progress/ETA, History with compliance checks & ffmpeg logs, Health Checks, Disk Space, Scheduled Tasks, Backup & Restore, Updates, Events, and Log Files.

## Supported Architectures

The Docker image is built on `ghcr.io/linuxserver/baseimage-alpine` and published to GitHub Container Registry (`ghcr.io/cidarr/cidarr`) and Docker Hub (`cidarr/cidarr`) for multi-arch deployments:

| Architecture | Tag |
|---|---|
| `x86-64` | `amd64` |
| `arm64` | `arm64v8` |

## Application Setup

Access the web UI at `http://<your-ip>:5656`.

1. **First-run setup:** create your username and password (or choose *Disabled for Local Addresses* / *External* for reverse-proxy auth).
2. **Connect Sonarr / Radarr:** go to **Settings → Sonarr** or **Settings → Radarr**, enter the URL and API key, click **Test**, and leave **Set up webhook automatically** enabled — Cidarr registers and monitors the webhook for you.
3. **Paths:** mount your media folders at the **same container paths** that Sonarr and Radarr use (for example `/tv` and `/movies`, or a unified `/data` mount). If your paths differ, add a mapping under **Remote Path Mappings** on the connection's settings page.
4. **Optional safety net:** enable the **Recycling Bin** under **Settings → Media Management** if you want originals moved into `.cidarr-recycle/<date>/` on the same volume instead of deleted immediately.

## Usage

### docker compose (recommended)

```yaml
services:
  cidarr:
    image: ghcr.io/cidarr/cidarr:latest
    container_name: cidarr
    environment:
      - PUID=1000
      - PGID=1000
      - TZ=Etc/UTC
    volumes:
      - /path/to/cidarr/config:/config
      - /path/to/tv:/tv          # same container path as in Sonarr
      - /path/to/movies:/movies  # same container path as in Radarr
    ports:
      - 5656:5656
    restart: unless-stopped
```

> Using a [TRaSH-Guides](https://trash-guides.info/Hardlinks/How-to-setup-for/Docker/) layout? Replace `/tv` and `/movies` with a single `- /path/to/data:/data` mount so Cidarr sees the exact same paths as Sonarr and Radarr. Also mirrored on Docker Hub as `cidarr/cidarr:latest`.

### docker cli

```bash
docker run -d \
  --name=cidarr \
  -e PUID=1000 \
  -e PGID=1000 \
  -e TZ=Etc/UTC \
  -p 5656:5656 \
  -v /path/to/cidarr/config:/config \
  -v /path/to/tv:/tv \
  -v /path/to/movies:/movies \
  --restart unless-stopped \
  ghcr.io/cidarr/cidarr:latest
```

## Parameters

| Parameter | Function |
|---|---|
| `-p 5656` | Web UI and webhook port |
| `-e PUID=1000` | User ID for file ownership (see [User / Group Identifiers](#user--group-identifiers)) |
| `-e PGID=1000` | Group ID for file ownership |
| `-e TZ=Etc/UTC` | Timezone for logs, schedules, and UI dates |
| `-e UMASK=002` | Optional file creation umask (standard linuxserver.io base image support) |
| `-v /config` | Persistent Cidarr data (`database.sqlite`, `app.key`, `log/`, `backups/`) |
| `-v /tv`, `-v /movies` (or `/data`) | Media volumes — use the same container paths as Sonarr/Radarr to avoid needing path mappings |

### Healthcheck

Cidarr exposes `GET /ping` returning `{"status":"OK"}` (matching Sonarr and Radarr):

```yaml
healthcheck:
  test: ["CMD-SHELL", "wget -qO- http://127.0.0.1:5656/ping || exit 1"]
  interval: 30s
  timeout: 5s
  retries: 3
```

## User / Group Identifiers

When using bind mounts (`-v`), permission mismatches can occur between the host OS and the container. Avoid this by setting `PUID` and `PGID` to match the owner of your media folders:

```bash
id your_user
```

## Reverse Proxy

If you run Cidarr behind Traefik, Caddy, Nginx Proxy Manager, or SWAG:

1. Open **Settings → General**, enable **Show Advanced**, and set:
   - **Application URL:** your external URL (e.g. `https://cidarr.example.com`), used as the default when setting up webhooks.
   - **Trusted Networks:** your reverse proxy's IP or Docker bridge CIDR (e.g. `172.17.0.1, 10.0.0.0/8`) so `X-Forwarded-*` headers are trusted.
2. If your reverse proxy handles authentication (Authelia, Authentik, etc.), you can set **Authentication Required** to **External**.

## Locked Out / Resetting Authentication

If you forget your password or misconfigure authentication, reset it from the host without losing your settings or history:

```bash
docker exec -it cidarr php artisan cidarr:reset-auth
```

Reloading the web UI will take you back to the first-run setup screen.

## Migrating from Cdarr v1

Cidarr v3 (formerly **Cdarr**, `jbreuer95/cdarr`) is a full rewrite with a new image name, database schema, and webhook format:

1. **Back up or start with a fresh `/config` directory** (v1's SQLite database is not migrated).
2. **Rescue any hidden files left behind by v1:** v1 hid files while encoding by renaming `Movie.mkv` → `.Movie.mkv`. If a v1 container crashed mid-encode, those files may still be sitting hidden in your media library. Preview them first before renaming:
   ```bash
   # List hidden media files left by v1 (skips Cidarr v3's .cidarr-recycle folder)
   find /path/to/media -path '*/.cidarr-recycle' -prune -o \
     -type f \( -name '.*.mkv' -o -name '.*.mp4' -o -name '.*.avi' -o -name '.*.mov' \) \
     ! -name '*.partial' -print
   ```
3. **Remove the old v1 webhooks** (`/api/sonarr`, `/api/radarr`) in Sonarr and Radarr under **Settings → Connect**, then let Cidarr v3 register its new authenticated webhooks automatically from **Settings → Sonarr / Radarr**.

## Updating

```bash
docker compose pull cidarr
docker compose up -d cidarr
```

Database migrations run automatically on container startup.

## License

Cidarr is open-source software licensed under the [MIT license](LICENSE).
