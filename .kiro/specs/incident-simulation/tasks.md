# Implementation Plan

Sequential (no parallel markers). Test-first where the behaviour is a rule: write the test, run it, see it fail, then implement. Never run `git commit` or `git push` unless the user asks in that message; propose Conventional Commit messages without attribution trailers.

- [x] 1. Data foundation
- [x] 1.1 Profiles and refresh attempts storage
  - Create the profile and refresh-attempt tables, models and a factory; the attempt row records the job id, attempt number, handler class, outcome, HTTP status and the two rate-limit values
  - Write the duplicate-username test first and watch it fail, then add the unique index
  - Done when the migration runs on the development and test databases and a duplicate username is rejected leaving exactly one row
  - _Requirements: 1.1, 1.2, 1.3, 1.5_
- [x] 1.2 Repeatable baseline profile
  - Provide a command that creates or resets `madison420ivy` to 120,000 likes, revision 10 and a recent successful refresh
  - Done when running it twice leaves one profile with those values
  - _Requirements: 1.4_

- [x] 2. Upstream seam and simulated upstream
- [x] 2.1 Upstream abstraction and HTTP implementation
  - Add the settings file (base address, HTTP and connect timeouts, slow delay, job timeout, handler, rate limit) with the ordering HTTP timeout < slow delay < job timeout
  - Define the upstream contract, its response value and the no-response failure; implement the HTTP version so that a timeout or connection failure becomes the no-response failure and 4xx/5xx come back as normal responses
  - Done when tests using a faked transport show status, headers and body returned for 429, 500 and 404, and a timeout reported as no response
  - _Requirements: 2.12, 3.1, 3.2, 3.3, 3.4_
- [x] 2.2 Fixtures, scenarios and response logic
  - Add the synthetic fixtures (old format 120000/rev 10, new format nested 121000/rev 11, old-shape 121000/rev 11) and the seven scenarios with the shared response logic, rate-limit headers and server-side scenario state with an atomic sequence counter and reset
  - Write the scenario tests first (status, headers, bodies, 429 without `Retry-After`, empty 500, exact 404 body, sequence 11 then 10, no test sleeps), see them fail, then implement
  - Done when all scenario tests pass with the slow delay set to zero in the test configuration
  - _Requirements: 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 2.9, 2.10_
- [x] 2.3 Fake upstream endpoint and scenario commands
  - Expose the endpoint by account and username without session or cookie handling and with no scenario parameter; unknown usernames answer 404 without a code; add commands to set a scenario for an account and to reset all scenario state
  - Done when an HTTP request to the running stack returns the scenario set for that account, two accounts with different scenarios answer independently, and no external host is referenced anywhere in the code
  - _Requirements: 2.1, 2.2, 2.8, 2.11, 2.12_

- [x] 3. Handler, logging and refresh job
- [x] 3.1 Broken handler and configuration switch
  - Define the handler contract and the broken handler (top-level likes or 0, top-level revision when present, no comparison, no validation, always marks success); bind the active handler from configuration with the broken one as a value
  - Done when unit tests show likes 0 and revision 11 for the nested format, likes overwritten with 0 for a body without likes and revision unchanged when absent
  - _Requirements: 5.1, 5.2, 5.3, 5.4, 5.5, 5.6, 5.7_
- [x] 3.2 Structured JSON logging channel
  - Add a JSON-to-stderr log channel as the local default and a null channel in tests
  - Done when a log line from the running stack appears as one JSON object in `docker compose logs`
  - _Requirements: 4.2, 4.5_
- [x] 3.3 Refresh job with context, logs and attempt rows
  - The job sets log context (account, profile, job id, attempt), stamps the last attempt, calls the upstream, logs status and both rate-limit values (or an unknown outcome when nothing arrived), delegates to the handler, records an attempt row with the handler class, and clears the context at the end; a no-response outcome is recorded and fails the job without touching stored data
  - Write the logging tests first (context keys present, rate-limit values logged, unknown outcome on timeout, no response body or token text in logs, context cleared afterwards), see them fail, then implement
  - Done when those tests pass and a failed no-response job leaves likes, revision and last success unchanged
  - _Requirements: 4.1, 4.2, 4.3, 4.4, 4.5, 5.7, 5.8_
- [x] 3.4 Command to request a refresh
  - Add a command that sets the scenario of the profile's account and dispatches the refresh job to the real queue
  - Done when running it in the stack makes Horizon process the job and a log line and attempt row appear
  - _Requirements: 4.1, 4.6_

- [x] 4. Reproduction and evidence
- [x] 4.1 Per-scenario reproduction tests against the broken handler
  - From a profile at 120,000 and revision 10, run each of the seven scenarios through the job and assert stored likes, revision, last-success time and job status, including new format giving 0 and 11, 429/500/404 overwriting likes with 0, older revision ending at 120000/10 after 121000/11, and the slow case failing with data unchanged
  - Done when the test file passes and every assertion states the broken behaviour it documents
  - _Requirements: 6.1, 6.2, 6.3, 6.4, 6.5, 6.6_
- [x] 4.2 Restart policy and the reproduction command
  - Give the Horizon and scheduler services a restart policy so a Horizon terminate brings them back with fresh configuration
  - Write the command that, for each scenario, resets state, restores the baseline, dispatches through the real queue, waits a bounded time for Horizon, reads the attempt rows and writes the evidence table with run time, handler seen in the rows and source commit (marked dirty when applicable), and warns when the handler seen differs from its own configuration
  - Done when the command runs to completion in the stack and the evidence file has one row per scenario
  - _Requirements: 6.7, 6.8_
- [x] 4.3 Run and save the real reproduction
  - Run the command against the live stack, confirm the table matches the test expectations, and refresh the saved test output
  - Done when `docs/evidence/incident-reproduction.md` exists with the header and seven rows, and the full suite is green
  - _Requirements: 6.7, 6.8_

- [x] 5. Closing notes
- [x] 5.1 Notes, time and defense
  - Complete the AI log with what proved wrong or unverified, record real minutes, finish the Spanish defense entry (decisions, trade-offs, what could break, 3 to 5 questions) and propose commit messages
  - Done when the three notes are updated and untracked by Git
  - _Requirements: 6.7_
