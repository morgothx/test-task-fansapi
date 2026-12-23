# Requirements Document

## Project Description (Input)
Who has the problem: Camilo, who must show on a live call that the queue keeps moving when the upstream misbehaves, and explain every number (this spec carries the 15% queue-recovery part of the assessment). Current situation: after spec `protect-the-data` the data is safe, but every failed attempt ends the job as failed after a single try; a 429, a 500, a timeout and a permanent error are all treated the same; nothing holds back an account that is being throttled, so one busy or throttled account can occupy every worker and make the oldest waiting jobs of the others keep getting older; the relation between the HTTP timeout, the job timeout, the worker timeout and Redis `retry_after` is not enforced or explained; there is no repeatable workload and no before/after measurement. What should change: failures are classified and handled differently with finite budgets (rate limits released on a randomized or `Retry-After` delay without spending the normal budget; server errors and timeouts retried with backoff and jitter; permanent and malformed responses never retried); one account cannot take all worker capacity and a throttled account recovers by itself when its limit clears; no two workers work on the same profile at the same time; the timeout ordering is enforced and explained; a replayed job after its write is harmless; every step can be followed in the logs; and a repeatable two-account workload reports successful refreshes, attempts per successful refresh and the age of the oldest waiting job, before and after, together with a check of the stored data.

## Introduction
This spec makes the queue resilient and measurable. Decisions taken with the engineer: the handler setting (`broken` or `safe`) and a new queue-protection setting (`off` or `on`) are independent, so the report can show which change fixed which symptom; "before" means broken handler with protections off, "after" means correct handler with protections on, and the two mixed cases can also be run. The refresh job, the failure reason codes and the attempt rows come from the earlier specs and are extended here.

## Boundary Context
- **In scope**: classification of failures; retries, backoff, `Retry-After` and randomized release; retry budgets; per-account protection and recovery; one-worker-per-profile guarantee; timeout ordering and its explanation; replay after the write; log and attempt-row detail for failure and recovery; the queue-protection setting; the repeatable workload, its metrics and the recorded before/after comparison; failing-first tests.
- **Out of scope**: the 50-million-jobs-a-day analysis, README, AI.md and publishing (spec 5); a dashboard or API; changing the data rules of spec `protect-the-data` (validation, revision ordering, schedule); real upstream calls.
- **Adjacent expectations**: spec `protect-the-data` supplies the correct handler, the failure reason codes, the unique job per profile and the schedule; spec `incident-simulation` supplies the simulated upstream with per-account scenarios and rate-limit headers. The simulated upstream must serve the workload's profiles with the same fixtures as the baseline profile. Workers do not reload settings by themselves: after changing a setting the queue workers must be restarted, and the evidence must show which settings the worker really used.
- **Known limit**: a local workload with small numbers does not prove behaviour under production load or a real worker crash; the evidence must say so.

## Requirements

### Requirement 1: Failure classes
**Objective:** As the engineer, I want every failed attempt put into a class that decides what happens next, so that rate limits, timeouts, server errors and permanent failures are not treated alike.

#### Acceptance Criteria
1. When an attempt fails, the Service shall assign it exactly one class: rate limited, temporary, or permanent.
2. The Service shall treat an HTTP 429 as rate limited.
3. The Service shall treat an HTTP 5xx, an HTTP 408 and the absence of a response (timeout or connection failure) as temporary, and shall record a timeout as an unknown outcome, never as a success.
4. The Service shall treat any other HTTP 4xx (including `account_not_found`), an invalid or malformed response body and a response over the size limit as permanent.
5. When an attempt is recorded, the Service shall store its class, the decision taken (retry, release, give up) and the delay chosen, next to the failure reason code that already exists.
6. When an attempt is recorded, the Service shall also store when the job was ready to run and when the attempt started, so that the waiting time of every attempt can be computed from stored data and not from sampling.
7. When an attempt is put back for later without reaching the upstream (account cooling, account limit, profile busy), the Service shall record it as a held attempt with its reason, and shall not count it as an upstream attempt.
8. The Service shall record, for every attempt, both the queue's delivery number and the number of the real request against the upstream, and shall log both, so that held deliveries are not mistaken for requests.

### Requirement 2: Retries for temporary failures
**Objective:** As the engineer, I want temporary failures retried a limited number of times with backoff, so that a short upstream problem heals without flooding the upstream.

