# Limits in full, and known improvements

The README lists the limits that matter. This is the complete list, with what a code review found and what was left on purpose.

- One run per workload column (16 jobs): variance is unknown; the held-attempt count moved between runs (12, 21 and 19 in three runs of the same case).
- The workload is local and small; its upstream is simulated and fast. It does not show production behaviour.
- Held attempts of a cooling account can race at the moment cooling starts: up to the per-account limit minus one extra requests can still reach the upstream. Not isolated in the evidence.
- The replay does not kill a process; it shows the write is safe to repeat, not a real crash between commit and acknowledgement.
- The job timeout does not interrupt a call blocked inside cURL (`docs/timeouts.md`).
- A `Retry-After` above the cap (20 s) is clamped to the cap; if the upstream is still limiting, the next 429 spends one rate-limit release.
- The simulated upstream counts rate limits per account and per minute, not per workspace.
- Migrations run when the `app` container starts (also in the published image). Acceptable for this exercise, not for production.
- The recorded workload commit hash (`da3a04f`) is the commit that was current when the runs were made. The code that ran was the working tree that became commits `055a92e` to `9fed95a`. The review changes made after the runs (`failed()`, the scheduler's mark on pending work, the input checks, `profiles:repair`) were not run through the workloads again.
- Template leftovers: `/up` (Laravel's health route, with a session) next to `/health`, and the unused `users`, password-reset, `jobs` and `cache` tables and the `User` model. The production image keeps composer, git and curl from its base stage. Redis has no password in the Docker Hub compose file (it is not published on a host port). Logs carry the profile's username (a public handle); a production system would log the profile id and keep the handle in the database only.
- `AccountThrottle::startCooling` reads and then writes the cooling time, so two workers hitting a 429 at the same moment can shorten it (the later write wins). An atomic version (Redis script) is not built.
- The `/profiles` page and the simulator are not meant to be exposed: they answer only with `FANSAPI_FAKE_UPSTREAM=true`.
- Tests also run on GitHub Actions on every push, together with `composer audit`.
- The image was built, inspected and run here on linux/amd64 only. An arm64 build under emulation was tried and stopped after about 31 minutes while still compiling PHP extensions; **arm64 is not verified** (`docs/evidence/prod-image.md`). The published image is amd64 only: on Apple silicon it runs emulated, or it can be built natively with `make up`.

## Found by the reviews
A review pass over the code (the `laravel-best-practices` rules, applied by the assistant and decided by me) found the points below. **Fixed**, each with a test written first (`docs/evidence/review-hardening-red.txt`):
- An unexpected exception (a bug, a database that is down) was retried with no wait until the pending-time limit. Now `maxExceptions = 3` and a `backoff()` of 5, 15 and 30 s plus up to 20% spread end it sooner; the attempt it leaves is closed as `unexpected_error` (never mistaken for a lost worker) and only the exception class is logged. A job whose profile was deleted is dropped quietly. Checked live with an unknown `FANSAPI_HANDLER`: the job failed after 28 s, the data was untouched. `failed()` records the reason once.
- `RefreshAttemptFailed` is a deliberate end already logged with its reason: it no longer reaches the exception reporter (it still appears in `failed_jobs`).
- Lazy loading is refused outside production; `Profile` and `RefreshAttempt` list their `$fillable` columns instead of `$guarded = []`; `refresh_attempts.profile_id` is indexed.
- `workload:run`, `incident:baseline`, `incident:replay`, `incident:reproduce`, `upstream:reset` and `upstream:scenario` rewrite data and ship in the production image: they now refuse to run unless `FANSAPI_FAKE_UPSTREAM` is on (`demo` already did).
- **Repair after the incident.** `profiles:repair` (`docs/production-plan.md`, Rollout) puts the revision back and queues a fresh refresh; found in a later review pass (`docs/evidence/profiles-repair-red.txt`).
- **Pending work is not scheduled again.** `profiles.refresh_queued_at` is set when the scheduler queues a profile, and the due scan leaves a profile out for one unique-job lifetime (`docs/evidence/pending-work-red.txt`). If the job is lost, the mark expires with the lock and the profile is scheduled again. This was a requirement of the exercise that the first version only half met (the unique lock dropped the duplicates, but each one was still built and sent to Redis every minute).
- `FANSAPI_HANDLER=broken` is refused unless the simulated upstream is switched on. The upstream client no longer follows redirects (a 302 is a plain response and so a failure). The simulator's route accepts only account and username shaped names (no dots, no slashes, at most 64 characters) and `profiles:track` checks the same shapes. `failed()` reads only its own job's attempts.
- Laravel Scout (database driver) searches `username` and `account` (the driver matches real columns, so the display name inside the `details` JSON cannot be indexed). It is used by `GET /profiles`, a read-only page that lists the stored data, searches it and shows the last 10 attempts of a profile, so the effect of a refresh can be seen. It answers 404 unless the simulated upstream is on and sets no cookie; in a real deployment it would sit behind authentication.
- `bootstrap/cache/*.php` (generated files, with the development providers in them) are no longer tracked.
- The container entrypoint runs `php artisan optimize` when `APP_ENV=production`, at start-up (not at build time) so the cached configuration comes from the deployment's own variables.

**Known, left as it is on purpose:**
- The scheduler still reads every due profile that is not marked each minute; with a large backlog that scan is the cost. The scaling answer is a stored `next_due_at` with one index, selecting only profiles that are due and not pending (proposal, `docs/scaling.md`). Dispatching in bulk (`Queue::bulk`) would not help: the unique lock is taken by `PendingDispatch` (read in `vendor/`), which bulk bypasses.
- No index on `profiles.likes`: without measurement it is a guess; `next_due_at` replaces the need.
- `RefreshProfileJob` is large (about 380 lines, and `finishAttempt` takes many parameters). With more time it would be split into an attempt-outcome object and a failure handler. Not done now: a large refactor next to the delivery date costs more than it gives.
- Not changed after checking: the `/` route is a closure, and `php artisan route:cache` works with it on this Laravel version (checked), so it was left alone. Tests use `RefreshDatabase` (speed only) and relation PHPDoc has no generics (cosmetic).
- Demo, incident and workload commands live in `app/` and therefore in the image; they are guarded as above rather than removed, because the Docker Hub compose file uses them.
