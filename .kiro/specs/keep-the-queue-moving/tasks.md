# Implementation Plan

Sequential (no parallel markers). Test-first: write the test, run it, see it fail, save the red output where the spec asks for it, then implement. Run `vendor/bin/pint --dirty --format agent` in the container after PHP edits. Never run `git commit` or `git push` unless the user asks in that message; propose Conventional Commit messages without attribution trailers. Horizon workers and the scheduler keep the PHP code and the settings they started with: after ANY change to PHP code or to a setting, run `horizon:terminate` and restart the scheduler container before a test through the real path (spike, replay, workload), otherwise the old code is being tested.

- [ ] 1. Foundation: settings, records and simulated upstream
- [x] 1.1 Queue settings, derived budgets, protection mode and random source
  - Add the queue settings, each readable from an environment value (protection mode, temporary-failure budget, backoff base and cap, rate-limit budget and delay range, announced-delay cap, cooling spread, per-account limit, hold delays, slot lifetime, pending margin) with the defaults of the design and in the example environment file
  - Add the protection mode reader (default on, unknown value refuses and names the setting), the replaceable random source with its system implementation, and the budget calculator that derives the longest pending time and the unique-lock lifetime from the settings
  - Write the tests first: the default mode, an unknown mode, the derived values for the default settings (660 s and 720 s), and the derived values after changing a budget
  - Replace the fixed 600 s setting of spec `protect-the-data` by the derived value, update its test, its design text (two places) and its Spanish defense notes (two places), and list under the evidence of that spec that the lifetime was changed here
  - Done when those tests pass, the unique-lock lifetime of the refresh job is read from the derived value instead of the fixed 600 s, and a search for `600` in the settings, tests, specs and notes finds no statement that still says the lifetime is 600 s
  - _Requirements: 3.4, 4.4, 6.1, 6.3, 6.4_
- [x] 1.2 Attempt records for class, decision, timing and both attempt numbers
  - Extend the attempt table with the failure class, decision, delay, held reason, protection mode, the workload run identifier, the delivery number and the real request number, and the ready, start, finish and next-ready times with microseconds; add the new outcomes (running, held) and the new failure reasons (attempt lost, pending time exceeded, rate-limit budget exhausted)
  - Done when the migration runs on the development and test databases, the earlier tests still pass and an attempt row can be stored with every new field
  - _Requirements: 1.5, 1.6, 1.7, 1.8, 6.5, 10.11_
- [x] 1.3 Simulated upstream additions for the workload
  - Add a rate-limited scenario that sends `Retry-After` beside the one that does not, make the workload's profile names resolve to the baseline fixtures, add the optional delay on rate-limited responses, and make the per-account request counter readable and clearable
  - Write the scenario tests first (header present or absent, fixture alias, delay applied only when configured, counter reset) with no real sleeping in tests
  - Done when the tests pass and a request for a workload profile answers with the same body as the baseline profile
  - _Requirements: 10.7, 10.8, 10.9_

- [ ] 2. Failing-first queue behaviour tests
- [x] 2.1 Job-level behaviour tests against the current job
  - Write tests that drive the real job with fake queue interactions and a fixed random source: a 429 with `Retry-After` is released for at least that long and not more than cap plus spread; a 429 without it is released within the random range; five or six 429s do not touch the temporary budget; a 5xx and a missing response are retried with a bounded jittered delay and end failed on the fourth; a permanent failure and a malformed body are never retried; an account that is cooling gets no upstream request and its job is released; a second job of the same profile while one runs is held; an account at its limit holds the next job; jobs of a held account do not delay a healthy account; an attempt row left running is counted as a lost attempt; the unique lock is at least as long as the longest pending time; protection off keeps one attempt and no holds while the data rules stay
  - Run them against the job as it is now (single attempt, no holds), confirm each behaviour test fails on an assertion for the right reason, and save the output
  - Some tests protect what already exists and cannot fail first (the unique-lock lifetime once 1.1 is in, protection off, the timeout order, replay after the write, which spec `protect-the-data` already covers); mark them in the saved evidence as guards, each with the reason it passes from the start
  - Done when the red output is saved in the evidence folder, shows assertion failures (not missing-class errors) for every behaviour test, and lists the guards with their reasons
  - _Requirements: 2.1, 2.3, 2.4, 3.1, 3.2, 3.3, 3.5, 3.6, 4.1, 4.2, 5.1, 5.2, 5.3, 5.4, 6.2, 12.1, 12.2, 12.3_