#### Acceptance Criteria
1. When an attempt fails with a temporary failure and the temporary-failure budget is not spent, the Service shall schedule another attempt for the same job after a delay that grows exponentially with each attempt and includes random jitter.
2. The Service shall bound the delay of every retry by a configured maximum.
3. The Service shall limit the number of attempts spent on temporary failures to a configured finite budget.
4. When the temporary-failure budget is spent, the Service shall end the job as failed and shall record the last failure reason.
5. When a retried attempt succeeds, the Service shall record the success, leave earlier failures in the history and complete the job.
6. When an earlier attempt ended with an unknown outcome (timeout) and a later attempt returns data, the Service shall apply the revision rule of spec `protect-the-data`, so that an older answer arriving through a retry cannot overwrite newer data.

### Requirement 3: Rate limits
**Objective:** As the engineer, I want a 429 to put the work back for a randomized or announced delay without using up the normal retry budget, so that a throttled account recovers instead of failing.

#### Acceptance Criteria
1. When an attempt fails with a rate-limited response that carries a valid `Retry-After` (a number of seconds or an HTTP date), the Service shall release the job for that long, bounded by a configured maximum, plus a short random spread, and never for less than the announced time.
2. When an attempt fails with a rate-limited response whose `Retry-After` is absent, empty, negative or not understood, the Service shall ignore it and release the job for a randomized delay within a configured range.
3. When a job is released because of a rate limit, the Service shall not count that attempt against the temporary-failure budget.
4. The Service shall draw every random delay from a source that tests can replace with a fixed sequence, so that the bounds of the randomized delays can be tested exactly.
5. The Service shall limit the number of rate-limit releases of a job to a configured finite number.
6. When the rate-limit releases are spent, the Service shall end the job as failed with a reason that tells it apart from a temporary failure.
7. When a response carries rate-limit headers, the Service shall log both values for the attempt.

### Requirement 4: One attempt per profile at a time
**Objective:** As the engineer, I want a guarantee that two workers never work on the same profile at the same time, so that a long attempt is not processed twice.

