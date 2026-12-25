# Profile refresh service: reproducing and fixing an upstream failure

I was asked to reproduce a failure in a service that refreshes creator profiles, fix it, show the results before and
after, and say what I would do in production. This is the short version. Everything else is linked.

- **Run it:** [SETUP_INSTRUCTIONS.md](SETUP_INSTRUCTIONS.md). Two commands from a published image, or `make up` from the source.
- **How I used AI, and what I did not check:** [AI.md](AI.md).
- **More detail:** the list at the end.

**Summary.** A Laravel 13 service refreshes profiles through Redis and Horizon from an upstream that is simulated
inside the application. No real service is ever called. The upstream moved `likes` from the top level to
`profile.likes` and started answering 429 and 500. The broken handler the exercise describes reads the top level, turns a missing value into
zero and counts every response as a success, so it zeroes good data while every job reports `completed`. I ran the
same workload three times, with two accounts (one throttled) and 8 profiles each:

| | broken handler, protection off | correct handler, protection off | correct handler, protection on |
|---|---|---|---|
| Successful refreshes | 0 of 16 | 8 of 16 | 16 of 16 |
| Stored data check (damaged profiles) | 16 | 0 | 0 |
| Attempts per successful refresh | not computable (0 successful refreshes, 16 attempts) | 2 | 1.19 |
| Oldest waiting job age (s) | 5.1 | 4.7 | 2.1 |

A refresh is successful when the stored data is the expected data. Attempts per successful refresh is the upstream
attempts divided by those refreshes, so it cannot be computed for the broken handler: it left none. Oldest waiting job
age is the age of the oldest job at the moment a worker picked it up, from when it was ready to when its attempt started.

The handler fixed the data, and the queue protection let the throttled account recover by itself. This is one small
local run per column. It does not show how the system behaves at production volume.

## 1. The failure and the evidence

The symptoms I was given: the jobs that have waited longest wait ever longer, the workers say jobs completed while some
profiles hold stale or empty values, a busy account slows the others, and no release came before it.

I reproduced the cause through the real path: Redis queue, Horizon worker, real HTTP to the simulated upstream,
handler, PostgreSQL. I started from a profile with 120,000 likes at revision 10.

| Scenario | Upstream answers | Stored likes (before -> after) | Job |
|---|---|---|---|
| old format | 200 `likes` at top level | 120000 -> 120000 | completed |
| new format | 200 `profile.likes` = 121000, revision 11 | 120000 -> **0** | completed |
| rate limited | 429, no Retry-After | 120000 -> **0** | completed |
| server error | 500, empty body | 120000 -> **0** | completed |
| slow | no answer within the HTTP timeout | 120000 -> 120000 | failed |
| older revision after a newer one | 200 (11) then 200 (10) | 121000 -> **120000** | completed, completed |

A completed job is never proof that a profile was refreshed. To see it yourself: `make demo ARGS="new_format --handler=broken"`.
To look at the stored data and the last attempts of each profile, open <http://localhost:8200/profiles>.

The upstream is simulated on purpose: the real service must not be called from a test project, and an incident has to be
repeatable. `GET /fake-upstream/{account}/{username}` answers from named scenarios and local JSON fixtures
(`resources/upstream-fixtures`), so the workers make real HTTP calls through the same `ProfileUpstream` seam a real client
would use. It is off by default in the image (the routes answer 404) and switched on in `docker-compose.hub.yml`.

The evidence is in `docs/evidence/`. The full reproduction is `incident-reproduction.md` (broken) and
`incident-reproduction-safe.md` (correct). I wrote the correct-behaviour tests before the fix and ran them against the
broken handler first (`protect-red-broken-handler.txt`), then against the fix (`protect-green-safe-handler.txt`). The
queue tests have their own red run in a separate worktree (`queue-red-job-behaviour.txt`: 34 fail, 6 guards pass) and
a green one. The last full run is `tests-latest.txt` (439 passed).