- [ ] 3. Classification and retry decisions
- [x] 3.1 Failure classifier and `Retry-After` reader
  - Write tests first: 429 is rate limited; 5xx, 408, no response and a lost attempt are temporary; other 4xx, account not found, invalid bodies and too-large responses are permanent; `Retry-After` as seconds, as an HTTP date in the future, negative, empty, in the past, garbage and huge
  - Implement both so that an unusable header returns nothing and a usable one returns whole seconds
  - Done when every case in the table passes
  - _Requirements: 1.1, 1.2, 1.3, 1.4, 3.1, 3.2_
- [x] 3.2 Retry policy and bounded backoff
  - Write tests first for every row of the decision table: permanent gives up; rate limited releases with the announced time plus spread (never below it) or the random range, spends only its own budget and gives up with its own reason when spent; temporary retries with a jittered exponential delay, gives up on the fourth; protection off always gives up
  - Check the bounds with the random source fixed at its minimum, middle and maximum, and check the delay cap with a configuration in which the third delay would pass it
  - Done when the policy tests pass with no sleeping and the cap test shows the delay held at the cap
  - _Requirements: 2.1, 2.2, 2.3, 2.4, 3.1, 3.2, 3.3, 3.5, 3.6_

- [ ] 4. Attempt bookkeeping
- [x] 4.1 Attempt recorder and budgets counted from rows
  - Write tests first: beginning an attempt stores its ready and start times; finishing stores class, decision and delay; a held attempt is stored with its reason and is not counted as an upstream attempt; the temporary and rate-limit counts come from finished rows of the job; an attempt left running when the next delivery arrives is closed as a lost attempt (temporary, unknown outcome) and counted; a spent budget after that ends the job
  - Implement the recorder so that it is the only writer of attempt rows
  - Done when the tests pass and the counts of a job can be read from its rows alone
  - _Requirements: 1.5, 1.6, 1.7, 1.8, 7.3_

- [ ] 5. Account protection
- [x] 5.1 Account cooling state
  - Write tests first: starting cooling for an account does not affect another; cooling is extended and never shortened; the entry outlives the cooling so that the first caller after it can log the end once; the start and end are logged with account and length and nothing else
  - Done when the tests pass with the cache store replaced by a controllable clock
  - _Requirements: 5.1, 5.2, 5.6, 9.2_
- [x] 5.2 Hold middleware for cooling, profile run and account limit
  - Write tests first: a cooling account releases the job for the remaining time plus a random spread and makes no upstream request; a second job of a running profile is held and does not spend any budget; the run lock outlives the job timeout and is released by its owner only; at the per-account limit the next job is held, a free slot lets it run, a full funnel never reaches the exception path; held attempts are recorded with their reason; a healthy account's job runs while another account is cooling or full; the per-account limit is lower than the worker capacity
  - Implement the three middleware so that each hold is one released job with one recorded row
  - Done when the isolation tests pass and the worst-case extra requests at the moment cooling starts equal the per-account limit minus one
  - _Requirements: 4.2, 4.6, 5.1, 5.2, 5.3, 5.4, 5.5, 5.6, 5.7, 5.8_