#### Acceptance Criteria
1. While a refresh of a profile is queued, waiting for a retry, or running, the Service shall not queue another refresh for that profile.
2. While an attempt for a profile is running, if a second attempt for the same profile (for example a job delivered again by the queue) reaches a worker, then the Service shall not run it concurrently and shall put it back for later without counting it against any retry budget.
3. The Service shall keep the protection of criterion 1 for the whole time a refresh can stay pending, including all retry and rate-limit delays, and shall release it on its own after that time if a worker dies.
4. The Service shall derive the lifetime of that protection from the retry and rate-limit budgets (their number of attempts, their longest delays including the queue's redelivery time after a timed-out attempt, and the attempt duration, plus a margin that also covers the time a job waits in the queue), and an automated test shall fail if the budgets are changed so that the protection becomes shorter than the longest possible pending time.
5. The Service shall give every job a maximum pending time, equal to that longest possible time; when it passes, the job shall end as failed with a reason that names it.
6. When an attempt is put back because another attempt of the same profile is running, because its account is cooling or because its account is at its limit, the Service shall not spend any retry budget; these holds shall be bounded only by the maximum pending time.
7. While an attempt is running, the Service shall keep the exclusive right to run that profile for longer than the job timeout and shorter than the queue redelivery time, so that a live job keeps it and a dead worker loses it before its job is delivered again.

### Requirement 5: Account isolation and recovery
**Objective:** As the engineer, I want one throttled or busy account unable to take all worker capacity, so that other accounts keep refreshing and the throttled one recovers by itself.

#### Acceptance Criteria
1. When an account receives a rate-limited response, the Service shall hold back every request for that account for a cooling period (the announced or randomized delay) and shall not send upstream requests for it during that time.
2. While an account is cooling, the Service shall not keep a worker busy with that account's jobs: they shall be put back for later and the worker shall take other work.
3. The Service shall limit the number of simultaneous attempts for any single account to a configured number lower than the total worker capacity, and the evidence shall state both numbers (the configured maximum number of worker processes and the per-account limit).
4. While one account is rate limited, the Service shall keep refreshing the profiles of other accounts, and the oldest ready job of those accounts shall not wait longer than the evidence run's recorded bound.
5. When the rate limit of an account clears, the Service shall resume that account's refreshes without manual action and shall refresh the pending profiles of that account.
6. The Service shall keep cooling, concurrency and rate-limit state per account, shared by all workers, and shall not store credentials or personal data in it.
7. The Service shall state in the evidence that two jobs of one account can pass the cooling check at the same moment, so that up to the per-account limit minus one extra requests can reach the upstream during a burst.
8. When an account stops cooling, the Service shall spread the return of that account's held jobs over a short random interval, so that they do not all reach the upstream in the same second.

### Requirement 6: Queue protection setting
**Objective:** As the engineer, I want the queue protections switchable independently from the handler, so that the before and after report can show which change fixed which symptom.

#### Acceptance Criteria
1. The Service shall provide a queue-protection setting with the values off and on, independent of the handler setting.
2. While protection is off, the Service shall behave as before this spec: one attempt per job, no classification-based retry, no account cooling, no per-account limit and no exclusive run per profile; the data protections of spec `protect-the-data` (validation, revision order, one queued job per profile) stay active, because they belong to the handler and to the job, not to this setting.
3. If the queue-protection setting is absent, then the Service shall use on.
4. If the queue-protection setting holds an unknown value, then the Service shall refuse to process refreshes and name the setting in the error.
5. When an attempt is recorded, the Service shall store which protection mode and which handler processed it.
6. If the handler a worker used differs from the one the workload command is configured for, then the workload command shall warn and name the commands that restart the workers and the scheduler.
7. The Service shall read the protection mode once, when a job is dispatched, and shall store it in the job, and the worker shall follow that mode for the whole life of that job, so that a job is never run under a different mode than the one it was dispatched with.

### Requirement 7: Timeout ordering
**Objective:** As the engineer, I want the HTTP timeout, job timeout, worker timeout and queue redelivery time in a safe order with concrete values, so that a running attempt is never handed to a second worker.

#### Acceptance Criteria
1. The Service shall be configured so that the HTTP timeout is shorter than the job timeout, the job timeout is shorter than the worker timeout, and the worker timeout is shorter than the queue redelivery time (`retry_after`), with the concrete values stated in the evidence.
2. If these values are changed so that the order no longer holds, then an automated test shall fail and name the values that break it.
3. When a job exceeds its own timeout, the worker process is stopped before the job can record anything; the Service shall recognise that attempt as a failed attempt with unknown outcome when the job is next delivered, and shall apply the temporary-failure rules to it from then on.
4. The evidence shall explain, for each pair of neighbouring values, what happens if their order is reversed, how long it takes for a timed-out job to be delivered again (a delay that is different from the retry delays of Requirement 2), and how the Service avoids two workers processing the same long-running attempt.
5. The automated order test shall check the timeout that the job itself declares and not only the worker's default, because the job's own timeout is the one that applies, and shall check that the exclusive-run time of Requirement 4 sits between the job timeout and the queue redelivery time.
6. The Service shall verify that the process-control extension the workers need for job timeouts is present in the worker container, and the evidence shall show the result.
7. The evidence shall say that the HTTP timeout normally ends a slow attempt long before the job timeout does, so that the job timeout acts as a backstop.
8. The Service shall produce the timeout evidence with temporary settings, given to the processes that read them (the job's own timeout is stored when the job is dispatched and the redelivery time is read by the worker) and not stored in the repository, and the evidence shall show, afterwards, the order test and the queue check passing with the normal values.

### Requirement 8: Replay after the write
**Objective:** As the engineer, I want to show what happens when a worker dies after writing to the database but before acknowledging the job, so that a redelivered job cannot corrupt data.

#### Acceptance Criteria
1. The Service shall provide a repeatable way to run the same job again after its database write was committed.
2. When a job is replayed after its write, the Service shall leave the profile's likes, revision and fields as they were and shall record the replay as a confirmation or a discard.
3. When a job is replayed after its write, the Service shall not create a second profile.
4. The evidence shall state what this local replay proves and what it does not prove about a real worker crash.

### Requirement 9: Follow a failure and its recovery
**Objective:** As the engineer, I want the logs and attempt records to let me follow one account, profile, job and attempt through a failure and its recovery, so that I can investigate a new symptom live.

#### Acceptance Criteria
1. When a retry, a release, a cooling period or a give-up decision happens, the Service shall write a log entry with the account, profile, job id, attempt number, failure class, reason code, decision and delay.
2. When an account starts and stops cooling, the Service shall write a log entry for each event with the account and the length of the period.
3. The Service shall not write secrets, credentials, personal data or response bodies to logs or attempt records.
4. The workload evidence shall include the ordered trail of one throttled profile from its first rate-limited attempt to its recovery, built from the recorded attempts.

### Requirement 10: Repeatable workload
**Objective:** As the engineer, I want one command that creates the same two-account load every time, so that the before and after runs are comparable.

#### Acceptance Criteria
1. The Service shall provide a command that runs a workload with at least two accounts: one whose requests are rate limited for a burst of a configured length and then clear, and one that always receives valid responses.
2. The workload shall go through the real queue, the real workers and the real HTTP path to the simulated upstream.
3. The workload shall use small configured numbers of profiles, jobs, delays and burst length that finish quickly on a developer machine, and shall record those numbers in its output.
4. When the workload starts, the Service shall put every workload profile in a known starting state (last valid likes 120,000, revision 10) and clear the scenario and counter state of the simulated upstream, and the cooling, concurrency, run-lock and unique-job state of the workload's accounts and profiles.
5. When the workload ends or the wait limit is reached, the Service shall report which jobs did not finish.
6. The workload shall not call any real external host.
7. The simulated upstream shall offer a rate-limited scenario that sends `Retry-After` and one that does not, and the workload shall be able to use either.
8. The simulated upstream shall answer the workload's profiles with the same fixtures as the baseline profile.
9. The workload may add a configured delay to the rate-limited responses, to model an upstream that is slow while it throttles; when it does, the delay shall be recorded in the output.
10. If the queue still holds any job when a workload starts (ready, delayed or reserved), then the Service shall refuse to run and name the command that empties the queue, because a job keeps the mode it was dispatched with and would pollute the new run.
11. The Service shall give every workload run an identifier, store it on the attempts of the jobs that run dispatched, and compute the report only from the attempts of that identifier.

### Requirement 11: Before and after metrics
**Objective:** As the engineer, I want the same workload measured before and after, so that I can show what the change achieved with numbers and with the stored data.

#### Acceptance Criteria
1. The workload report shall give, per account and in total: jobs dispatched, jobs completed, jobs failed, upstream attempts made, held attempts, upstream requests received by the simulated upstream, refreshes the system recorded as successful, and refreshes that left the profile with the expected data.
2. The workload report shall give attempts per successful refresh (using the refreshes that left the expected data), and shall state when it cannot be computed.
3. The workload report shall give the waiting time of the jobs that were ready to run, computed from the stored ready and start times of the attempts, as its peak during the run and per account; for jobs that never started it shall use their age at the end of the run; and it shall give the number of jobs deliberately delayed for retry, counted separately, together with the drain time, the recovery time and the list of unfinished jobs, which must be read together.
4. The workload report shall give the time to drain the queue and, for the throttled account, the time from the end of the burst to its recovery.
5. After the run, the workload report shall check the stored data of every workload profile against the expected likes and revision, list any that differ, and state how many profiles are damaged (the before run is expected to show damaged profiles and the after run none).
6. The workload report shall be saved with its date, the handler and protection mode seen in the worker's attempts, the source commit, the workload numbers and the timeout values.
7. The workload report shall compare the upstream attempts counted from the stored rows with the requests counted by the simulated upstream and flag any difference.
8. The recorded evidence shall contain the report of the before run (broken handler, protection off) and of the after run (correct handler, protection on) side by side, and shall say that a small local workload does not prove production behaviour.

### Requirement 12: Failing-first evidence
**Objective:** As the engineer, I want the queue rules proven by tests that fail before the fix, so that the changes are not a matter of opinion.

#### Acceptance Criteria
1. The Service shall have tests, written before the queue changes, for failure classification, the temporary-failure budget and backoff bounds, `Retry-After` handling, the randomized rate-limit delay, the separate rate-limit budget, permanent failures not being retried, cooling and per-account concurrency, one attempt per profile, the timeout ordering and replay after the write.
2. The tests shall run against the behaviour of spec `protect-the-data` before the queue changes, shall be seen failing for the right reason, and their failing output shall be saved as evidence; a test that protects behaviour that already exists and passes from the start shall be marked in the evidence as a guard, with the reason.
3. The tests shall run without waiting on real delays, using fake queue interactions to check the delay a job is put back for and a replaceable random source for the jitter bounds.
4. When the queue changes are in place, the same tests shall pass and the passing output shall be saved.
