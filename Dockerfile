# syntax=docker/dockerfile:1

FROM ghcr.io/linuxserver/baseimage-alpine:3.24 AS base

RUN \
  apk add --no-cache \
    findmnt \
    jellyfin-ffmpeg=7.1.3_p5-r0 \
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
    sqlite && \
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
