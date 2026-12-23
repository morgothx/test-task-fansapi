# Requirements Document

## Project Description (Input)
Who has the problem: Camilo, who must show that the incident reproduced in spec `incident-simulation` is fixed and explain every rule live (this spec carries 70% of the assessment). Current situation: the broken handler reads `likes` only from the top level, defaults a missing value to 0, ignores the HTTP status, compares no revisions and marks every response as a successful refresh; profiles carry only the last attempt and last success; nothing schedules refreshes or prevents duplicates. What should change: a correct handler, selectable next to the broken one, that accepts both response formats, validates before any write, applies a revision only if it is newer in one atomic conditional write, never erases the last valid data and never counts a failure as a success, keeps attempt, success and failure details apart, stays safe under duplicate and concurrent jobs, bounds the size of what it reads, and schedules refreshes every 24 hours for profiles above 100,000 likes and every 72 hours for the others without queueing a profile twice. Work starts with correct-behaviour tests that fail against the broken handler, saved as evidence.

## Introduction
This spec turns the recorded incident into a verified fix. It delivers the correct response handling and storage rules, the failure bookkeeping, duplicate and concurrency protection, the refresh schedule, and the evidence that the same seven scenarios now leave the data intact. Decisions taken with the engineer: the profile stores `likes`, `revision` and a fixed list of public profile fields; `likes` and `revision` must be non-negative integers, given either as a JSON integer or as text made only of digits (so `"121000"` is accepted and `"12.5"`, `"abc"`, `"-5"`, booleans and null are rejected); an older revision is discarded and an equal revision confirms the data; the schedule is based on the last attempt.

## Boundary Context
- **In scope**: parsing and validation; revision-ordered conditional write; failure and discard bookkeeping; the correct handler and its configuration switch; duplicate and concurrent protection (profile creation and refresh jobs); the refresh schedule; payload size and content limits; failing-first tests and the before/after evidence.
- **Out of scope**: retries, backoff, `Retry-After`, releasing jobs on 429, per-account rate limiting, worker and queue timeouts, the workload and queue metrics (spec 4); scaling analysis, README, AI.md, publishing (spec 5). In this spec any failed attempt ends the job as failed without retrying.
- **Adjacent expectations**: spec `incident-simulation` supplies the simulated upstream, the broken handler, the refresh job, attempt rows, structured logs and `incident:reproduce`; the handler contract and the `FANSAPI_HANDLER` switch stay unchanged, and the broken handler stays available for the before/after comparison. Spec 4 will build retries on the failure bookkeeping defined here.
- **Known limit**: behaviour of the real upstream for these cases was never observed; the rules are defined against the simulated scenarios and the exercise text.

## Requirements

### Requirement 1: Correct handler and safe default
**Objective:** As the engineer, I want a correct handler selectable beside the broken one, so that the before and after comparison runs on the same code path.

#### Acceptance Criteria
1. The Service shall provide a correct response handler as its own component, separate from the broken handler.
2. The Service shall select the active handler through the existing handler setting, with the correct handler and the broken handler as its two accepted values.
3. If the handler setting is absent, then the Service shall use the correct handler.
4. If the handler setting holds an unknown value, then the Service shall refuse to process refreshes and name the setting in the error.
5. When an attempt is recorded, the Service shall store which handler processed it.

### Requirement 2: Accept both response formats
**Objective:** As the engineer, I want likes read from either location, so that a change of upstream format does not corrupt data.

#### Acceptance Criteria
1. When a response carries `likes` at the top level, the Service shall read that value.
2. When a response carries `likes` inside a `profile` object, the Service shall read that value.
3. If a response carries `likes` in both locations with different values, then the Service shall treat the response as invalid.
4. The Service shall read `revision` from the top level of the response for both formats.

### Requirement 3: Validate before any write
**Objective:** As the engineer, I want every response validated before data changes, so that bad input can never reach storage.

#### Acceptance Criteria
1. If `likes` is missing, then the Service shall treat the response as invalid.
2. When `likes` is the integer 0, the Service shall treat it as valid.
3. When `likes` is a JSON integer, or text made only of digits, that is not negative, the Service shall treat it as valid and store it as an integer.
4. If `likes` is negative, has a fraction or exponent (including `12.0` and `1e3`), is text that is not made only of digits (including empty text, signs and spaces), is a boolean or null, or exceeds the largest value the storage can hold, then the Service shall treat the response as invalid.
5. If `revision` is missing, or is not a non-negative integer given as a JSON integer or as text made only of digits, or exceeds the largest storable value, then the Service shall treat the response as invalid.
6. If the response body is not a JSON object, or is empty, then the Service shall treat the response as invalid.
7. The Service shall only treat a response with HTTP status 200 as a candidate for storage.
8. When a response is invalid, the Service shall not change any stored profile value.

### Requirement 4: Revision-ordered atomic write
**Objective:** As the engineer, I want only newer data applied in one atomic step, so that late or duplicated responses cannot overwrite newer data.

#### Acceptance Criteria
1. When a valid response carries a revision greater than the stored one, or the profile has no stored revision, the Service shall store its likes, revision and allowed profile fields in a single atomic conditional write.
2. When a valid response carries a revision lower than the stored one, the Service shall discard it, leave the stored data unchanged and log the discard with the stored and incoming revisions.
3. When a valid response carries a revision equal to the stored one, the Service shall leave the stored data unchanged and record the attempt as a confirmation that the data is current.
4. While two attempts for the same profile run concurrently, the Service shall leave the profile with the data of the highest revision received, regardless of the order in which they finish.
5. The Service shall decide whether a revision is newer inside the write itself, not from a value read earlier.

