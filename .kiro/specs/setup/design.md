# Design Document: setup

## Overview
**Purpose**: a Docker-only Laravel 13 skeleton on PHP 8.5.14 that later specs build on: web, Horizon, scheduler, PostgreSQL, Redis, Pest and CI.
**Users**: the engineer (develop, demo live) and reviewers (clone, start, test).
**Impact**: turns an empty repository into a runnable, tested, CI-checked application with no domain logic.

### Goals
- `make up` starts everything from a clean checkout; `make test` runs the suite. Nothing needs host PHP.
- Same image and Compose stack for development, tests and CI.
- No secrets in Git or image context.

### Non-Goals
- Profiles, jobs, upstream, retries, rate limiting (specs 2 to 4).
- Production image, Docker Hub, zip, README, AI.md (spec 5).
- Frontend build, mail, object storage.

## Boundary Commitments

### This Spec Owns
- Dockerfile (`base`, `vendor`, `development` stages), Compose stack, Makefile commands, entrypoint.
- Laravel skeleton, locked dependencies, `config.platform.php`.
- `/health` endpoint, Horizon gate, Scout driver config, Pest + test database.
- CI workflow, `.env.example`, `.gitignore`, `.dockerignore`.
- Boost installation; `notes/` scaffolding.

### Out of Boundary
- Any model, migration or job for profiles; queue names, retries, timeouts (spec 4); production stage (spec 5).

### Allowed Dependencies
- Docker Engine and Compose on the host, `make`, and nothing else.
- Images pinned by exact tag: FrankenPHP, `postgres`, `redis`, `composer`.

### Revalidation Triggers
- Change of image tag or PHP version; service names or ports; `make` target names; test database name; `/health` contract; `.env.example` keys. Later specs and CI depend on these.

## Architecture

### Architecture Pattern & Boundary Map
```mermaid
graph TB
  Host[Host: docker, make] --> Compose
  subgraph Compose
    app[app: FrankenPHP classic, migrates on start]
    horizon[horizon: artisan horizon]
    scheduler[scheduler: artisan schedule:work]
    db[(postgres)]
    redis[(redis)]
  end
  app --> db
  app --> redis
  horizon --> db
  horizon --> redis
  scheduler --> db
  scheduler --> redis
  Volume[bind mount .:/app incl. .env] -.-> app
  Volume -.-> horizon
  Volume -.-> scheduler
```
- Pattern: one image, three roles by command. `app` is the only service that migrates (`RUN_MIGRATIONS=true`); `horizon` and `scheduler` wait for `app` to be healthy, so there is no migration race.
- Containers run as a non-root user whose UID matches the host (as in docket).
- Laravel reads `/app/.env` from the bind mount. Compose injects only `DB_HOST=db` and `REDIS_HOST=redis`, and does not use `env_file` (see research.md, env precedence).

### Technology Stack

| Layer | Choice / Version | Role | Notes |
|-------|------------------|------|-------|
| Runtime | `dunglas/frankenphp:1.14.2-php8.5.14-trixie` | PHP 8.5.14, classic mode | Decision: 8.6.1 tried first and dropped (its image has no pecl; phpredis needed a manual phpize build). `docker pull` first (1.6) |
| Framework | Laravel 13 (`laravel/laravel` ^13) | Application | `config.platform.php = 8.5.14` |
| Queue | Redis 8 (pinned at implementation), phpredis, Horizon ^5 | Queue backend, supervisor | |
| Search | Scout ^11, database driver | Foundation only | No searchable model yet |
| Database | PostgreSQL 18 alpine (as docket) | Data + `fansapi_testing` DB | |
| Tests | Pest ^5 + pest-plugin-laravel | Suite | PHP ^8.4 constraint satisfied |
| Dev tooling | Laravel Boost ^2 (dev) | Guidelines, MCP | |
| CI | GitHub Actions, SHA-pinned | Build stack, run tests, audit | Reuses Compose |

## File Structure Plan

