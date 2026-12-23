# Research Log: protect-the-data

## Summary
Extension of spec `incident-simulation`. Laravel 13 behaviour checked with Boost `search-docs` and `vendor/` on 2026-12-22.

## Findings
- **Unique jobs** (docs, queues, "Unique Jobs"): `ShouldBeUnique` acquires a cache lock keyed by `uniqueId()` at dispatch; if held, the job is not dispatched. The lock is released when the job completes or fails all its attempts. Needs a lock-capable cache (redis, array and others). Not applied to jobs inside batches.
- **Lock expiry** (`Bus/UniqueLock.php`): the TTL is `uniqueFor()` (method) or the `UniqueFor` attribute, and falls back to `0`. A lock taken with 0 seconds has no expiry, so a job that defines neither would stay locked forever after a worker crash. `uniqueFor()` must be defined and must exceed queue wait plus the job timeout.
- **Scheduler** (docs, scheduling): `withoutOverlapping(minutes)` and `onOneServer()` use cache locks; default `withoutOverlapping` lock lasts 24h unless a value is given.
- **Insert-or-ignore**: `Builder::insertOrIgnore` compiles to `INSERT ... ON CONFLICT DO NOTHING` on PostgreSQL (`PostgresGrammar::compileInsertOrIgnore`) and returns the number of rows inserted. This makes "track a profile" idempotent and race-free given the unique index on `username`.
- **Conditional write**: a single `UPDATE ... WHERE id = ? AND (revision IS NULL OR revision < ?)` is evaluated by PostgreSQL under a row lock. At READ COMMITTED a concurrent second UPDATE waits for the first and re-evaluates its WHERE against the committed row, so the newer revision always wins whatever the arrival order. (PostgreSQL semantics; not re-tested against two live connections here.)
- **Horizon**: `local` environment runs up to 3 worker processes, so two jobs of different profiles can run in parallel; jobs of the same profile cannot be queued together because of the unique lock.
- **Integer coercion**: `json_decode` returns floats for integers beyond `PHP_INT_MAX`, and `12.0` decodes to float; both fall out as invalid. Digit-only text goes through `FILTER_VALIDATE_INT`, which also rejects values above `PHP_INT_MAX`, the same bound as PostgreSQL `bigint`.

## Unverified
- Real parallel race of two writers on one row was not exercised; order independence is shown deterministically (apply 10 then 11, and 11 then 10).
- Capping bytes while downloading: plan is `Content-Length` check plus chunked read of a streamed body (`withOptions(['stream' => true])`). Not yet verified: that Guzzle's stream handler still maps a read timeout to a connection failure (Laravel `ConnectionException`), and that peak memory stays near the limit. Both are verified live in a task.
- `uniqueFor()` with real Redis and Horizon: same `UniqueLock` class is used on dispatch; proven by a real-Redis test and a manual Horizon-stopped check saved as evidence.

## Synthesis
- **Generalization**: one result type (`RefreshResult`) for both handlers; the job records and logs whatever the handler returns, so the broken handler stays comparable.
- **Build vs adopt**: adopt `ShouldBeUnique`, `insertOrIgnore`, the scheduler and Postgres row locking; build only the parser, the conditional write and the due-query.
- **Simplification**: the schedule check is one command run every minute, one indexed query, one dispatch per due profile; no per-profile scheduler entries.
