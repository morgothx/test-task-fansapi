# Implementation Plan

Sequential (no parallel markers). Test-first where the behaviour is a rule: write the test, run it, see it fail, save the red output, then implement. Run `vendor/bin/pint --dirty --format agent` in the container after PHP edits. Never run `git commit` or `git push` unless the user asks in that message; propose Conventional Commit messages without attribution trailers.

- [x] 1. Foundation: storage, settings and result contract
- [x] 1.1 Failure bookkeeping and detail storage
  - Add to profiles the last failure time, the last failure reason, a bounded details document and an index on the last attempt time; add to refresh attempts the failure reason and the incoming and stored revisions
  - Add the new settings (response size limit, unique lock duration, hot threshold and hours, cold hours, text length caps) with the lock duration larger than the job timeout
  - Done when both migrations run on the development and test databases and the settings read back with the documented defaults
  - _Requirements: 6.1, 6.2, 6.3, 6.4, 9.2, 9.3_
- [x] 1.2 Refresh result contract
  - Define the outcome vocabulary (marked success for the broken handler, applied, confirmed, discarded as older, failed), the fixed failure reason codes without any response content, and a result value carrying outcome, reason and both revisions
  - Change the handler contract to return the result and the job to record it on the attempt row (replacing the old no-response outcome with failed plus a reason); the broken handler keeps its behaviour and only reports marked success; add the truncated flag to the upstream response
  - Done when the spec 2 tests, updated for the new vocabulary and flag, pass and the broken handler still shows the same data changes as before
  - _Requirements: 5.6, 6.5, 6.6_

- [x] 2. Failing-first correct-behaviour tests
- [x] 2.1 Behaviour tests against the real job
  - Write feature tests that drive the real job with the handler chosen by a test variable (default the correct handler): new format keeps 121000 and revision 11; 429, 500 and 404 leave data and last success untouched and record a failure; no-response is a failure; older revision arriving last does not overwrite; missing likes is invalid while explicit 0 is valid; running the same refresh twice leaves the same data
  - Assertions look at stored data and attempt rows, never at job status alone
  - Run against the broken handler, confirm each rule fails for the right reason, and save the output
  - Done when the red output is saved in the evidence folder and shows assertion failures, not errors from missing classes
  - _Requirements: 5.6, 10.1, 10.2_

- [x] 3. Response parsing and validation
- [x] 3.1 Parser for likes, revision and public fields
  - Write dataset tests first and watch them fail: likes at top level or inside the profile object; both present and equal accepted; both present and different invalid; missing likes invalid; integer 0 valid; digit-only text valid; negative, signed, spaced, empty, fractional, exponent, boolean, null and above-maximum values invalid; revision from the top level with the same integer rule; empty, malformed and non-object bodies invalid
  - Implement the parser so it returns likes, revision and only the whitelisted public fields, with text truncated to the configured caps and counts kept only when valid
  - Done when the whole parser dataset passes and a body with unknown extra fields stores none of them
  - _Requirements: 2.1, 2.2, 2.3, 2.4, 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 9.2, 9.3_

- [x] 4. Revision-ordered write
- [x] 4.1 Conditional write, confirmation and discard
  - Write tests first: applying revision 10 then 11 and 11 then 10 both end at 11; an equal revision changes only the last success time; a lower revision changes nothing and reports stored and incoming revisions; a profile without a stored revision accepts the first response; likes, revision and fields change in one write
  - Implement the single conditional write, the second conditional write used to tell a confirmation from a discard, and a failure write that touches only the failure fields
  - Done when the tests pass and a failure write is shown to leave likes, revision and last success unchanged
  - _Requirements: 4.1, 4.2, 4.3, 4.4, 4.5, 6.1, 6.2, 6.3, 6.4_

- [x] 5. Bounded upstream reading and the correct handler
- [x] 5.1 Size-capped upstream reading
  - Write tests first: a declared length over the limit is rejected without reading the body; a large streamed body is read in chunks and stops at the limit with the truncated flag; a normal body is returned whole; a timeout still ends as no response
  - Implement the streamed, chunked reading in the HTTP upstream
  - Done when the tests pass and a live check against a throwaway server sending 5 MB records peak memory near the limit and the slow scenario still ending as no response in streaming mode, both saved as evidence; if streaming breaks timeouts, fall back to the length check plus a download cap and record why
  - _Requirements: 9.1_
