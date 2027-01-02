# syntax=docker/dockerfile:1

# hardware-packages downloads ffmpeg and the graphics drivers, in a folder for each processor type.
FROM scratch AS hardware-packages

# Jellyfin's package holds ffmpeg and ffprobe, with the AMD and Intel drivers that go with them.
ADD --checksum=sha256:e8876066aa6579b1a00e21381e5400021e53a982723257bec6a3cef6c1ad4068 \
  https://github.com/jellyfin/jellyfin-ffmpeg/releases/download/v8.1.3-2/jellyfin-ffmpeg8_8.1.3-2-resolute_amd64.deb /amd64/jellyfin-ffmpeg.deb
ADD --checksum=sha256:7275caec563f0a306bae222767eb56510febac4245b62fcf25ab77bf85bf0f5c \
  https://github.com/jellyfin/jellyfin-ffmpeg/releases/download/v8.1.3-2/jellyfin-ffmpeg8_8.1.3-2-resolute_arm64.deb /arm64/jellyfin-ffmpeg.deb

# Intel's OpenCL driver needs these exact versions together. They match Jellyfin's Docker image:
# https://github.com/jellyfin/jellyfin-packaging/blob/master/docker/Dockerfile
ADD --checksum=sha256:61712caaddeba3d38e4f79e2a0fb23fea25596ca2d72c3144c6eea2331ec4301 \
  https://github.com/intel/compute-runtime/releases/download/26.35.39758.10/intel-opencl-icd_26.35.39758.10-0_amd64.deb /amd64/intel-opencl-icd.deb
ADD --checksum=sha256:6031a63d6e8a12ce61c14efc15f2c8e727061286e3820b8594e6d00615e04d54 \
  https://github.com/intel/compute-runtime/releases/download/26.35.39758.10/libigdgmm12_22.10.0_amd64.deb /amd64/libigdgmm12.deb
ADD --checksum=sha256:0a6e64a663ae65a0fa02d6912ae3b6b37cf85b90c21cc423fd9fef70aaf4f628 \
  https://github.com/intel/intel-graphics-compiler/releases/download/v2.41.5/intel-igc-core-2_2.41.5+22716_amd64.deb /amd64/intel-igc-core.deb
ADD --checksum=sha256:779e1b9e88098eb25711e9a8f67c2752665bad22f134aa40ed5649f6e1b87058 \
  https://github.com/intel/intel-graphics-compiler/releases/download/v2.41.5/intel-igc-opencl-2_2.41.5+22716_amd64.deb /amd64/intel-igc-opencl.deb

# vmaf unpacks Netflix's program that measures video quality.
FROM ghcr.io/linuxserver/baseimage-ubuntu:resolute AS vmaf

RUN \
  apt-get update && \
  apt-get install -y --no-install-recommends unzip

ADD --checksum=sha256:c0bb6d354f7009530fab5749e1309bd90f9c45a5a10e90250e6e558c48cfdd02 \
  https://github.com/Netflix/vmaf/releases/download/v3.2.1/vmaf-linux-x86_64-gcc.zip /vmaf/amd64.zip
ADD --checksum=sha256:94fddd3fa6440c68664d0498eb0716ae0808e2bae2ecede767deb6a30753c74e \
  https://github.com/Netflix/vmaf/releases/download/v3.2.1/vmaf-linux-arm64-clang.zip /vmaf/arm64.zip

RUN \
  unzip "/vmaf/$(dpkg --print-architecture).zip" vmaf -d /usr/bin && \
  chmod 755 /usr/bin/vmaf

# av-scenechange compiles the program that finds where scenes start.
FROM ghcr.io/linuxserver/baseimage-ubuntu:resolute AS av-scenechange

RUN \
  apt-get update && \
  apt-get install -y --no-install-recommends \
    build-essential \
    cargo-1.97 \
    nasm

WORKDIR /src

# The patch prints where each scene starts as soon as it is found. Without it, av-scenechange only prints them at the end.
COPY docker/av-scenechange.patch .
ADD --checksum=sha256:5c3f43dfe38335514e5de4a2313f5684dbbf3433bd67db35b15f8fb344da16ea \
  https://static.crates.io/crates/av-scenechange/av-scenechange-0.25.0.crate av-scenechange.tar.gz

RUN \
  mkdir av-scenechange && \
  tar -xzf av-scenechange.tar.gz -C av-scenechange --strip-components=1 && \
  cd av-scenechange && \
  patch -p1 < ../av-scenechange.patch && \
  RUSTC=rustc-1.97 cargo-1.97 build --release --locked --bin av-scenechange && \
  cp target/release/av-scenechange /usr/bin/

