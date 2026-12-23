# Requirements Document

## Project Description (Input)
Who has the problem: Camilo, who must reproduce an upstream production incident live and explain it. Current situation: the repository has only the runnable skeleton (spec `setup`); there is no profile data, no refresh job and no upstream to fetch from, and the real OnlyFans and FansAPI services must never be called. What should change: a small simulated upstream inside the app, driven by named scenarios and local JSON fixtures, behind a `ProfileUpstream` interface; profiles with a unique username; queued refresh jobs that make real HTTP calls to that upstream and log account, profile, job id and attempt; and a deliberately BROKEN handler, selectable by configuration, that reproduces the incident exactly (reads `likes` from the top level, defaults a missing value to 0, marks every response as a successful refresh). The result is a recorded reproduction, starting from a profile whose last valid likes is 120,000, showing what the broken handler does in each scenario. Fixing the handler is out of scope (spec 3).

## Introduction
This spec delivers the incident as a repeatable experiment: the data model it runs on, the simulated upstream that produces each failure, the broken handler under test, and the evidence of what that handler does. The payload shapes of the exercise are kept exactly; around them the simulation follows FansAPI conventions (error body, rate-limit headers) as documented at docs.onlyfansapi.com.

## Boundary Context
- **In scope**: profile and refresh-attempt storage; the simulated upstream and its seven scenarios; the upstream abstraction and its HTTP implementation; the refresh job; structured logging; the broken handler and its configuration switch; tests and the recorded reproduction.
- **Out of scope**: validation, safe writes, revision comparison, scheduling and duplicate protection (spec 3, `protect-the-data`); retries, rate limiting, timeouts policy and workload (spec 4); scaling analysis and documents (spec 5). No UI, no public API.
- **Adjacent expectations**: spec `setup` provides the queue worker (Horizon), Redis, PostgreSQL, the test database and the test command. Spec 3 will replace the broken handler with a correct one behind the same switch, so the switch and the handler contract must stay stable. Spec 4 relies on accounts being independent and on the upstream being able to throttle one account without affecting another.
- **Evidence order**: the tests of this spec pass because they document the broken behaviour. The failing-test evidence (correct-behaviour tests that fail against the broken handler and pass after the fix) belongs at the start of spec 3 and is saved under `docs/evidence/`. The queue symptoms of the incident (oldest waiting jobs getting older, one busy account delaying the others) are reproduced in spec 4 by running the workload with the broken handler.
- **Known limit**: the fixtures are synthetic. Whether the real upstream behaves like these scenarios was not verified, because the real service is never called.

## Requirements

### Requirement 1: Profiles and refresh records
**Objective:** As the engineer, I want profiles and refresh outcomes stored, so that I can show what the incident did to the data.

#### Acceptance Criteria
1. The Service shall store, per profile, a unique username, the account it belongs to, the current likes value and the current revision.
2. The Service shall store, per profile, the time of the last refresh attempt and the time of the last refresh marked successful, as separate values.
3. If a profile with an already existing username is created, then the Service shall reject it and keep exactly one profile for that username.
4. The Service shall provide a repeatable way to create the starting profile `madison420ivy` with 120,000 likes and revision 10, marked as successfully refreshed.
5. The Service shall store a refresh attempt record per attempt, containing the job identifier, attempt number, outcome and the HTTP status received, if any.

### Requirement 2: Simulated upstream
**Objective:** As the engineer, I want a local upstream that fails on demand, so that the incident is reproducible without the real service.

#### Acceptance Criteria
1. The Service shall expose a simulated profile endpoint addressed by account and username, and its request shall carry no scenario parameter, so that the client request is identical to one made against a real upstream.
2. The simulated upstream shall answer according to the scenario currently set for the addressed account, and the available scenarios shall be: old format, new format, rate limited without `Retry-After`, server error with empty body, slow response, older revision after a newer one, and account not found.
3. The simulated upstream shall answer the old-format scenario with `likes` 120000 and `revision` 10 at the top level, and the new-format scenario with `profile.likes` 121000 inside a `profile` object and `revision` 11, exactly as the exercise defines them.
4. The simulated upstream shall answer the rate-limited scenario with status 429 and no `Retry-After` header, and the server-error scenario with status 500 and an empty body.
5. The simulated upstream shall answer the account-not-found scenario with status 404 and the body `{"error": "Not Found", "code": "account_not_found"}`.
6. When the slow scenario is selected, the simulated upstream shall delay its answer by a configured number of seconds that is longer than the HTTP client timeout and shorter than the job timeout, so that the client gives up before the worker would terminate the job.
7. Where a scenario is a sequence, the simulated upstream shall serve its responses in a fixed order, so that the older-revision scenario delivers revision 11 first and revision 10 afterwards, even when several workers request concurrently.
8. The Service shall provide a way to set the scenario of an account and to reset all scenario state, including sequence positions, so that every run and every test starts from a known state.
9. The simulated upstream shall include `x-rate-limit-limit-minute` and `x-rate-limit-remaining-minute` headers on its responses.
10. The simulated upstream shall serve profile content from local JSON fixtures for the username `madison420ivy`, and the fixtures shall contain only synthetic data.
11. If a different account is addressed than the one a scenario is bound to, then the simulated upstream shall answer that account independently of the scenario of the first account.
12. The Service shall never send a request to onlyfans.com or to the real FansAPI.

