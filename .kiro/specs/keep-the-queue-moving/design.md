# Design Document: keep-the-queue-moving

## Overview
**Purpose**: make the refresh queue survive a misbehaving upstream: failures are classified and handled with finite budgets, one account cannot take all worker capacity, one profile is never worked twice at once, and a repeatable two-account workload measures the difference before and after.
**Users**: the engineer (live demo, call) and reviewers.
**Impact**: extends the refresh job and attempt rows, adds a small `app/Queue` layer, three job middleware, the workload and replay commands, and a queue check command.

### Goals
- Every failure class has a different, bounded behaviour that can be shown in a test and in the logs.
- A throttled account stops costing upstream requests and worker time, and recovers by itself.
- All numbers (budgets, delays, timeouts, capacity) are written down and checked by tests.
- Before/after reports come from stored data (attempt rows, profiles), not from sampling or from what the handler claims.

### Non-Goals
- Scaling analysis, README, AI.md, publishing (spec 5). No dashboard.
- Changing the data rules of spec 3.
- Measuring a real worker crash or production load.

## Boundary Commitments

### This Spec Owns
- Failure classification, retry policy, `Retry-After` parsing, randomness seam.
- Account cooling, per-account concurrency, per-profile exclusive run (as job middleware).
- Attempt-row timing, class, decision and held attempts; orphaned-attempt detection.
- The queue-protection setting (`on|off`), the derived maximum pending time and unique-lock lifetime, the timing order check.
- Workload, comparison and replay commands; the queue check command; the new simulated-upstream scenario and fixture alias.
- Failing-first tests and the before/after evidence.

### Out of Boundary
- Validation, revision order, schedule, handler logic (spec 3); the simulated upstream's existing scenarios (spec 2).
- 50M jobs/day analysis, README, delivery (spec 5).

### Allowed Dependencies
- Spec 3: `ResponseHandler`, `RefreshResult`, `FailureReason`, `ProfileWriter::recordFailure`, `DueProfiles`, the unique job.
- Spec 2: `ScenarioStore`, `ScenarioResponder`, `Dispatcher` use in `incident:reproduce`.
- Laravel `release`, `retryUntil`, `fail`, cache locks, `Redis::funnel`.

### Revalidation Triggers
- `refresh_attempts` gains columns (including `run_id`) and two outcomes (`running`, `held`); `incident:reproduce` and spec 3 tests read `outcome`.
- The protection mode is read once, when the job is dispatched, stored in the job, and followed by the worker for that job (middleware, policy, recorded mode). Settings that the worker still reads at start: the handler and all numeric settings. After changing a setting, restart Horizon (`horizon:terminate`) AND the scheduler container (it dispatches jobs with the mode it started with).
- New failure reason codes (`attempt_lost`, `pending_time_exceeded`, `rate_limit_exhausted`).
- `FANSAPI_QUEUE_PROTECTION` joins `FANSAPI_HANDLER` as a setting that workers read only at start.

## Architecture

### Architecture Pattern & Boundary Map
```mermaid
graph TB
  Sched[profiles:dispatch-due] -->|unique lock| Job
  WL[workload:run] -->|Dispatcher| Job
  subgraph Worker pipeline
    M1[HoldWhileAccountCooling] --> M2[RunOneAttemptPerProfile]
    M2 --> M3[LimitAccountConcurrency]
    M3 --> Job[RefreshProfileJob.handle]
  end
  Job --> Rec[AttemptRecorder]
  Job --> Up[ProfileUpstream]
  Job --> H[ResponseHandler]
  Job --> Cls[FailureClassifier]
  Cls --> Pol[RetryPolicy]
  Pol --> RA[RetryAfter]
  Pol --> Rnd[Randomness]
  Pol --> Bud[RetryBudgets]
  Job -->|429| Thr[AccountThrottle]
  M1 --> Thr
  Rec --> DB[(refresh_attempts)]
  Thr --> R[(Redis cache)]
  M2 --> R
  M3 --> R
```
- The job stays the orchestrator. Middleware only decide "hold or go". The policy is a pure function of (class, headers, counts, randomness). The recorder is the only writer of attempt rows.
- `protection = off` makes `middleware()` return nothing and the policy return "give up" for every failure: exactly spec 3 behaviour, plus timing columns.

