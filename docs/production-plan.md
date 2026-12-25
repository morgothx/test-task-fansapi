# Production plan

The README has the short version. This is the full one, with the measurements.

**What I assume.** The symptoms in the README, and no release before them: the cause is outside the code. The fix is
already shipped in the image, so the rollout is configuration (`FANSAPI_HANDLER`, `FANSAPI_QUEUE_PROTECTION`) plus one
repair command. Both settings are read when a process starts and are the same for every account, so a change needs a
restart of the workers and of the scheduler.

**What exists today and what does not.** Every query below was run against the local database. Horizon's own
wait-time panel and the Redis queue length were not exercised against real traffic. A canary slice (a second worker
group on its own queue) is a proposal: it is not built.

## What I measure, and how

| What | Why it matters | How |
|---|---|---|
| Damaged profiles | The signature of the incident: likes at 0 right after a refresh recorded as a success | `select count(*) from profiles where likes = 0 and last_success_at > now() - interval '24 hours';` A real profile can have 0 likes, so also compare with `php artisan profiles:repair --since="<start>" --dry-run`. |
| Successes that were not a success | A refresh recorded as a success when the upstream did not answer 200 | `select count(*) from refresh_attempts where outcome = 'marked_success' and http_status is distinct from 200 and started_at > now() - interval '24 hours';` Must be 0 after the fix. |
| Attempts per success | Retry amplification: how many upstream requests one refresh costs | `select round(count(*) filter (where outcome not in ('running','held'))::numeric / nullif(count(*) filter (where outcome in ('applied','confirmed')), 0), 2) from refresh_attempts where decision is distinct from 'hold' and started_at > now() - interval '24 hours';` The numerator is every finished attempt that was not a hold, including those with no answer. |
| Wait before an attempt | The symptom: jobs that wait longer and longer | `select round(percentile_cont(0.95) within group (order by extract(epoch from (started_at - ready_at)))::numeric, 2) from refresh_attempts where started_at > now() - interval '24 hours' and ready_at is not null;` and the queue with `docker compose exec horizon php artisan queue:monitor redis:default`, which prints the pending, delayed and reserved jobs and how long ago the oldest pending job arrived. (`redis-cli llen queues:default` returns 0 because the keys carry the application's prefix.) |
| 429 and held attempts per account | Whether one account is eating the capacity | `select p.account, count(*) filter (where a.http_status = 429) as rate_limited, count(*) filter (where a.decision = 'hold') as held from refresh_attempts a join profiles p on p.id = a.profile_id where a.started_at > now() - interval '24 hours' group by 1;` |
| Outcomes by reason | What the refreshes are doing now | `select outcome, http_status, failure_reason, count(*) from refresh_attempts where started_at > now() - interval '15 minutes' group by 1,2,3;` |
| Stuck attempts | A worker that died mid-attempt | `select count(*) from refresh_attempts where outcome = 'running' and started_at < now() - interval '5 minutes';` |
| Stale profiles | The cost of pausing | `select count(*) from profiles where last_success_at is null or last_success_at < now() - interval '72 hours';` |
| Failed jobs | Jobs that ended without a refresh | `select count(*) from failed_jobs where failed_at > now() - interval '15 minutes';` and `docker compose exec horizon php artisan horizon:status`. |
| Following one case | Account, profile, job and attempt through a failure and a recovery | `docker compose logs --no-log-prefix horizon | grep '"profile":"<username>"'`. Each line has `account`, `profile`, `job_id` and `attempt`. No bodies, no secrets. |

## First 15 minutes: check and mitigate

1. **0 to 3 min, confirm and size it.** Check that Horizon runs, how long the queue is and how old the waits are, and
   what the attempts of the last 15 minutes say (outcomes by reason). Run `php artisan fansapi:check-queue` to rule
   out a timeout misconfiguration.
2. **3 to 6 min, find the damage.** Count damaged profiles and successes that were not a success, per account.
3. **6 to 9 min, stop the damage first.** Pause dispatching and the workers: `docker compose stop scheduler` and
   `docker compose exec horizon php artisan horizon:pause`. A paused queue loses nothing, while a running broken
   handler keeps overwriting good data. Stale data is the lesser harm.
4. **9 to 12 min, switch the handler.** Set `FANSAPI_HANDLER=safe` and `FANSAPI_QUEUE_PROTECTION=on`, then restart the
   workers and the scheduler. Do not release dispatching yet.
5. **12 to 15 min, decide and report.** Continue to the rollout, or escalate. Send the first update.

## Rollout, as a canary

The broken handler is what damages data, so I never put traffic back on it, not even as a control. While a canary runs,
the rest of the profiles stay paused: stale is cheaper than wrong (an assumption about the business
that the account owners must agree with).

1. **Canary of the safe handler.** The safe handler has never run in production, so I let a small slice run first.
   - *Built today:* with dispatching still paused, refresh a handful of profiles by hand
     (`php artisan profiles:refresh <username>`) and read the outcome rows.
   - *Proposed, not built:* a second Horizon supervisor on its own queue with the safe handler, and a dispatcher that
     sends one low-volume account (or about 5% of profiles by id) there. That would make the canary real traffic.
   - Widen in steps: the slice for 15 minutes, then 25%, then everything for 30 minutes, only if every gate below
     passes at each step. The times are assumptions.
2. **Repair the data, one account at a time.** First save the table: `pg_dump --table=profiles` (the repair writes to
   it and cannot be undone by itself). Run `php artisan profiles:repair --since="<start of the incident>" --dry-run`
   and compare its count with the damaged count. `--since` is read in UTC unless the value carries an offset, so write
   the offset: `--since="2026-12-24 14:30:00-05:00"` is 19:30 UTC. Then repair the smallest account first with
   `--account=<account>`, check its profiles against the gates, and go on with the next account, the largest last.
   A plain re-refresh is not enough for the new format: the broken handler stored revision 11 together with 0
   likes, so the correct handler only confirms it. The command puts the revision back to the last one the correct
   handler applied and queues a fresh refresh. Inside one account there is no slice: the dry-run count and the table
   dump are the safety.
3. **Protection on.** Same idea as step 1, on the throttled account first: protection holds that account's jobs while
   it cools, so the others keep their share. Watch 30 minutes before calling it done.

**Gates.** Widen only while all of these hold, measured over the last step:
- damaged profiles: 0 new ones;
- successes that were not a success: 0;
- attempts per success: at most 2 (the correct handler without protection measured 2, with protection 1.19);
- wait before an attempt: p95 not growing, and the queue length falling;
- failed jobs and stuck attempts: no growth;
- for the protection step, held attempts of the throttled account stop growing once its limit clears.

## Roll back when

- A gate fails while widening: stop widening and pause that slice again. **Do not go back to the broken handler.**
- Damaged profiles above 0 after the safe handler is on: stop the scheduler and escalate.
- The wait keeps growing 10 minutes after protection is on: set `FANSAPI_QUEUE_PROTECTION=off` (one attempt per job)
  and investigate.
- Attempts per success above 2 for 10 minutes: look at the upstream before widening retries.
- Held attempts growing while upstream requests fall to zero for an account that should have recovered: clear that
  account's cooling and look at its limit.
- The repair made things worse: restore the `profiles` table from the dump taken before it, then ask why.
- Worker restarts or memory growth: lower the per-account limit.

## Verify recovery

Watch for 60 minutes before closing, and say what the window cannot show (a profile in the 24-hour group does not
come due twice in an hour).
- Damaged profiles are 0, and the repair dry-run lists nothing.
- The p95 wait is below one scheduler cycle (60 s) and the queue is falling.
- Attempts per success is near 1, and failed jobs and stuck attempts do not grow.
- The throttled account's refreshes succeed after its limit clears.
- Stale profiles fall back to the level from before the incident.

## Communication

Tell the on-call peer and the owner of the affected accounts within 5 minutes. The customer message says what is wrong
(profile refreshes returned stale or zero values for some profiles), what is not affected, what is being done (a safe
handler is being switched on and the affected profiles repaired and refreshed again), what to expect and when the
next update comes. Update every 30 minutes while it is open, even if nothing changed. Close with how many profiles
were affected and how many were restored. No internal details and no response bodies in any message.
