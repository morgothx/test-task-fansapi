# Design Document: incident-simulation

## Overview
**Purpose**: reproduce the incident as a repeatable experiment: data model, simulated upstream, refresh job, the broken handler, and a recorded reproduction.
**Users**: the engineer (live demo, call) and reviewers.
**Impact**: adds domain code to the skeleton from spec `setup`. Nothing is fixed here.

### Goals
- Every scenario producible on demand, per account, with no scenario parameter in the request.
- The refresh path (queue, HTTP, handler, storage) identical to what spec 3 will fix.
- A saved table showing what the broken handler does in each of the seven scenarios.

### Non-Goals
- Validation, revision comparison, safe writes, scheduling, duplicate protection (spec 3).
- Retries, rate limiting, timeout policy, workload (spec 4).
- UI and public API.

## Boundary Commitments

### This Spec Owns
- Tables `profiles` and `refresh_attempts`, their models and factories.
- The fake upstream: route, controller, scenarios, fixtures, scenario store.
- `ProfileUpstream`, its HTTP implementation and `UpstreamResponse`.
- `RefreshProfileJob`, the `ResponseHandler` contract and `BrokenResponseHandler`, the config switch.
- JSON logging channel and log context contract.
- Commands `incident:baseline`, `upstream:scenario`, `upstream:reset`, `profiles:refresh`, `incident:reproduce`.
- Tests and `docs/evidence/incident-reproduction.md`.

### Out of Boundary
- Any correct handler, parser, validator, conditional write, failure columns, scheduler (spec 3).
- Retry/backoff, `tries`, release on 429, account rate limiter, workload command (spec 4).

### Allowed Dependencies
- Spec `setup`: Horizon, Redis, PostgreSQL, test DB, `make` commands.
- Laravel `Http`, queue, `Log`, `Redis` facades. No new Composer package.

### Revalidation Triggers
- `ResponseHandler` contract or the `fansapi.handler` config key (spec 3 plugs a correct handler in).
- `ProfileUpstream` / `UpstreamResponse` shape and `NoUpstreamResponse` semantics.
- Scenario names, the fake endpoint path, fixture file names.
- Columns of `profiles` and `refresh_attempts`, log context keys (`account`, `profile`, `job_id`, `attempt`).
- The ordering `http_timeout < slow_delay < job_timeout` (spec 4 builds worker timeouts on it).

## Architecture

### Architecture Pattern & Boundary Map
```mermaid
graph LR
  Cmd[profiles:refresh] --> Job[RefreshProfileJob on Redis queue]
  Job --> Up[ProfileUpstream]
  Up --> Http[HttpProfileUpstream]
  Http -->|HTTP GET| Fake[FakeUpstreamController]
  Fake --> Resp[ScenarioResponder]
  Resp --> Store[ScenarioStore Redis]
  Resp --> Fix[JSON fixtures]
  Job --> H[ResponseHandler]
  H --> Broken[BrokenResponseHandler]
  Broken --> DB[(profiles)]
  Job --> Att[(refresh_attempts)]
```
- Pattern: ports and adapters at one seam, `ProfileUpstream`. The fake endpoint lives in the same app but is reached only over HTTP, so a worker makes a real network call.
- Handler selected by `config('fansapi.handler')` in a service provider binding; only `broken` exists now.
- Worker reaches the fake upstream at `http://app:8000` (Compose service name).

### Technology Stack

| Layer | Choice | Role | Notes |
|-------|--------|------|-------|
| HTTP client | Laravel `Http` | `HttpProfileUpstream` | `timeout` 5s, `connectTimeout` 2s |
| Scenario state | Redis (default connection) | scenario per account, sequence counter, rate counter | atomic `INCR`; shared by all workers |
| Queue | Redis + Horizon | runs `RefreshProfileJob` | `tries=1`, `timeout=30` here |
| Storage | PostgreSQL | `profiles`, `refresh_attempts` | unique index on `username` |
| Logs | Monolog JSON to stderr | `docker compose logs` shows JSON lines | channel `json_stderr` |
| Tests | Pest | scenarios, handler, logs | `Http::fake` delegating to `ScenarioResponder` |

Timeout ordering (2.6): `http_timeout 5s < slow_delay 12s < job_timeout 30s`, and web `max_execution_time` is 30s. Values live in `config/fansapi.php`.

## File Structure Plan