### Technology Stack

| Layer | Choice | Role | Notes |
|---|---|---|---|
| Retry timer | Queue delayed set via `release($seconds)` | Backoff and rate-limit delays | No scheduler needed |
| Ceiling | `retryUntil()` | Maximum pending time, framework-enforced | Wins over `$tries` (vendor-verified) |
| Counters | Rows of `refresh_attempts` per job uuid | Temporary and rate-limit budgets | Chosen over `$maxExceptions` (research.md) |
| Account state | Cache (Redis) key with TTL | Cooling | Shared by all workers |
| Account cap | `Redis::funnel` | Simultaneous attempts per account | Slot expires by itself |
| Profile run | `Cache::lock` with TTL | One running attempt per profile | Owner-checked release |
| Randomness | `Randomness` interface | Jitter, seeded in tests | |
| Tests | Pest, `withFakeQueueInteractions`, `Http::fake` | No real waiting | |

### Settings (`config/fansapi.php`, section `queue`)

| Key | Default | Meaning |
|---|---|---|
| `protection` (`FANSAPI_QUEUE_PROTECTION`) | `on` | `on` or `off` |
| `temporary_attempts` | 4 | the 4th temporary failure ends the job |
| `backoff_base` / `backoff_max` | 2 s / 30 s | delay = min(max, base * 2^(n-1)), jittered to [d/2, d] |
| `rate_limit_releases` | 6 | rate-limit releases a job may use |
| `rate_limit_delay_min` / `_max` | 3 s / 8 s | random delay when no usable `Retry-After` |
| `retry_after_cap` | 20 s | upper bound for an announced delay |
| `cooling_jitter` | 5 s | spread of held jobs when cooling ends |
| `account_limit` | 2 | simultaneous attempts per account (local capacity: Horizon `maxProcesses` = 3) |
| `account_limit_delay_min` / `_max` | 1 s / 3 s | hold delay at the account limit |
| `profile_busy_delay_min` / `_max` | 2 s / 5 s | hold delay when the profile is running |
| `slot_seconds` (`FANSAPI_QUEUE_SLOT_SECONDS`) | 60 | lifetime of an account slot and of the per-profile run lock; read by the worker when it takes the lock, so a spike can lower it |
| `pending_margin` | 120 s | allowance for holds and for time waiting in the queue before a worker takes the job |

Derived (`RetryBudgets`): longest pending time

`W = temporary_attempts * max(backoff_max + http_timeout, retry_after) + rate_limit_releases * (retry_after_cap + cooling_jitter + http_timeout) + pending_margin`

= 4 * max(30 + 5, 90) + 6 * (20 + 5 + 5) + 120 = 360 + 180 + 120 = **660 s**. The temporary term uses `retry_after` (90 s) because the slowest temporary failure is a timed-out job, which comes back only when the queue redelivers it, not after a backoff. `pending_margin` also covers the time a job waits in the queue before a worker takes it (`retryUntil` counts from dispatch) and the holds, which spend no budget. `retryUntil` = dispatch time + W; unique lock lifetime = W + 60 = **720 s** (replaces the fixed 600 s of spec 3, kept above `attempt_lost`). A test recomputes W from the live settings.

Timing order (concrete): HTTP 5 s < job 30 s < supervisor `timeout` 60 s < `retry_after` 90 s; run lock and slot 60 s are > job 30 s and < 90 s (strict, as in requirement 7.1). The HTTP value is a total deadline for the whole transfer (cURL handler; verified against a dripping body, `docs/evidence/size-cap-spike.md`), not a per-read timeout.

## File Structure Plan

