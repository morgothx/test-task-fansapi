# Profile refresh service: reproducing and fixing an upstream failure

**Summary.**
A Laravel 13 service refreshes creator profiles through Redis and Horizon from an upstream that is simulated inside the application (no real service is ever called).
The incident: the upstream changed `likes` from the top level to `profile.likes` and started answering 429 and 500. A handler that reads the top level, defaults a missing value to zero and counts every response as a success zeroes the stored data while every job reports `completed`.
See it with one command (needs Docker): `make reproduce` (the table is also in `docs/evidence/incident-reproduction.md`).
Same workload, two accounts (one throttled), 8 profiles each, one run per column:

| | broken handler, protection off | correct handler, protection off | correct handler, protection on |
|---|---|---|---|
| Refreshes with the expected data | 0 of 16 | 8 of 16 | 16 of 16 |
| Damaged profiles (stored likes wrong) | 16 | 0 | 0 |
| Upstream attempts per successful refresh | 1 ("success" = a 429 counted as done) | 2 | 1.19 |
| Longest wait of an attempt (s) | 5.1 | 4.7 | 2.1 |

The handler fixed the data; the queue protection let the throttled account recover by itself. Limits are listed in section 9; nothing here proves behaviour at production volume.

## Contents
1. [The incident and the evidence](#1-the-incident-and-the-evidence)
2. [Run it](#2-run-it)
3. [The fix](#3-the-fix)
4. [Results: before, mixed, after](#4-results-before-mixed-after)
5. [Timeouts and `retry_after`](#5-timeouts-and-retry_after)
6. [Why the upstream is simulated](#6-why-the-upstream-is-simulated)
7. [Production plan](#7-production-plan)
8. [Scaling to 50 million jobs a day](#8-scaling-to-50-million-jobs-a-day)
9. [Limits](#9-limits)
10. [Time spent](#10-time-spent)
11. [Docker Hub](#11-docker-hub)
12. [Evidence index](#12-evidence-index)

## 1. The incident and the evidence
Symptoms as reported: the jobs that have waited longest wait ever longer; the workers say jobs completed, yet some profiles hold stale or empty values; a busy account slows the others; no release preceded it.

Cause, reproduced through the real path (Redis queue, Horizon worker, real HTTP to the simulated upstream, handler, PostgreSQL), starting from a profile with 120,000 likes at revision 10: the broken handler reads `likes` from the top level, defaults a missing value to 0 and marks every response as a successful refresh.

| Scenario | Upstream answers | Stored likes (before -> after) | Job |
|---|---|---|---|
| old format | 200 `likes` at top level | 120000 -> 120000 | completed |
| new format | 200 `profile.likes` = 121000, revision 11 | 120000 -> **0** | completed |
| rate limited | 429, no Retry-After | 120000 -> **0** | completed |
| server error | 500, empty body | 120000 -> **0** | completed |
| slow | no answer within the HTTP timeout | 120000 -> 120000 | failed |
| older revision after a newer one | 200 (11) then 200 (10) | 121000 -> **120000** | completed, completed |

Full table with attempt outcomes: `docs/evidence/incident-reproduction.md` (broken) and `docs/evidence/incident-reproduction-safe.md` (correct). A completed job is never proof that a profile was refreshed.

Failing-first evidence: the correct-behaviour tests were written before the fix and run against the broken handler (`docs/evidence/protect-red-broken-handler.txt`), then against the fix (`protect-green-safe-handler.txt`). The queue-behaviour tests were run in a separate worktree at the commit that holds only the tests (`queue-red-job-behaviour.txt`: 34 fail, 6 guards pass, each with its reason), then after the implementation (`queue-green-job-behaviour.txt`). Latest full run: `docs/evidence/tests-latest.txt` (426 passed).

## 2. Run it
Needs Docker with Compose. Nothing runs on the host. `make` is a convenience; every target has a plain `docker compose` equivalent.

**Two commands, from the published image** (no source, no `.env`; details in section 11): download `docker-compose.hub.yml` and run `docker compose -f docker-compose.hub.yml up -d --wait`. **From the repository** (builds the image natively, runs the tests and the demo): `make up`, then the table below.

| Goal | `make` | Plain Docker |
|---|---|---|
| Start everything | `make up` | `cp .env.example .env && docker compose up -d --build --wait` |
| Run the tests | `make test` | `docker compose up -d --wait db redis && ./scripts/ensure-testing-db.sh && docker compose run --rm -T -e RUN_MIGRATIONS=false app composer test` |
| See the incident (broken handler) | `make reproduce` | `scripts/reproduce.sh broken` |
| Same scenarios, correct handler | `make reproduce-fixed` | `scripts/reproduce.sh safe` |
| Workload, broken + off / correct + off / correct + on | `make workload-before` / `workload-mixed` / `workload-after` | `scripts/workload.sh broken off before` (etc.) |
| Compare the three runs | `make workload-compare` | `docker compose exec app php artisan workload:compare docs/evidence/workload-before.json docs/evidence/workload-mixed.json docs/evidence/workload-after.json` |
| Show one case live (before / after, one command) | `make demo ARGS="new_format --handler=broken"` | `scripts/demo.sh new_format --handler=broken` (then `--handler=safe`; other cases: `scripts/demo.sh` lists them) |
| Check the timeout order | | `docker compose exec horizon php artisan fansapi:check-queue` |
| Replay a job after its write | | `docker compose exec app php artisan incident:replay` |

Services: `app` (FrankenPHP classic mode, http://localhost:8200, serves `/health` and the simulated upstream), `horizon` (queue workers), `scheduler` (dispatches due profiles every minute), `db` (PostgreSQL 18), `redis`. The `app` container runs the migrations at start (a known limit, see section 9). The simulated upstream is switched on by `FANSAPI_FAKE_UPSTREAM=true`, which `.env.example` sets for local work.

Two switches choose the behaviour, in `.env`: `FANSAPI_HANDLER=broken|safe` and `FANSAPI_QUEUE_PROTECTION=on|off`. Workers and the scheduler keep the code and settings they started with, so after changing a setting or PHP code run `docker compose exec horizon php artisan horizon:terminate` and `docker compose restart scheduler` (the scripts above do it for you and restore `.env` afterwards). The protection mode is stored in each job when it is dispatched, so a job already queued keeps its own mode.

## 3. The fix
**Protecting the data** (`app/Refresh`): the parser accepts `likes` at the top level or inside `profile`; a missing `likes` is invalid, an explicit 0 is valid, negative or non-numeric values and a non-integer revision are invalid; the write is one conditional `UPDATE ... WHERE revision IS NULL OR revision < ?`, so an older revision arriving last changes nothing and is logged; a failure or invalid response never erases the last valid data and never counts as a success; last attempt, last success and last failure (with a reason code) are separate fields; a unique index on the username and a unique job per profile prevent duplicates; profiles above 100,000 likes refresh every 24 hours, all others (exactly 100,000 included) every 72 hours, and a profile with a refresh already pending is not scheduled again. Response bodies are size-capped and never logged.

**Keeping the queue moving** (`app/Queue`, `app/Jobs/RefreshProfileJob.php`):
- Failures are classed: rate limited (429), temporary (5xx, 408, no response, a lost attempt) and permanent (other 4xx, malformed or oversized body). A timeout is an unknown outcome, never a success.
- Rate limits are released after the announced `Retry-After` (bounded by a cap, plus a random spread) or a random 3-8 s when none is sent, with their own budget of 6; temporary failures retry with exponential backoff and jitter, 4 attempts; permanent failures are never retried. A held attempt (account cooling, account at its limit, profile busy) spends no budget. The longest a job may stay pending is derived from the budgets: 660 s (the job is failed with `pending_time_exceeded` after that), and the unique-job lock lasts 720 s.
- Account isolation: a 429 starts a shared cooling for that account in Redis, so its other jobs are held without sending requests; an account can have at most 2 attempts running (there are 3 worker processes locally, 10 in production) so it cannot take every worker; the healthy account keeps its share.
- One attempt per profile at a time: unique job (`ShouldBeUnique`), a profile lock, and the queue's own reservation (see section 5).
- Every attempt is a row (`refresh_attempts`) with class, decision, delay, held reason, delivery number and real request number, and when it was ready, started and finished, so waiting time comes from stored data.
- Logs are JSON on stderr with `account`, `profile`, `job_id` and `attempt` (and the rate-limit headers `x-rate-limit-limit-minute` / `x-rate-limit-remaining-minute` of each response). No secrets, no bodies.

## 4. Results: before, mixed, after
Same workload in all three: two accounts with 8 profiles each, the first answering 429 (with `Retry-After: 4`) for 20 s and delaying each 429 by 1.5 s, 3 worker processes, per-account limit 2. Chosen before the first run and never changed; only the two switches differ. One run per column.

| Figure | broken + off | correct + off | correct + on |
|---|---|---|---|
| Jobs finished / dispatched | 16 / 16 | 16 / 16 | 16 / 16 |
| Upstream attempts | 16 | 16 | 19 |
| Held attempts (no request made) | 0 | 0 | 19 |
| Recorded successes | 16 | 8 | 16 |
| Refreshes with the expected data | 0 | 8 | 16 |
| Attempts per recorded success | 1 | 2 | 1.19 |
| Longest wait of an attempt (s) | 5.12 | 4.74 | 2.07 |
| Damaged profiles | 16 | 0 | 0 |
| Drain time (s) | 6.43 | 5.98 | 28.5 |
| Recovery after the limit cleared (s) | not applicable | not applicable | 8.35 |

"Longest wait of an attempt" is the age of the oldest waiting job at the moment a worker picked it up (from when it was ready to when its attempt started). The age of the oldest job still unfinished at the end is empty in all three runs because every job finished (`workload-comparison.md`).

How to read it (`docs/evidence/workload-reading.md`, `workload-comparison.md`):
- **Broken + off** damaged all 16 profiles, the healthy account included (the new format reads as 0 likes), and counted every 429 as a success. It finished before the limit cleared, so it never "recovered".
- **Correct + off** keeps the data right (0 damaged) but the throttled account makes one attempt per profile, fails on the 429 and stays at the old data for good: 8 of 16 refreshed.
- **Correct + on** refreshed all 16: the throttled account was held while cooling and finished after the limit cleared. The price is time (28.5 s to drain against about 6 s) and 19 attempts for 16 refreshes.
- Waits: with the account limit of 2, the healthy account is not stuck behind the throttled one. The longest wait of 5.1 s in the first column (4.7 s in the second) is three waves of about 1.55 s each, because 3 workers all served the throttled account; earlier runs of the same columns showed up to 8 s and the extra seconds were not traced.
- Recovery of 8.35 s in the last column: 6.54 s was the delay still running on the last job's previous 429 (`Retry-After` 4 s plus up to 5 s of spread), 1.77 s waiting for a worker and a slot, 0.03 s the successful attempt (breakdown in `workload-after.md`).
- The attempt rows match the upstream's own counters in every run.

Replay after the write (`docs/evidence/replay-after-write.md`): the same job payload was pushed again after its database write; likes 121000 / revision 11 were unchanged and only the last-success time moved. This proves the write is safe to repeat. It does not prove a real crash between commit and acknowledgement: nothing was killed.

## 5. Timeouts and `retry_after`
Values here: HTTP request 5 s < job timeout 30 s < supervisor (worker) timeout 60 s < Redis `retry_after` 90 s; the profile lock and the per-account slot last 60 s (more than the job, less than `retry_after`). `fansapi:check-queue` prints them and fails when the order is wrong (`docs/evidence/queue-check.txt`).
- **`retry_after`** is how long the queue keeps a reserved job invisible. After that it hands the job to another worker whether or not the first is still running. If it were shorter than the job timeout, two workers would run the same attempt.
- **Job timeout** is the longest one attempt may run; the worker arms an alarm for it and kills itself when it fires. The supervisor timeout is the outer limit for a worker; the job's own value wins when the job declares one. If the supervisor's were lower than the job's, workers would be killed before the job's own handling.
- **HTTP timeout** must be the shortest. A recorded trace (`docs/evidence/timeout-spike.md`) shows the job alarm firing at 3 s but PHP handling it only when a blocking cURL call returns, at 5 s: the job timeout does not interrupt a request, the HTTP timeout does. That is why HTTP < job is mandatory.
- **A killed worker** leaves its attempt row `running`; after `retry_after` the job is delivered again and the leftover row is closed as `attempt_lost` (a temporary failure, counted, never a success). The spike shows four such cycles and the job ending on budget with the data untouched.
- **Two workers on the same long attempt** are prevented by the queue's reservation (`retry_after` above the job timeout), a unique job per profile, a per-profile lock, and finally the conditional write by revision.

## 6. Why the upstream is simulated
The real service must not be called from a test project, and an incident needs to be repeatable. `GET /fake-upstream/{account}/{username}` answers from named scenarios and local JSON fixtures, so workers make real HTTP calls through the same `ProfileUpstream` seam a real client would use. The fixtures are synthetic (invented name, ids and text); only the handle `madison420ivy` comes from the exercise. The simulated upstream is **off by default in the production image** (the routes answer 404) and is switched on explicitly in `docker-compose.hub.yml`; a real deployment leaves it off. Its rate-limit counters are per account and per minute, not shared by workspace as in the real service.

## 7. Production plan
Assumes the symptoms of section 1 and no deployment: the cause is outside, so the fix is configuration plus the already shipped code.

**First 15 minutes**
1. *0-3 min, confirm and size it.* `docker compose exec horizon php artisan horizon:status`; queue length and age of the oldest waiting job; `docker compose exec horizon php artisan fansapi:check-queue`. Recent attempts by outcome: `select outcome, http_status, failure_reason, count(*) from refresh_attempts where started_at > now() - interval '15 minutes' group by 1,2,3;`
2. *3-6 min, find the damage.* Profiles whose likes dropped to 0 while `last_success_at` is recent are the signature: `select username, account, likes, revision, last_success_at from profiles where likes = 0;`. Count them per account.
3. *6-9 min, stop the bleeding.* If the broken handler is running, set `FANSAPI_HANDLER=safe` and `FANSAPI_QUEUE_PROTECTION=on`, restart workers and scheduler (section 2). If unsure, pause dispatch first (`docker compose stop scheduler`, `horizon:pause`): a paused queue loses nothing, a running broken handler keeps overwriting.
4. *9-12 min, verify.* New attempt rows read `applied`/`confirmed`/`failed` with a reason, never `marked_success` on a 429; held attempts appear for the throttled account; the oldest waiting age stops growing.
5. *12-15 min, decide.* Continue, roll back (below) or escalate; send the first update.

**Follow one case in the logs** (`docker compose logs --no-log-prefix horizon | grep '"profile":"<username>"'`): each line carries `account`, `profile`, `job_id` and `attempt` (delivery), plus `upstream_attempt`, the class, the decision and the delay. No bodies, no secrets.

**Communication.** Tell the on-call peer and the owner of the affected accounts within 5 minutes. To the customer: what is wrong ("profile refreshes are returning stale or zero values for some profiles"), what is not affected (data already fixed upstream, other accounts), what is being done (a safe handler is being switched on and affected profiles repaired and refreshed again), what to expect and when the next update is. Updates every 30 minutes while it is open, even when nothing changed, then a closing note with the number of profiles affected and restored. Never put internal details or bodies in the message.

**Rollout.** (1) Switch the handler to `safe` alone and watch one scheduler cycle (the stored data is protected from that moment). (2) Repair the damaged profiles. A plain re-refresh is NOT enough for the new format: the broken handler stored the new revision (11) together with 0 likes, so the correct handler sees an equal revision and only confirms it. `php artisan profiles:repair --since="<when the incident began>" --dry-run` lists the profiles whose last change came from an attempt recorded as a success by the broken handler; without `--dry-run` it puts their revision back to the last one the correct handler applied (none if there never was one) and queues a fresh refresh. Profiles damaged by a 429, a 500 or a 404 (no revision in those bodies) are also refreshed again, with the revision left alone. Until the refresh succeeds the profile still shows 0 likes (and, with 0 likes, falls in the 72-hour group), which is why the command queues the refresh itself. Checked live: 0 likes / revision 11 became 121,000 / 11 (`docs/evidence/profiles-repair-red.txt` is the failing-first run). (3) Switch protection to `on` and watch for 30 minutes. Settings are per process, not per account, so there is no per-account canary here; one could be built with a separate worker group on its own queue (a proposal, not built). The mode is stored in each job at dispatch, so jobs already queued finish as they were queued.

**Roll back when** (each is observable): damaged profiles above 0 after the safe handler is on -> stop the scheduler and escalate (never go back to the broken handler: it is the cause); the oldest waiting age still growing 10 minutes after protection is on -> set protection `off` (single attempt per job) and investigate; attempts per successful refresh above 2 for 10 minutes -> look at the upstream before widening retries; held attempts growing while upstream attempts fall to zero for an account that should have recovered -> clear that account's cooling and look at its limit; worker restarts or memory growth -> lower the account limit.

**Recovery check.** Damaged profiles = 0; the oldest waiting job age is below one schedule cycle; attempts per successful refresh near 1; no growth in failed jobs; the throttled account's refreshes succeeding after its limit cleared. Watch for 60 minutes before closing: the check is no new damage, a falling queue and a stable attempts-per-success figure (the 24-hour group cannot be observed through a whole cycle in that time).

## 8. Scaling to 50 million jobs a day
Everything here is arithmetic and reasoning. **Nothing was measured at this volume.** Numbers come from `scripts/scaling-numbers.sh` (`docs/evidence/scaling-numbers.txt`); each is marked measured here (M), documented by the vendor (D) or an assumption (A).

**Arrival.** 50,000,000 / 86,400 = 578.7 jobs per second on average, 34,722 per minute (arithmetic). The average hides the peak: a 3x peak (A) is 1,736 per second.

**The first ceiling is not the workers.** The upstream limits requests **per team/workspace**, shared by every key and connected account, in a fixed 60-second window (D: docs.onlyfansapi.com, Rate Limits). The documented plans are 60 (Free), 1,000 (Basic) and 5,000 (Pro) requests a minute; Enterprise is custom. One request per job is 34,722 a minute: 6.9 times the Pro plan on average and 20.8 times at the 3x peak. With the 1.19 attempts per success measured in the burst workload (M, one small run) it is 41,319 a minute, 8.3 times. Cached profile responses last 24 hours and cost no credit but **still count against the limit**; `?fresh=true` skips the cache and costs credits (D).

**So the answer to "what changes" is demand first, infrastructure second:**
1. Reduce and prioritise demand: refresh by how often a profile actually changes (build on the 24 h / 72 h rule: quiet profiles less often, active ones more), ask for fresh data only when needed, and discuss a higher plan with the vendor.
2. A workspace-wide token budget in front of the per-account cooling and the per-account limit, so the shared budget is spent on purpose and a burst of one account cannot starve the rest (proposal, untested).
3. Only then more worker capacity. More workers cannot raise throughput above the shared limit. Spreading the load over several workspaces to get around the limit is not proposed: it works against the vendor's terms.

**Workers (Little's law: concurrent workers = arrival rate x time per job).** The real time per job is unknown (the upstream is simulated; locally a healthy attempt took 0.04 s (M), which says nothing about the real upstream):

| time per job (A) | workers at the average | workers at a 3x peak |
|---|---|---|
| 0.2 s | 116 | 347 |
| 0.5 s | 289 | 868 |
| 1 s | 579 | 1,736 |
| 2 s | 1,157 | 3,472 |

This work waits on the network, so these are processes waiting. A Horizon worker measured 59 MB idle (M, one reading) against a 128 MB restart ceiling (configuration); 868 workers is 50 to 109 GB. Several concurrent HTTP requests per process would cut that (proposal, untested).

**Other limits, in the order I expect to meet them after the upstream limit:**
- *Dispatch side.* The scheduler would have to find and dispatch about 34,700 due profiles a minute. That needs an indexed "due and not pending" selection taken in batches (proposal).
- *Held attempts.* A throttled account's waiting jobs are put back repeatedly while it cools: 19 holds for 8 jobs in a 28.5 s run (M) is 0.083 per job per second. Linearly, 10,000 jobs waiting on throttled accounts would mean about 833 holds a second, each one a queue release, an attempt row and a log line, more than the useful work (assumption: linear, not measured). Parking cooled jobs until the cooling ends, or counting holds instead of storing a row each, would remove it (proposal).
- *Uniqueness locks.* 579 x 720 s = 416,667 keys is the ceiling if every lock lived its whole lifetime. A lock is released when its job finishes, so the normal figure is the jobs in flight (about 289 at 0.5 s per job) plus the backlog; held jobs keep their lock while they wait, and the keys of killed jobs wait out the 720 s.
- *Database.* One attempt row per attempt and per hold at this rate is tens of millions of rows a day: retention, partitioning by day and fewer indexes are needed (proposal). Write contention per profile is bounded by the unique job.
- *Redis* holds the queue, the locks and the cooling: memory per queued job and operations per second are the numbers to measure.
- *Log volume*: one JSON line per attempt at 579 a second.

**What to measure next:** peak arrivals and their shape; the real time per job and its tail; concurrency actually reached; retry amplification (attempts per success) and held attempts per minute; Redis memory and commands per second; database writes per second and table growth; the share of the workspace limit consumed, per account; the largest accounts.

**Likely bottleneck of this solution, evidence, first change.** The workspace limit, not the code. Evidence: requests per minute against `x-rate-limit-limit-minute` and `x-rate-limit-remaining-minute` (already logged on every attempt) summed per workspace; 429 share; attempts per success. First change: reduce demand (refresh by change rate, `fresh` only when needed) and add the workspace-wide token budget. After that, the held-attempt rotation and the dispatch query.

**Built and tested here:** the per-account limit and cooling, the retry budgets, the attempt records and the three-way workload. **Proposals, untested:** everything marked "proposal" above.

## 9. Limits
- One run per workload column (16 jobs): variance is unknown; the held-attempt count moved between runs (12, 21 and 19 in three runs of the same case).
- The workload is local and small; its upstream is simulated and fast. It does not show production behaviour.
- Held attempts of a cooling account can race at the moment cooling starts: up to the per-account limit minus one extra requests can still reach the upstream. Not isolated in the evidence.
- The replay does not kill a process; it shows the write is safe to repeat, not a real crash between commit and acknowledgement.
- The job timeout does not interrupt a call blocked inside cURL (section 5).
- A `Retry-After` above the cap (20 s) is clamped to the cap; if the upstream is still limiting, the next 429 spends one rate-limit release.
- The simulated upstream counts rate limits per account and per minute, not per workspace.
- Migrations run when the `app` container starts (also in the published image). Acceptable for this exercise, not for production.
- The recorded workload commit hashes are those of the working tree when each run was made; the tree was not yet committed.
- Template leftovers: `/up` (Laravel's health route, with a session) next to `/health`, and the unused `users`, password-reset, `jobs` and `cache` tables and the `User` model. The production image keeps composer, git and curl from its base stage. Redis has no password in the Docker Hub compose file (it is not published on a host port). Logs carry the profile's username (a public handle); a production system would log the profile id and keep the handle in the database only.
- `AccountThrottle::startCooling` reads and then writes the cooling time, so two workers hitting a 429 at the same moment can shorten it (the later write wins). An atomic version (Redis script) is not built.
- The `/profiles` page and the simulator are not meant to be exposed: they answer only with `FANSAPI_FAKE_UPSTREAM=true`.
- The GitHub Actions result is not known to the assistant that prepared this README; it was only checked locally.
- The image was built, inspected and run here on linux/amd64 only. An arm64 build under emulation was tried and stopped after about 31 minutes while still compiling PHP extensions; **arm64 is not verified** (`docs/evidence/prod-image.md`). The published image is amd64 only: on Apple silicon it runs emulated, or it can be built natively with `make up`.

### Known improvements (from a code review against Laravel best practices)
A review pass over the code (the `laravel-best-practices` rules, read by the assistant, decided by the engineer) found the points below. **Fixed**, each with a test written first (`docs/evidence/review-hardening-red.txt`):
- An unexpected exception (a bug, a database that is down) was retried with no wait until the pending-time limit. Now `maxExceptions = 3` and a `backoff()` of 5, 15 and 30 s plus up to 20% spread end it sooner; the attempt it leaves is closed as `unexpected_error` (never mistaken for a lost worker) and only the exception class is logged. A job whose profile was deleted is dropped quietly. Checked live with an unknown `FANSAPI_HANDLER`: the job failed after 28 s, the data was untouched. `failed()` records the reason once.
- `RefreshAttemptFailed` is a deliberate end already logged with its reason: it no longer reaches the exception reporter (it still appears in `failed_jobs`).
- Lazy loading is refused outside production; `Profile` and `RefreshAttempt` list their `$fillable` columns instead of `$guarded = []`; `refresh_attempts.profile_id` is indexed.
- `workload:run`, `incident:baseline`, `incident:replay`, `incident:reproduce`, `upstream:reset` and `upstream:scenario` rewrite data and ship in the production image: they now refuse to run unless `FANSAPI_FAKE_UPSTREAM` is on (`demo` already did).
- **Repair after the incident.** `profiles:repair` (section 7, Rollout) puts the revision back and queues a fresh refresh; found by an outside review (`docs/evidence/profiles-repair-red.txt`).
- **Pending work is not scheduled again.** `profiles.refresh_queued_at` is set when the scheduler queues a profile, and the due scan leaves a profile out for one unique-job lifetime (`docs/evidence/pending-work-red.txt`). If the job is lost, the mark expires with the lock and the profile is scheduled again. This was a requirement of the exercise that the first version only half met (the unique lock dropped the duplicates, but each one was still built and sent to Redis every minute).
- `FANSAPI_HANDLER=broken` is refused unless the simulated upstream is switched on. The upstream client no longer follows redirects (a 302 is a plain response and so a failure). The simulator's route accepts only account and username shaped names (no dots, no slashes, at most 64 characters) and `profiles:track` checks the same shapes. `failed()` reads only its own job's attempts.
- Laravel Scout (database driver) searches `username` and `account` (the driver matches real columns, so the display name inside the `details` JSON cannot be indexed). It is used by `GET /profiles`, a read-only page that lists the stored data, searches it and shows the last 10 attempts of a profile, so the effect of a refresh can be seen. It answers 404 unless the simulated upstream is on and sets no cookie; in a real deployment it would sit behind authentication.
- `bootstrap/cache/*.php` (generated files, with the development providers in them) are no longer tracked.
- The container entrypoint runs `php artisan optimize` when `APP_ENV=production`, at start-up (not at build time) so the cached configuration comes from the deployment's own variables.

**Known, left as it is on purpose:**
- The scheduler still reads every due profile that is not marked each minute; with a large backlog that scan is the cost. The scaling answer is a stored `next_due_at` with one index, selecting only profiles that are due and not pending (proposal, section 8). Dispatching in bulk (`Queue::bulk`) would not help: the unique lock is taken by `PendingDispatch` (read in `vendor/`), which bulk bypasses.
- No index on `profiles.likes`: without measurement it is a guess; `next_due_at` replaces the need.
- `RefreshProfileJob` is large (about 380 lines, and `finishAttempt` takes many parameters). With more time it would be split into an attempt-outcome object and a failure handler. Not done now: a large refactor next to the delivery date costs more than it gives.
- Not changed after checking: the `/` route is a closure, and `php artisan route:cache` works with it on this Laravel version (checked), so it was left alone. Tests use `RefreshDatabase` (speed only) and relation PHPDoc has no generics (cosmetic).
- Demo, incident and workload commands live in `app/` and therefore in the image; they are guarded as above rather than removed, because the Docker Hub compose file uses them.

## 10. Time spent
From the engineer's own log (`notes/time.md`, not part of the submission); figures marked *to confirm* are the assistant's estimate from timestamps:

| Piece | Minutes |
|---|---|
| setup (Laravel, Docker, CI) | ~80 *(to confirm)* |
| incident simulation | ~45 *(to confirm)* |
| protecting the data | ~68 *(to confirm)* |
| keeping the queue moving | *(to fill in)* |
| scaling and delivery (documents, image, packaging) | *(to fill in)* |

The exercise suggests about two hours for the best candidates and six to seven in total; this took longer because every piece was specified, reviewed and measured before it was built.

## 11. Docker Hub
Image: `camilocastroarteaga/fansapi-profile-fetch:v1.0.0`. Built from the `production` stage of the `Dockerfile`: the application and production dependencies only, no tests, no notes, no `.env`; runs as user 1000 (not root) on port 8000; the logs go to the container's error output; health check on `/health`.

**Run it** (needs Docker with Compose; no source needed, no `.env`, no key to generate):
```bash
curl -fsSLO https://raw.githubusercontent.com/morgothx/test-task-fansapi/main/docker-compose.hub.yml
docker compose -f docker-compose.hub.yml up -d --wait
curl http://localhost:8200/health
```
A one-shot `keygen` service writes the application key into a volume the first time and the containers read it through `APP_KEY_FILE` (how it works, and how production should supply the key from a secret: `docs/docker-hub.md`). Only `app` migrates; `horizon` and `scheduler` wait until it is healthy. The compose file switches the simulated upstream on (`FANSAPI_FAKE_UPSTREAM=true`) because the exercise's upstream is simulated; the image itself has it off.

**What runs from the image.** The image has no tests: run them from the repository or the zip (`make test`). From the image: `docker compose -f docker-compose.hub.yml exec app php artisan <command>` with `incident:baseline`, `profiles:refresh madison420ivy --scenario=new_format`, `incident:reproduce --output=storage/app/repro.md`, `incident:replay`, `fansapi:check-queue`, `workload:run`, `workload:compare`. To see the incident from the image set `FANSAPI_HANDLER=broken` (shell or a `.env` next to the compose file) and restart the stack. The `make` targets and `scripts/` are repository tools.

**Published image.** `camilocastroarteaga/fansapi-profile-fetch:v1.0.0` (and `:latest`, same manifest), **linux/amd64 only**, built from commit `a534bf7`. Registry digest: `sha256:1b4bb3e23e20f660bbd6bb054429d3f42c79d0dc6dcfe9e6619831f79dda9c80`. It was pulled again from the registry (local copy removed first) and the hub stack ran from it: `/health`, a refresh through the queue and `/profiles` (`docs/evidence/prod-image.md`). `docker-compose.hub.yml` pins `platform: linux/amd64`, so on Apple silicon it runs emulated; to run natively build it there with `make up` (or `docker build --target production .`). **arm64 is not published or verified.**

How it was published (by the repository owner, after `docker login`):
```bash
docker build --target production -t camilocastroarteaga/fansapi-profile-fetch:v1.0.0 .
docker tag camilocastroarteaga/fansapi-profile-fetch:v1.0.0 camilocastroarteaga/fansapi-profile-fetch:latest
docker push camilocastroarteaga/fansapi-profile-fetch:v1.0.0 && docker push camilocastroarteaga/fansapi-profile-fetch:latest
docker buildx imagetools inspect camilocastroarteaga/fansapi-profile-fetch:v1.0.0    # registry digest
```
A multi-architecture build (`docker buildx build --platform linux/amd64,linux/arm64 ... --push`) should run on a native arm64 or amd64 machine: emulated compilation of the PHP extensions took more than half an hour here without finishing.

## 12. Evidence index
All under `docs/evidence/`:
- Incident: `incident-reproduction.md` (broken), `incident-reproduction-safe.md` (correct).
- Data protection, red then green: `protect-red-broken-handler.txt`, `protect-green-safe-handler.txt`, `profile-unique-red.txt`, `refresh-job-red.txt`, `fake-upstream-red.txt`, `health-red.txt`, `unique-job-redis.txt`, `size-cap-spike.md`.
- Queue: `queue-red-job-behaviour.txt`, `queue-green-job-behaviour.txt`, `queue-check.txt`, `timeout-spike.md`, `replay-after-write.md`.
- Workload: `workload-before.md/.json`, `workload-mixed.md/.json`, `workload-after.md/.json`, `workload-comparison.md`, `workload-reading.md`.
- Delivery: `prod-image.md`, `scaling-numbers.txt`, `fake-switch-red.txt`, `ai-tool-files-review.md`, `clean-checkout.txt`, `tests-latest.txt`.
- How AI was used and what was checked: `AI.md`.
