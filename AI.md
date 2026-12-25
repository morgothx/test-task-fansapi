# AI.md

Author: Camilo Castro. This file says which AI tools were used, what was checked independently, which suggestions were wrong, and what is **not** verified. Statements marked *(engineer to confirm)* describe the engineer's own role and are drafted from the working log; they must be confirmed before this is submitted.

## Tools and what they did
- **Claude Code** (an AI coding agent in the terminal) built the project: the Laravel code, the tests, the Docker and Compose files, the scripts, the evidence runs and the first draft of the documents. It worked from specifications written in the Kiro format (requirements, design, tasks) with an approval gate between phases, and followed a rule of writing the failing test first for the data and queue rules.
- **Laravel Boost** (tooling for Laravel projects) supplied the project guidelines (`CLAUDE.md`, `boost.json`, the skill files under `.claude/skills`, an MCP configuration in `.mcp.json`). During most of the work its MCP server could not connect, so Laravel documentation was checked by reading `vendor/` and the vendor's published text instead. See `docs/evidence/ai-tool-files-review.md`.
- **A second Claude conversation, separate from the one that built the code,** reviewed each specification (requirements, design, tasks) and several results before approval. The engineer pasted its review into the build session; the build session applied the corrections it accepted and argued with the ones it did not. *(engineer to confirm: how the review conversation was used)*

## What the engineer did *(engineer to confirm)*
Decided the scope, the order of the five specifications, the two independent switches (handler and queue protection) that make a before/mixed/after comparison possible, the dropping of PHP 8.6 for 8.5, keeping the exercise's handle in the fixtures, and approved every phase. Ran the commits and pushes personally (the agent never committed or pushed without being asked). Forwarded the review conversation's comments and decided which to accept.

## What was checked independently
- Library behaviour was read in `vendor/` rather than assumed: queue attempt counting, `retryUntil` against `$tries`, job timeout against the supervisor's, unique-lock lifetime, Redis funnel, Horizon defaults.
- The vendor's documentation (docs.onlyfansapi.com text index) for error bodies, rate-limit headers, the per-team limit and the 24-hour profile cache.
- FrankenPHP's documentation on running without root and on unprivileged ports.
- Live spikes in the real stack (Redis, Horizon, HTTP, PostgreSQL), recorded in `docs/evidence/`: the response-size cap mechanism, a killed worker and redelivery, and a timestamped trace of when the job alarm fires during a blocking cURL call.
- Red then green test runs saved as evidence; the queue-behaviour red run was repeated in a separate git worktree at the commit that holds only the tests.
- The production image: built, inspected (user, extensions, what is absent), run with `fansapi:check-queue`, and started through `docker-compose.hub.yml` with a refresh through its queue (`docs/evidence/prod-image.md`).
- Scripts compare README figures with the evidence files (`scripts/check-docs.sh`) and scan the repository and the history for secrets.

## Incorrect or rejected suggestions that were caught
(The full list is in the engineer's working log; the ones below are the ones that mattered.)
1. **PHP 8.6 image:** the agent's first Dockerfile failed (`pecl: not found`) and a hand-built extension was proposed; the engineer chose PHP 8.5.14, which installs the extension normally.
2. **Commit messages:** the agent added an AI attribution trailer; the engineer's rule forbids it, and the agent now never adds one.
3. **Streaming size cap:** the design (and a review comment) used a streamed read to cap the body. A live spike showed the stream handler downloads the whole body before the timeout applies. Replaced by the default cURL handler with a capped sink, whose total timeout held in a drip test.
4. **Likes as numeric text:** the agent first rejected `"121000"`; the exercise says to reject non-numeric values, and numeric text is numeric, so it is accepted.
5. **Unique-lock lifetime and the retry window:** the first window arithmetic left out the random spread added to `Retry-After`; corrected to 660 s with a 720 s lock, derived from the budgets and tested.
6. **`release()` spends attempts:** releasing a job counts as an attempt, so a retry budget based on the framework's attempt count would run out on held jobs; own counters from attempt rows replaced it.
7. **Order of timeouts found by the spike:** the per-profile lock and the account slot had to be shorter than `retry_after` but longer than the job, or a redelivered job waits on the dead attempt's lock; the spike needed its own values for the slot.
8. **Job timeout versus cURL:** assumed to cut a blocked request; a timestamped trace showed the alarm is handled only when cURL returns, so the HTTP timeout is what limits it.
9. **Test helper bug:** seven tests were first recorded red for the wrong reason (the first `Http::fake` wins). Fixed, and the red run repeated in a worktree.
10. **Stale reproduction:** the incident reproduction written for the first specification was not re-run after the queue changes and showed an unfinished attempt as finished; found while writing the README, fixed, re-recorded.
11. **Key command:** a review comment proposed generating the key through the compose file, which refuses to start without one; replaced with two commands that were run.
12. **Unique-key count:** a review comment gave 417,000 as the number of live uniqueness keys; that is the ceiling, the normal figure is the jobs in flight. Both are in the README.
13. **Boost installer:** it configured tools the engineer does not use and added files; they were removed.
14. **Code review against Laravel best practices:** the assistant listed ten findings; the engineer forwarded a second conversation's verdict and the findings were fixed, documented or dropped (README, "Known improvements"). Two claims were wrong and were caught by running the command: the assistant's finding that `php artisan route:cache` fails on the closure route (it succeeds on this Laravel version), which the second conversation repeated; and the assistant's first mass-assignment list left out `profile_id`, which tests set directly (the suite showed it).
15. **External review (a separate conversation, asked for by the engineer):** it read the repository and the exercise text and found a real defect the assistant had missed: after the broken handler stores the new revision with 0 likes, a correct refresh only confirms it, so the production plan's "re-refresh the damaged profiles" did not repair anything (`profiles:repair` was added, test first). It also found the half-met "do not schedule pending work again" requirement, an open redirect risk, a path-shape problem in the simulator route and a `failed()` that could read another job's rows; all fixed with tests. Overstated or wrong in that review, caught by the assistant: Scout is named in the exercise but search is explicitly not required, and the first design indexed a field that is not a column (the database driver would fail); the workloads did not need to be re-run for the scheduling change (they do not use the scheduler path). The assistant also did not apply the review's instruction to protect `profiles:repair` like the demo commands: it is the production recovery tool, so a simulator-only switch would make it unusable when needed.

## Not verified
- GitHub Actions has not been seen to pass by the assistant that prepared these documents; tests were run locally in the same containers.
- The multi-architecture image: the amd64 image was built and run; an arm64 build was attempted under emulation (see `docs/evidence/prod-image.md`); the registry digest exists only after the engineer's push.
- Nothing was measured at 50 million jobs a day. The scaling section is arithmetic, vendor documentation and proposals, each marked as such. The local workload is small, one run per case, and its upstream is simulated.
- Behaviour against the real upstream was never observed; the scenarios are the ones the exercise defines.
- The replay after the database write does not kill a process.
- The new limit of three unexpected exceptions is tested at the unit level and was observed once live (an unknown handler name: failure after 28 s); it was not run at volume, and the worker's own counting of exceptions is the framework's, read in `vendor/` but not tested here.
- Pinned images (PostgreSQL, Redis) are pinned by tag, not by digest.
- The time figures in the README for the first four specifications are estimates from timestamps until the engineer confirms them.
