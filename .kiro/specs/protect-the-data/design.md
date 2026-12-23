# Design Document: protect-the-data

## Overview
**Purpose**: replace the incident behaviour with a correct handler and the rules around it: validation, revision-ordered write, failure bookkeeping, duplicate protection and schedule.
**Users**: the engineer (live demo, call) and reviewers.
**Impact**: adds columns to `profiles` and `refresh_attempts`, a second handler beside the broken one, a due-profile command run by the scheduler, and failing-first evidence.

### Goals
- Same seven scenarios, same real path, but the data survives (before/after comparison).
- Every rule testable without a socket, deterministically.
- Simple code that can be explained line by line.

### Non-Goals
- Retries, `Retry-After`, release on 429, per-account limiter, queue timeouts, workload (spec 4).
- Retrying a response that was too large (it is a failure like any other).

## Boundary Commitments

### This Spec Owns
- `ProfileResponseParser`, `ParsedProfile`, `FailureReason`, `RefreshResult`, `SafeResponseHandler`.
- The atomic conditional write and the confirmation/discard classification.
- New columns on `profiles` and `refresh_attempts`, the failure bookkeeping.
- Unique-job protection on `RefreshProfileJob`, `TrackProfile` (idempotent create), `profiles:dispatch-due` and its schedule entry.
- Size and content limits (`fansapi` config), the handler switch default.
- Failing-first tests and the before/after evidence.

### Out of Boundary
- Retry/backoff policy, 429 handling beyond recording a failure, rate limits, worker/queue timeout tuning (spec 4).
- Documents, scaling analysis, publishing (spec 5).

### Allowed Dependencies
- Spec `incident-simulation`: `ProfileUpstream`, `UpstreamResponse`, the job, attempt rows, structured logs, `incident:reproduce`, fake upstream.
- Laravel unique jobs, cache locks (Redis), scheduler, `insertOrIgnore`.

### Revalidation Triggers
- `ResponseHandler::handle` now returns a `RefreshResult` instead of `void`; `BrokenResponseHandler` and the job change with it.
- `UpstreamResponse` gains a `truncated` flag (spec 2 constructor callers and tests are updated).
- Attempt outcome vocabulary: `marked_success` (broken only), `applied`, `confirmed`, `discarded_older`, `failed` (replaces the `no_response` outcome; the reason moves to `failure_reason`).
- `profiles` and `refresh_attempts` columns; `FANSAPI_HANDLER` values `safe` and `broken` and its new default `safe`.
- Failure reason codes (spec 4 builds retry decisions on them).

## Architecture

### Architecture Pattern & Boundary Map
```mermaid
graph LR
  Sched[schedule every minute] --> Due[profiles:dispatch-due]
  Due -->|unique lock per profile| Job[RefreshProfileJob]
  Job --> Up[ProfileUpstream]
  Job --> H{ResponseHandler}
  H --> Safe[SafeResponseHandler]
  H --> Broken[BrokenResponseHandler]
  Safe --> P[ProfileResponseParser]
  Safe --> W[ProfileWriter conditional UPDATE]
  W --> DB[(profiles)]
  Job --> Att[(refresh_attempts)]
  Track[profiles:track] -->|insertOrIgnore| DB
```
- Pattern: the job stays the orchestrator; the handler owns interpretation and storage; the parser is a pure function of the body; the writer is the only code that changes `likes` and `revision`.
- The job translates a `Failed` result into an exception, so `failed_jobs` agrees with the attempt row.

### Technology Stack

| Layer | Choice | Role | Notes |
|-------|--------|------|-------|
| Atomicity | PostgreSQL single `UPDATE` with `WHERE` on revision | Revision order | Row lock, READ COMMITTED re-check |
| Idempotent create | `insertOrIgnore` (`ON CONFLICT DO NOTHING`) | Track profile | Unique index from spec 2 |
| Duplicate jobs | `ShouldBeUnique` + `uniqueFor()` on Redis cache | One job per profile | TTL must exceed wait + timeout |
| Schedule | `routes/console.php`, `everyMinute`, `withoutOverlapping(5)`, `onOneServer` | Due check | `scheduler` container runs `schedule:work`; the overlap lock is 5 minutes, because the default lasts 24h and a crash mid-run would block the check for a day |
| Tests | Pest, `Queue::fake`, time travel | Rules | Failing-first via `TEST_HANDLER` |