### Directory Structure
```
Dockerfile                          # stages: base, vendor, development
compose.yaml                        # app, horizon, scheduler, db, redis
Makefile                            # up, down, test, test-evidence, shell, artisan
.env.example                        # non-secret local defaults
.dockerignore                       # excludes .env, vendor, notes, .kiro, .git (tests stay in context)
docker/
├── entrypoint.sh                   # composer install if no vendor, key if local, optional migrate, exec "$@"
├── frankenphp/Caddyfile            # classic php_server, plain HTTP :8000
├── php/conf.d/10-fansapi.ini       # expose_php off, UTC, memory_limit
scripts/ensure-testing-db.sh        # idempotent create of the test DB (existing volumes skip init)
app/Http/Controllers/HealthController.php   # /health: DB select 1 + Redis ping, 200 or 503
app/Providers/HorizonServiceProvider.php    # Horizon default gate kept: allowed in local, empty allow-list elsewhere (verified in vendor + test)
routes/web.php                      # / minimal response, /health
config/horizon.php, config/scout.php, config/queue.php   # Redis, database driver
phpunit.xml, tests/Pest.php, tests/Feature/HealthTest.php
docs/evidence/                      # saved test output (committed)
.github/workflows/tests.yml         # build, make test, composer audit
```

### Modified Files
- `.gitignore`: already ignores `/notes/`; keep `.env`, `vendor`.
- `composer.json`: platform pin, `scripts.test`.

## System Flows
```mermaid
sequenceDiagram
  participant U as make up
  participant C as compose
  participant A as app entrypoint
  U->>U: cp .env.example .env if missing
  U->>C: up -d --build
  C->>C: db, redis healthy
  C->>A: start app
  A->>A: composer install if no vendor
  A->>A: key:generate if APP_ENV=local and key empty
  A->>A: migrate --force if RUN_MIGRATIONS=true
  A->>C: /health returns 200 -> app healthy
  C->>C: start horizon, scheduler
```
Test flow: `make test` runs `scripts/ensure-testing-db.sh`, then `docker compose run --rm -e RUN_MIGRATIONS=false app composer test`. `make test-evidence` pipes the same output to `docs/evidence/tests-latest.txt` with `tee`.

## Requirements Traceability

