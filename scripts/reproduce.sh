#!/usr/bin/env bash
# Reproduces the incident through the real path (Redis queue -> Horizon worker -> HTTP -> handler -> PostgreSQL):
#   scripts/reproduce.sh [handler: broken|safe]     (default: broken)
# Sets FANSAPI_HANDLER in .env for the run, restarts the workers so they use it, runs `incident:reproduce`,
# prints the table and restores the original .env (also on error). The table is written to
# storage/app/incident-reproduction-<handler>.md (not tracked); the recorded ones are in docs/evidence/.
set -euo pipefail

handler=${1:-broken}
compose=${COMPOSE:-docker compose}

cd "$(dirname "$0")/.."
[[ -f .env ]] || cp .env.example .env
backup=$(mktemp)
cp .env "$backup"

restore() {
  cp "$backup" .env && rm -f "$backup"
  $compose restart app >/dev/null
  $compose exec -T horizon php artisan horizon:terminate >/dev/null || true
}
trap restore EXIT

if grep -q '^FANSAPI_HANDLER=' .env; then sed -i "s|^FANSAPI_HANDLER=.*|FANSAPI_HANDLER=$handler|" .env; else printf 'FANSAPI_HANDLER=%s\n' "$handler" >> .env; fi

$compose up -d --wait app >/dev/null
$compose restart app >/dev/null
$compose up -d --wait app >/dev/null
$compose exec -T horizon php artisan horizon:terminate >/dev/null || true
for _ in $(seq 1 30); do $compose exec -T horizon php artisan horizon:status 2>/dev/null | grep -q running && break; sleep 2; done

out="storage/app/incident-reproduction-$handler.md"
$compose exec -T app php artisan incident:baseline >/dev/null
$compose exec -T app php artisan incident:reproduce --output="$out"
echo; cat "$out"