### Requirement 5: Failures never damage data or count as success
**Objective:** As the engineer, I want failures recorded as failures, so that stale or empty data is never presented as fresh.

#### Acceptance Criteria
1. If the upstream answers with a status other than 200, then the Service shall record a failure and leave likes, revision and the last success time unchanged.
2. If no response arrives (timeout or connection failure), then the Service shall record a failure whose reason states that the outcome is unknown and leave stored data unchanged.
3. If a response is invalid, then the Service shall record a failure naming the validation rule that failed and leave stored data unchanged.
4. When an attempt ends in failure, the Service shall end the refresh job as failed and not as completed.
5. When a response is discarded as older, the Service shall not count it as a success and shall not count it as a failure.
6. The Service shall treat a job that completes as no proof of a successful refresh: only a stored success time and an attempt outcome count.

### Requirement 6: Distinct attempt, success and failure details
**Objective:** As the engineer, I want attempt, success and failure details kept apart, so that I can see the state of a profile at a glance.

#### Acceptance Criteria
1. The Service shall store for each profile the time of the last attempt, the time of the last success, the time of the last failure and the reason of the last failure as four separate values.
2. When an attempt starts, the Service shall set the last attempt time.
3. When an attempt applies new data or confirms an equal revision, the Service shall set the last success time and leave the failure values untouched.
4. When an attempt fails, the Service shall set the last failure time and reason and leave the last success time untouched.
5. The Service shall store the failure reason as a short code from a fixed set (no response, HTTP status, account not found, a named validation rule, response too large) containing no content from the response.
6. When an attempt ends in any outcome, the Service shall record an attempt row with the outcome among applied, confirmed, discarded as older, and failed.

### Requirement 7: Duplicate and concurrent protection
**Objective:** As the engineer, I want duplicate or concurrent work to be harmless, so that repeated or parallel jobs cannot create or corrupt profiles.

#### Acceptance Criteria
1. When a profile is requested for tracking and a profile with that username already exists, the Service shall keep the existing profile and report that it already exists, without error.
2. While two requests to track the same new username run concurrently, the Service shall end with exactly one profile.
3. While a refresh job for a profile is queued or running, the Service shall not queue another refresh job for that profile.
4. If a worker dies while a refresh job is running, then the Service shall release the protection against queueing that profile again on its own, after a time longer than the maximum job duration, so that the profile is not blocked forever.
5. When the same refresh is executed twice (for example a job replayed after its write), the Service shall leave the profile's likes, revision and profile fields as they were after the first execution; only the attempt and success times may move.
6. If a refresh job is replayed after its database write was committed but before it was acknowledged, then the Service shall not corrupt data and shall record the replay as a confirmation or a discard.

### Requirement 8: Refresh schedule
**Objective:** As the engineer, I want refreshes scheduled by popularity, so that busy profiles stay fresher without extra load.

#### Acceptance Criteria
1. When a profile has more than 100,000 likes, the Service shall consider it due for refresh once its last attempt is older than 24 hours.
2. When a profile has 100,000 likes or fewer, or no likes stored yet, the Service shall consider it due once its last attempt is older than 72 hours.
3. When a profile has never had an attempt, the Service shall consider it due immediately.
4. The Service shall run the schedule check periodically and queue a refresh for each due profile.
5. While a profile has a refresh job queued or running, the Service shall not queue it again at a schedule check.
6. The Service shall use the exact boundary rule: exactly 100,000 likes belongs to the 72-hour group.
7. The Service shall base the due time on the last attempt, whether that attempt succeeded or failed.

### Requirement 9: Bounded payload and no leaks
**Objective:** As the engineer, I want responses read within fixed limits and stored in part, so that memory use and logs stay small and safe.

#### Acceptance Criteria
1. If a response body is larger than the configured size limit, then the Service shall treat the response as invalid with the reason response too large, checking the size before the body is decoded and without storing or logging any of it.
2. The Service shall store only `likes`, `revision` and a fixed list of public profile fields (name, about, posts, photos and videos counts), and shall discard every other field of the response.
3. The Service shall limit the length of each stored text field and truncate text beyond the limit.
4. The Service shall not write response bodies or profile content to logs; it shall log only status, sizes, revisions, outcomes and reason codes.
5. When a discard, confirmation, failure or application occurs, the Service shall log it with account, profile, job id and attempt.

### Requirement 10: Failing-first evidence and before/after
**Objective:** As the engineer, I want proof that the tests fail before the fix and pass after, so that the fix is demonstrated and not asserted.

#### Acceptance Criteria
1. The Service shall provide correct-behaviour tests written before the handler, and shall save the output of a run showing them failing against the broken handler.
2. The Service shall cover in tests: format change, failed requests, duplicate execution, an older revision arriving last, explicit 0 versus missing likes, and the 100,000 boundary.
3. When the correct handler is active, the Service shall pass those tests, and shall save that output.
4. When the real-path reproduction runs with the correct handler, the Service shall show for each of the seven scenarios the stored likes, revision, success time and job status, saved as evidence alongside the broken-handler record.
5. The evidence shall state the handler, the run time and the source commit.