```
database/migrations/..._add_queue_details_to_refresh_attempts_table.php  # class, decision, delay_ms, held_reason, protection, ready_at, started_at, finished_at, next_ready_at
config/fansapi.php, .env.example          # queue section, FANSAPI_QUEUE_PROTECTION, throttle response delay
app/Queue/QueueProtection.php             # on|off from config; unknown value throws naming the setting
app/Queue/Randomness.php, SystemRandomness.php   # between(float,float); bound in AppServiceProvider
app/Queue/FailureClass.php                # enum: RateLimited, Temporary, Permanent
app/Queue/FailureClassifier.php           # reason code -> class (req 1)
app/Queue/RetryAfter.php                  # seconds | HTTP date -> ?int, ignores empty/negative/garbage
app/Queue/RetryBudgets.php                # counts from rows, W, uniqueFor
app/Queue/RetryDecision.php               # readonly: action (Retry|Release|GiveUp), delaySeconds, reason
app/Queue/RetryPolicy.php                 # pure decision (req 2, 3)
app/Queue/AccountThrottle.php             # cooling start/remaining/ended + log events
app/Queue/AttemptRecorder.php             # begin, finish, hold, orphans, counts
app/Queue/Middleware/HoldWhileAccountCooling.php
app/Queue/Middleware/RunOneAttemptPerProfile.php
app/Queue/Middleware/LimitAccountConcurrency.php
app/Queue/QueueTimings.php                # values + violations (order), used by test and command
app/Jobs/RefreshProfileJob.php            # modified: middleware(), retryUntil(), uniqueFor derived, begin/decide/release/fail, failed()
app/Refresh/FailureReason.php, RefreshOutcome.php   # + attempt_lost, pending_time_exceeded, rate_limit_exhausted; + Held, Running
app/FakeUpstream/Scenario.php, ScenarioResponder.php # + RateLimitedRetryAfter; throttle delay; workload fixture alias
app/Workload/WorkloadSpec.php, WorkloadMetrics.php, WorkloadReport.php
app/Console/Commands/QueueCheck.php       # fansapi:check-queue
app/Console/Commands/WorkloadRun.php      # workload:run
app/Console/Commands/WorkloadCompare.php  # workload:compare before.json after.json
app/Console/Commands/ReplayAfterWrite.php # incident:replay
tests/Feature/... RetryPolicyTest, RetryAfterTest, FailureClassifierTest, JobRetryBehaviourTest,
  AccountIsolationTest, ProfileExclusiveRunTest, QueueTimingsTest, PendingTimeTest, ReplayAfterWriteTest, WorkloadMetricsTest
docs/evidence/queue-red-*.txt, queue-green-*.txt, queue-check.txt, timeout-spike.md, replay-after-write.md,
  workload-before.{md,json}, workload-after.{md,json}, workload-comparison.md
```

## System Flows

### One attempt
```mermaid
sequenceDiagram
  participant Q as Queue
  participant M as Middleware (on only)
  participant J as RefreshProfileJob
  participant R as AttemptRecorder
  participant U as Upstream
  Q->>M: deliver job
  alt account cooling
    M->>R: hold(cooling)
    M->>Q: release(remaining + jitter)
  else profile running elsewhere
    M->>R: hold(profile_busy)
    M->>Q: release(random)
  else account at its limit
    M->>R: hold(account_limit)
    M->>Q: release(random)
  else go
    M->>J: handle
    J->>R: begin (closes orphans as temporary failure attempt_lost)
    J->>U: fetch
    J->>J: handler -> result
    alt success or discarded older
      J->>R: finish(complete)
    else failed
      J->>J: classify -> policy
      alt Retry or Release
        J->>R: finish(retry|release, delay)
        J->>Q: release(delay); on 429 start account cooling
      else GiveUp
        J->>R: finish(give_up)
        J->>J: fail(e) and throw
      end
    end
  end
```

### Decision table (`RetryPolicy`, protection on)

