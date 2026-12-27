# syntax=docker/dockerfile:1

FROM ghcr.io/linuxserver/baseimage-alpine:3.25 AS ffmpeg

RUN \
  apk add --no-cache \
    build-base \
    bzip2-dev \
    chromaprint-dev \
    dav1d-dev \
    fontconfig-dev \
    freetype-dev \
    fribidi-dev \
    gmp-dev \
    lame-dev \
    libass-dev \
    libbluray-dev \
    libdrm-dev \
    libopenmpt-dev \
    libplacebo-dev \
    libtheora-dev \
    libva-dev \
    libvorbis-dev \
    libvpx-dev \
    libwebp-dev \
    meson \
    nasm \
    opencl-dev \
    openssl-dev \
    opus-dev \
    patch \
    pax-utils \
    shaderc-dev \
    vulkan-loader-dev \
    x264-dev \
    x265-dev \
    xxd \
    xz-dev \
    zimg-dev \
    zlib-dev && \
  if [ "$(apk --print-arch)" = x86_64 ]; then apk add --no-cache libvpl-dev; fi

WORKDIR /src

ADD --checksum=sha256:5df7386911bc15fd1ca783132528748d219768ae4fc5f8e0b61184f041648092 \
  https://github.com/Netflix/vmaf/archive/refs/tags/v3.2.1.tar.gz vmaf.tar.gz

RUN \
  mkdir vmaf && \
  tar -xzf vmaf.tar.gz -C vmaf --strip-components=1 && \
  meson setup vmaf/build vmaf/libvmaf \
    --prefix=/usr \
    --libdir=lib \
    --buildtype=release \
    --default-library=static \
    -Denable_docs=false \
    -Denable_tests=false \
    -Denable_tools=false && \
  meson install -C vmaf/build

ADD --checksum=sha256:f8fefe98e57cb02b884bc67b843712071b7c652822b86786fd64da7e015e4078 \
  https://github.com/jellyfin/jellyfin-ffmpeg/archive/refs/tags/v8.1.3-2.tar.gz jellyfin-ffmpeg.tar.gz