Defaults in `config/fansapi.php`: `max_response_bytes` 262144, `unique_lock_seconds` 600 (> `job_timeout` 30 plus expected wait; superseded by spec `keep-the-queue-moving`, where the lifetime is derived from the retry budgets: 720 s), `schedule.hot_threshold` 100000, `hot_hours` 24, `cold_hours` 72, text caps `name` 100 and `about` 500 characters.

## File Structure Plan

```
database/migrations/..._add_failure_and_details_to_profiles.php   # last_failure_at, last_failure_reason, details (json)
database/migrations/..._add_failure_reason_to_refresh_attempts.php # failure_reason, incoming_revision, stored_revision
app/Refresh/ParsedProfile.php           # readonly: likes, revision, details (whitelisted, truncated)
app/Refresh/InvalidProfileResponse.php  # exception carrying a FailureReason
app/Refresh/FailureReason.php           # fixed reason codes (no response content)
app/Refresh/ProfileResponseParser.php   # body -> ParsedProfile | InvalidProfileResponse (req 2, 3, 9)
app/Refresh/RefreshOutcome.php          # enum: MarkedSuccess, Applied, Confirmed, DiscardedOlder, Failed
app/Refresh/RefreshResult.php           # readonly: outcome, ?reason, ?incomingRevision, ?storedRevision
app/Refresh/ProfileWriter.php           # conditional UPDATE, confirm UPDATE, failure UPDATE
app/Upstream/UpstreamResponse.php       # modified: adds `truncated` (body exceeded the limit and was cut or not read)
app/Upstream/HttpProfileUpstream.php    # modified: capped sink + on_headers (see Components)
app/Upstream/CappedBodyStream.php       # sink that refuses writes over the limit
app/Refresh/SafeResponseHandler.php     # status check, size check, parse, write, classify
app/Refresh/ResponseHandler.php         # modified: returns RefreshResult
app/Refresh/BrokenResponseHandler.php   # modified only to return MarkedSuccess (behaviour untouched)
app/Refresh/RefreshAttemptFailed.php    # exception thrown by the job after recording a failure
app/Jobs/RefreshProfileJob.php          # modified: ShouldBeUnique, uniqueId, uniqueFor, records result, fails on Failed
app/Profiles/TrackProfile.php           # idempotent create (insertOrIgnore)
app/Profiles/DueProfiles.php            # query for profiles due by 24h/72h rule
app/Console/Commands/TrackProfileCommand.php   # profiles:track {account} {username}
app/Console/Commands/DispatchDueProfiles.php   # profiles:dispatch-due
app/Providers/AppServiceProvider.php    # modified: handler match safe|broken, default safe
routes/console.php                      # modified: schedule entry
config/fansapi.php, .env.example        # modified: new keys, FANSAPI_HANDLER=safe
app/Console/Commands/IncidentReproduce.php  # modified: terminal states for new outcomes, --output per handler
tests/Feature/CorrectBehaviourTest.php, ProfileResponseParserTest.php, ProfileWriterTest.php,
  UniqueRefreshTest.php, DueProfilesTest.php, TrackProfileTest.php
docs/evidence/protect-red-broken-handler.txt, protect-green-safe-handler.txt, incident-reproduction-safe.md
```

