# syntax=docker/dockerfile:1
#
# One image definition for every environment.
#   base         FrankenPHP (classic mode) + PHP extensions + Composer, non-root user
#   development  base + dev php.ini; code is bind-mounted
#   vendor       production Composer dependencies only (no dev packages)
#   production   runtime code + vendor, no tests/docs/notes/specs/.env, non-root uid 1000, health check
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

# ---------------------------------------------------------------------------
# Production dependencies. Only composer.json/composer.lock are copied first so this layer is cached until they change.
FROM base AS vendor
USER root
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

# ---------------------------------------------------------------------------
# What a reviewer runs from Docker Hub. Nothing environment-specific is baked in: no .env, no key, no
# credentials. Everything is read at run time (see docker-compose.hub.yml). Tests are not shipped.
FROM base AS production

# The user is created in `base` with build arguments UID/GID (the host's in development). The published image must
# not depend on who builds it, so the build fails if it is not 1000.
RUN test "$(id -u app)" = "1000" && test "$(id -g app)" = "1000"

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

WORKDIR /app
COPY --chown=app:app --from=vendor /app/vendor ./vendor
COPY --chown=app:app composer.json composer.lock artisan ./
COPY --chown=app:app app ./app
COPY --chown=app:app bootstrap ./bootstrap
COPY --chown=app:app config ./config
COPY --chown=app:app database ./database
COPY --chown=app:app public ./public
COPY --chown=app:app resources ./resources
COPY --chown=app:app routes ./routes
COPY --chown=app:app storage ./storage
COPY --chown=app:app docker/entrypoint.sh ./docker/entrypoint.sh

# Autoloader and package discovery run here, with production dependencies only.
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev --no-scripts \
    && php artisan package:discover --ansi \
    && mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && chown -R app:app /app/storage /app/bootstrap/cache \
    && chmod +x docker/entrypoint.sh

# Mount point of the volume that holds the generated APP_KEY (docker-compose.hub.yml). Created here, owned by the
# application user and private, so a new named volume starts with the right owner and mode.
RUN mkdir /keys && chown app:app /keys && chmod 700 /keys

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=json_stderr

USER app

# The web container answers /health. The worker and scheduler containers run the same image with another command and
# switch this check off in the compose file.
HEALTHCHECK --interval=10s --timeout=3s --start-period=60s --retries=5 \
    CMD curl -fsS http://127.0.0.1:8000/health || exit 1

ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
