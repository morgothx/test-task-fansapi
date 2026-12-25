# Incident reproduction (correct handler)

- Generated (UTC): 2026-12-23 20:16:36
- Handler seen in the worker attempt rows: `App\Refresh\SafeResponseHandler`
- Handler configured for the command: `App\Refresh\SafeResponseHandler`
- Source commit: `da3a04f` + uncommitted changes (dirty)
- Timeouts: HTTP 5s < slow delay 12s < job 30s
- Path: Redis queue -> Horizon worker -> real HTTP to /fake-upstream -> handler -> PostgreSQL
- Every scenario starts from the last valid data: 120000 likes, revision 10.

| Scenario | Upstream response | Likes | Revision | Last success time | Job | Attempt outcome | Last failure |
|---|---|---|---|---|---|---|---|
| old_format | 200 | 120000 -> 120000 | 10 -> 10 | advanced | completed | confirmed | - |
| new_format | 200 | 120000 -> 121000 | 10 -> 11 | advanced | completed | applied | - |
| rate_limited | 429 | 120000 -> 120000 | 10 -> 10 | unchanged | failed | failed | http_429 |
| rate_limited_retry_after | 429 | 120000 -> 120000 | 10 -> 10 | unchanged | failed | failed | http_429 |
| server_error | 500 | 120000 -> 120000 | 10 -> 10 | unchanged | failed | failed | http_500 |
| slow | none | 120000 -> 120000 | 10 -> 10 | unchanged | failed | failed | no_response |
| older_revision (2 refreshes) | 200 then 200 | 120000 -> 121000 -> 121000 | 10 -> 11 -> 11 | advanced | completed then completed | applied then discarded_older | - |
| account_not_found | 404 | 120000 -> 120000 | 10 -> 10 | unchanged | failed | failed | account_not_found |

A job reported `completed` is not proof that the data is right: see every row where the job completed but likes became 0.