```
config/fansapi.php                       # upstream base_url, http/connect timeout, slow_delay, job_timeout, rate limit, handler
config/logging.php                       # + channel json_stderr (JsonFormatter)
app/Models/Profile.php                   # likes, revision, last_attempt_at, last_success_at
app/Models/RefreshAttempt.php            # job_uuid, attempt, outcome, http_status, rate limit headers
database/migrations/..._create_profiles_table.php
database/migrations/..._create_refresh_attempts_table.php
database/factories/ProfileFactory.php
app/Upstream/ProfileUpstream.php         # interface: fetch(account, username): UpstreamResponse
app/Upstream/UpstreamResponse.php        # readonly: status, headers, body
app/Upstream/NoUpstreamResponse.php      # exception: timeout / connection failure
app/Upstream/HttpProfileUpstream.php     # Http client implementation
app/FakeUpstream/Scenario.php            # enum of the 7 scenarios
app/FakeUpstream/ScenarioStore.php       # set/get/reset per account, sequence + rate counters (Redis)
app/FakeUpstream/ScenarioResponder.php   # scenario -> status, headers, body (shared with tests)
app/Http/Controllers/FakeUpstreamController.php   # GET /fake-upstream/{account}/{username}
resources/upstream-fixtures/madison420ivy/{old_format,old_format_rev11,new_format}.json
app/Refresh/ResponseHandler.php          # interface: handle(Profile, UpstreamResponse): void
app/Refresh/BrokenResponseHandler.php    # the incident, on purpose
app/Jobs/RefreshProfileJob.php           # fetch, log, delegate, record attempt
app/Console/Commands/{IncidentBaseline,UpstreamScenario,UpstreamReset,RefreshProfile,IncidentReproduce}.php
routes/web.php                           # + fake-upstream route without session/cookie middleware
app/Providers/AppServiceProvider.php     # binds ProfileUpstream and ResponseHandler
tests/Feature/FakeUpstreamTest.php, BrokenHandlerReproductionTest.php, RefreshJobLoggingTest.php, ProfileTest.php
docs/evidence/incident-reproduction.md   # generated by incident:reproduce
```

### Modified Files
- `compose.yaml`: `restart: unless-stopped` on `horizon` and `scheduler`, so `horizon:terminate` (needed to load a new `FANSAPI_HANDLER`) brings the worker back with fresh config.
- `.env.example`: `LOG_CHANNEL=json_stderr`, `FANSAPI_HANDLER=broken`, `FAKE_UPSTREAM_URL=http://app:8000`.
- `phpunit.xml`: `FANSAPI_SLOW_DELAY=0`, `LOG_CHANNEL=null`, `FAKE_UPSTREAM_URL=http://fake-upstream.test`.

## System Flows
```mermaid
sequenceDiagram
  participant C as profiles:refresh
  participant Q as Redis queue / Horizon
  participant J as RefreshProfileJob
  participant U as HttpProfileUpstream
  participant F as /fake-upstream (app)
  participant H as BrokenResponseHandler
  C->>F: (scenario already set for account via upstream:scenario)
  C->>Q: dispatch(profileId)
  Q->>J: handle (job_id, attempt)
  J->>J: Log::withContext, set last_attempt_at
  J->>U: fetch(account, username)
  U->>F: GET (timeout 5s)
  alt no response (timeout)
    U-->>J: NoUpstreamResponse
    J->>J: log outcome=unknown, attempt row no_response, rethrow
  else any response
    F-->>U: status, headers, body
    U-->>J: UpstreamResponse
    J->>J: log status + rate-limit headers
    J->>H: handle(profile, response)
    H->>H: likes = top-level likes ?? 0; revision = top-level revision if present; last_success_at = now
    J->>J: attempt row marked_success
  end
  J->>J: finally Log::withoutContext
```

## Requirements Traceability

