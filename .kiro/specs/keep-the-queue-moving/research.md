# Research Log: keep-the-queue-moving

## Summary
Extension of specs `incident-simulation` and `protect-the-data`. Everything below was read in `vendor/` (Laravel 13, Horizon) on 2026-12-22, not only in the docs, and the container was inspected where noted.

## Verified in vendor
- **Attempts are counted when a job is reserved, not when it fails** (`Queue/LuaScripts::pop`: `reserved['attempts'] = reserved['attempts'] + 1`). Every `release()`, for any reason, therefore spends one of `$tries`. Requirement 3.3 (a 429 must not spend the normal budget) cannot be met with `$tries` alone.
- **`retryUntil` beats `$tries`** (`Worker::markJobAsFailedIfAlreadyExceedsMaxAttempts`): with a `retryUntil` still in the future the job is never failed for attempts; past it, the job is failed with `MaxAttemptsExceededException`. `retryUntil` is computed once when the job is pushed (`Queue::getJobExpiration`), so it is an absolute ceiling that survives releases.
- **Job `$tries` beats the supervisor `tries`** (`$job->maxTries() ?? $maxTries`). Horizon's `tries => 1` is only the default.
- **Job `$timeout` beats the supervisor `timeout`** (`Worker::timeoutForJob`: `$job->timeout() ?? $options->timeout`). The alarm is armed with that value (`pcntl_alarm`).
- **What a job timeout does** (`Worker::registerTimeoutHandler`): the SIGALRM handler marks the job failed if attempts are exhausted or if `failOnTimeout` is true, then **kills the worker process** (`kill(EXIT_ERROR)`). With `failOnTimeout = false` and attempts left, the job stays reserved and is delivered again only when `retry_after` (90 s) passes. User code cannot classify or back off in that case; the next delivery has to notice the dead attempt.
- **An exception does not end a job when `retryUntil` is open**: `Worker::handleJobException` releases the job with the backoff unless it `hasFailed()`. A final failure must therefore call `$this->fail($e)` (`InteractsWithQueue::fail` → `Job::fail`) and may then throw. Without a queue job (`dispatchSync`) `fail()` does nothing, so the throw stays for tests.
- **The unique lock stays held while a job is released** (`CallQueuedHandler::call`: the lock is released only `if (! $job->isReleased() ...)`), and is released when the job completes or fails. `uniqueFor()` still caps it.
- **`$maxExceptions` counts thrown exceptions only** (`Worker::markJobAsFailedIfWillExceedMaxExceptions`, cache counter per uuid) and not `release()` calls. Not used here (see decision).
- **Redis slots** (`Redis/Limiters/ConcurrencyLimiter`, `Redis::funnel()`): a slot lives for `releaseAfter` seconds, so a worker that dies loses its slot by itself.
- **`WithoutOverlapping`** is a cache lock with `expireAfter`; it releases silently, so it cannot record a held attempt. Hence custom middleware.
- **Payload `createdAt`** (`Queue::createPayloadArray`) is the original push time and does not change on release, so it cannot mean "ready since". Ready time is stored by us.
- **Fakes**: `withFakeQueueInteractions()` (`InteractsWithQueue`) gives a `FakeJob` with `assertReleased($delay)`; no real waiting is needed.
- **Container**: the Horizon container has `pcntl`, `posix` and `redis`; `pcntl_async_signals` exists. Local capacity is `maxProcesses = 3` (production 10).

## Decisions
- **Own counters from attempt rows, not `$maxExceptions`.** Temporary failures, rate-limit releases and orphaned attempts are counted from `refresh_attempts` rows of the job uuid; `retryUntil` is the safety ceiling. Why: `$maxExceptions` only sees exceptions, our decisions are `release()` calls; the counts live in the database, can be shown in the call and in the evidence, and can be tested with plain rows.
- **Holds spend nothing.** Releases for cooling, per-account limit and busy profile do not touch any budget; the only bound is the maximum pending time (`retryUntil` = unique lock lifetime minus a margin). Otherwise a long burst would fail jobs that never made a real attempt.
- **`failOnTimeout = false` in `on` mode**, so a job that blows its timeout is delivered again after `retry_after`; the new delivery finds an attempt row that never finished and counts it as a temporary failure (reason `attempt_lost`, unknown outcome). In `off` mode `failOnTimeout` stays true (spec 3 behaviour).
- **Timing values**: HTTP 5 s < job 30 s <= worker 60 s < `retry_after` 90 s, and the per-profile run lock and the per-account slot 60 s sit between job timeout and `retry_after`.

## Unverified
- A real `kill -9` of a worker was not performed; the dead-worker path is shown by an unfinished attempt row and by a spike with a deliberately short timeout (task), not by production behaviour.
- Redelivery after `retry_after` is shown in a spike with reduced values; the timing relation is the only thing it proves.
- Horizon's auto balancing across a single queue with many released jobs (churn) is not measured.

## Synthesis
- **Generalization**: one `Hold` path for three reasons (cooling, account limit, profile busy); one `RetryPolicy` for every failure class.
- **Build vs adopt**: adopt `release()`, `retryUntil`, `Cache::lock`, `Redis::funnel`; build only the classifier, the policy, the Retry-After parser, the three middleware, the attempt recorder and the workload.
- **Simplification**: no separate queue per account and no scheduler for retries; the queue's delayed set is the retry timer.