### Requirement 3: Upstream abstraction
**Objective:** As the engineer, I want the refresh logic to depend on an abstraction, so that a real client can be added later without touching the rest.

#### Acceptance Criteria
1. The Service shall obtain profile data only through a `ProfileUpstream` abstraction that returns the status, headers and body received, or reports that no response arrived.
2. The Service shall provide one implementation of `ProfileUpstream` that performs a real HTTP request to the simulated upstream.
3. If the HTTP request does not complete within the configured request timeout, then the implementation shall report that no response arrived and shall not report success.
4. The Service shall select the base address of the upstream from configuration.

### Requirement 4: Refresh jobs and observability
**Objective:** As the engineer, I want each refresh to run as a queued job that is easy to follow in the logs, so that a failure can be traced from account to attempt.

#### Acceptance Criteria
1. When a refresh is requested for a profile, the Service shall queue a refresh job that is processed by the queue worker.
2. While a refresh job runs, the Service shall write every log line with the account, the profile, the job identifier and the attempt number as structured context.
3. When an upstream attempt finishes, the Service shall log the HTTP status and the values of `x-rate-limit-limit-minute` and `x-rate-limit-remaining-minute`, when present.
4. If no response arrived for an attempt, then the Service shall log that the outcome is unknown and not that it succeeded.
5. The Service shall not write secrets, credentials, tokens or full response bodies to the logs.
6. The Service shall provide a command that sets the scenario of an account and requests a refresh of a profile, so that a run can be started repeatably.

### Requirement 5: Broken handler reproducing the incident
**Objective:** As the engineer, I want the faulty behaviour reproduced exactly and kept separately, so that the before and after comparison is honest.

#### Acceptance Criteria
1. The Service shall provide a broken response handler as its own class, separate from any corrected handler.
2. The broken handler shall read `likes` from the top level of the response only.
3. If `likes` is missing, then the broken handler shall store 0.
4. The broken handler shall mark every response it receives as a successful refresh, whatever its status or body.
5. The broken handler shall store the revision received at the top level, without comparing it to the stored one, and shall leave the stored revision unchanged when the response has none.
6. The Service shall select the active handler by configuration, with the broken handler available as one value.
7. While the broken handler is active, the Service shall let the job finish as completed whenever the handler returns, without regard to the data written.
8. If no response arrives for an attempt, then the Service shall fail the job without changing the stored likes or revision and without marking a successful refresh, with the broken handler as with any other, because the incident's data bug does not apply to this case.

### Requirement 6: Recorded reproduction
**Objective:** As the engineer, I want evidence of what the broken handler does, so that I can show the failure live and prove the fix later.

#### Acceptance Criteria
1. The Service shall provide automated tests that start from the profile with 120,000 likes and revision 10 and run each of the seven scenarios against the broken handler.
2. The tests shall assert, for each scenario, the stored likes, the stored revision, the last-success time and the final job status.
3. When the new-format scenario runs against the broken handler, the tests shall show that the stored likes becomes 0 and the stored revision becomes 11 while the refresh is marked successful.
4. When the rate-limited, server-error or account-not-found scenario runs against the broken handler, the tests shall show the previously stored likes being overwritten and the refresh being marked successful.
5. When the older-revision scenario runs against the broken handler, the tests shall show that revision 10 is accepted after revision 11 and overwrites the stored data.
6. When the slow scenario runs, the tests shall show the job failed, the stored data unchanged and no success recorded, and the record shall note that this symptom belongs to queue behaviour (spec 4).
7. The Service shall produce a saved record of the reproduction, with one row per scenario showing the starting state, the response, the resulting stored state and the job status.
8. The Service shall run the reproduction at least once through the real queue worker and a real HTTP request to the simulated upstream, and save the result, in addition to the automated tests, with the run time, the handler that processed the attempts and the source commit stated in the saved record.