## System Flows
```mermaid
sequenceDiagram
  participant J as RefreshProfileJob
  participant H as SafeResponseHandler
  participant P as Parser
  participant W as ProfileWriter
  J->>J: set last_attempt_at, log context
  J->>H: handle(profile, response)
  alt status != 200
    H-->>J: Failed(http_NNN or account_not_found)
  else body larger than limit
    H-->>J: Failed(response_too_large)
  else
    H->>P: parse(body)
    alt invalid
      P-->>H: InvalidProfileResponse(reason)
      H-->>J: Failed(invalid:reason)
    else valid
      H->>W: applyIfNewer(profile, parsed)
      W->>W: UPDATE ... WHERE revision IS NULL OR revision < incoming
      alt 1 row
        W-->>J: Applied
      else 0 rows
        W->>W: UPDATE last_success_at WHERE revision = incoming
        alt 1 row
          W-->>J: Confirmed
        else
          W-->>J: DiscardedOlder(stored, incoming)
        end
      end
    end
  end
  J->>J: record attempt row, log; Failed -> write failure fields, throw RefreshAttemptFailed
```
Order independence (4.4): the newer revision always lands, and a later older one finds `revision < incoming` false and `revision = incoming` false, so it is discarded. The classification uses the second conditional UPDATE, so it never relies on a value read earlier (4.5).

## Requirements Traceability

| Req | Realized by |
|-----|-------------|
| 1.1, 1.2 | `SafeResponseHandler` separate class; `AppServiceProvider` match `safe`, `broken` |
| 1.3 | config default `safe`, `.env.example` |
| 1.4 | match throws `InvalidArgumentException` naming `FANSAPI_HANDLER` |
| 1.5 | attempt row `handler` column (already exists) |
| 2.1, 2.2, 2.3, 2.4 | `ProfileResponseParser`: top-level or `profile.likes`; both present and different gives `invalid:conflicting_likes`; revision from top level |
| 3.1, 3.2, 3.3, 3.4, 3.5 | parser integer coercion: int >= 0 or digit-only text via `FILTER_VALIDATE_INT`; missing key gives `invalid:missing_likes`; explicit 0 valid |
| 3.6 | empty body, malformed JSON or non-object give `invalid:*` |
| 3.7 | handler returns `Failed(http_NNN)` for any status other than 200 |
| 3.8 | `Failed` path never calls the writer |
| 4.1, 4.5 | `ProfileWriter::applyIfNewer` single conditional UPDATE |
| 4.2 | `DiscardedOlder` result and `warning` log with stored and incoming revision |
| 4.3 | `Confirmed` via second conditional UPDATE `WHERE revision = incoming` |
| 4.4 | order-independence tests: 10 then 11 and 11 then 10 end at 11 |
| 5.1, 5.2, 5.3 | `Failed` results with reasons `http_NNN`, `account_not_found`, `no_response`, `invalid:*` |
| 5.4 | job throws `RefreshAttemptFailed`; lands in `failed_jobs` |
| 5.5 | `DiscardedOlder` does not touch success or failure fields; job completes |
| 5.6 | tests assert stored data and attempt outcome, never job status alone |
| 6.1, 6.2, 6.3, 6.4 | columns `last_attempt_at`, `last_success_at`, `last_failure_at`, `last_failure_reason`; writer methods touch only their own fields |
| 6.5 | `FailureReason` fixed codes, no response text |
| 6.6 | `RefreshOutcome` stored in `refresh_attempts.outcome` |
| 7.1, 7.2 | `TrackProfile` with `insertOrIgnore`; `profiles:track` reports created or existing |
| 7.3, 7.4 | `ShouldBeUnique`, `uniqueId` = profile id, `uniqueFor()` = `unique_lock_seconds` (600; later derived by spec `keep-the-queue-moving`, 720 s) |
| 7.5, 7.6 | replay tests: handle twice gives equal likes, revision, details; second is `Confirmed` |
| 8.1, 8.2, 8.3, 8.6, 8.7 | `DueProfiles` query on `last_attempt_at` with `> 100000` (hot, 24h) else (72h); null attempt is due |
| 8.4, 8.5 | `profiles:dispatch-due` scheduled every minute (`withoutOverlapping(5)`), iterated with `chunkById` so memory stays flat; dispatch dropped by the unique lock when pending |
| 9.1 | `HttpProfileUpstream` never stores more than `max_response_bytes`: `Content-Length` over the limit refuses the body, otherwise the capped sink aborts the transfer at the limit, setting `truncated`; handler returns `Failed(response_too_large)` before any `json_decode` |
| 9.2, 9.3 | parser whitelists name, about, posts, photos, videos counts; text capped (100, 500) |
| 9.4, 9.5 | job logs status, size, revisions, outcome, reason; never bodies; context keys as in spec 2 |
| 10.1, 10.2, 10.3 | `CorrectBehaviourTest` run with `TEST_HANDLER=broken` (red, saved) then `safe` (green, saved) |
| 10.4, 10.5 | `incident:reproduce` run with `safe`; evidence header unchanged (time, handler, commit) |