- [ ] 6. Refresh job integration
- [x] 6.1 Mode in the job, retries, holds and final failure
  - Store the protection mode in the job when it is dispatched and make the worker follow it: with protection on the job has no attempt limit, a maximum pending time, redelivery after a timeout, the three hold middleware and the retry policy; with it off it behaves as before this spec apart from the new timing columns
  - Make the job carry the workload run identifier when it has one (empty for the scheduler) and store it on every attempt row
  - Make a retry or a rate-limit release put the job back with the chosen delay, start account cooling on a rate limit, write the failure fields of the earlier spec on every failed attempt, and end the job as failed with an explicit failure call followed by the exception; make the failed hook record the pending-time and lost-attempt reasons only when the job's last attempt did not already give up
  - Log every retry, release, hold and give-up with account, profile, job id, both attempt numbers, class, reason, decision and delay, and never any body text; write tests that capture the logs
  - Done when the whole job-level test file of 2.1 passes unchanged, the earlier suites still pass, a job dispatched off and run by an on worker keeps behaving as off, a job dispatched on and run by an off worker keeps behaving as on, and the failure fields are not overwritten by the failed hook
  - _Requirements: 2.5, 2.6, 3.7, 4.1, 4.3, 4.5, 4.6, 6.2, 6.5, 6.7, 9.1, 9.3, 10.11_

- [ ] 7. Timeouts and replay
- [x] 7.1 Timing order check and queue check command
  - Write the order test first: HTTP timeout below the job's own timeout, below the supervisor timeout, below the queue redelivery time, all strictly; the run lock and slot lifetime between the job timeout and the redelivery time; the per-account limit below the number of worker processes; the error names the values that break the order
  - Implement the check as one component used by the test and by a command that prints the values, the capacity, the derived pending time and whether the process-control extension is loaded, and exits with an error on a violation; run the command inside the worker container and save its output
  - Done when the test passes, breaks with a clear message when a value is changed, and the saved output shows the concrete values and the extension present
  - _Requirements: 4.7, 5.3, 7.1, 7.2, 7.5, 7.6_
- [x] 7.2 Timeout spike with reduced values
  - The job's own timeout and the redelivery time are not worker options (the job's declared timeout wins over the worker's, and the redelivery time is read from the connection settings), so give them as temporary environment values to the processes that read them: the dispatching process (the job stores its timeout when it is dispatched) and a separate worker process started for the spike on a dedicated queue that Horizon does not serve, which also gets a lowered lifetime for the run lock and the account slot (read by the worker when it takes them) so that the spike keeps the normal order at a small scale (job timeout 3 s < lock and slot 5 s < redelivery 7 s); otherwise the lock of the dead attempt (60 s) would hold every redelivery in a busy-profile hold and the evidence would show a delay that has nothing to do with what is being tested; never edit `.env` or the repository, and print the effective values (job timeout, lock and slot lifetime, redelivery time) from inside those processes before starting (the configuration is not cached in the container, which was checked, so environment values apply)
  - Run the spike (job timeout below the HTTP timeout, lock and slot lifetime and redelivery time in the same order) against a slow upstream: show the worker process stopped, the job delivered again only after the redelivery time, the earlier attempt row closed as a lost attempt and counted, and the data untouched; write what each neighbouring pair of values would cause if reversed and how two workers are kept off the same attempt; say that the HTTP timeout normally ends a slow attempt first
  - After the spike stop the process that was started, run the order test and the queue check with the normal values and save their green output in the same evidence file, saying that the settings are back to normal
  - Done when a saved evidence file shows the kill, the redelivery delay and the lost-attempt row, the green order test and queue check afterwards, and states what the spike does not prove
  - _Requirements: 7.3, 7.4, 7.7, 7.8_
