<p align="center">
  <img src="https://raw.githubusercontent.com/Cidarr/Cidarr/main/public/logo-on-light.svg#gh-light-mode-only" alt="Cidarr" width="220" />
  <img src="https://raw.githubusercontent.com/Cidarr/Cidarr/main/public/logo-on-dark.svg#gh-dark-mode-only" alt="Cidarr" width="220" />
</p>

<p align="center">
  <a href="https://github.com/Cidarr/Cidarr/releases"><img src="https://img.shields.io/github/v/release/Cidarr/Cidarr?style=flat-square&logo=github" alt="GitHub Release" /></a>
  <a href="https://github.com/Cidarr/Cidarr/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/Cidarr/Cidarr/ci.yml?branch=main&style=flat-square&label=CI" alt="CI" /></a>
  <a href="https://hub.docker.com/r/cidarr/cidarr"><img src="https://img.shields.io/docker/pulls/jbreuer95/cdarr?style=flat-square&logo=docker&logoColor=white" alt="Docker Pulls" /></a>
  <a href="https://hub.docker.com/r/cidarr/cidarr"><img src="https://img.shields.io/docker/image-size/cidarr/cidarr/latest?style=flat-square&logo=docker&logoColor=white&label=image%20size" alt="Docker Image Size" /></a>
  <a href="https://github.com/Cidarr/Cidarr/blob/main/LICENSE"><img src="https://img.shields.io/github/license/Cidarr/Cidarr?style=flat-square" alt="License" /></a>
  <a href="https://github.com/sponsors/wake-up-jelle"><img src="https://img.shields.io/badge/Sponsor-GitHub-ea4aaa?style=flat-square&logo=githubsponsors&logoColor=white" alt="Sponsor on GitHub" /></a>
</p>

Cidarr converts videos imported by Sonarr and Radarr into a format that Jellyfin, Plex, and Emby can direct-play without transcoding on the fly.

The container follows the linuxserver.io layout on port 5656, with configuration in `/config` and `PUID`/`PGID` file ownership.

## What it does

- Cidarr probes each imported file with `ffprobe` and skips files that already match the target profile.
- Cidarr writes MP4 files with `+faststart` so playback starts before the file finishes loading.
- Cidarr encodes non-compliant video to 8-bit H.264 with `yuv420p` and `bt709`, capped at 1080p and 30 fps. It handles deinterlacing, anamorphic scaling, and HDR or Dolby Vision tonemapping with `tonemapx`. Compliant video streams copy without re-encoding.
- When a video needs re-encoding, Smart Quality encodes short samples, measures their quality with VMAF, and picks the highest CRF that still meets the profile's target. A profile can use a fixed CRF instead, or the experimental and very slow per-scene mode, which finds the right CRF for every scene. It can also limit the bitrate for each resolution.
- Each language gets an AAC stereo default audio track built from the main track rather than commentary. Compatible AAC, AC3, and EAC3 tracks stay untouched. DTS, TrueHD, FLAC, and PCM tracks convert to compatible codecs.
- Text subtitles convert to `mov_text` inside the MP4. Image subtitles such as PGS and VobSub are dropped because MP4 cannot store them.
- Each conversion writes to a hidden `.partial` file next to the source. Cidarr probes the output to check duration, tracks, and compliance, verifies that the source file did not change during the encode, and replaces the original atomically.
- Originals move to `.cidarr-recycle/YYYY-MM-DD/` on the same volume when the Recycling Bin is enabled, and can be restored from History.
- Cidarr connects to multiple Sonarr and Radarr instances, registers webhooks from the connection settings page, supports Remote Path Mappings, and triggers a rescan after replacement.
- Cidarr can tell Jellyfin, Emby and Plex to update their library after it replaces or restores a file.
- The web UI includes Queue with progress and ETA, History with compliance checks and ffmpeg logs, Health Checks, Disk Space, Scheduled Tasks, Backup and Restore, Updates, Events, and Log Files.

## Supported architectures

The image uses `ghcr.io/linuxserver/baseimage-ubuntu` and publishes to GitHub Container Registry at `ghcr.io/cidarr/cidarr` and Docker Hub at `cidarr/cidarr`.

| Architecture | Tag |
|---|---|
| `x86-64` | `amd64` |
| `arm64` | `arm64v8` |

## Application setup

Open the web UI at `http://<your-ip>:5656`.

1. Create a username and password on the first-run screen, or select Disabled for Local Addresses or External if a reverse proxy handles login.
2. Open Settings, then Sonarr or Radarr. Enter the URL and API key, click Test, and leave Set up webhook automatically checked so Cidarr registers the webhook for you.
3. Mount your media folders at the same container paths that Sonarr and Radarr use, such as `/tv` and `/movies`, or a single `/data` mount. If the container paths differ, add a mapping under Remote Path Mappings on the connection settings page.
4. Enable the Recycling Bin under Settings, then Media Management if you want originals moved to `.cidarr-recycle/<date>/` instead of deleted after replacement.
5. To keep your media server up to date, open Settings, then Connect, and add Jellyfin, Emby or Plex. If it uses other paths than Cidarr, fill in Map Paths.

## Usage

### Docker Compose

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
    cpu_shares: 256  # other containers go first when the processor is busy
    restart: unless-stopped
