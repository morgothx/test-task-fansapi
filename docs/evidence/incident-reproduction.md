# Incident reproduction (broken handler)

- Generated (UTC): 2026-12-23 20:15:45
- Handler seen in the worker attempt rows: `App\Refresh\BrokenResponseHandler`
- Handler configured for the command: `App\Refresh\BrokenResponseHandler`
- Source commit: `da3a04f` + uncommitted changes (dirty)
- Timeouts: HTTP 5s < slow delay 12s < job 30s
- Path: Redis queue -> Horizon worker -> real HTTP to /fake-upstream -> handler -> PostgreSQL
- Every scenario starts from the last valid data: 120000 likes, revision 10.

| Scenario | Upstream response | Likes | Revision | Last success time | Job | Attempt outcome | Last failure |
|---|---|---|---|---|---|---|---|
| old_format | 200 | 120000 -> 120000 | 10 -> 10 | advanced | completed | marked_success | - |
| new_format | 200 | 120000 -> 0 | 10 -> 11 | advanced | completed | marked_success | - |
| rate_limited | 429 | 120000 -> 0 | 10 -> 10 | advanced | completed | marked_success | - |
| rate_limited_retry_after | 429 | 120000 -> 0 | 10 -> 10 | advanced | completed | marked_success | - |
| server_error | 500 | 120000 -> 0 | 10 -> 10 | advanced | completed | marked_success | - |
| slow | none | 120000 -> 120000 | 10 -> 10 | unchanged | failed | failed | no_response |
| older_revision (2 refreshes) | 200 then 200 | 120000 -> 121000 -> 120000 | 10 -> 11 -> 10 | advanced | completed then completed | marked_success then marked_success | - |
| account_not_found | 404 | 120000 -> 0 | 10 -> 10 | advanced | completed | marked_success | - |

A job reported `completed` is not proof that the data is right: see every row where the job completed but likes became 0.