## 2. The fix

**Data** (`app/Refresh`):
- The parser accepts `likes` at the top level or inside `profile`. A missing `likes` is invalid, an explicit 0 is valid, and negative or non-numeric values are invalid.
- The write is one conditional `UPDATE ... WHERE revision IS NULL OR revision < ?`, so an older revision arriving last changes nothing and is logged.
- A failed or invalid response never erases the last valid data and never counts as a success. Last attempt, last success and last failure are separate fields.
- A unique index on the username and a unique job per profile prevent duplicates. A profile with a refresh already pending is not scheduled again.
- Profiles above 100,000 likes refresh every 24 hours, the others (exactly 100,000 included) every 72 hours.
- Response bodies are size-capped and never logged.
- The broken handler stays in the code only to reproduce the incident: it is refused unless the simulated upstream is switched on.
- Laravel Scout (database driver) indexes `username` and `account`, and the `/profiles` page searches with it.

**Queue** (`app/Queue`, `app/Jobs/RefreshProfileJob.php`):
- Failures are classed as rate limited (429), temporary (5xx, no answer, a lost attempt) or permanent (other 4xx, malformed or oversized body). A timeout is an unknown outcome, never a success.
- A 429 waits for the announced `Retry-After`, with a cap and a random spread, and has its own budget. Temporary failures retry with backoff and jitter. Permanent ones never retry. The longest a job may stay pending comes from those budgets: 660 s.
- A 429 starts a shared cooling for that account in Redis, and an account may run at most 2 attempts at once. The throttled account cannot take every worker.
- Every attempt is a row in `refresh_attempts`, so waiting time comes from stored data. Logs are JSON with `account`, `profile`, `job_id` and `attempt`, and no secrets or bodies.
- **Worker timeout, job timeout and `retry_after`.** They are ordered on purpose: HTTP request 5 s, job 30 s, worker (supervisor) 60 s, `retry_after` 90 s. `retry_after` must exceed the job, or the queue hands a running attempt to a second worker. The HTTP timeout must be the shortest, because I measured that the job timeout does not interrupt a call blocked inside cURL: the alarm is handled only when cURL returns. `php artisan fansapi:check-queue` fails when the order is wrong. More in `docs/timeouts.md`.
- **Two workers on the same long attempt** are prevented in four layers: the queue's reservation (`retry_after` above the job timeout), a unique job per profile, a lock per profile, and finally the conditional write by revision.

**Recovery:** `php artisan profiles:repair --since=<time in UTC> --dry-run`. A normal refresh does not repair what the broken
handler wrote, because it stored revision 11 together with 0 likes and the correct handler only confirms it.

## 3. Before and after

The workload is identical in the three runs: two accounts with 8 profiles each, the first answering 429 (with
`Retry-After: 4`) for 20 s, 3 worker processes, a limit of 2 per account. I chose it before the first run and never
changed it. Only the two switches differ.

| Figure | broken + off | correct + off | correct + on |
|---|---|---|---|
| Jobs finished / dispatched | 16 / 16 | 16 / 16 | 16 / 16 |
| Upstream attempts | 16 | 16 | 19 |
| Held attempts (no request made) | 0 | 0 | 19 |
| Recorded as a success by the handler | 16 | 8 | 16 |
| Successful refreshes | 0 | 8 | 16 |
| Attempts per successful refresh | not computable (0 successful refreshes, 16 attempts) | 2 | 1.19 |
| Attempts per recorded success | 1 | 2 | 1.19 |
| Oldest waiting job age (s) | 5.12 | 4.74 | 2.07 |
| Stored data check (damaged profiles) | 16 | 0 | 0 |
| Drain time (s) | 6.43 | 5.98 | 28.5 |
| Recovery after the limit cleared (s) | not applicable | not applicable | 8.35 |

Oldest waiting job age is measured from the stored attempt rows: the time between a job being ready and its attempt
starting. The age of a job still unfinished at the end is empty in all three runs, because every job finished. The
stored data check compares each profile's likes with the expected value.

