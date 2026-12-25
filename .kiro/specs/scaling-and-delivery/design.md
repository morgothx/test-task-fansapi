# Design Document: scaling-and-delivery

## Overview
This spec turns the finished work into a deliverable: three documents (README with the 50M-jobs-a-day explanation and the production plan, AI.md, and a checklist against the exercise kept in the engineer's notes), a production image with a Docker Hub compose file, a reproducible zip and repository checks, and a small set of scripts that prove the documents match the stored evidence. Only two pieces of application behaviour change: the simulated upstream gets an on/off switch (off unless enabled), and the Dockerfile gets a production stage.

### Goals
- A reviewer with little time reads ten lines and sees what failed, one command to see it, and the three-column table; everything else is indexed below.
- Every number in the documents is traceable to an evidence file, a test or the vendor documentation, and a script checks the ones that can be checked.
- The published image runs from `docker-compose.hub.yml` with a documented key step, no secrets, only `app` migrating, the simulator explicitly on, non-root, health-checked.
- Nothing private or literal from the exercise reaches the repository or the zip. The fixtures are synthetic; only the handle `madison420ivy` comes from the exercise (kept by decision of the engineer; the README says so).

### Non-Goals
Changing data or queue rules; a production benchmark; pushing to GitHub or Docker Hub; a license choice; a dashboard.

## Boundary Commitments
### This Spec Owns
`README.md`, `AI.md`, the `production` stage of the `Dockerfile`, `docker-compose.hub.yml`, the `FANSAPI_FAKE_UPSTREAM` switch, `scripts/` for packaging and checks, the delivery evidence in `docs/evidence/`, ignore and export rules, and (outside Git) `notes/checklist.md`.
### Out of Boundary
Everything under `app/Queue`, `app/Refresh`, `app/Workload` and the jobs; the dev stage and `compose.yaml` behaviour (must keep working unchanged).
### Allowed Dependencies
Docker, Docker buildx, `git archive`, `zip`, gitleaks (container image), `awk`/`bash`. No new Composer or PHP dependency.
### Revalidation Triggers
Any change to a figure in `docs/evidence/` after the README is written; any change to the queue settings (the 660 s / 720 s figures); a change to the Dockerfile base images.

## Architecture
### Existing Architecture Analysis
`Dockerfile` has `base` and `development` stages; the base already creates a non-root `app` user with the host UID, removes the file capability from the FrankenPHP binary and serves on `:8000`. `docker/entrypoint.sh` installs Composer dependencies if `vendor/` is missing, generates a key only when `APP_ENV=local` (otherwise fails naming `APP_KEY`), and migrates when `RUN_MIGRATIONS=true`; `compose.yaml` migrates only in `app` and makes `horizon` and `scheduler` wait for `app` to be healthy. The simulator routes are registered unconditionally in `routes/web.php`.

### Architecture Pattern & Boundary Map
```mermaid
graph TB
  subgraph Build
    B[base stage] --> D[development stage]
    B --> V[vendor stage: composer install --no-dev]
    V --> P[production stage: code + vendor, no tests, non-root, healthcheck]
  end
  P -->|buildx amd64+arm64, pushed by the engineer| H[Docker Hub image]
  H --> C[docker-compose.hub.yml: app, horizon, scheduler, db, redis]
  G[git tracked files] --> Z[scripts/package.sh: scans, git archive, zip]
  E[docs/evidence + config] --> K[scripts/check-docs.sh: README figures]
```

### Technology Stack
Docker multi-stage build, FrankenPHP classic mode (unchanged), Compose, buildx, gitleaks (container), bash and awk for the checks. No change to Laravel, PHP or database versions.

## File Structure Plan
### New files
- `README.md`, `AI.md` (English).
- `docker-compose.hub.yml`: services `app`, `horizon`, `scheduler`, `db`, `redis`, from `${FANSAPI_IMAGE:?...}`.
- `scripts/package.sh`: refuses a dirty tree, runs the checks, builds `dist/Camilo_Castro.zip` with `git archive` (tracked files only; `.gitattributes` `export-ignore` for what must not ship), lists its contents.
- `scripts/check-docs.sh`: compares README figures with the evidence files and configuration; checks the commands named in the README exist; searches the tracked files for the exercise's distinctive phrases (phrase list kept in `notes/`, not tracked).
- `scripts/scaling-numbers.sh`: the arithmetic of the scaling section (per second, per minute, Little's law, uniqueness keys, holds), printed with its assumptions, output stored in `docs/evidence/scaling-numbers.txt`.
- `tests/Feature/FakeUpstreamSwitchTest.php`: the simulator answers 404 when off and works when on.
- Evidence: `prod-image.md` (build, size, user, extensions, healthcheck, `fansapi:check-queue` inside the image, hub-compose smoke with one refresh), `secret-scan.txt`, `history-trailers.txt`, `exercise-phrases-check.txt`, `zip-contents.txt`, `zip-fresh-run.txt`, `docs-consistency.txt`, `scaling-numbers.txt`.
- Outside Git: `notes/checklist.md`, `notes/defense.md` additions.
### Modified files
`Dockerfile` (vendor and production stages), `config/fansapi.php` (`fake_upstream.enabled`), `routes/web.php` (register simulator routes only when enabled), `.env.example` (`FANSAPI_FAKE_UPSTREAM=true` for local with a comment that production keeps it `false`; hub variables documented), `.gitignore` (`dist/`), `.gitleaks.toml` (new; allows the documented local passwords one by one), `phpunit.xml` (switch on), `.dockerignore`/`.gitattributes` (ship rules), `Makefile` (`image`, `package`), `.github/workflows/tests.yml` (a step that builds the production stage, so the image cannot rot unnoticed; its result is only known after the push).

## System Flows
### Delivery sequence
1. Finish code (switch, production stage); suite green. 2. Write documents from evidence. 3. Run `check-docs.sh` and fix mismatches. 4. Build the production image locally; run the hub compose against it; store evidence. 5. Commit everything. 6. `package.sh`: tree clean, gitleaks on tree and history, trailer check, exercise-phrase check, zip, unzip into an empty directory and run the README's start and test commands; store results. 7. The engineer creates the Docker Hub account, runs the documented push, pushes to GitHub, sends the zip link by email.

### Image tag, digest, architectures
The image is tagged `v1.0.0` and `latest`; the README points at `v1.0.0`; the digest of the locally built image is stored in `prod-image.md`. For arm64 the sequence is: `docker run --privileged --rm tonistiigi/binfmt --install arm64`, then `docker buildx build --platform linux/amd64,linux/arm64 ...`; if emulation or the build fails, that is recorded and the README says arm64 was not built here. The engineer's push uses the same command with `--push`.

### What runs from the image
The image has no tests. Tests run from the repository or the zip; from the image: `docker compose exec app php artisan incident:reproduce`, `fansapi:check-queue`, `incident:replay`, `workload:run`, `workload:compare` (the README lists them; `scripts/workload.sh` and the `make` targets are repository tools).

### Hub compose start
`docker compose -f docker-compose.hub.yml up -d`: interpolation fails at once if `FANSAPI_IMAGE` or `APP_KEY` is unset (message names the variable and the command that fixes it); `db` and `redis` become healthy; `app` (`RUN_MIGRATIONS=true`) migrates and passes its health check; `horizon` and `scheduler` start after `app` is healthy.

## Requirements Traceability
| Requirement | Satisfied by |
|---|---|
| 1.1-1.10 | README structure below; `check-docs.sh` |
| 2.1-2.6 | README "Production plan" (first 15 minutes, communication, rollout, rollback, recovery) |
| 3.1-3.15 | README "Scaling" + `scaling-numbers.sh` + vendor documentation citations |
| 4.1-4.6 | `AI.md` drafted from `notes/ai-log.md`, engineer confirms |
| 5.1-5.17 | `Dockerfile` production stage, `docker-compose.hub.yml`, `FANSAPI_FAKE_UPSTREAM`, `prod-image.md` |
| 6.1-6.8 | `package.sh`, gitleaks, ignore and export rules, AI-tool file review |
| 7.1-7.5 | `check-docs.sh`, final `tests-latest.txt`, notes |
| 8.1-8.4 | `notes/checklist.md` built from `notes/enunciado-source.md` |

### README structure (summary first, then index)
1. Summary (at most ten lines): what failed, `make reproduce-incident`-style command (the existing command, named in the README), the three-column table. 2. Index. 3. The incident and the evidence. 4. Run it (make and docker compose side by side; ports; services). 5. The fix (data; queue; the two switches and restarts). 6. Results (before / mixed / after, evidence file list). 7. Timeouts: HTTP, job, supervisor, `retry_after`, and the recorded trace. 8. Why the upstream is simulated. 9. Limits. 10. Time spent. 11. Production plan. 12. Scaling to 50M jobs a day. 13. Docker Hub: build, push, run, key step. 14. Evidence index.

## Components and Interfaces
### Simulator switch
`config('fansapi.fake_upstream.enabled')` from `FANSAPI_FAKE_UPSTREAM`, default `false` in code; `true` in `.env.example` (so `make up`, CI and `phpunit.xml` keep working). `routes/web.php` registers `/fake-upstream/...` only when true, so an off instance answers 404 (no route). The `HttpProfileUpstream` URL setting is unchanged; the hub compose sets the switch to `true` and `FAKE_UPSTREAM_URL=http://app:8000`.

### Production stage
- `vendor` stage: `composer install --no-dev --optimize-autoloader --no-scripts` against `composer.json`/`composer.lock` only (cache-friendly), then the code is copied.
- `production` stage from `base`: copies `app bootstrap config database public resources routes artisan composer.json composer.lock docker/entrypoint.sh` and fixtures, never `tests`, `docs`, `notes`, `.kiro`, `.claude`, `scripts`, `.env`; writable `storage` and `bootstrap/cache` owned by `app`; production php.ini plus the existing ini; `ENV APP_ENV=production APP_DEBUG=false`; `HEALTHCHECK` on `/health`; `USER app`; same entrypoint and command; fixed UID/GID 1000 (not taken from the host); `LOG_CHANNEL=json_stderr` so logs reach `docker compose logs`. Non-root on port 8000 (above 1023, capability removed) is verified against the FrankenPHP documentation and by `id`/curl in the running container.
- Contains `pcntl`, `posix`, `redis` (installed in `base`); `php artisan fansapi:check-queue` run inside the image is stored.

### `docker-compose.hub.yml`
`image: ${FANSAPI_IMAGE:?set FANSAPI_IMAGE (see README: Docker Hub)}` on every app service; `APP_KEY: ${APP_KEY:?missing APP_KEY: generate one (see README)}`; `APP_ENV: production`; environment-specific values (database, Redis, `FANSAPI_HANDLER`, `FANSAPI_QUEUE_PROTECTION`) from the `.env` made from `.env.example`, none baked into the image; `RUN_MIGRATIONS` true only for `app`; `horizon` and `scheduler` `depends_on: app: service_healthy`; no bind mounts, no published database port.

### Scaling arithmetic (`scaling-numbers.sh`, assumptions in the output)
Per second 50,000,000/86,400 = 578.7; per minute 34,722; Little's law with an assumed 0.5 s per job: ~290 concurrent, with an assumed 3x peak: ~870; per-process memory is measured with `ps` in the running Horizon container and multiplied; uniqueness keys: ceiling 579 x 720 = ~416,900, steady state = jobs in flight; held attempts: measured ratio from `workload-after.json` (held attempts per throttled job over the run), then scaled to an assumed backlog, each hold costing one queue operation, one attempt row and one log line; dispatch: ~35,000 profiles a minute to find, which needs an indexed "due and not pending" selection in batches (proposal); upstream: 34,722 requests a minute against the documented plan limits (Pro 5,000) shows the shared workspace limit is hit about seven times over at average load, before any worker limit; so the order of change is: (1) reduce and prioritise demand (refresh by observed change rate, building on the 24 h / 72 h rule; `fresh` only when needed, since a cached profile lasts 24 hours and still counts against the limiter; discuss a higher plan with the vendor), (2) a workspace-wide token budget in front of the per-account cooling and per-account limit so the shared budget is spent on purpose, (3) only then more worker capacity. Spreading the load over several workspaces to dodge the limit is explicitly not proposed. A sensitivity table shows concurrent workers for 0.2, 0.5, 1 and 2 s per job (average and 3x peak) next to the locally measured time (milliseconds, simulated upstream, not representative).

## Data Models
No schema change.

## Error Handling
- Scripts exit non-zero with the failing file or commit named; `package.sh` builds nothing when a check fails (6.8).
- A figure the scripts cannot verify is printed as "not checked", never as ok.

## Testing Strategy
- Failing-first Pest test for the simulator switch (404 off / 200 on); full suite stays green.
- `docker build --target production`, then run the container: user is not root, extensions present, `/health` ok, `fansapi:check-queue` exit 0, one refresh through the hub compose reaches `applied` in the database, `tests/` absent from the image, no `.env` in the image.
- Compose negative cases: missing `FANSAPI_IMAGE`, missing `APP_KEY` fail with the intended message.
- `check-docs.sh` run on the final README; a deliberately wrong figure makes it fail (shown once).
- Zip: unpack to an empty directory, follow the README, tests pass.

## Known Limits
- The image is built for the engineer's machine architecture here; the arm64 build is only attempted if QEMU is available; otherwise it is documented as not built here.
- The production image migrates at start (documented; not advisable in production).
- GitHub Actions result is unknown until the engineer pushes.
- The scaling section is arithmetic and reasoning, not a measurement of 50M jobs a day.
