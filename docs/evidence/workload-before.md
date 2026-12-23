# Workload report

- Date: 2026-12-23 05:03:59 UTC
- Commit: fd1e82e
- Handler seen in the attempts: App\Refresh\BrokenResponseHandler
- Queue protection seen in the attempts: off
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
| Upstream attempts | 8 | 8 | 16 |
| Held attempts (no request made) | 0 | 0 | 0 |
| Recorded successes | 8 | 8 | 16 |
| Expected-data refreshes | 0 | 0 | 0 |
| Attempts per recorded success | 1 | 1 | 1 |
| Attempts per expected-data refresh | not computable | not computable | not computable |
| Longest wait of an attempt (s) | 4.7 | 4.91 | 4.91 |
| Average wait of an attempt (s) | 2.95 | 4.8 | 3.88 |
| Worker time used by attempts (s) | 12.28 | 0.16 | 12.45 |
| Peak concurrent attempts | 3 | 1 | 3 |
| Oldest unfinished job age (s) | - | - | - |
| Damaged profiles | 8 | 8 | 16 |
| Drain time (s) | 6.24 | 4.94 | 6.24 |
| Recovery after the burst cleared (s) | - | - | - |

## Reading the waits

All jobs are dispatched at the same moment, so every job is ready at time zero and an attempt's wait is the time until a worker is free for it. The attempts used 12.45 s of worker time in total on 3 worker processes, so the last job to start waits about that time divided by the processes, plus the time workers spend on jobs of the throttled account (each rate-limited response is delayed by the upstream for the recorded throttle delay).

## Attempt rows against what the upstream says it sent

Status 0 means the client got no response. A difference is shown, not hidden: a request that the upstream counted but the worker never recorded (a killed worker) or the reverse appears here.

- acct_burst status 429: rows 8 | upstream 8 | ok
- acct_ok status 200: rows 8 | upstream 8 | ok

## Trail of one throttled profile

| Delivery | Request | Outcome | HTTP | Decision | Held because | Delay (ms) | Started |
|---|---|---|---|---|---|---|---|
| 1 | 1 | marked_success | 429 | complete | - | - | 05:03:40.551 |