| Class | Condition | Decision | Spends |
|---|---|---|---|
| Permanent | always | give up | none |
| RateLimited | releases used < 6 | release; delay = min(20 s, `Retry-After`) + random(0, `cooling_jitter`), never below the announced value; without a usable header, random 3-8 s | rate-limit budget |
| RateLimited | releases used = 6 | give up, reason `rate_limit_exhausted` | |
| Temporary | temporary failures so far + 1 < 4 | retry; delay = jitter in [d/2, d], d = min(30, 2*2^(n-1)) | temporary budget |
| Temporary | temporary failures so far + 1 = 4 | give up, keeps the last reason | |
| (any) hold | cooling, account limit, profile busy | release, no attempt | nothing; bounded by `retryUntil` |

Protection off: every failure is "give up".

### Timeout path
A job that passes its own 30 s timeout is stopped by the worker (process killed) before it can record anything. With `failOnTimeout = false` (protection on) the job stays reserved until `retry_after` (90 s). The next delivery finds its previous attempt row still `running`, closes it as a temporary failure with reason `attempt_lost` (unknown outcome: a timeout, an out-of-memory kill or a dead worker all look the same here) and applies the temporary budget. The delay of this path (90 s) is the queue's redelivery time, not a backoff. In practice the 5 s HTTP timeout fires first, so this is a backstop.

## Requirements Traceability