How I read it (`workload-reading.md` and `workload-comparison.md` in `docs/evidence/`):
- **Broken, protection off** damaged all 16 profiles, the healthy account included, and counted every 429 as a success.
- **Correct, protection off** keeps the data right, but the throttled account makes one attempt per profile, fails on the 429 and stays at the old data: 8 of 16.
- **Correct, protection on** refreshed all 16. The price is time (28.5 s against about 6 s) and 19 attempts for 16 refreshes.
- The recovery of 8.35 s breaks down in `workload-after.md`: 6.54 s was a delay still running, 1.77 s waiting for a worker and 0.03 s the attempt itself.

I also pushed the same job payload again after its database write (`replay-after-write.md`). The likes and revision
did not change. This shows the write is safe to repeat. It does not show what happens when a worker really dies
between commit and acknowledgement, because I did not kill one.

## 4. Remaining limits

What I did not verify, and what is not good enough for production:
- **The workload figures come from the code before the last review round.** I ran the three workloads on the code that became commits `055a92e` to `9fed95a`. The later changes (`failed()` reading its own job's attempts, the scheduler's mark on pending work, the input checks) are covered by tests, but I did not run the workloads again.
- **One run per column, 16 jobs.** I do not know the variance. The held-attempt count moved between runs (12, 21 and 19 for the same case).
- **The upstream is simulated and fast.** It rate-limits per account and per minute, not per workspace as the real one does. Nothing here is proof about production.
- **No real crash.** The replay re-runs a payload; I never killed a worker mid-attempt. The job timeout also does not interrupt a call blocked inside cURL (`docs/timeouts.md`).
- **50 million jobs a day is arithmetic, not a measurement.** Section 6 and `docs/scaling.md`.
- **Migrations run when the `app` container starts**, also in the published image. Fine for this exercise, not for production.
- **The scheduler still reads every due profile that is not marked, each minute.** A stored `next_due_at` with one index would fix it.
- **Template leftovers:** the `/up` route, the unused `users`, password-reset, `jobs` and `cache` tables and the `User` model.
- **Logs carry the profile's username**, a public handle. Production would log the profile id.
- **The `/profiles` page and the simulator** answer only with `FANSAPI_FAKE_UPSTREAM=true` and have no authentication.

Unfinished:
- **arm64.** The published image is linux/amd64 only. I tried an arm64 build under emulation and stopped it after about 31 minutes. On Apple silicon the compose file runs the image emulated, or you build it natively with `make up`.
- **Atomic cooling.** Two workers hitting a 429 in the same instant can shorten an account's cooling, because the cooling time is read and then written. A Redis script would fix it.
- **`RefreshProfileJob` is about 380 lines.** I would split it into an outcome object and a failure handler. Not worth the risk next to the deadline.

The complete list, and what a code review found and fixed, is in `docs/known-improvements.md`.

## 5. Production plan

Short version. The full one, with the queries I run, is `docs/production-plan.md`. I assume the symptoms above and no
release before them, so the cause is outside the code and the fix is two settings plus one repair command.

**First 15 minutes: check and mitigate.**
1. *0 to 3 min.* Confirm and size it: is Horizon running, how long is the queue, how old are the waits, and what are the last 15 minutes of attempts (`refresh_attempts` by outcome and reason).
2. *3 to 6 min.* Count the damage: profiles at 0 likes with a recent success, and attempts recorded as a success without an HTTP 200.
3. *6 to 9 min.* Stop the damage first: pause the scheduler and the workers. A paused queue loses nothing, a running broken handler keeps overwriting.
4. *9 to 12 min.* Set `FANSAPI_HANDLER=safe` and `FANSAPI_QUEUE_PROTECTION=on`, restart workers and scheduler, and keep dispatching paused.
5. *12 to 15 min.* Decide and send the first update.

