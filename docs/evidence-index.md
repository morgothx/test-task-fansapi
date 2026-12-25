# Evidence index
All under `docs/evidence/`. How AI was used and what was checked is `AI.md` in the project root, not here.
- Incident: `incident-reproduction.md` (broken), `incident-reproduction-safe.md` (correct).
- Data protection, red then green: `protect-red-broken-handler.txt`, `protect-green-safe-handler.txt`, `profile-unique-red.txt`, `refresh-job-red.txt`, `fake-upstream-red.txt`, `health-red.txt`, `unique-job-redis.txt`, `size-cap-spike.md`.
- Queue: `queue-red-job-behaviour.txt`, `queue-green-job-behaviour.txt`, `queue-check.txt`, `timeout-spike.md`, `replay-after-write.md`.
- Workload: `workload-before.md/.json`, `workload-mixed.md/.json`, `workload-after.md/.json`, `workload-comparison.md`, `workload-reading.md`.
- Delivery: `scaling-numbers.txt`, `fake-switch-red.txt`, `ai-tool-files-review.md`, `clean-checkout.txt`, `tests-latest.txt`.
- Added after the code review and a later review pass, each a failing-first run: `review-hardening-red.txt`, `profiles-repair-red.txt`, `repair-account-red.txt`, `horizon-processes-red.txt`, `pending-work-red.txt`, `broken-guard-red.txt`, `input-hardening-red.txt`, `failed-by-job-red.txt`, `profiles-page-red.txt`, `app-key-file-red.txt`, `demo-command-red.txt`.
- The published image, its digest and every check made on it: `prod-image.md`.