| Req | Realized by |
|-----|-------------|
| 1.1, 1.2 | `profiles` migration and `Profile` model |
| 1.3 | unique index on `profiles.username`; `ProfileTest` expects `UniqueConstraintViolationException` |
| 1.4 | `incident:baseline` (`updateOrCreate` madison420ivy, `acct_demo`, 120000, rev 10, `last_success_at` now) |
| 1.5 | `refresh_attempts` table written by the job |
| 2.1, 2.2 | `FakeUpstreamController` reads the account's scenario from `ScenarioStore`; no query parameter |
| 2.3, 2.10 | fixtures `old_format.json` (`likes` 120000, `revision` 10), `new_format.json` (`profile.likes` 121000, `revision` 11); synthetic content |
| 2.4, 2.5 | `ScenarioResponder` cases `rate_limited` (429, no `Retry-After`), `server_error` (500, empty body), `account_not_found` |
| 2.6 | `slow` case sleeps `fansapi.slow_delay` (12s) then serves `old_format` |
| 2.7 | `older_revision`: Redis `INCR` per account+username; step 1 serves `old_format_rev11` (`{"likes": 121000, "revision": 11}`, old shape), step 2 and later serve `old_format` (120000, rev 10). The two fixtures carry different likes on purpose, so the regression from 121000 back to 120000 is visible |
| 2.8 | `ScenarioStore::set/reset`, commands `upstream:scenario`, `upstream:reset`; tests call reset in `beforeEach` |
| 2.9 | `ScenarioResponder` adds both headers; remaining = limit minus a per-account minute counter (0 on 429) |
| 2.11 | scenario state keyed by account; test with two accounts |
| 2.12 | only `HttpProfileUpstream` makes requests, base URL from config pointing at the app; tests use `Http::fake`; no external host appears in code |
| 3.1, 3.2, 3.4 | `ProfileUpstream`, `HttpProfileUpstream`, `fansapi.upstream.base_url` |
| 3.3 | `ConnectionException` mapped to `NoUpstreamResponse` |
| 4.1, 4.6 | `RefreshProfileJob` on the `redis` queue; `profiles:refresh {username} {--scenario=}` sets the scenario then dispatches |
| 4.2 | `Log::withContext(['account','profile','job_id','attempt'])` at job start, cleared in `finally` |
| 4.3, 4.4 | log line per attempt with `http_status`, `rate_limit_limit`, `rate_limit_remaining`; `outcome=unknown` on no response |
| 4.5 | log fields are scalar values only; body logged as `body_bytes` count; test asserts body and token strings absent |
| 5.1, 5.2, 5.3, 5.4, 5.5, 5.6, 5.7, 5.8 | `BrokenResponseHandler`, `fansapi.handler` binding, job failing on `NoUpstreamResponse` |
| 6.1, 6.2, 6.3, 6.4, 6.5, 6.6, 6.7, 6.8 | `BrokenHandlerReproductionTest` (per-scenario assertions); `incident:reproduce` writes the evidence table (6.7) and is the real-queue run (6.8, see below) |

## Components and Interfaces

**ProfileUpstream**: `fetch(string $account, string $username): UpstreamResponse`; throws `NoUpstreamResponse` when nothing arrived. `UpstreamResponse` is `final readonly` with `int $status`, `array $headers` (lower-cased names), `string $body`.

**ResponseHandler**: `handle(Profile $profile, UpstreamResponse $response): void`. Contract kept stable for spec 3.

**BrokenResponseHandler**: `$data = json_decode($body, true)`; `likes = $data['likes'] ?? 0` (top level only; a non-array body is treated as empty); `revision = $data['revision']` only if present; `last_success_at = now()`; save. It does not compare, validate or inspect the status.

**RefreshProfileJob**: constructor `(int $profileId)`; `$tries = 1`, `$timeout = config('fansapi.job_timeout')`. `handle()` sets context, stamps `last_attempt_at`, calls upstream, logs, delegates to the handler, writes a `refresh_attempts` row (`marked_success` or `no_response`). `NoUpstreamResponse` is recorded and rethrown, so the job lands in `failed_jobs` and the profile is untouched.

**FakeUpstreamController**: unknown username returns 404 `{"error":"Not Found"}` without `code`, as FansAPI does for a missing resource. Route registered without cookie/session/CSRF middleware like `/health`.

**incident:reproduce**: for each scenario it resets the upstream, runs `incident:baseline`, sets the scenario, dispatches the job to the real Redis queue and waits (poll `refresh_attempts` and `failed_jobs`, bounded wait) for Horizon to process it, then reads the profile. `older_revision` dispatches two jobs in order. It writes `docs/evidence/incident-reproduction.md` with one row per scenario: response, likes before and after, revision before and after, success time changed, job status.

