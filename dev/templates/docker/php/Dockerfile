# syntax=docker/dockerfile:1.7
ARG PHP_VERSION=8.4

FROM php:${PHP_VERSION}-fpm-bookworm

ARG INSTALL_XDEBUG=false
ARG UID=1000
ARG GID=1000

# https://github.com/mlocati/docker-php-extension-installer
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/

# Extensions WordPress and TypeRocket use, plus Composer for dependency
# management inside the container. Xdebug is optional (INSTALL_XDEBUG=true).
RUN set -eux; \
    install-php-extensions \
        bcmath \
        exif \
        gd \
        intl \
        mysqli \
        opcache \
        pdo_mysql \
        zip \
        @composer; \
    if [ "$INSTALL_XDEBUG" = "true" ]; then install-php-extensions xdebug; fi

# Git and unzip for Composer, a MySQL client for WP-CLI database commands.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        default-mysql-client \
        git \
        less \
        unzip; \
    rm -rf /var/lib/apt/lists/*

# WP-CLI
RUN set -eux; \
    curl -fsSL -o /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar; \
    chmod +x /usr/local/bin/wp

# Match the PHP-FPM user to the host user so files written by WordPress
# (uploads, caches) and by Composer stay owned by you on Linux hosts.
RUN set -eux; \
    groupmod -o -g "$GID" www-data; \
    usermod -o -u "$UID" -g "$GID" www-data

ENV XDEBUG_MODE=off

WORKDIR /var/www/html
