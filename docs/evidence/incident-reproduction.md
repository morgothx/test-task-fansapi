# Incident reproduction (broken handler)

- Generated (UTC): 2026-12-23 02:10:17
- Handler seen in the worker attempt rows: `App\Refresh\BrokenResponseHandler`
- Handler configured for the command: `App\Refresh\BrokenResponseHandler`
- Source commit: `1b7cb59` + uncommitted changes (dirty)
- Timeouts: HTTP 5s < slow delay 12s < job 30s
- Path: Redis queue -> Horizon worker -> real HTTP to /fake-upstream -> handler -> PostgreSQL
- Every scenario starts from the last valid data: 120000 likes, revision 10.

| Scenario | Upstream response | Likes | Revision | Last success time | Job |
|---|---|---|---|---|---|
| old_format | 200 | 120000 -> 120000 | 10 -> 10 | advanced | completed |
| new_format | 200 | 120000 -> 0 | 10 -> 11 | advanced | completed |
| rate_limited | 429 | 120000 -> 0 | 10 -> 10 | advanced | completed |
| server_error | 500 | 120000 -> 0 | 10 -> 10 | advanced | completed |
| slow | none | 120000 -> 120000 | 10 -> 10 | unchanged | failed |
| older_revision (2 refreshes) | 200 then 200 | 120000 -> 121000 -> 120000 | 10 -> 11 -> 10 | advanced | completed then completed |
| account_not_found | 404 | 120000 -> 0 | 10 -> 10 | advanced | completed |

A job reported `completed` is not proof that the data is right: see every row where the job completed but likes became 0.
