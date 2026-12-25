# Production plan

The README has the short version. This is the full one, with the measurements.

**What I assume.** The symptoms in the README, and no release before them: the cause is outside the code. The fix is
already shipped in the image, so the rollout is configuration (`FANSAPI_HANDLER`, `FANSAPI_QUEUE_PROTECTION`) plus one
repair command. Both settings are read when a process starts and are the same for every account, so a change needs a
restart of the workers and of the scheduler.

**What exists today and what does not.** Every query below was run against the local database, and `queue:monitor`
against the local queue. Horizon's own wait-time panel was not exercised against real traffic. Nothing in the rollout
below is a feature I did not build: it uses the two settings, `profiles:repair` and Horizon's own configuration.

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
4. **9 to 12 min, put the fix in place.** Set `FANSAPI_HANDLER=safe` and `FANSAPI_QUEUE_PROTECTION=on`, then restart the
   workers and the scheduler. Do not release dispatching yet. In real life this is a code deployment; the two
   switches exist in this exercise so that the incident and the fix can be shown on the same code.
5. **12 to 15 min, decide and report.** Continue to the rollout, or escalate. Send the first update.

## Rollout

**Why there is no canary of the handler.** I considered one and dropped it. When the previous version is the bug,
there is no control version to go back to. The correct handler fails safe: in the worst case it leaves old data, it
never writes damaged data. Exposing it in stages would remove little risk and would cost freshness for every profile
kept waiting. The real risks are elsewhere: the repair, which writes, and resuming a backed-up queue against the
workspace's shared request limit. The rollout is staged there.

1. **Pause.** Already done in the first 15 minutes: scheduler stopped, workers paused. Nothing is lost while paused.
2. **Fix on every worker.** In real life, a code deployment to all of them. In this exercise, the two switches
   (`FANSAPI_HANDLER=safe`, `FANSAPI_QUEUE_PROTECTION=on`) and a restart of the workers and the scheduler. Both are
   tools of the exercise, so I say it here instead of presenting them as a production feature.
3. **Smoke test.** With dispatching still paused, refresh a few profiles by hand and read their rows in
   `refresh_attempts`: `php artisan profiles:refresh <username>`. Pick profiles the upstream answers in each format
   (in the exercise: `--scenario=old_format` and `--scenario=new_format`). Expect `applied` or `confirmed`, the likes
   you expect, and never `marked_success`.
4. **Resume at a reduced rate, then raise it.** A backed-up queue released all at once sends a burst to the workspace's
   shared limit and turns the backlog into 429s. Start the workers with few processes and go up in steps of 3, then 5,
   then 10 (the default), at least 15 minutes per step (an assumption). The first step cannot be 2: with a per-account
   limit of 2, one account would take every worker. Each step keeps the per-account limit below the worker count, so
   the isolation holds during the ramp (`fansapi:check-queue` checks it and fails otherwise). The number is
   `HORIZON_MAX_PROCESSES`, read by the production supervisor in `config/horizon.php` (10 when it is not set). After
   changing it, restart Horizon so it reads the new value: `php artisan horizon:terminate` and let the process manager
   start it again with the new environment. With the Compose file, `HORIZON_MAX_PROCESSES=5 docker compose -f
   docker-compose.hub.yml up -d` recreates the containers with it. Horizon already adds at most one process every
   3 seconds (`balanceMaxShift`, `balanceCooldown`). The per-account cap `FANSAPI_QUEUE_ACCOUNT_LIMIT` (2) is a second
   lever. Start the scheduler again only when the backlog has drained below one scheduler cycle. Go up a step only
   while every gate below holds.
5. **Repair the data, one account at a time.** First save the table: `pg_dump --table=profiles` (the repair writes to
   it and cannot be undone by itself). Run `php artisan profiles:repair --since="<start of the incident>" --dry-run`
   and compare its count with the damaged count. `--since` is read in UTC unless the value carries an offset, so write
   the offset: `--since="2026-12-24 14:30:00-05:00"` is 19:30 UTC. Then repair the smallest account first with
   `--account=<account>`, check its profiles against the gates, and go on with the next account, the largest last.
   A plain re-refresh is not enough for the new format: the broken handler stored revision 11 together with 0
   likes, so the correct handler only confirms it. The command puts the revision back to the last one the correct
   handler applied and queues a fresh refresh. Inside one account there is no slice: the dry-run count and the table
   dump are the safety.

**Gates.** Go up a step only while all of these hold, measured over the last step:
- damaged profiles: 0 new ones;
- successes that were not a success: 0;
- attempts per success: at most 2 (the correct handler without protection measured 2, with protection 1.19);
- wait before an attempt: p95 not growing, and the queue falling;
- 429 share not rising, and `x-rate-limit-remaining-minute` (logged on every attempt) not close to 0;
- failed jobs and stuck attempts: no growth;
- held attempts of a throttled account stop growing once its limit clears.

## Roll back

When the previous version is the bug, rollback means stop, not revert. I never put the broken handler back, not even
to compare.

- **A gate fails:** pause again (stop the scheduler, `horizon:pause`) and stay on the last step that held. Look before
  going up again.
- **Damaged profiles above 0 after the fix is in place:** stop the scheduler and escalate.
- **The wait keeps growing 10 minutes after protection is on:** set `FANSAPI_QUEUE_PROTECTION=off` (one attempt per
  job) and investigate.
- **Attempts per success above 2 for 10 minutes:** look at the upstream before widening retries.
- **Held attempts growing while upstream requests fall to zero for an account that should have recovered:** clear that
  account's cooling and look at its limit.
- **The repair made things worse:** pause, then restore the `profiles` table from the dump taken before it, and ask
  why before repairing again.
- **Worker restarts or memory growth:** lower `HORIZON_MAX_PROCESSES` (never to the per-account limit or below it) or the per-account limit.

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