## Components and Interfaces

**ResponseHandler** (changed): `handle(Profile $profile, UpstreamResponse $response): RefreshResult`.

**RefreshResult**: `outcome` (`RefreshOutcome`), `reason` (`?string`, a `FailureReason` code), `incomingRevision`, `storedRevision`. Factory methods per outcome.

**ProfileResponseParser::parse(string $body): ParsedProfile**: `json_decode` with depth 8; not an object gives `invalid:not_object`. `likes`: collect from top level and from `profile.likes`; none gives `missing_likes`; two different coerced values give `conflicting_likes`. `asNonNegativeInt(mixed): ?int`: int >= 0, or string matching `^\d+$` passing `FILTER_VALIDATE_INT`; anything else (float, bool, null, negative, signed, spaced, exponent, too large) is not valid. Details: from `profile` object when present, else top level; keys `name`, `about` (truncated with `mb_substr`), `posts_count`, `photos_count`, `videos_count` (kept only when valid non-negative integers).

**ProfileWriter**:
- `applyIfNewer(Profile, ParsedProfile): RefreshResult` as in the flow: first `UPDATE profiles SET likes, revision, details, last_success_at, updated_at WHERE id = ? AND (revision IS NULL OR revision < ?)`; on 0 rows `UPDATE profiles SET last_success_at WHERE id = ? AND revision = ?`; on 0 rows read the stored revision for the log only.
- `recordFailure(Profile, string $reason): void`: `UPDATE ... SET last_failure_at, last_failure_reason WHERE id = ?`, touching nothing else.

**HttpProfileUpstream (changed)**: no `stream` option. The body goes to a sink (`CappedBodyStream`) that refuses any write that would pass `max_response_bytes`, which makes cURL abort the transfer; an `on_headers` callback remembers status and headers and refuses the body outright when `Content-Length` already exceeds the limit. An aborted transfer caused by the cap returns the real status and headers, an empty body and `truncated = true`; any other transport error stays `NoUpstreamResponse`. cURL's total timeout covers the body. (The first plan, `stream => true` plus chunked reads, was rejected by the live spike: Guzzle's stream handler downloads the whole body first and its timeout does not cover the body. Evidence: `docs/evidence/size-cap-spike.md`.)

**SafeResponseHandler**: status != 200 -> `Failed` with `account_not_found` when status 404 and body `code` is `account_not_found` (small bodies only), else `http_<status>`; `$response->truncated` (or, defensively, `strlen(body) > max_response_bytes`) -> `Failed(response_too_large)`; then parse and write.

**RefreshProfileJob** (changed): `implements ShouldQueue, ShouldBeUnique`; `uniqueId(): string` profile id; `uniqueFor(): int` from config; after the handler returns: record attempt row with outcome, reason, revisions; if `Failed`, call `recordFailure` and throw `RefreshAttemptFailed(reason)`. No-response path becomes `Failed(no_response)` through the same code. `tries` stays 1.

**TrackProfile::track(account, username): bool**: `insertOrIgnore`; true when created.

**DueProfiles::query()**: due when `last_attempt_at IS NULL` or `(likes > hot_threshold AND last_attempt_at < now - hot_hours)` or `((likes IS NULL OR likes <= hot_threshold) AND last_attempt_at < now - cold_hours)`.

**profiles:dispatch-due**: `chunkById` over `DueProfiles`, `RefreshProfileJob::dispatch($id)`; prints how many were due.

## Data Models
`profiles` adds: `last_failure_at` timestamp null, `last_failure_reason` string(64) null, `details` json null. Index on `last_attempt_at`.
`refresh_attempts` adds: `failure_reason` string(64) null, `incoming_revision` and `stored_revision` unsigned bigint null.