| Req | Realized by |
|-----|-------------|
| 1.1, 1.2 | Dockerfile `ARG FRANKENPHP_IMAGE`; Caddyfile without worker block |
| 1.3 | `composer.json` `config.platform.php` |
| 1.4, 1.5 | `notes/ai-log.md` entries (plan B tag documented here) |
| 1.6 | Task: `docker pull` the tag before first build |
| 2.1 | Laravel skeleton, committed `composer.lock` |
| 2.2, 2.3 | Makefile targets wrap `docker compose`; entrypoint runs composer in container |
| 3.1, 3.6 | `compose.yaml` five services |
| 3.2, 3.5 | entrypoint (key, migrate; idempotent) |
| 3.3 | `HealthController` and container healthcheck |
| 3.4 | `depends_on: condition: service_healthy`; healthchecks on db and redis |
| 4.1, 4.4 | `phpunit.xml` sets `DB_DATABASE=fansapi_testing`, Redis db index 1, `scripts/ensure-testing-db.sh` |
| 4.2 | `tests/Feature/HealthTest.php` |
| 4.3 | `make test-evidence` |
| 5.1, 5.2, 5.3 | `QUEUE_CONNECTION=redis`, Horizon, `SCOUT_DRIVER=database`, `php artisan horizon:status` |
| 5.4 | `HorizonServiceProvider` gate |
| 6.1, 6.2, 6.3, 6.4 | `tests.yml`: Compose build + `make test` + `composer audit --locked`; actions pinned by SHA (reuse docket's checkout SHA) |
| 7.1, 7.2, 7.3, 7.4 | `.env.example`, `.gitignore`, `.dockerignore`, committed `.kiro/specs` |
| 7.5, 7.6, 7.7 | entrypoint: key only when `APP_ENV=local`; otherwise exit with a message naming `APP_KEY` |
| 8.1 | `composer require --dev laravel/boost`, `boost:install` in container |
| 8.2, 8.3, 8.4 | `notes/` files, defense entry, time log (task checkpoints) |

## Components and Interfaces

**HealthController** (`GET /health`, registered without cookie/session/CSRF middleware): runs `DB::select('select 1')` and `Redis::ping()`; returns `200 {"status":"ok"}` or `503 {"status":"unavailable","error":"...","code":"dependency_unavailable"}`, matching FansAPI's error body shape. No exception text, hosts or credentials in the body.

**entrypoint.sh** contract (env in, behaviour):
- `APP_ENV=local` and empty `APP_KEY` -> `php artisan key:generate`.
- `APP_ENV!=local` and empty `APP_KEY` -> print `APP_KEY is required`, exit 1.
- `RUN_MIGRATIONS=true` -> `php artisan migrate --force`.
- Then `exec "$@"`.

**HorizonServiceProvider**: unchanged default. `Horizon::check` allows `local` and otherwise falls to the `viewHorizon` gate, whose allow-list is empty, so the dashboard is closed outside local. A test asserts 403 in production.

**Makefile** (thin wrappers over `docker compose`; stable names, see Revalidation Triggers): `up` (copy env, `docker compose up -d --build --wait`), `down`, `test`, `test-evidence`, `shell`, `artisan`.

**CI**: `actions/checkout` (SHA `3d3c42e5aac5ba805825da76410c181273ba90b1`, v7.0.1, reused from docket), then `cp .env.example .env`, `make test`, `docker compose run --rm app composer audit --locked`.

## Error Handling
- Dependency down at start: Compose waits on health; `/health` returns 503 afterwards.
- Pinned tag unavailable or a package rejects 8.5: log the choice in `notes/ai-log.md`.
- Test DB missing on an existing volume: `ensure-testing-db.sh` creates it.
- `boost:install` incompatible with a container-only PHP: fall back to a `.mcp.json` that runs `docker compose exec -T app php artisan boost:mcp`; log the result.

## Testing Strategy
- `HealthTest`: 200 when DB and Redis answer (4.2, 3.3); 503 with generic body when the DB connection is forced to fail (3.3).
- Smoke: `php artisan horizon:status` after `make up` is a manual check (5.3), recorded in evidence.
- Config assertions in a test: queue connection `redis`, Scout driver `database` (5.1, 5.2).
- Gate test: `viewHorizon` denied outside `local` (5.4).
- Queue isolation: `phpunit.xml` sets `QUEUE_CONNECTION=sync`, `REDIS_DB=1` and a distinct `REDIS_PREFIX`; a test asserts those values, so the development Horizon (db 0, its own prefix) can never pick up test jobs (5.1, 4.4). Tests needing queue assertions use `Queue::fake()`.
- Suite uses database `fansapi_testing`; a test asserts the active DB name is not the development one (4.1, 4.4).

## Known Limits
- Migrations run on start of `app` (3.2); the same entrypoint runs in the published image in spec 5. Documented in the README.
- No production stage here; CI proves the dev image only. Spec 5's production stage decides whether `tests/` ships in the image (excluded there, not in `.dockerignore`, so dev and CI can still run tests).
- `make` is a convenience: the README (spec 5) must also list the equivalent `docker compose` commands for reviewers without `make`.
- Dev stack binds `.:/app`; nothing here proves image immutability.

## Implementation Notes (deviations from the first draft)
- PHP 8.5.14 instead of 8.6.1: the 8.6 image has no pecl (see research.md and `notes/ai-log.md`).
- No `vendor` Docker stage and no Postgres init script: the test database is created only by `scripts/ensure-testing-db.sh` (works for fresh and existing volumes).
- Pest was installed with the first health test (task 2.1), so task 4.1 only added isolation and config tests.
- `horizon` and `scheduler` disable the base image's inherited healthcheck (it probes the Caddy admin API, which is off).
- Found by the clean-copy run: an empty `tests/Unit` is not tracked by Git and made PHPUnit fail on a fresh checkout; fixed with `.gitkeep`.