| Req | Realized by |
|---|---|
| 1.1-1.4 | `FailureClassifier` (429 rate limited; 5xx, 408, `no_response`, `attempt_lost` temporary; other `http_*`, `account_not_found`, `invalid:*`, `response_too_large` permanent) |
| 1.5, 1.6, 1.7, 1.8 | new `refresh_attempts` columns written by `AttemptRecorder` (`ready_at`, `started_at`, `finished_at`, `next_ready_at`; held rows with `held_reason`, not counted as upstream attempts; delivery `attempt` and real `upstream_attempt`, both in the logs) |
| 2.1, 2.2, 2.3, 2.4 | `RetryPolicy` temporary branch, `RetryBudgets` counting rows |
| 2.5 | later success recorded by the same attempt flow; earlier failed rows stay |
| 2.6 | writes still go through `ProfileWriter` (revision rule) whichever attempt delivers the data |
| 3.1, 3.2, 3.4 | `RetryAfter` parser, `Randomness` seam; the `Retry-After` delay adds `random(0, cooling_jitter)` and is never below the announced value |
| 3.3, 3.5, 3.6 | rate-limit counter separate from temporary counter; reason `rate_limit_exhausted` |
| 3.7 | existing attempt row fields `rate_limit_limit/remaining` and the job log |
| 4.1 | `ShouldBeUnique` kept; lock not released on `release()` |
| 4.2 | `RunOneAttemptPerProfile` (hold `profile_busy`) |
| 4.3, 4.4 | `uniqueFor()` = `RetryBudgets::maxPendingSeconds()` + 60; test `PendingTimeTest` |
| 4.5 | `retryUntil()` = W; framework fails the job past it; `failed()` records `pending_time_exceeded` |
| 4.6 | holds record rows but spend no budget |
| 4.7 | run lock lifetime 60 s between job timeout 30 s and `retry_after` 90 s; `QueueTimingsTest` |
| 5.1, 5.2 | `AccountThrottle` + `HoldWhileAccountCooling` (no upstream call, worker freed at once) |
| 5.3 | `LimitAccountConcurrency` (`account_limit` 2 < `maxProcesses` 3); `QueueCheck` prints both |
| 5.4, 5.5 | workload evidence; cooling ends by TTL, jobs return on their own |
| 5.6 | Redis keys hold only account id, counters and timestamps |
| 5.7 | stated in the evidence and in Known Limits: up to `account_limit - 1` extra requests per burst |
| 5.8 | hold delay on cooling = remaining + random(0, `cooling_jitter`) |
| 6.1-6.4 | `QueueProtection` (default `on`, unknown value throws naming the setting) |
| 6.2 | `off`: no middleware, `tries` 1, no `retryUntil`, `failOnTimeout` true, policy always gives up; handler and unique job untouched |
| 6.5 | rows store `protection` and `handler` |
| 6.6, 6.7 | the mode travels with the job; `workload:run` compares the configured handler with the one the attempts show and prints the restart commands (Horizon and scheduler) |
| 7.1, 7.2, 7.5 | `QueueTimings` + test: reads the job's own `timeout`, supervisor timeout, `retry_after`, HTTP timeout, run lock and slot |
| 7.3 | timeout path above (orphan detection) |
| 7.8 | the spike runs in its own worker process started with settings passed on its command line (nothing written to `.env` or config), on a dedicated queue; afterwards `QueueTimingsTest` and `fansapi:check-queue` are run with the normal values and their green output is saved in the same evidence file |
| 7.4, 7.7 | evidence `timeout-spike.md` and `queue-check.txt`; explanations for the call in defense notes |
| 7.6 | `fansapi:check-queue` run in the Horizon container reports `pcntl` |
| 8.1-8.3 | `incident:replay` pushes the same serialized payload again through the real queue; Pest test re-runs the same job |
| 8.4 | `replay-after-write.md` states what it proves and what it does not |
| 9.1, 9.2 | log events `refresh attempt held`, `refresh retry scheduled`, `refresh gave up`, `account cooling started/ended` with account, profile, job id, attempt, class, reason, decision, delay |
| 9.3 | no bodies, no secrets (same rule as spec 2/3, tested) |
| 9.4 | `WorkloadReport` timeline of one throttled profile from its rows |
| 10.1-10.6 | `WorkloadRun` via `Dispatcher`, real queue and HTTP; spec recorded in output; step 4 also resets cooling, funnel, run-lock and unique-job state of the workload accounts and profiles |
| 10.10 | `WorkloadRun` checks the queue size first (ready + delayed + reserved, `Queue::size()`) and refuses to start when it is not 0, naming `php artisan queue:clear redis --queue=default` |
| 10.11 | `run_id` column on `refresh_attempts`, carried by the job (null for scheduler jobs); `WorkloadMetrics` filters on it |
| 10.7, 10.8, 10.9 | scenario `RateLimitedRetryAfter`; fixture alias `workload_*` to `madison420ivy`; optional throttle response delay |
| 11.1-11.5 | `WorkloadMetrics` from rows and profiles plus the upstream counters |
| 11.6, 11.8 | report header and `WorkloadCompare` side-by-side file with the honesty statement |
| 11.7 | `WorkloadReport` reconciles attempt rows with the simulated upstream's request counters and flags a difference |
| 12.1-12.4 | tests written first and run against spec 3 job behaviour (red), then green; fake queue interactions and seeded `Randomness` |

## Components and Interfaces

`QueueProtection`: `isOn(): bool`; throws `InvalidArgumentException('Unknown FANSAPI_QUEUE_PROTECTION "...": use "on" or "off".')`.

`Randomness`: `between(float $min, float $max): float`. Tests bind a fake that returns a fixed fraction of the range (min, max or mid) to check bounds exactly.

`FailureClassifier::classify(string $reason): FailureClass`. `RetryAfter::seconds(?string $header, CarbonInterface $now): ?int`: digits -> int; otherwise an HTTP date in the future -> seconds until it; empty, negative, past or unparseable -> null.

`RetryBudgets`: `usedTemporary(string $jobUuid): int`, `usedRateLimit(string $jobUuid): int` (counts finished rows by class), `maxPendingSeconds(): int`, `uniqueSeconds(): int`.

`RetryPolicy::decide(FailureClass $class, ?string $retryAfterHeader, int $temporaryUsed, int $rateLimitUsed): RetryDecision`, with `RetryDecision{action, delaySeconds, reason}`. `Retry` and `Release` differ only in the budget they spend and in whether the account starts cooling.