## Error Handling
- Unknown handler value: refuses to run, names `FANSAPI_HANDLER`.
- Any `Failed` result: failure fields written, job fails, no retry in this spec.
- Worker dies mid-job: unique lock expires after `unique_lock_seconds`; a replay is a confirmation or a discard, never corruption (7.4 to 7.6).
- Unique lock expiring while a job still waits in a very long queue could allow a second queued job; that stays harmless because the write is conditional.

## Testing Strategy
- **Failing-first (10.1)**: `CorrectBehaviourTest` drives the real job with `TEST_HANDLER` (default `safe`). Run first with `TEST_HANDLER=broken`: it must fail on assertions (new format keeps 121000, failures keep 120000, older revision does not overwrite, 429 not a success). Output saved to `docs/evidence/protect-red-broken-handler.txt`. Run with `safe` and save the green output.
- Parser: dataset for likes (0 valid, missing, `"121000"` valid, `"12.5"`, `"abc"`, `"-5"`, `"1e3"`, `12.0`, `true`, `null`, above max, nested and top level, both equal, both different) and revision; empty and non-object bodies; field truncation and whitelist.
- Writer: apply 10 then 11 and 11 then 10 both end at 11; equal confirms and moves only `last_success_at`; null stored revision accepts the first.
- Failures: 429, 500 empty, 404 `account_not_found`, no response, invalid body: data untouched, `last_failure_*` set, `last_success_at` untouched, job failed, attempt row `failed`.
- Duplicates: handle twice leaves equal likes, revision and details; replay recorded as confirmed; `uniqueFor` exceeds `job_timeout`.
- Unique lock on real Redis: a test switches the cache to the Redis store (test db 1, own prefix), dispatches the same profile twice with `Queue::fake` and asserts one job; plus a manual proof saved as evidence: stop Horizon, run `profiles:refresh` twice, `LLEN queues:default` equals 1, start Horizon, and the job runs once.
- Tracking: second `profiles:track` for the same username keeps one row and reports existing.
- Schedule: due rules at 24h/72h, exactly 100000 is in the 72h group, 100001 in the 24h group, never-attempted due, pending profile not queued twice, schedule entry registered every minute.
- Logs: discard log carries stored and incoming revision; no body text.
- Size cap: tests cover a body over the limit and a declared length over the limit (both truncated, no body kept); a live spike with a 5 MB response from a throwaway PHP server shows the transfer aborted and that a stalled body and slow headers still end as no response.
- Stretch (only if time allows): a two-process test with `pcntl_fork` where one process holds the row lock on revision 11 and the other tries revision 10, to show the re-check on a real second connection.
- Real path: `incident:reproduce` with `FANSAPI_HANDLER=safe` after `horizon:terminate`, evidence saved.

## Known Limits
- The cap relies on Guzzle's cURL handler honouring a short sink write (verified live, see the spike); fakes and other transports ignore the sink, so the same cap is re-applied to what they hand over. Memory inside cURL's own buffer (16 KB per write) is not measured.
- Parallel writers were not run against two live connections; order independence is tested deterministically and rests on PostgreSQL row-lock semantics.
- A profile that fails waits for the next 24h/72h slot (schedule is on last attempt); fast retries are spec 4.
- Lock TTL is a trade-off: too short allows a duplicate queued job (harmless), too long delays recovery after a crash.

## Implementation Notes
- The size cap uses a sink that refuses writes over the limit, not a streamed chunked read (spike result, `docs/evidence/size-cap-spike.md`).
- A no-response attempt goes through the same path as any failure: the job records it, writes the failure fields and ends with `RefreshAttemptFailed` (spec 2 tests that expected `NoUpstreamResponse` were updated).
- `incident:baseline` now also clears the failure fields and details, found when a stale `no_response` leaked into the next scenario row of the safe-handler reproduction.
- `incident:reproduce` waits for a non-failed attempt row or a failed job (a failed attempt row alone is not final), and its table gains the attempt outcome and last failure reason.
- The default handler is `safe`; tests of the broken handler set it explicitly.
- Not done: the optional two-process row-lock test (stretch in the testing strategy).
