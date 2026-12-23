# syntax=docker/dockerfile:1
#
# One image definition for every environment.
#   base         FrankenPHP (classic mode) + PHP extensions + Composer, non-root user
#   development  base + dev php.ini; code is bind-mounted
# The production stage is added in spec 5 (scaling-and-delivery).
#
# The tag is pinned to an exact PHP patch release on purpose: a floating tag
# (php8.6, latest) could reuse a cached, unpatched layer on rebuild.
# Tried 8.6.1 first: its image has no pear/pecl, so phpredis needed a manual phpize build.
# 8.5.14 carries the same 17 Dec 2026 security fixes and installs redis normally.

ARG FRANKENPHP_IMAGE=dunglas/frankenphp:1.14.2-php8.5.14-trixie
ARG COMPOSER_IMAGE=composer:2.11.4

FROM ${COMPOSER_IMAGE} AS composer

FROM ${FRANKENPHP_IMAGE} AS base

ARG UID=1000
ARG GID=1000

# opcache and posix ship with PHP; pcntl is required by Horizon.
RUN install-php-extensions pdo_pgsql redis intl bcmath pcntl zip

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcap2-bin unzip curl git \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/bin/composer

# Unprivileged user with the host UID so bind-mounted files keep sane ownership.
# FrankenPHP listens on :8000, so it needs no capability to bind a low port.
RUN groupadd --gid ${GID} app \
    && useradd --uid ${UID} --gid app --create-home --shell /bin/bash app \
    && setcap -r /usr/local/bin/frankenphp \
    && chown -R app:app /config/caddy /data/caddy

COPY docker/frankenphp/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/php/conf.d/10-fansapi.ini "$PHP_INI_DIR/conf.d/10-fansapi.ini"

WORKDIR /app
ENV SERVER_NAME=:8000
EXPOSE 8000

# ---------------------------------------------------------------------------
FROM base AS development

RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

USER app

CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
