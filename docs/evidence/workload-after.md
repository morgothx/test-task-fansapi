# Workload report

- Date: 2026-12-23 05:03:02 UTC
- Commit: fd1e82e
- Handler seen in the attempts: App\Refresh\SafeResponseHandler
- Queue protection seen in the attempts: on
- accounts: acct_burst (rate limited), acct_ok (healthy)
- profiles_per_account: 8
- burst_seconds: 20
- upstream_retry_after_seconds: 4
- upstream_throttle_delay_ms: 1500
- worker_processes: 3
- account_limit: 2
- http_timeout_s: 5
- job_timeout_s: 30
- retry_after_s: 90
- start_state: every profile at 120000 likes, revision 10; expected after a correct refresh: 121000 likes, revision 11

## Figures

| Figure | acct_burst | acct_ok | Total |
|---|---|---|---|
| Jobs | 8 | 8 | 16 |
| Jobs finished | 8 | 8 | 16 |
| Unfinished jobs | 0 | 0 | 0 |
| Upstream attempts | 12 | 8 | 20 |
| Held attempts (no request made) | 21 | 0 | 21 |
| Recorded successes | 8 | 8 | 16 |
| Expected-data refreshes | 8 | 8 | 16 |
| Attempts per recorded success | 1.5 | 1 | 1.25 |
| Attempts per expected-data refresh | 1.5 | 1 | 1.25 |
| Longest wait of an attempt (s) | 2.44 | 1.9 | 2.44 |
| Average wait of an attempt (s) | 1.27 | 1.81 | 1.49 |
| Worker time used by attempts (s) | 6.39 | 0.17 | 6.56 |
| Peak concurrent attempts | 2 | 1 | 3 |
| Oldest unfinished job age (s) | - | - | - |
| Damaged profiles | 0 | 0 | 0 |
| Drain time (s) | 27.62 | 1.93 | 27.62 |
| Recovery after the burst cleared (s) | 7.52 | - | - |

## Reading the waits

All jobs are dispatched at the same moment, so every job is ready at time zero and an attempt's wait is the time until a worker is free for it. The attempts used 6.56 s of worker time in total on 3 worker processes, so the last job to start waits about that time divided by the processes, plus the time workers spend on jobs of the throttled account (each rate-limited response is delayed by the upstream for the recorded throttle delay).

## Where the recovery of acct_burst went (7.52 s from the limit clearing to its last success)

- 7.1 s: from the limit clearing until the last job was ready again (the cooling or retry delay of its earlier 429 was still running: announced Retry-After plus the random spread of that release)
- 0.39 s: waiting for a free worker and for the account's attempt slot
- 0.02 s: the attempt that succeeded

## Attempt rows against what the upstream says it sent

Status 0 means the client got no response. A difference is shown, not hidden: a request that the upstream counted but the worker never recorded (a killed worker) or the reverse appears here.

- acct_burst status 200: rows 8 | upstream 8 | ok
- acct_burst status 429: rows 4 | upstream 4 | ok
- acct_ok status 200: rows 8 | upstream 8 | ok

## Trail of one throttled profile

| Delivery | Request | Outcome | HTTP | Decision | Held because | Delay (ms) | Started |
|---|---|---|---|---|---|---|---|
| 1 | 1 | failed | 429 | release | - | 8000 | 05:02:36.787 |
| 2 | 2 | failed | 429 | release | - | 7000 | 05:02:48.772 |
| 3 | 3 | applied | 200 | complete | - | - | 05:02:59.409 |
