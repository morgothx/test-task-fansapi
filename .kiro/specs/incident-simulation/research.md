# Research Log: incident-simulation

## Summary
Greenfield on top of spec `setup`. Light discovery: Laravel 13 APIs checked in `vendor/`, FansAPI conventions from `docs.onlyfansapi.com/llms.txt` (see `notes/ai-log.md`).

## Findings
- **Logging context**: `Log::withContext()` and `Log::withoutContext()` exist (`Logger.php`, `LogManager.php`). Context set with `withContext` lives as long as the process, so a queue worker would leak one job's context into the next unless it is cleared in `finally`.
- **Queue job identity**: `Job::uuid()` and `attempts()` exist on queue jobs. A sync job (tests) has no real uuid, so the job generates a fallback.
- **HTTP client**: `Http::timeout()` and `connectTimeout()` exist. A timeout raises `ConnectionException`; non-2xx responses do not throw unless `->throw()` is used, so 429/500/404 come back as normal responses.
- **Web request time limit**: `php.ini-development` sets `max_execution_time=30` for web requests, so the slow scenario delay must stay well under 30s.
- **FansAPI conventions** (verified from the docs): errors are `{"error": "...", "code"?: "..."}`; a 404 without `code` means a missing resource, with `account_not_found` a missing account; rate-limit headers `x-rate-limit-limit-minute` and `x-rate-limit-remaining-minute`; limits are per workspace.
- **Test database vs development stack**: Pest runs in a one-off container against `fansapi_testing` and Redis db 1, while Horizon uses the development database and Redis db 0. A Pest test therefore cannot hand a job to the real Horizon and read the result. The real queue + HTTP path is exercised by an Artisan command run inside the stack instead.

## Unverified (verify during implementation, log in notes/ai-log.md)
- FrankenPHP classic mode serves a request that sleeps 12s without starving `/health` (thread pool size not checked).
- `Log::withoutContext()` with no argument clears everything set by `withContext`.

## Synthesis
- **Generalization**: one `ScenarioResponder` produces fake responses for both the HTTP endpoint and the in-process `Http::fake` used by tests, so the tests exercise the same logic that serves the endpoint.
- **Build vs adopt**: no package. Redis `INCR` gives atomic sequences and the rate-limit counter. Laravel's own `Http`, queue and `failed_jobs` give transport, queue and job status.
- **Simplification**: no `revision` default or validation anywhere: those belong to spec 3. The broken handler is about 15 lines on purpose.