- [x] 5.2 Correct handler and handler selection
  - Implement the correct handler: any status other than 200 is a failure (account not found when the body says so), a truncated response is a failure, an invalid body is a failure with the parser reason, otherwise the conditional write decides applied, confirmed or discarded
  - Make the default handler the correct one, keep the broken one selectable, refuse an unknown value naming the setting, and update the example environment file
  - Done when the behaviour tests from 2.1 run against the correct handler without changing them, an unknown value fails with a message naming the setting, and each attempt row stores the handler used
  - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 3.7, 3.8, 5.1, 5.2, 5.3, 5.5, 9.1_

- [x] 6. Job behaviour, duplicates and logging
- [x] 6.1 Failure handling and logging in the job
  - After the handler returns, record the attempt with outcome, reason and revisions; for a failed result write the failure fields and end the job as failed so it appears among failed jobs; an older discard completes the job without touching success or failure fields
  - Log applied, confirmed, discarded (with stored and incoming revisions) and failed with account, profile, job id and attempt, and never any body text; write tests that capture the logs and check for absence of body content
  - Done when the tests show failed results land in failed jobs with data intact, discards complete without success or failure change, and log lines carry the expected fields only
  - _Requirements: 5.1, 5.2, 5.3, 5.4, 5.5, 6.5, 9.4, 9.5_
- [x] 6.2 One job per profile and safe replay
  - Make the job unique per profile with a lock duration longer than the job timeout so a dead worker cannot block a profile for ever
  - Write tests: two dispatches for the same profile queue one job, the lock duration exceeds the job timeout, running the same refresh twice leaves likes, revision and fields equal, a replay after a committed write is recorded as a confirmation or discard
  - Prove it on real Redis: a test with the cache on the Redis store, and a manual check with Horizon stopped showing one waiting job after two dispatches, saved as evidence
  - Done when the tests pass and the manual evidence shows a queue length of 1 and a single execution after Horizon starts
  - _Requirements: 7.3, 7.4, 7.5, 7.6_

- [x] 7. Tracking and schedule
- [x] 7.1 Idempotent profile tracking
  - Write tests first: tracking an existing username keeps one row and reports it already exists; many concurrent-style attempts end with one row
  - Implement tracking with an insert that ignores conflicts and a command that reports created or existing
  - Done when running the command twice for one username leaves one profile and prints two different messages
  - _Requirements: 7.1, 7.2_
- [x] 7.2 Due profiles and scheduled dispatch
  - Write tests first with controlled time: more than 100,000 likes is due after 24 hours, exactly 100,000 and 100,001 fall in their right groups, missing likes uses 72 hours, a never-attempted profile is due at once, a failed attempt counts as the last attempt, a profile with a pending job is not queued again
  - Implement the due query and a command that queues due profiles in chunks, registered to run every minute with a 5-minute overlap lock on one server
  - Done when the tests pass, the schedule shows the command every minute, and running the command twice in a row queues each due profile once
  - _Requirements: 8.1, 8.2, 8.3, 8.4, 8.5, 8.6, 8.7_

- [x] 8. Validation and evidence
- [x] 8.1 Green run and real-path comparison
  - Run the behaviour tests against the correct handler and save the green output; restart the queue worker after the setting change, run the incident reproduction with the correct handler for all seven scenarios and save it beside the broken-handler record, with date, handler and commit in its header
  - Done when both evidence files exist, the real-path table shows the data surviving every scenario, and the earlier broken-handler record is untouched
  - _Requirements: 10.3, 10.4, 10.5_
- [x] 8.2 Final checks and notes
  - Run the full suite and the formatter, update the AI log with every correction and unverified item, add the Spanish defense entry (key decisions, trade-offs, what can break, likely questions including schedule by last attempt, differing likes invalid, atomicity, lock lifetime, size cap), log the real time and propose commit messages
  - Optionally add the two-process test where one connection holds a row lock on a newer revision while another tries an older one, if time allows
  - Done when the full suite is green, the formatter reports nothing to fix, and the notes are updated
  - _Requirements: 10.1, 10.2, 10.3_
