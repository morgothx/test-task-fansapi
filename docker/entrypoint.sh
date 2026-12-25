#!/bin/sh
# Container start-up contract (see .kiro/specs/setup/design.md):
#   - install Composer dependencies if vendor/ is missing
#   - APP_KEY empty: generate it when APP_ENV=local, otherwise fail naming APP_KEY
#   - RUN_MIGRATIONS=true: run migrations
#   - APP_ENV=production: cache configuration, routes and events (here, not at build time, because the
#     configuration must come from the environment variables of THIS deployment)
#   - then exec the given command
set -e
cd /app

# Value of a variable: process environment first, then the .env file.
env_value() {
    eval "current=\${$1:-}"
    if [ -n "$current" ]; then
        printf '%s' "$current"
        return
    fi
    if [ -f .env ]; then
        grep -E "^$1=" .env | head -n1 | cut -d= -f2- | tr -d '"' || true
    fi
}

if [ ! -f .env ] && [ -f .env.example ]; then
    cp .env.example .env
fi

if [ ! -d vendor ]; then
    composer install --no-interaction --prefer-dist
fi

APP_ENV_VALUE=$(env_value APP_ENV)
if [ -z "$(env_value APP_KEY)" ]; then
    if [ "$APP_ENV_VALUE" = "local" ]; then
        php artisan key:generate --no-interaction
    else
        echo "APP_KEY is required when APP_ENV is not local" >&2
        exit 1
    fi
fi

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force --no-interaction
fi

if [ "$APP_ENV_VALUE" = "production" ]; then
    php artisan optimize --no-interaction
fi

exec "$@"