- [x] 7.3 Replay after the write
  - Write the test first: running the same job again after its write leaves likes, revision and fields as they were, records the replay as a confirmation, and creates no second profile
  - Implement a command that dispatches one refresh, captures the pushed payload, waits for the attempt row, pushes the identical payload again through the real queue and reports data and rows before and after; run it and save the output with a statement of what it proves (the data stays correct if the job runs twice) and what it does not (a worker killed between commit and acknowledgement)
  - Done when the test passes and the saved output shows an applied row followed by a confirmed row of the same job and one profile
  - _Requirements: 8.1, 8.2, 8.3, 8.4_

- [ ] 8. Workload and before/after report
- [x] 8.1 Workload metrics and report
  - Write tests first with stored rows of two runs (the report must read only its own run): attempts, held attempts, recorded and expected-data successes, attempts per successful refresh (and the not-computable case), waiting time per attempt from ready and start times, per-account peaks, unfinished jobs by age, delayed-for-retry jobs counted apart, drain and recovery times, damaged profiles, and the reconciliation of attempt rows with the upstream's request counts with a difference flagged
  - Implement the metrics and the report, including the ordered trail of one throttled profile and the header with date, handler and mode seen in the attempts, commit, workload numbers and timeout values
  - Done when the tests pass and a report built from rows shows every figure of the requirement
  - _Requirements: 9.4, 10.11, 11.1, 11.2, 11.3, 11.4, 11.5, 11.6, 11.7_
- [x] 8.2 Workload command
  - Implement a command that first refuses to run, naming the command that empties the queue, when the queue holds any ready, delayed or reserved job; then creates the two-account workload with small recorded numbers and a run identifier, puts each profile at 120,000 likes and revision 10, resets the upstream and the cooling, concurrency, run-lock and unique-job state of the workload's accounts and profiles, dispatches through the real queue, clears the burst after its length, waits until every job is finished or the wait ends, reports unfinished jobs, warns when the worker's handler differs from the configured one and names the restart commands for Horizon and the scheduler, and writes the report and a data file
  - Write the refusal test first (a leftover job makes it stop) and a test that a second run's report ignores the first run's rows
  - Done when a run through the real queue produces a report with all figures, a second run starts from the same state, and a run with a leftover job is refused with the command named
  - _Requirements: 6.6, 10.1, 10.2, 10.3, 10.4, 10.5, 10.6, 10.10, 10.11_
- [x] 8.3 Before and after runs and comparison
  - Implement the comparison of two data files; run the before case (broken handler, protection off) and the after case (correct handler, protection on) with the same numbers, restarting Horizon and the scheduler between them, and save both reports and the side-by-side file; include the statements on the accepted race, on the cooling jitter, and that a small local workload does not prove production behaviour
  - If the before run shows no damage, or the numbers differ from what is expected, that is a finding to investigate and write down; the workload numbers are never adjusted to obtain the expected result
  - Done when the comparison reports what the two runs really showed (the expectation is damaged profiles before and none after), with the request counts per account on the upstream, the held attempts, the recovery after the burst clears, and any surprise explained
  - _Requirements: 5.4, 5.5, 5.7, 11.6, 11.8_

- [ ] 9. Close the spec
- [x] 9.1 Green evidence and final checks
  - Run the job-level behaviour tests and save the passing output beside the red one; run the real-Redis unique-job proof of spec `protect-the-data` again and replace its evidence (the lifetime is now the derived value); search the evidence, notes, tests and test names for requirement numbers of this spec that changed while it was written and for stale statements of 600 s; run the full suite and the formatter; run the earlier real-path reproductions to confirm nothing regressed; update the design with implementation notes, the AI log (including the corrections of this spec), the Spanish defense entry (decisions, trade-offs, what can break, likely questions on budgets, holds, timeout order, replay and metrics) and the time log; propose commit messages
  - After the user pushes, confirm that the GitHub Actions run passes with the new migrations and the real-Redis tests (check with the GitHub CLI if it is authenticated, otherwise ask for the result and say it was not seen)
  - Done when the full suite is green, the formatter reports nothing to fix, the pipeline result is known or its absence is stated, and the notes are updated
  - _Requirements: 12.4_