# base holds everything Cidarr needs to run, without Cidarr itself.
FROM ghcr.io/linuxserver/baseimage-ubuntu:resolute AS base

RUN --mount=from=hardware-packages,target=/hardware-packages \
  apt-get update && \
  apt-get install -y --no-install-recommends /hardware-packages/"$(dpkg --print-architecture)"/*.deb && \
  apt-get clean && \
  rm -rf /var/lib/apt/lists/* /var/tmp/* /tmp/*

# php8.5-fpm needs systemd or systemd-standalone-tmpfiles. Naming the small one keeps systemd out of the image.
RUN \
  apt-get update && \
  apt-get install -y --no-install-recommends \
    nginx \
    php8.5-cli \
    php8.5-curl \
    php8.5-fpm \
    php8.5-intl \
    php8.5-mbstring \
    php8.5-sqlite3 \
    php8.5-xml \
    php8.5-zip \
    sqlite3 \
    systemd-standalone-tmpfiles \
    util-linux && \
  apt-get clean && \
  rm -rf /var/lib/apt/lists/* /var/tmp/* /tmp/*

COPY --from=vmaf /usr/bin/vmaf /usr/bin/vmaf
COPY --from=av-scenechange /usr/bin/av-scenechange /usr/bin/av-scenechange

RUN \
  mkdir -p /home/abc && \
  usermod -d /home/abc abc

ENV HOME=/home/abc
# linuxserver's init adds abc to the group that owns these devices.
ENV ATTACHED_DEVICES_PERMS="/dev/dri -type c"
# Tells the NVIDIA Container Toolkit which driver libraries to pass in from the host. Encoding needs video, which is off by default.
ENV NVIDIA_DRIVER_CAPABILITIES="compute,video,utility"
# Turns off a part of AMD's driver that is unstable when HDR is converted to SDR on the card. Jellyfin does the same:
# https://github.com/jellyfin/jellyfin/blob/master/MediaBrowser.Controller/MediaEncoding/EncodingHelper.cs
ENV AMD_DEBUG="noefc"

COPY docker/root/ /

EXPOSE 5656
VOLUME /config

# tools adds Node.js and Composer, which only building and developing Cidarr need.
FROM base AS tools

# The official Node.js builds load libatomic.
RUN \
  apt-get update && \
  apt-get install -y --no-install-recommends libatomic1

COPY --from=node:26-trixie-slim /usr/local/ /usr/local/
COPY --from=composer/composer:2-bin /composer /usr/bin/composer

# build installs Cidarr's packages and compiles the frontend.
FROM tools AS build

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY . .
RUN \
  composer dump-autoload --optimize --classmap-authoritative --no-dev && \
  npm run build

# prod is the image that users run.
FROM base AS prod

ARG CIDARR_VERSION=dev
ENV CIDARR_VERSION=${CIDARR_VERSION}

LABEL org.opencontainers.image.title="Cidarr" \
  org.opencontainers.image.description="Proactive direct-play video converter for Sonarr and Radarr" \
  org.opencontainers.image.source="https://github.com/Cidarr/Cidarr" \
  org.opencontainers.image.licenses="MIT"

COPY --from=build --chown=abc:abc /app/app /app/app
COPY --from=build --chown=abc:abc /app/bootstrap /app/bootstrap
COPY --from=build --chown=abc:abc /app/config /app/config
COPY --from=build --chown=abc:abc /app/database /app/database
COPY --from=build --chown=abc:abc /app/public /app/public
COPY --from=build --chown=abc:abc /app/resources/cloudflare /app/resources/cloudflare
COPY --from=build --chown=abc:abc /app/resources/views /app/resources/views
COPY --from=build --chown=abc:abc /app/routes /app/routes
COPY --from=build --chown=abc:abc /app/storage /app/storage
COPY --from=build --chown=abc:abc /app/vendor /app/vendor
COPY --from=build --chown=abc:abc /app/artisan /app/composer.json /app/

# dev is the development container. It gets Cidarr's code from a volume.
FROM tools AS dev

ADD --chmod=644 https://cli.github.com/packages/githubcli-archive-keyring.gpg /etc/apt/keyrings/githubcli.gpg

# Ubuntu's own gh package is years behind, so this uses GitHub's repository.
RUN \
  echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/githubcli.gpg] https://cli.github.com/packages stable main" > /etc/apt/sources.list.d/github-cli.list && \
  apt-get update && \
  apt-get install -y --no-install-recommends \
    gh \
    git \
    less \
    openssh-client \
    php8.5-pcov

ENV APP_ENV=local

COPY docker/dev/root/ /
