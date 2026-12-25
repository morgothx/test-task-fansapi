# AI.md

## Tools I used

- **Claude Code** built the project: the Laravel code, the tests, the Docker and Compose files, the scripts, the evidence runs and the first drafts of the documents. It worked from specifications in the Kiro format (requirements, design, tasks) with my approval between phases, and wrote the failing test first for the data and queue rules.
- **Laravel Boost** supplied the project guidelines and skill files. Its MCP server could not connect for most of the work, so I checked Laravel behaviour by reading `vendor/` instead (`docs/evidence/ai-tool-files-review.md`).
- **Separate Claude conversations** reviewed each specification, the code against the Laravel best practices, and the whole repository against the exercise. I pasted their reviews into the build session, applied what held up and dropped what did not.

I decided the scope, the order of the five specifications, the two independent switches (handler and queue protection) that make a before and after comparison possible, PHP 8.5 instead of 8.6, and I approved every phase. I made every commit and every push myself.

## What I checked

- Library behaviour in `vendor/` instead of from memory: attempt counting, `retryUntil` against `$tries`, job timeout against the supervisor's, unique-lock lifetime, Horizon defaults.
- The vendor's documentation for error bodies, rate-limit headers, the per-workspace limit and the 24-hour profile cache.
- Live spikes in the real stack, recorded in `docs/evidence/`: the response-size cap, a killed worker and its redelivery, and a timestamped trace of a job alarm during a blocking cURL call.
- Red then green test runs saved as evidence, the queue red run repeated in a separate git worktree.
- The production image: built, inspected, pulled again from the registry and run from `docker-compose.hub.yml` with a refresh through the queue (`docs/evidence/prod-image.md`).
- `scripts/check-docs.sh` compares the figures in the documents with the evidence files, and `scripts/package.sh` scans the code and the history for secrets.

## Incorrect suggestions I caught

1. **Streaming size cap.** The design and a review comment capped the body with a streamed read. A live spike showed it downloads the whole body before the timeout applies. I replaced it with the default cURL handler and a capped sink.
2. **Job timeout versus cURL.** I assumed the job timeout cuts a blocked request. A timestamped trace showed the alarm is handled only when cURL returns, so the HTTP timeout is what limits it.
3. **`release()` spends attempts.** A retry budget based on the framework's attempt count would run out on held jobs, so my own counters from the attempt rows replaced it.
4. **A stale reproduction.** The first incident reproduction showed an unfinished attempt as finished after the queue changes. I found it while writing the README and re-recorded it.
5. **Helper bug.** Seven tests were first red for the wrong reason (the first `Http::fake` wins). I fixed it and repeated the red run.
6. **Wrong claims about `route:cache`.** The assistant, and then a reviewer, said it fails on the closure route. Running it showed it works on this Laravel version, so I left the route alone.
7. **A real defect the build session missed.** An outside review showed that a correct refresh does not repair what the broken handler wrote, because it stores revision 11 with 0 likes. That is why `profiles:repair` exists.
8. **Overstated review points.** One said Scout was required, but the exercise says a search is not. The first Scout design also indexed a field that is not a column, which the database driver cannot search. Scout is in because it is cheap and shows the data.
9. **Attribution.** The agent added an AI trailer to commit messages. My rule forbids it, so none of the commits has one.

The longer list of smaller catches is in my working notes, which are not part of the submission.

## What I have not verified

- Behaviour against the real upstream. I never saw it; the scenarios are the ones the exercise defines.
- Anything at 50 million jobs a day. The scaling section is arithmetic, the vendor's documentation and proposals, each marked as such. The local workload is small, one run per case, with a simulated upstream.
- A real worker crash. The replay re-runs a payload after its write; it kills no process.
- The arm64 image. The amd64 image was built, published and run; an arm64 build under emulation was stopped after 31 minutes.
- The limit of three unexpected exceptions at volume. It is tested in unit tests and was seen once live, and the framework's own counting is read in `vendor/` but not tested here.
- The canary in the production plan. It is a proposal, not built.
- PostgreSQL and Redis images are pinned by tag, not by digest.