```

Converting videos can use the whole processor. The `cpu_shares` line lets other containers, such as Jellyfin or Plex, go first when the server is busy. When it isn't, Cidarr still runs at full speed. To always keep part of the processor free, open Settings, then Encoding, and lower Processor Threads.

If you follow the [TRaSH-Guides](https://trash-guides.info/Hardlinks/How-to-setup-for/Docker/) layout, replace `/tv` and `/movies` with a single `- /path/to/data:/data` mount so Cidarr sees the same paths as Sonarr and Radarr. The same image is mirrored on Docker Hub as `cidarr/cidarr:latest`.

### Docker CLI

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
  --cpu-shares=256 \
  --restart unless-stopped \
  ghcr.io/cidarr/cidarr:latest
```

## Hardware encoding

Cidarr can encode on an Intel, AMD or NVIDIA graphics card. This is usually faster, but files are usually larger at the same quality. If the card can't encode a video, Cidarr uses the processor.

For Intel and AMD, add this to the `cidarr` service in your Compose file, or `--device /dev/dri:/dev/dri` to `docker run`:

```yaml
devices:
  - /dev/dri:/dev/dri
```

For NVIDIA, install the driver and the [NVIDIA Container Toolkit](https://docs.nvidia.com/datacenter/cloud-native/container-toolkit/latest/install-guide.html) on the host. Then add this to the `cidarr` service, or `--gpus all` to `docker run`:

```yaml
deploy:
  resources:
    reservations:
      devices:
        - driver: nvidia
          count: all
          capabilities: [gpu]
```

Recreate the container, open Settings, then Encoding, choose the card, click Test, and save.

Intel and NVIDIA cards haven't been tested on real hardware yet. If something doesn't work, please [open an issue](https://github.com/Cidarr/Cidarr/issues) with the result of the Test button.

## Parameters

| Parameter | Function |
|---|---|
| `-p 5656` | Web UI and webhook port. |
| `-e PUID=1000` | User ID for file ownership. See [User and group identifiers](#user-and-group-identifiers). |
| `-e PGID=1000` | Group ID for file ownership. |
| `-e TZ=Etc/UTC` | Timezone for scheduled tasks, such as the daily backup. The web UI shows dates in the timezone of your browser, and log files use UTC. |
| `-v /config` | Stores `database.sqlite`, `app.key`, `log/`, and `backups/`. |
| `-v /tv`, `-v /movies` | Media volumes. Use the same container paths as Sonarr and Radarr, or mount `/data` if your stack uses a single root. |
| `-e UMASK=002` | Optional file creation umask supported by the linuxserver.io base image. |
| `--device /dev/dri` | Optional. Passes an Intel or AMD graphics card to Cidarr. See [Hardware encoding](#hardware-encoding). |
| `--gpus all` | Optional. Passes NVIDIA graphics cards to Cidarr. See [Hardware encoding](#hardware-encoding). |

### Healthcheck

`GET /ping` returns `{"status":"OK"}`, the same contract as Sonarr and Radarr.

```yaml
healthcheck:
  test: ["CMD-SHELL", "wget -qO- http://127.0.0.1:5656/ping || exit 1"]
  interval: 30s
  timeout: 5s
  retries: 3
```

## User and group identifiers

Bind mounts can hit permission errors between the host OS and the container. Set `PUID` and `PGID` to match the owner of your media folders:

```bash
id your_user
```

## Reverse proxy

Cidarr trusts private and Docker networks by default, so Traefik, Caddy, Nginx Proxy Manager, SWAG, and Cloudflare Tunnel work over HTTPS out of the box.

For optional reverse proxy settings:

1. Open Settings, then General, and click Show Advanced.
2. Set Application URL to your external URL, such as `https://cidarr.example.com`. Cidarr uses this as the default URL when registering webhooks.
3. Set Trusted Networks only if your reverse proxy sits outside private/Docker networks (such as a remote VPS) or if you want to restrict trust to specific proxy IPs.
4. Set Authentication Required to External if your reverse proxy handles login with Authelia or Authentik.

## Resetting authentication

If you forget your password or misconfigure authentication, reset it from the host without losing settings or conversion history:

```bash
docker exec -it cidarr reset-auth
```

Reload the web UI to open the first-run setup screen again.

## Migrating from Cdarr v1

Cidarr v3 replaces Cdarr v1, previously published as `jbreuer95/cdarr`. It uses a new image name, database schema, and webhook format.

1. Start with a fresh `/config` directory. Cidarr v3 does not migrate the v1 SQLite database.
2. Check for hidden files left behind by v1. Cdarr v1 hid files during transcoding by renaming `Movie.mkv` to `.Movie.mkv`, and a crashed encode left those files hidden on disk. Preview them before renaming:
   ```bash
   # List hidden media files left by v1, skipping Cidarr v3's .cidarr-recycle folder
   find /path/to/media -path '*/.cidarr-recycle' -prune -o \
     -type f \( -name '.*.mkv' -o -name '.*.mp4' -o -name '.*.avi' -o -name '.*.mov' \) \
     ! -name '*.partial' -print
   ```
3. Remove the old v1 webhooks at `/api/sonarr` and `/api/radarr` in Sonarr and Radarr under Settings, then Connect. Let Cidarr v3 register its new authenticated webhooks from Settings, then Sonarr or Radarr.

## Updating

```bash
docker compose pull cidarr
docker compose up -d cidarr
```

Database migrations run automatically when the container starts.

## License

Cidarr is open-source software licensed under the [MIT license](LICENSE).