**Roll out.** I did not plan a canary of the handler. When the previous version is the bug, there is no control version
to go back to, and the correct handler fails safe: at worst it leaves old data, never damaged data. Staging it would
remove little risk and cost freshness. The real risks are the repair, which writes, and resuming a backed-up queue
against the workspace's shared limit. So:
1. *Pause* (above).
2. *Fix on every worker* (done at minute 9 to 12; in real life a code deployment). The two switches (`FANSAPI_HANDLER`, `FANSAPI_QUEUE_PROTECTION`) are a tool of this exercise.
3. *Smoke test.* With dispatching paused, run `profiles:refresh` on a few profiles of each response format and read their rows: `applied` or `confirmed`, never `marked_success`.
4. *Resume at a reduced rate.* Start Horizon with 3 processes and go up to 5 and then 10 (`HORIZON_MAX_PROCESSES`, then restart Horizon), with the gates below. Each step keeps the per-account limit below the worker count, so the isolation holds during the ramp (`fansapi:check-queue` checks it). Start the scheduler again once the backlog has drained.
5. *Repair, account by account.* Dump the `profiles` table first, run `profiles:repair --since=<time in UTC> --dry-run`, compare its count with the damaged count, then repair the smallest account with `--account=<account>`, check it, and go on.

I go up a step only while these hold: no new damaged profiles, no success without a 200, at most 2 attempts per success
(1.19 measured with protection on), p95 wait not growing, 429 share not rising, failed jobs and stuck attempts not growing.

**Roll back.** When the previous version is the bug, rollback means stop, not revert. If a gate fails, pause again and
stay on the last step that held. If the wait keeps growing 10 minutes after protection is on, set protection to `off`.
If the repair makes things worse, restore the dumped table. I never put the broken handler back.

**Verify recovery** for 60 minutes: zero damaged profiles, p95 wait under one scheduler cycle and a falling queue,
attempts per success near 1, no growth in failed jobs, and the throttled account succeeding once its limit clears. A
profile in the 24-hour group does not come due twice in that hour, so the window cannot show everything.

## 6. Scaling: the next limit

50 million jobs a day is 579 jobs per second on average. The average hides the peak. This is arithmetic and reasoning;
I measured nothing at that volume (`docs/scaling.md`).

- **The first ceiling is the upstream, not my workers.** The vendor documents a limit per workspace shared by every key and account, between 60 and 5,000 requests a minute on the listed plans. One request per job is 34,722 a minute, about 7 times the largest listed plan. More workers cannot raise throughput above that.
- **The first change is to cut demand,** not to add machines: refresh by how often a profile really changes, ask for fresh data only when needed, and keep a workspace-wide budget in front of the per-account cooling.
- **Next,** the scheduler's due scan, the repeated holds of a cooled account, the Redis locks and the volume of attempt rows. Each is a proposal in `docs/scaling.md`.
- **What I would measure next:** peak arrivals, real time per job and its tail, concurrency reached, attempts per success, Redis memory and commands per second, database writes per second, and each account's share of the workspace limit. The headers `x-rate-limit-limit-minute` and `x-rate-limit-remaining-minute` are already logged on every attempt.

## 7. Time spent

About 10 hours of working time over four days. That includes the time spent waiting for test runs, image builds and
pushes. The exercise suggests about two hours for the best candidates. This took longer because I specified, reviewed
and measured each piece before building it.

## Where to look

- `SETUP_INSTRUCTIONS.md`: how to run it.
- `AI.md`: tools, what I checked, what I caught, what I did not verify.
- `docs/production-plan.md`: the full plan and the queries.
- `docs/scaling.md`: the 50 million jobs a day reasoning.
- `docs/timeouts.md`: the timeout order and `retry_after`.
- `docs/known-improvements.md`: every limit, and what a code review changed.
- `docs/docker-hub.md`: the published image and how its key is created.
- `docs/evidence-index.md`: what each file in `docs/evidence/` proves.