**AccountThrottle**: `coolingRemaining(string $account): ?float`; `startCooling(string $account, float $seconds): void` (extends, never shortens); logs `account cooling started` (account, seconds). The cache entry stores `cooling_until` and lives for `slot_seconds` longer than the cooling itself, so that the first caller to find it expired can pull it (atomically) and log `account cooling ended` (account, length) once; without the longer life the entry would vanish and the end could never be logged.

**AttemptRecorder**: `begin(Profile, jobUuid, attempt, readyAt): AttemptRow` (inserts a `running` row; first closes any older `running` row of the same job as `failed`, class temporary, reason `attempt_lost`); `finish(AttemptRow, RefreshResult, ?UpstreamResponse, RetryDecision|null)`; `hold(Profile, jobUuid, attempt, reason, delay)`.

**Middleware** (all take the job, return `$job->release(delay)` after `hold()`): `HoldWhileAccountCooling` (cheap, runs first, takes no lock); `RunOneAttemptPerProfile` (`Cache::lock('fansapi:profile-run:{id}', slot_seconds)`, owner-checked release in `finally`); `LimitAccountConcurrency` (`Redis::funnel('fansapi:account:{account}')->limit(account_limit)->releaseAfter(slot_seconds)->block(0)`; `block(0)` throws `LimiterTimeoutException` when no slot is free, which is caught and turned into an `account_limit` hold, never allowed into the exception path where the worker would back it off on its own).

**RefreshProfileJob (changed)**: constructor stores `dispatchedAt` and `protection` (`on|off`, read once from the setting) and, in `on` mode, `tries = 0`, `failOnTimeout = false`; every later decision uses `$this->protection`, so one job is always coherent with itself (a job dispatched `off` has `tries = 1` and would die on its first `release()` under an `on` worker); `retryUntil()` returns now + W (null in `off`); `uniqueFor()` = W + 60; `middleware()` returns the three middleware (empty in `off`); `handle()` runs the flow above; a final failure writes the failure fields (spec 3), then calls `$this->fail($e)` and throws; `failed(Throwable)` records `pending_time_exceeded` (framework `MaxAttemptsExceededException`) or `attempt_lost` (`failOnTimeout` kill) on the profile, and only when the job's last attempt row is not already a `give_up` (it runs after `fail($e)` too, and must not overwrite the failure fields already written).

**QueueTimings**: `values(): array` and `violations(): array` over the chain above plus `maxProcesses` (from the Horizon environment) and `pcntl` availability; `fansapi:check-queue` prints them and exits non-zero on a violation.

**Workload**: `workload:run {--burst-seconds=20} {--profiles=12} {--throttle-delay-ms=0} {--retry-after} {--wait=180} {--output=...}`. First checks that the queue is empty (`Queue::size()` counts ready, delayed and reserved jobs) and refuses to run otherwise, naming `php artisan queue:clear redis --queue=default`, because a job keeps the mode and the run it was dispatched with and a leftover from the previous run would pollute this one. Then creates a `run_id` (ULID), creates profiles `workload_burst_NN` for `acct_burst` and `workload_ok_NN` for `acct_ok` at 120,000 / revision 10, resets upstream state and the cooling, funnel, run-lock and unique-job state of those accounts and profiles, sets `acct_burst` to rate limited (with or without `Retry-After`) and `acct_ok` to the new format, dispatches all jobs (each carries the `run_id`), clears the burst after `burst-seconds`, polls until every job is terminal or the wait ends. Expected result for every profile: 121,000 / revision 11. Writes a Markdown report and a JSON file; `workload:compare` merges two JSON files into the side-by-side evidence.

**Metrics** (`WorkloadMetrics`): per account and total, reading only the attempt rows of the run's `run_id` (a second run, or the scheduler, cannot leak into it). Upstream attempts = rows with a response or `no_response` (not held). Recorded successes = rows with outcome `applied`, `confirmed` or `marked_success`. Expected-data refreshes = profiles that end at 121,000 / 11. Attempts per successful refresh = upstream attempts / expected-data refreshes (stated as not computable when 0). Waiting time of an attempt = `started_at - ready_at`; peak and per-account peak; unfinished jobs use their age at the end; delayed-for-retry jobs counted apart. Also: held attempts, upstream requests received (from the simulated upstream's counters), drain time, time from burst end to the last throttled profile's success, damaged profiles.

