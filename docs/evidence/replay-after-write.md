# Replay of a job after its database write (task 7.3)

Recorded 2026-12-23 (UTC) through the real path: Redis queue -> Horizon worker -> real HTTP to `/fake-upstream` ->
SafeResponseHandler -> PostgreSQL. Correct handler, queue protection on.

`incident:replay` resets `madison420ivy` to the baseline (120000 likes, revision 10), sets the account to the
`new_format` scenario, dispatches one refresh, waits for its attempt row, then pushes the **identical payload**
(same job id) onto the queue again and compares the data before and after.

```
$ docker compose exec app php artisan incident:replay
Job id in both runs: f39509f9-229a-4124-ae08-ae4ba9c9b23d
+------------------+--------+----------+-----------------------------------------------------------------------------------------------------------------------------------------+---------------------+----------+--------------+
|                  | likes  | revision | details                                                                                                                                 | last_success_at     | profiles | attempt rows |
+------------------+--------+----------+-----------------------------------------------------------------------------------------------------------------------------------------+---------------------+----------+--------------+
| after the write  | 121000 | 11       | {"name":"Synthetic Creator","about":"Synthetic fixture. Not real profile data.","posts_count":413,"photos_count":381,"videos_count":32} | 2026-12-23 04:38:58 | 1        | 1            |
| after the replay | 121000 | 11       | {"name":"Synthetic Creator","about":"Synthetic fixture. Not real profile data.","posts_count":413,"photos_count":381,"videos_count":32} | 2026-12-23 04:39:01 | 1        | 2            |
+------------------+--------+----------+-----------------------------------------------------------------------------------------------------------------------------------------+---------------------+----------+--------------+
Attempt rows (job id, delivery, outcome):
  f39509f9-229a-4124-ae08-ae4ba9c9b23d | delivery 1 | applied
  f39509f9-229a-4124-ae08-ae4ba9c9b23d | delivery 1 | confirmed
Result: likes, revision and details are the same and there is one profile.
exit code: 0
```

## What this proves
- A job that runs a second time after its write changes nothing that matters: `likes`, `revision` and `details` are
  equal, there is still one profile, and the second run is recorded as `confirmed` (same revision) next to the first
  `applied`. Only `last_success_at` moves (a confirmation is a success). The protection is the conditional write of
  spec `protect-the-data` (`UPDATE ... WHERE revision < ?`, then a confirmation `WHERE revision = ?`), not the queue.
- The attempt rows keep both runs, so the repeat is visible, not silent.

## What this does not prove
- Nothing was killed. The replay is a second push of the same payload, so it shows the effect of running the job
  twice, not the moment a worker dies between the commit and the acknowledgement. That kill is shown, at the request
  stage, by `timeout-spike.md`; the commit-then-die point itself was not produced.
- A pushed payload starts its delivery counter again (`delivery 1` twice): this is a fresh push with the same job id,
  not a redelivery by the queue after `retry_after`.
- One profile, one worker at a time. Two workers running the same payload at the same moment is covered by the run
  lock and the unique-job lock (tests), not by this run.
