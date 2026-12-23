# Timeout spike: a worker killed by the job timeout (task 7.2)

Recorded 2026-12-23 (UTC) in the real stack: Redis queue, a separate `queue:work` process in the Horizon container,
real HTTP to `/fake-upstream`, PostgreSQL. Not a unit test.

## What it shows
A job whose attempt outlives the **job timeout** is killed with its worker. The queue hands it to a worker again only
after `retry_after`; the attempt row left `running` is then closed as a lost attempt (`attempt_lost`, a temporary
failure, never a success), counted against the temporary budget, and the job ends when that budget is spent. The data
is never touched by a killed attempt.

## How (nothing stored in the repository, `.env` or the containers' environment)
The job's own timeout is **not** a worker option (the job's declared timeout beats the worker's) and `retry_after` is
read from the connection settings, not an option either. Both come from environment values, so they were given
to the two processes that read them, on a queue (`spike`) that Horizon does not serve:

```
# dispatching process: the job stores its timeout when it is dispatched
docker compose exec -e FANSAPI_JOB_TIMEOUT=3 app php <dispatch one refresh onto queue 'spike'>
# the spike worker, restarted in a loop (a killed worker does not come back by itself; Horizon normally restarts it)
docker compose exec -e FANSAPI_JOB_TIMEOUT=3 -e FANSAPI_QUEUE_SLOT_SECONDS=5 -e REDIS_QUEUE_RETRY_AFTER=7 horizon \
  bash -c 'for i in $(seq 1 40); do php artisan queue:work redis --queue=spike --stop-when-empty --sleep=1; sleep 1; done'
```
The profile `workload_spike_01` (account `acct_spike`, 120000 likes, revision 10) is on the `slow` scenario: the
simulated upstream answers after 12 s.

Effective values printed from inside each process before starting (the configuration is not cached in the container):

| | job timeout | HTTP timeout | run lock + account slot | retry_after |
|---|---|---|---|---|
| normal process | 30 | 5 | 60 | 90 |
| spike dispatcher | **3** | 5 | 60 | 90 |
| spike worker | **3** | 5 | **5** | **7** |

**Order.** Normal values: job 30 < lock and slot 60 < retry_after 90. Spike: job 3 < lock and slot 5 < retry_after 7:
the same order at a small scale. The only pair broken on purpose is HTTP timeout (5) against job timeout (3), so that
the job timeout, and not the HTTP timeout, is what ends the attempt. Without the lowered slot value the lock of the
dead attempt (60 s) would have held every redelivery in a `profile_busy` hold until it expired, a delay that has
nothing to do with what is being tested.

## Result

```
## Rows of the spike job
delivery 1 | req 1 | failed   | attempt_lost   | retry     | started 04:35:01.443 | finished 04:35:10.103
delivery 2 | req 2 | failed   | attempt_lost   | retry     | started 04:35:10.113 | finished 04:35:18.837
delivery 3 | req 3 | failed   | attempt_lost   | retry     | started 04:35:18.861 | finished 04:35:25.302
delivery 4 | req 4 | failed   | attempt_lost   | give_up   | started 04:35:25.321 | finished 04:35:34.023
profile after: likes 120000 revision 10 last_failure_reason attempt_lost

Worker output (RUNNING = a job was taken; STOPPED Job timed out = the worker was killed by the job timeout):
  2026-12-23 04:35:01 App\Jobs\RefreshProfileJob ..................... RUNNING
  2026-12-23 04:35:06 Worker STOPPED Job timed out
  2026-12-23 04:35:10 App\Jobs\RefreshProfileJob ..................... RUNNING
  2026-12-23 04:35:15 Worker STOPPED Job timed out
  2026-12-23 04:35:18 App\Jobs\RefreshProfileJob ..................... RUNNING
  2026-12-23 04:35:23 Worker STOPPED Job timed out
  2026-12-23 04:35:25 App\Jobs\RefreshProfileJob ..................... RUNNING
  2026-12-23 04:35:30 Worker STOPPED Job timed out
  2026-12-23 04:35:33 App\Jobs\RefreshProfileJob ..................... RUNNING
  2026-12-23 04:35:34 App\Jobs\RefreshProfileJob ............... 104.75ms FAIL
```

Reading it:
- **Killed, not failed.** Four deliveries each started a request (`req 1..4`) and the worker died on "Job timed out";
  each row stayed `running` until the next delivery closed it as `attempt_lost`. No `held` rows: the lock and the slot
  (5 s) had expired before the redelivery (7 s), as the order requires.
- **Redelivered after `retry_after`, not at once and not after 60-90 s.** The gaps between starts are 8.7, 8.7, 6.4
  and 7.7 s: `retry_after` (7 s) plus the restart and polling of the loop.