**Replay** (`incident:replay`): dispatches one refresh, captures the pushed payload from the `JobQueued` event, waits for the attempt row, then `pushRaw`s the identical payload (same uuid) and waits again. Reports data before/after, the two attempt rows (`applied` then `confirmed`) and that one profile exists.

## Data Models
`refresh_attempts` adds: `failure_class` string(16) null, `decision` string(16) null (`complete`, `retry`, `release`, `give_up`, `hold`), `delay_ms` unsigned int null, `held_reason` string(24) null, `protection` string(8), `run_id` string(26) null (workload runs only), `upstream_attempt` unsigned small int null (the real request number against the upstream; held rows leave it null), `ready_at`, `started_at`, `finished_at`, `next_ready_at` timestamps with microseconds (null where not applicable). `outcome` gains `running` and `held`. `attempt` stays the queue's delivery number (holds count in it); logs carry both `attempt` and `upstream_attempt`, so a log line that says `attempt 9` can be told apart from the second real request. Index on (`job_uuid`, `attempt`). `ready_at` of a first attempt is the job's `dispatchedAt`; for later attempts it is the previous row's `next_ready_at`; for an attempt delivered again after a timeout it is estimated as the dead attempt's `started_at` + `retry_after` (stated in the evidence).

## Error Handling
- Unknown `FANSAPI_QUEUE_PROTECTION`: the job refuses to run and names the setting.
- Redis unavailable during a hold check: the exception propagates and the job is retried by the queue; no upstream call is made without the checks (fail closed).
- Pending time passed: the framework fails the job; `failed()` records the reason; data untouched.
- Final failure: failure fields written (spec 3), `fail($e)` so the worker does not release it, then the exception is thrown.
- Replay or redelivery after a committed write: the conditional write makes it a confirmation or a discard.

## Testing Strategy
- **Failing-first (12.1, 12.2)**: job-level tests against the current job (spec 3 behaviour, single attempt, no holds) written and run before any change: 429 releases with `Retry-After` / random delay, 429 does not spend the temporary budget, 5xx and `no_response` retry with bounded jittered delay and end failed after 4, permanent never retried, cooling stops upstream calls and releases with jitter, account limit holds, a running profile is held, `uniqueFor` covers `W`, timing order. Output saved to `docs/evidence/queue-red-*.txt`; the same files pass afterwards (`queue-green-*.txt`).
- **Unit-level**: `RetryPolicy` table (every cell), `RetryAfter` forms (seconds, HTTP date, negative, empty, garbage, huge), classifier map, backoff bounds with a fake `Randomness` at min, mid and max, budgets counted from rows. The default budget (base 2 s, 3 retries: 2, 4, 8 s) never reaches the 30 s cap, so the cap is tested with its own configuration (for example base 10 s, cap 15 s) in which the third delay would exceed it. A `Retry-After` delay is never below the announced value and never above cap + jitter.
- **Isolation**: with account A cooling, no HTTP request for A is made and B's job completes; with the limit full, the next A job is held and B is not; when cooling ends, held jobs return spread over `cooling_jitter`.
- **Orphan**: a `running` row of the same job closes as `attempt_lost`, counts toward the temporary budget, and exhausting it fails the job.
- **Timings**: `QueueTimingsTest` fails with the names of the values unless HTTP < job < supervisor timeout < `retry_after` (all strict), run lock/slot outside (job, `retry_after`), or the job's own timeout is above the supervisor's.
- **Unique lifetime**: `uniqueFor()` >= W and W recomputed after changing a budget.
- **Replay**: same job run twice leaves equal data, rows `applied` then `confirmed`, one profile.
- **Mode off**: single attempt, no middleware, spec 3 data protections intact.
- **Real path**: `fansapi:check-queue` in the Horizon container; `incident:replay`; a timeout spike showing the kill, the redelivery and the `attempt_lost` row. The job's declared timeout (`fansapi.job_timeout`, stored in the job at dispatch) and `retry_after` (`queue.connections.redis.retry_after`, read by the worker when it reserves and migrates jobs) are not worker options, so they are given as temporary environment values (for example `FANSAPI_JOB_TIMEOUT=3`, `FANSAPI_QUEUE_SLOT_SECONDS=5`, `REDIS_QUEUE_RETRY_AFTER=7`) to the dispatching process and to a separate `queue:work` process on a dedicated queue that Horizon does not serve. Verified: the configuration is not cached in the container, and the environment values reach `config()` (retry_after 7 and job timeout 3 inside a process started with them, 90 and 30 in a normal one); no extra connection is needed. The spike keeps the same order as the normal values, at a small scale: job timeout 3 s < run lock and account slot 5 s < `retry_after` 7 s (normal: 30 < 60 < 90). Without the lower slot value the lock of the dead attempt (60 s) would keep every redelivery in a `profile_busy` hold until it expired, a delay unrelated to what the spike tests. Nothing is written to `.env` or the repository, and the normal order stays intact; afterwards the order test and `fansapi:check-queue` are run again with the normal values and their green output is saved with the spike; `workload:run` in both modes after `horizon:terminate`, then `workload:compare`.

