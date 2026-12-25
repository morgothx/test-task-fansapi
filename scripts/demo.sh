#!/usr/bin/env bash
# One command for the live demo.
#   scripts/demo.sh                                  active switches and the list of cases
#   scripts/demo.sh new_format --handler=broken      the incident: likes 120000 -> 0 and the job still "completed"
#   scripts/demo.sh new_format --handler=safe        the same refresh with the correct handler
#   scripts/demo.sh recovery                         a rate-limited account recovers by itself (protection on)
#   scripts/demo.sh reset                            safe handler, baseline data, clean simulator
# Other options go to `php artisan demo`: --protection=on|off, --wait=SECONDS.
# --handler is handled here, not in PHP: workers read FANSAPI_HANDLER when they start, so .env is edited and Horizon is
# restarted from the host (`horizon:terminate` only reaches a master running in the same container). Docker brings
# Horizon back (restart policy). The handler stays as set until the next --handler or `reset`.
set -euo pipefail

compose=${COMPOSE:-docker compose}
cd "$(dirname "$0")/.."
[[ -f .env ]] || cp .env.example .env

handler=""
args=()
for arg in "$@"; do
  case "$arg" in
    --handler=*) handler=${arg#--handler=} ;;
    *) args+=("$arg") ;;
  esac
done
[[ "${args[0]:-}" == "reset" && -z "$handler" ]] && handler=safe

horizon_running() { $compose exec -T app php artisan horizon:status 2>/dev/null | grep -q running; }

if [[ -n "$handler" ]]; then
  [[ "$handler" == "broken" || "$handler" == "safe" ]] || { echo "--handler takes broken or safe" >&2; exit 2; }
  current=$(grep -E '^FANSAPI_HANDLER=' .env | tail -1 | cut -d= -f2 || true)
  if [[ "$current" != "$handler" ]]; then
    echo "Switching the workers from '${current:-unset}' to '$handler' (edits .env, restarts Horizon)..."
    if grep -q '^FANSAPI_HANDLER=' .env; then sed -i "s|^FANSAPI_HANDLER=.*|FANSAPI_HANDLER=$handler|" .env; else printf 'FANSAPI_HANDLER=%s\n' "$handler" >> .env; fi
    $compose exec -T horizon php artisan horizon:terminate >/dev/null
    for _ in $(seq 1 30); do horizon_running || break; sleep 1; done
    for _ in $(seq 1 60); do horizon_running && break; sleep 2; done
    horizon_running || { echo "Horizon did not come back. Check: $compose ps horizon" >&2; exit 1; }
    echo "Workers ready."
  fi
fi

exec $compose exec -T app php artisan demo "${args[@]}"