- **The budget ends it.** The fifth delivery found the fourth attempt still `running`, closed it as lost, saw four
  temporary failures (the budget) and ended the job as failed **without a request** (`FAIL` in the worker output; the
  last row says `give_up`; no `req 5`).
- **Data intact.** The profile stayed at 120000 / revision 10; `last_failure_reason` is `attempt_lost`.
- **The job timeout (3 s) took effect at about 5 s, not at 3 s.** Each worker was stopped about 5 s after it took the job,
  which is the HTTP timeout. Confirmed by the trace below: PHP runs the alarm handler only after the blocking cURL call
  returns. It is the reason for the rule HTTP timeout < job timeout: the job timeout does not cut a request that is
  blocked inside cURL; the HTTP timeout is what limits it. With the normal values the 12 s upstream is cut at 5 s by
  the HTTP timeout (`no_response`, a temporary failure retried with backoff) and the job timeout (30 s) is never reached.

## Trace of the alarm (timestamps)
The worker arms `pcntl_alarm(job timeout)` with async signals (Worker::registerTimeoutHandler, checked in `vendor/`:
the alarm is exactly the job timeout, no extra seconds). A throwaway script in the Horizon container reproduced it:
alarm 3 s, then a `curl_exec` against the 12 s slow scenario with a 5 s cURL timeout, and, as a control, a userland loop.

```
== cURL blocked in a 12 s upstream answer, HTTP timeout 5 s, alarm 3 s
  0.00 s  start: alarm in 3 s; mode = curl
  0.00 s  curl_exec begins (its own timeout: 5 s)
  5.00 s  SIGALRM handler runs (the worker would kill itself here)
  5.00 s  curl_exec returned: Operation timed out after 5002 milliseconds with 0 bytes received

== control: userland loop (usleep), alarm 3 s
  0.00 s  start: alarm in 3 s; mode = loop
  3.00 s  SIGALRM handler runs (the worker would kill itself here)
```
So the signal arrives at 3 s but PHP handles it at 5 s, when cURL gives control back; in PHP code the handler runs on
time (3 s). Consequence: a job blocked in cURL is limited by the HTTP timeout, and the job timeout is a backstop only for
work that blocks outside native calls (PHP code, or a native call without its own timeout, where it would not fire at
all until the call returns).

## What each neighbouring pair would cause if reversed
- **HTTP timeout >= job timeout:** the worker is killed while the request is still running; the outcome is unknown
  (`attempt_lost`) instead of a clean `no_response`, and the delay to the next try is `retry_after` instead of a short backoff.
- **Job timeout >= supervisor timeout:** Horizon kills the worker first and the job never gets to record anything.
- **Supervisor timeout >= retry_after:** the queue can deliver the job to another worker while the first still runs.
- **Lock and slot <= job timeout:** a live attempt loses its lock and a second worker can start the same profile.
- **Lock and slot >= retry_after:** the dead attempt's lock outlives the redelivery, which is then held (`profile_busy`)
  until the lock expires (this is what the spike would have shown without the lowered slot value).

## How two workers are kept off the same attempt
The queue gives a reserved job to nobody until `retry_after` has passed; the run lock (60 s, between the job timeout
and `retry_after`) makes a second delivery of a live attempt wait (`profile_busy`) and expires on its own for a dead
one; the profile's unique-job lock keeps a second job for the same profile from being queued at all.

## Back to normal
After the spike: the loop ended by itself (no process of mine left running), the spike profile and its rows and the
`spike` queue keys were removed, no spike variable exists in the container environment, `.env` and the settings files
were never edited for it. With the normal values:

```
$ docker compose exec app php artisan test tests/Feature/QueueTimingsTest.php
  Tests:    12 passed (31 assertions)
  Duration: 0.51s

$ docker compose exec horizon php artisan fansapi:check-queue
+-----------------------------------------+-------+
| Setting                                 | Value |
+-----------------------------------------+-------+
| HTTP timeout (s)                        | 5     |
| job timeout (s)                         | 30    |
| supervisor timeout (s)                  | 60    |
| run lock / account slot (s)             | 60    |
| retry_after (s)                         | 90    |
| per-account limit                       | 2     |
| worker processes (smallest environment) | 3     |
| longest pending time (s)                | 660   |
| unique-job lock (s)                     | 720   |
| pcntl loaded                            | yes   |
+-----------------------------------------+-------+
Timeout order holds: HTTP < job < supervisor < retry_after; job < lock and slot < retry_after; account limit < processes.
exit 0
```

## What this does not prove
- Reduced values: a 3 s timeout and a 7 s redelivery, not the production 30 s and 90 s. The order is the same; the
  durations are not.
- One worker killed at a time, one profile. Behaviour under many simultaneous kills (churn) was not measured.
- It shows a kill during the request. A kill between the database commit and the acknowledgement is not produced
  here; `incident:replay` shows the effect of running the job twice after its write, not the kill.