# The same options as Alpine's jellyfin-ffmpeg package, plus libvmaf, which that package leaves out:
# https://gitlab.alpinelinux.org/alpine/aports/-/blob/3.25-stable/community/jellyfin-ffmpeg/APKBUILD
# libvmaf is partly C++, so linking it statically also needs libstdc++.
# scanelf lists the libraries the programs load, in the so:<name> form that apk can install.
RUN \
  mkdir jellyfin-ffmpeg && \
  tar -xzf jellyfin-ffmpeg.tar.gz -C jellyfin-ffmpeg --strip-components=1 && \
  cd jellyfin-ffmpeg && \
  for file in debian/patches/*.patch; do patch -p1 -i "$file" || exit 1; done && \
  ./configure \
    --prefix=/usr/lib/jellyfin-ffmpeg \
    --target-os=linux \
    --extra-version=Jellyfin \
    --extra-libs=-lstdc++ \
    --disable-doc \
    --disable-ffplay \
    --disable-librtmp \
    --disable-libxcb \
    --disable-sdl2 \
    --disable-shared \
    --disable-xlib \
    --enable-chromaprint \
    --enable-gmp \
    --enable-gpl \
    --enable-libass \
    --enable-libbluray \
    --enable-libdav1d \
    --enable-libdrm \
    --enable-libfontconfig \
    --enable-libfreetype \
    --enable-libfribidi \
    --enable-libmp3lame \
    --enable-libopenmpt \
    --enable-libopus \
    --enable-libplacebo \
    --enable-libshaderc \
    --enable-libtheora \
    --enable-libvmaf \
    --enable-libvorbis \
    --enable-libvpx \
    --enable-libwebp \
    --enable-libx264 \
    --enable-libx265 \
    --enable-libzimg \
    --enable-opencl \
    --enable-openssl \
    --enable-pic \
    --enable-pthreads \
    --enable-static \
    --enable-vaapi \
    --enable-version3 \
    --enable-vulkan \
    $([ "$(apk --print-arch)" = x86_64 ] && echo --enable-libvpl) && \
  make -j"$(nproc)" ffmpeg ffprobe && \
  mkdir /usr/lib/jellyfin-ffmpeg && \
  cp ffmpeg ffprobe /usr/lib/jellyfin-ffmpeg/ && \
  scanelf --needed --nobanner --format '%n#p' ffmpeg ffprobe | tr ',' '\n' | sort -u | sed 's/^/so:/' > /usr/lib/jellyfin-ffmpeg/libraries

FROM ghcr.io/linuxserver/baseimage-alpine:3.25 AS av-scenechange

RUN \
  apk add --no-cache \
    build-base \
    cargo \
    nasm

WORKDIR /src

ADD --checksum=sha256:5c3f43dfe38335514e5de4a2313f5684dbbf3433bd67db35b15f8fb344da16ea \
  https://static.crates.io/crates/av-scenechange/av-scenechange-0.25.0.crate av-scenechange.tar.gz

RUN \
  mkdir av-scenechange && \
  tar -xzf av-scenechange.tar.gz -C av-scenechange --strip-components=1 && \
  cd av-scenechange && \
  cargo build --release --locked --bin av-scenechange && \
  cp target/release/av-scenechange /usr/bin/

FROM ghcr.io/linuxserver/baseimage-alpine:3.25 AS base

COPY --from=ffmpeg /usr/lib/jellyfin-ffmpeg/ /usr/lib/jellyfin-ffmpeg/
COPY --from=av-scenechange /usr/bin/av-scenechange /usr/bin/av-scenechange

RUN \
  apk add --no-cache \
    findmnt \
    libgcc \
    nginx \
    php85 \
    php85-ctype \
    php85-curl \
    php85-dom \
    php85-fileinfo \
    php85-fpm \
    php85-iconv \
    php85-intl \
    php85-mbstring \
    php85-openssl \
    php85-pcntl \
    php85-pdo_sqlite \
    php85-phar \
    php85-posix \
    php85-session \
    php85-simplexml \
    php85-tokenizer \
    php85-xml \
    php85-xmlwriter \
    php85-zip \
    php85-zlib \
    sqlite \
    $(cat /usr/lib/jellyfin-ffmpeg/libraries) && \
  sed -i \
    -e 's/^user = nobody/user = abc/' \
    -e 's/^group = nobody/group = abc/' \
    -e 's/^;clear_env = no/clear_env = no/' \
    -e 's/^;catch_workers_output = yes/catch_workers_output = yes/' \
    -e 's/^;decorate_workers_output = no/decorate_workers_output = no/' \
    /etc/php85/php-fpm.d/www.conf && \
  sed -i 's#^;error_log = .*#error_log = /proc/self/fd/2#' /etc/php85/php-fpm.conf && \
  mkdir -p /home/abc && \
  usermod -d /home/abc abc

ENV HOME=/home/abc

COPY docker/root/ /

EXPOSE 5656
VOLUME /config

FROM base AS build

RUN apk add --no-cache nodejs npm

COPY --from=composer/composer:2-bin /composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY . .
RUN \
  composer dump-autoload --optimize --classmap-authoritative --no-dev && \
  npm run build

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
COPY --from=build --chown=abc:abc /app/resources/views /app/resources/views
COPY --from=build --chown=abc:abc /app/routes /app/routes
COPY --from=build --chown=abc:abc /app/storage /app/storage
COPY --from=build --chown=abc:abc /app/vendor /app/vendor
COPY --from=build --chown=abc:abc /app/artisan /app/composer.json /app/

FROM base AS dev

RUN \
  apk add --no-cache \
    git \
    github-cli \
    nodejs \
    npm \
    openssh-client \
    php85-pecl-pcov && \
  echo 'memory_limit = 1G' > /etc/php85/conf.d/99-dev.ini

ENV APP_ENV=local

COPY --from=composer/composer:2-bin /composer /usr/bin/composer
COPY docker/dev/root/ /
