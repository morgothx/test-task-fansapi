#!/bin/sh
# Idempotently create the test database. Postgres init scripts only run on a
# fresh volume, so existing volumes would otherwise miss it.
set -e
docker compose exec -T db sh -c 'psql -U "$POSTGRES_USER" -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname = '"'"'fansapi_testing'"'"'" | grep -q 1 || createdb -U "$POSTGRES_USER" fansapi_testing'
