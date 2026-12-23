#!/usr/bin/env bash
# Runs the two-account workload with fixed switches, so a run can be repeated by anyone:
#   scripts/workload.sh <handler: broken|safe> <protection: off|on> <name>
# Sets the two switches in .env for the duration of the run (the original file is restored afterwards, even on error),
# restarts the workers and the scheduler so they load them, empties the queue, runs the workload through the real
# path and writes docs/evidence/workload-<name>.{md,json}. The scheduler is stopped meanwhile so that it adds no jobs.
set -euo pipefail

handler=${1:?handler: broken|safe}
protection=${2:?protection: off|on}
name=${3:?name of the run}
compose=${COMPOSE:-docker compose}
throttle_ms=${FANSAPI_THROTTLE_DELAY_MS:-1500}

cd "$(dirname "$0")/.."
[[ -f .env ]] || cp .env.example .env
backup=$(mktemp)
cp .env "$backup"

restore() {
  cp "$backup" .env && rm -f "$backup"
  $compose restart app >/dev/null
  $compose exec -T horizon php artisan horizon:terminate >/dev/null || true
  $compose start scheduler >/dev/null
}
trap restore EXIT

set_env() { # set_env KEY VALUE
  if grep -q "^$1=" .env; then sed -i "s|^$1=.*|$1=$2|" .env; else printf '%s=%s\n' "$1" "$2" >> .env; fi
}
set_env FANSAPI_HANDLER "$handler"
set_env FANSAPI_QUEUE_PROTECTION "$protection"
set_env FANSAPI_THROTTLE_DELAY_MS "$throttle_ms"

$compose stop scheduler >/dev/null
$compose restart app >/dev/null
$compose up -d --wait app >/dev/null
$compose exec -T horizon php artisan horizon:terminate >/dev/null || true
for _ in $(seq 1 30); do $compose exec -T horizon php artisan horizon:status 2>/dev/null | grep -q running && break; sleep 2; done
$compose exec -T app php artisan queue:clear redis --queue=default --force >/dev/null

commit=$(git rev-parse --short HEAD 2>/dev/null || true)
$compose exec -T app php artisan workload:run --profiles=8 --burst=20 --wait=240 \
  --commit="$commit" --output="docs/evidence/workload-$name"