## Known Limits
- Accepted race: two jobs of one account can both pass the cooling check at the same moment; one gets the 429 and the other is already in flight. At most `account_limit - 1` extra requests per burst reach the upstream. The evidence states this and the report shows the real count.
- The report cross-checks the upstream attempts counted from the rows against the requests counted by the simulated upstream and flags any difference (a killed attempt can explain a small one); an unexplained mismatch is a bug.
- The replay pushes the same payload again; it does not kill a worker between commit and acknowledgement. It proves the data stays correct if the job runs twice; it does not prove what Redis and Horizon do in a real crash.
- The timeout spike uses reduced values to make the redelivery quick; it proves the order logic, not production timing.
- The workload is small and the throttled responses are instant unless a delay is configured; it shows the mechanism and the counts, not behaviour at 50M jobs/day.
- Many held jobs cycle through the queue; their churn cost (queue operations, CPU) is not measured here and belongs to the scaling analysis.
- Workers read settings at start; the dispatcher process and the worker may disagree until Horizon is restarted. The workload reports the mismatch.

## Implementation Notes (written after the build)
- **Retry-After above the cap.** Criterion 3.1 bounds the delay by a maximum, so an announced time above `retry_after_cap` is clamped to the cap (plus the spread); "never below the announced time" therefore holds up to the cap. If the upstream is still limiting afterwards it answers 429 again, which spends one rate-limit release.
- **No queue, no release.** A released job on the `sync` driver (or `dispatchSync`) is never delivered again, so the job throws the failure instead of dropping it silently. `phpunit.xml` forces protection `off` for the spec 3 job tests (single attempt); queue behaviour tests set `on` explicitly.
- **Timestamps.** `RefreshAttempt` writes `Y-m-d H:i:s.u` so waits are measured in fractions of a second.
- **Replay.** `incident:replay` captures the pushed payload from `JobQueued` (the Redis queue adds `id` and `attempts` after the payload hooks run, so a hook's copy is not replayable) and refuses the sync driver.
- **Spike.** The job timeout fired at about 5 s, not 3 s, in the timeout spike: PHP runs the alarm handler only after the blocking cURL call returns (confirmed by a timestamped trace); see `docs/evidence/timeout-spike.md`.
- **Recovery metric** is empty when a run finished before the limit cleared (no negative figure).
- **Reproduction commands** (`incident:reproduce`, spec 2/3 evidence) assume a single attempt: run them with `FANSAPI_QUEUE_PROTECTION=off`.
