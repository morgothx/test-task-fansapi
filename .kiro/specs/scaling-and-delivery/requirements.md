# Requirements Document

## Project Description (Input)
Who has the problem: Camilo, who must hand in a take-home for a Technical Support Engineer role and then, on a 30-minute call, reproduce the failure live and explain every decision, including AI-generated code. Current situation: the incident is reproduced (spec `incident-simulation`), the data is protected (spec `protect-the-data`), and the queue recovers and is measured (spec `keep-the-queue-moving`), but nothing a reviewer reads first exists yet: there is no README, no AI.md, no scaling explanation for 50 million jobs a day, no production image, no Docker Hub compose file, and no submission zip. What should change: the work becomes deliverable and defensible. A README explains the failure, the evidence, the fix, the before/after numbers, the limits, the time spent and a production plan; the 50M-jobs-a-day question is answered with numbers and stated assumptions; AI.md says honestly what the AI did and what was checked; a production image and `docker-compose.hub.yml` let a reviewer run the published image; and `Camilo_Castro.zip` plus the public repository contain exactly what should be shared, and nothing secret.

## Introduction
This spec produces the documents and the delivery package and checks that everything in them is true. It adds no behaviour to the data or queue rules. Decisions taken with the engineer (the requirements were approved with the engineer's additions on 2026-12-23): README and AI.md are written in English; the scaling explanation is a section of the README (not a separate file); the Docker Hub account does not exist yet, so the published image name is a placeholder the engineer replaces, and the engineer, not the assistant, creates the account, logs in and pushes. The assistant never pushes to GitHub or Docker Hub.

## Boundary Context
- **In scope**: README; the 50M-jobs-a-day explanation; the production plan (first 15 minutes, rollout, rollback criteria, recovery check); AI.md; a production image stage; `docker-compose.hub.yml`; the submission zip and its contents rule; the repository's public-readiness (no secrets, ignore rules, license decision left to the engineer); a final consistency check that every claim in the documents matches stored evidence; CI keeps passing.
- **Out of scope**: changes to data rules, retry policy, holds, workload or metrics (specs 3 and 4); a real Docker Hub push, GitHub push or Docker Hub account creation (the engineer does them); real upstream calls; a benchmark at production volume (the explanation must say it was not measured); a dashboard.
- **Adjacent expectations**: earlier specs supply the evidence files in `docs/evidence/`, the Makefile targets, `scripts/workload.sh`, the `FANSAPI_HANDLER` and `FANSAPI_QUEUE_PROTECTION` settings and the commands `incident:reproduce`, `fansapi:check-queue`, `incident:replay`, `workload:run` and `workload:compare`. The notes folder (`notes/`) stays out of Git and out of the zip; its time log, AI log and defense notes are sources, not deliverables. Known limits from earlier specs (migrations run at container start; Retry-After above the cap is clamped; one run per workload case; the job timeout does not interrupt a call blocked in cURL; the replay does not kill a process) are stated in the README, not hidden.

## Requirements

### Requirement 1: README for a reviewer
**Objective:** As a reviewer, I want one README that tells me what failed, how to see it, what was changed and what the numbers are, so that I can check the work without asking.

#### Acceptance Criteria
1. The README shall start with what the project is, what the incident was (symptom, cause, effect on stored data) and how to reproduce it with one command.
2. The README shall give the commands to start the stack, run the tests and run the workload, both as `make` targets and as the equivalent `docker compose` commands, and shall say which ports and services start.
3. The README shall describe the fix in two parts (protecting the data; keeping the queue moving) and the settings that choose between the broken and the correct behaviour, including the need to restart workers and scheduler after a change.
4. The README shall present the before, mixed and after workload figures (successful refreshes, attempts per successful refresh, oldest waiting job age, damaged profiles, recovery time) taken from the stored evidence files, and shall say which switch changed which figure.
5. The README shall list the evidence files by name and say what each one shows.
6. The README shall state the limits honestly: what the local tests and workload do not prove, the single run per case, the known behaviours listed in this spec's boundary, that migrations run at container start, and anything not measured.
7. The README shall state the time actually spent per piece of work, taken from the engineer's own log, and shall mark any figure the engineer has not confirmed.
8. The README shall explain, in plain terms, the relation between the HTTP timeout, the job timeout, the worker (supervisor) timeout and Redis `retry_after`, and why they are ordered as they are, referring to the recorded trace for the job timeout.
9. The README shall open with a summary of at most ten lines (what failed, one command to see it, and the three-column before/mixed/after table), followed by a table of contents; the rest of the README shall follow below it.
10. If a statement in the README cannot be backed by a stored file, a test or a command a reviewer can run, then the README shall not make it as a fact.

### Requirement 2: Production plan
**Objective:** As a Technical Support Engineer, I want a plan for the first minutes of a real incident of this kind, so that the response is ordered and reversible.

#### Acceptance Criteria
1. The README shall contain a plan for the first 15 minutes after the alert: what to look at first, in which order, with which commands or log fields, and what to decide at the end.
2. The README shall describe how the fix is rolled out in steps (including how the queue-protection and handler settings allow a partial or reversible rollout) and what is checked between steps.
3. The README shall state rollback criteria as observable conditions (for example a damaged-profile count above zero, a growing oldest-waiting-job age, an error rate), each with the action it triggers.
4. The README shall describe how to check that the system has recovered, including the stored-data check and the queue-age check, and how long to watch before declaring the incident closed.
5. The plan shall include communication: who is told and when (the on-call peer and the owner of the affected accounts), what the affected customer is told (what is wrong, what is not affected, what is being done, what to expect, said without internal detail), and how often updates are given until the incident is closed.
6. The plan shall say how to follow one account, profile, job and attempt through the logs without exposing secrets or response bodies.

### Requirement 3: Fifty million jobs a day
**Objective:** As the engineer, I want a reasoned answer to "what changes at 50 million jobs a day", so that I can defend scaling decisions on the call.

#### Acceptance Criteria
1. The README shall state the arithmetic: 50,000,000 jobs a day is about 579 jobs a second on average, and shall state the assumption used for peaks (labelled as an assumption) and the resulting worker count from an explicit time per job.
2. The explanation shall identify the first limits that would be hit (queue store, database writes per refresh and per attempt row, the connection count, worker processes, the upstream rate limits, the log volume, the dispatch side, the rotation of held attempts and the number of live uniqueness keys) and say, for each, why it matters and how it would be measured.
3. The explanation shall say what keeps one throttled account from occupying capacity at that scale (the per-account limit and cooling already built) and what would have to change (for example per-account queues or sharding of workers) and why.
4. The explanation shall say what would change in the data store and the attempt table at that volume (retention of attempt rows, partitioning, indexes, write batching) without claiming any of it was built or measured.
5. The explanation shall compute the number of concurrent workers with Little's law (arrival rate multiplied by time per job) from an explicit time per job and an explicit peak factor, both labelled as assumptions, shall say that this work waits on the network so the figure counts processes waiting, shall state the memory cost per worker process as an assumption to measure, and shall present concurrent HTTP clients per process as a proposal.
6. The explanation shall cover the dispatch side: how many profiles per minute the scheduler would have to find and dispatch at that volume (about 35,000), and that this needs an indexed selection of due profiles taken in batches, presented as a proposal.
7. The explanation shall quantify the rotation of held attempts (how many held rows and queue operations each throttled account produces per minute at the recorded settings, scaled to the scenario, with the assumptions named) and the number of uniqueness keys alive at once (arrival rate multiplied by the 720-second lock lifetime, about 417,000), and shall say what each means for Redis memory and database writes.
8. The explanation shall treat the upstream's documented shared limit per team or workspace (the plan limits per minute, taken from the vendor documentation and cited) as the likely global ceiling: it shall compute the requests per minute implied by the scenario (about 34,700), compare them with the documented plan limits, and propose, as untested, a workspace-wide token budget in front of the per-account controls, with what it would protect and how it would be measured.
9. The explanation shall relate the scenario to the upstream's documented cached profile responses and the `fresh` option (a cached answer costs no credit but still counts against the rate limit), and shall say what that implies for how often the service should ask for a fresh answer.
10. The explanation shall name the likely bottleneck of this solution, the evidence that would confirm it, and the first change to make, in that order.
11. The explanation shall distinguish what was built and tested here from what is a proposal, and shall mark every proposal as untested.
12. The explanation shall say which numbers are measured in this repository (taken from the evidence files) and which are assumptions.
13. If the engineer is asked about a figure not backed by a measurement, the documents shall already say it is an assumption.
14. The explanation shall draw the conclusion that, with the shared upstream limit several times above the largest documented plan, more workers cannot raise throughput, so the first change is to reduce and prioritise demand (refresh according to how often a profile changes, ask for fresh data only when needed because it costs credits, discuss a higher plan with the upstream vendor), and only then to scale the infrastructure; it shall not propose spreading the load over several workspaces to avoid the limit.
15. The explanation shall show how the worker count changes with the time per job (at least 0.2, 0.5, 1 and 2 seconds) beside the time measured locally, and shall say that the measured time comes from a simulated upstream and says nothing about the real one.

### Requirement 4: AI.md
**Objective:** As a reviewer, I want an honest account of how the AI was used, so that I can judge what the engineer understands.

#### Acceptance Criteria
1. AI.md shall say which tools were used and for which kinds of work (specs, code, tests, documents, review).
2. AI.md shall list the concrete cases in which a suggestion was wrong, rejected, corrected or not verifiable, drawn from the engineer's AI log, each with what was done about it.
3. AI.md shall say what was checked independently (vendor source, official documents, a spike, a recorded test run) and what was taken on trust.
4. AI.md shall say which parts the engineer wrote or decided themself and which were generated, without claiming more understanding than the engineer has confirmed.
5. AI.md shall not contain secrets, personal data other than the engineer's name as author, or text copied from private conversations.
6. When the engineer has not confirmed a statement about their own role, AI.md shall mark it for the engineer to confirm before submission.

### Requirement 5: Production image and Docker Hub compose file
**Objective:** As a reviewer, I want to run the published image with one command and no secrets baked in, so that I can try the service without building it.

#### Acceptance Criteria
1. The Dockerfile shall provide a production stage that contains the application code and production dependencies only (no test code, no development dependencies, no `.env`, no notes), runs as a non-root user, and has a health check.
2. The production image shall contain no secret, key, password or personal data, and shall read every environment-specific value at runtime.
3. The repository shall contain `docker-compose.hub.yml`, which starts the service, the queue worker, the scheduler, the database and Redis from an image name that the engineer replaces (placeholder shown in the README), and shall start with one command and an environment file made from `.env.example`.
4. When the stack from `docker-compose.hub.yml` is started from a locally built production image, the service shall become healthy, migrate its database at start (documented as a known limit), and complete one profile refresh through the queue, which the evidence shall show.
5. The README shall give the exact commands to build, tag and push the image, and shall say that the engineer performs the push after creating the Docker Hub account.
6. The development workflow (`make up`, `make test`, CI) shall keep working unchanged.
7. If the image name placeholder is still present, then the README shall say so in a visible place and the compose file shall fail clearly instead of pulling an unknown image.
8. The production image shall have the simulated upstream switched off by default, so that its routes are not served; `docker-compose.hub.yml` shall switch it on explicitly, and the README shall say that it does, why (the exercise's upstream is simulated) and that a real deployment would leave it off. While it is off, a request to a simulated-upstream route shall be answered as not found.
9. When the application key is missing, the stack from `docker-compose.hub.yml` shall fail to start with a message naming the missing value, and the README shall give the exact command that generates a key before the first start.
10. Only one service (the web application) shall run the database migrations at start; the queue worker and the scheduler shall wait until that service is healthy.
11. The production image shall run as a non-root user and shall still serve on its port, using a port above 1023 or a capability, whichever the FrankenPHP documentation supports, verified against that documentation and by starting the container.
12. The published image shall be built for both linux/amd64 and linux/arm64 with Docker buildx, and the README shall give the command; the arm64 emulation shall be tried before it is given up, and if the engineer's machine still cannot build both, the README shall say which was built and which was not.
13. The production image shall contain what the queue worker needs (the process-control, POSIX and Redis extensions), and running `fansapi:check-queue` inside a container started from it shall be stored as evidence.
14. The image shall carry a version tag (not only `latest`), and the digest of the image built and tested here shall be stored in the evidence, so that the README points at an exact, verifiable image.
15. The README shall say that the image contains no tests, that the tests run from the repository or the zip, and which commands can be run from the image with `docker compose exec`.
16. In the production image the application logs shall go to the container's error output so that `docker compose logs` shows them, never to a file inside the container.
17. The user of the production image shall have a fixed identifier (1000), not the identifier of whoever builds it.

### Requirement 6: Submission zip and public repository
**Objective:** As the engineer, I want the zip and the public repository to contain what should be shared and nothing else, so that nothing private leaks and a reviewer can run it.

#### Acceptance Criteria
1. The delivery shall include a script or command that builds `Camilo_Castro.zip` from tracked files only, excluding `vendor`, `node_modules`, `.env`, `notes/`, caches and logs, and that contains the README, AI.md, `docker-compose.hub.yml`, the evidence files and the specs.
2. When the zip is unpacked in an empty directory, the stack shall start and the test suite shall pass using only the README's commands, which the evidence shall show.
3. Before the zip is built, a scan of the tracked files, of the Git history and of the zip with gitleaks run through Docker shall report no secret-like value (keys, tokens, passwords other than the documented local defaults), and its output shall be stored. The documented local defaults shall be allowed one by one in a gitleaks configuration file, never by disabling a rule; if the scan finds anything real in the history, then the engineer shall be told before the repository is made public.
4. The repository's ignore rules shall keep `.env`, `notes/`, `.worktrees/`, vendor and build output out of Git, and the repository shall have no tracked file that is only a working note.
5. The Git history shall carry no AI attribution trailer in commit messages (the engineer's rule), checked by a command whose result is stored.
6. The engineer's AI-tool files (project instructions, tool configuration, Laravel Boost files) shall each be reviewed and either included in the repository as evidence of how the AI was used, or excluded by an ignore rule, with the decision written down; none shall contain a local path, a token or personal data.
7. The text of the original exercise shall not be copied into the tracked files: a search for its distinctive phrases in the tracked files, the specs included, shall be run and its result stored; a short quotation needed to explain a decision shall be marked as a quotation.
8. If any check in this requirement fails, then the engineer shall be told which file or commit failed before anything is shared.

### Requirement 7: Consistency of the delivered documents
**Objective:** As the engineer, I want every number and claim in the documents checked against the stored evidence, so that I can defend them live.

#### Acceptance Criteria
1. Every figure quoted in the README (test counts, workload figures, timings, budgets such as the 660 s window and the 720 s lock) shall match the evidence file or the configuration it comes from, checked by a reproducible comparison.
2. The latest test run stored in `docs/evidence/` shall be recorded from the final state of the repository.
3. The documents shall name the commands used to reproduce the incident, the replay and the workload, and each named command shall exist and run.
4. When the final state is pushed by the engineer, the GitHub Actions run shall be checked and its result recorded; if it cannot be checked by the assistant, then the documents shall not claim it passes.
5. The documents shall contain a short list of the questions most likely to be asked on the call, with pointers to the files that answer them, kept outside the zip (in the engineer's notes).

### Requirement 8: Coverage of the original exercise
**Objective:** As the engineer, I want proof that the submission answers everything the exercise asked, so that nothing is missed before it is sent.

#### Acceptance Criteria
1. The engineer's notes shall contain a checklist that lists every question, required item and deliverable of the original exercise (kept in the engineer's notes, outside Git and the zip) and, for each, the README section, file, test or command that answers it.
2. The checklist shall have no item without an answer; an item the work does not answer shall be marked as unfinished with the reason, and the README shall say so in its limits.
3. The exercise asks for an emailed download link to the zip (not an attachment); the checklist shall say so, and the zip's name shall be the one the engineer was told to use. The checklist shall include the items about the submission itself: the zip with source, lockfiles, setup instructions, fixtures, regression tests and a short README; the production plan; AI.md; and that the download link is sent by the engineer by email to the address given in the exercise.
4. The checklist shall include the topics the exercise says the call will cover (reproduce one failure and explain the fix, investigate a new symptom, an undocumented integration, a production incident), pointing to the notes that prepare each; the notes shall say where the work does not cover a topic.