**Stale worker config**: Horizon workers read configuration at start, so changing `FANSAPI_HANDLER` has no effect until `php artisan horizon:terminate` (compose restarts it). To make a stale worker impossible to miss, every attempt row stores the handler class the worker actually used; `incident:reproduce` reads it from the rows, prints it, and warns if it differs from the handler in the command's own configuration. The same check is required of the spec 4 workload, and the README (spec 5) must say to run `horizon:terminate` after a change.

**Evidence header**: the generated `docs/evidence/incident-reproduction.md` starts with the UTC time of the run, the handler(s) seen in the attempt rows, and the git commit (`git rev-parse --short HEAD`, with `+dirty` when the tree has uncommitted changes), so it is visibly a real run and not hand-written text.

**Requirement 6.8 (reworded, approved)**: Pest tests run against a test database and cannot hand work to the development Horizon, so the end-to-end case (real queue, real HTTP, real worker) is `incident:reproduce`, run inside the stack and saved as evidence, plus one Pest test that goes through `HttpProfileUpstream` with `Http::fake` delegating to the same `ScenarioResponder`. The wording of 6.8 now says the run is saved evidence in addition to the tests, not a Pest test.

## Data Models
`profiles`: `id`, `account` string, `username` string unique, `likes` unsigned bigint nullable, `revision` unsigned bigint nullable, `last_attempt_at` and `last_success_at` timestamps nullable, timestamps.
`refresh_attempts`: `id`, `profile_id` FK, `job_uuid` string, `attempt` unsigned small int, `handler` string (class of the handler the worker actually used), `outcome` string (`marked_success`, `no_response`), `http_status` unsigned small int nullable, `rate_limit_limit` and `rate_limit_remaining` int nullable, `created_at`. Index on `job_uuid`.

## Error Handling
- No response: `NoUpstreamResponse`, attempt row `no_response`, job fails, stored data untouched (5.8).
- Any HTTP response, however wrong: the broken handler stores what it reads (this is the incident).
- Stale log context between jobs: cleared in `finally`.

## Testing Strategy
- Speed rule: no test sleeps. `Http::fake` does not simulate timeouts by itself, so the slow case in Pest makes the fake throw `ConnectionException` directly; the endpoint test for the slow scenario runs with `FANSAPI_SLOW_DELAY=0` (set in `phpunit.xml`). The real 12s sleep happens only in `incident:reproduce`.
- `FakeUpstreamTest`: each scenario's status, headers, body, and `x-rate-limit-*` headers; 429 has no `Retry-After`; 500 body empty; 404 body exact; `older_revision` serves 11 then 10; two accounts answer independently; unknown username gives 404 without `code`.
- `BrokenHandlerReproductionTest`: starts from 120000/10 and asserts per scenario the stored likes, revision, `last_success_at` and job status (new format gives 0 and 11; 429/500/404 give 0 and revision 10 unchanged; older revision ends at 10 with likes 120000; slow gives failed job and unchanged data).
- `RefreshJobLoggingTest`: log lines carry account, profile, job_id, attempt; rate-limit headers logged; `outcome=unknown` on timeout; no body or secret strings; context cleared after the job.
- `ProfileTest`: duplicate username rejected, one row remains; baseline command is repeatable.
- Real path: `incident:reproduce` through Horizon, evidence saved.

## Known Limits
- Fixtures are synthetic; real upstream behaviour was never observed.
- The 12s slow request occupies a web thread; with many slow scenarios in parallel the fake upstream itself could starve (matters in the spec 4 workload).
- The fake endpoint lives in the same app and database host as the system under test; acceptable for a simulation, not a model of network behaviour.

## Implementation Notes (deviations from the draft)
- The restart policy for `horizon` and `scheduler` was added together with the refresh command (task 3.4), not in 4.2, because the first real run needed the workers to load new code.
- `ScenarioStore` keeps state in three Redis hashes (scenarios, sequence, rate) instead of per-key entries: `reset()` is three `DEL`s and `HINCRBY` stays atomic. Reason: phpredis prefixes keys, so `KEYS` + `DEL` would not match.
- The reproduction table shows the whole chain of values (e.g. `120000 -> 121000 -> 120000`), because the net result of the older-revision case hides the damage.
- `incident:reproduce` exits non-zero when the handler seen in the worker rows differs from its own configuration. That guard path is not exercised yet because only one handler exists (spec 3 adds the second).
- Pest helpers `fakeUpstreamTransport()` and `captureLogs()` live in `tests/Pest.php`.
- `Log::withContext` fields appear inside `context` of each JSON line.
