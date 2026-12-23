# Requirements Document

## Project Description (Input)
Foundation for the FansAPI take-home exercise (a Laravel profile-fetch service used to reproduce and fix an upstream incident). Who has the problem: Camilo, who must deliver a reproducible, defensible submission and explain every piece live. Current situation: empty repository; host has PHP 8.3, so nothing may depend on the host toolchain. What should change: a Docker-only Laravel 13 project on PHP 8.5.14 (FrankenPHP classic mode, pinned tag `dunglas/frankenphp:1.14.2-php8.5.14-trixie`, modelled on `../docket`), with Laravel Boost, PostgreSQL, Redis, Horizon, Scout (database driver) and Pest; Compose services app, horizon, scheduler, postgres and redis; one command to start everything, one command to run tests; GitHub Actions running tests on push. Specs live in `.kiro/specs/` and ship in the repo and zip as design evidence; `notes/` is private (never in Git, zip or image).

## Introduction
This spec delivers the runnable skeleton that the other four specs build on: an empty-but-working Laravel 13 application, its local runtime, its test runner and its CI. It contains no profile, refresh or upstream logic.

## Boundary Context
- **In scope**: the application skeleton and its locked dependencies; the local multi-service runtime; start and test commands; CI on push; AI-assistant guidance for Laravel (Boost); configuration hygiene (no secrets committed); the initial time log and AI log.
- **Out of scope**: profiles, jobs, fake upstream, data rules, retries, rate limiting, workload, README/AI.md, Docker Hub publishing and the submission zip (specs 2 to 5).
- **Known limit (document in README)**: migrations run automatically at start, so a container started from the published image also migrates on boot; acceptable for this exercise, not for production.
- **Time box**: this spec should take 45 to 60 minutes; the scored work is in spec 3.
- **Adjacent expectations**: later specs rely on a worker process that runs queued jobs, a scheduler process that runs scheduled tasks, a relational database, a key-value store, and a test suite that can use them. This spec does not define queue, retry or timeout behaviour.

## Requirements

### Requirement 1: Pinned, patched runtime
**Objective:** As the engineer, I want the application to run on an exact, current, patched PHP release, so that the submission is reproducible and not exposed to known runtime advisories.

#### Acceptance Criteria
1. The Setup shall run the application on PHP 8.5.14 from the exact pinned image tag `dunglas/frankenphp:1.14.2-php8.5.14-trixie`, never a floating tag.
2. The Setup shall serve HTTP in FrankenPHP classic mode, not worker mode.
3. The Setup shall declare the PHP platform version in the dependency manifest so dependencies resolve for the container runtime and not for the host PHP.
4. If dependency resolution fails on the pinned PHP version, then the Setup shall report the failing package and the choice made (lower package, different tag or documented exception) in `notes/ai-log.md`.
5. The Setup shall record in `notes/ai-log.md` that PHP 8.5.14 is the 17 December 2026 security release (8.6.1 was tried first and dropped, see design), with the source used to verify it (php.net ChangeLog-8), and that the two Apache-module fixes in it do not apply to FrankenPHP.
6. Before building on the pinned image tag, the Setup shall verify that the tag can be pulled.

### Requirement 2: Docker-only toolchain
**Objective:** As the engineer, I want every command to run in containers, so that the host PHP 8.3 never influences results.

#### Acceptance Criteria
1. The Setup shall provide a Laravel 13 application with dependency lockfiles committed.
2. The Setup shall not require PHP or Composer on the host to build, run or test the project.
3. When the engineer runs a documented one-liner, the Setup shall execute Composer, Artisan and Pest inside the application container.

### Requirement 3: One-command start
**Objective:** As a reviewer, I want one command to bring up the whole stack, so that I can reproduce the exercise without manual steps.

#### Acceptance Criteria
1. When the start command is run on a clean checkout with Docker available, the Setup shall start the web application, the queue worker supervisor (Horizon), the scheduler, PostgreSQL and Redis.
2. When the stack starts, the Setup shall create the application key if missing and apply database migrations without manual steps.
3. While the stack is running, the Setup shall expose a health endpoint that returns success only when the application can reach PostgreSQL and Redis.
4. If PostgreSQL or Redis is unavailable at start, then the Setup shall wait for it to become healthy before starting the dependent services, and shall not report the stack as ready until it is.
5. When a second start is run on an existing stack, the Setup shall keep stored data and not fail.
6. The Setup shall run the web application, Horizon and the scheduler as separate services so each can be restarted and observed independently.

### Requirement 4: One-command tests
**Objective:** As the engineer, I want one command that runs the whole test suite, so that regressions and evidence are cheap to produce.

#### Acceptance Criteria
1. When the test command is run, the Setup shall run the Pest suite against a database separate from the development data and exit non-zero on any failure.
2. The Setup shall include a smoke test proving the application boots and its health endpoint responds.
3. The Setup shall provide a way to save the test output to a file for use as submission evidence.
4. While tests run, the Setup shall not touch development data.

### Requirement 5: Queue and search foundations present
**Objective:** As the engineer, I want Horizon, Redis queues and Scout installed and configured, so that later specs build on them without rework.

#### Acceptance Criteria
1. The Setup shall use Redis as the queue backend and run Horizon as the worker supervisor.
2. The Setup shall configure Scout with the database driver.
3. When Horizon is running, the Setup shall let the engineer confirm from the command line that workers are active.
4. Where the Horizon dashboard is reachable, the Setup shall restrict it so it is not open to arbitrary users outside the local environment.

### Requirement 6: Continuous integration
**Objective:** As a reviewer, I want tests to run automatically on every push, so that the repository shows its own evidence.

#### Acceptance Criteria
1. When code is pushed to the repository, the CI workflow shall run the test suite on PHP 8.5 with PostgreSQL and Redis available.
2. If any test fails, then the CI workflow shall report the run as failed.
3. The CI workflow shall pin third-party actions to immutable references.
4. The CI workflow shall fail on known security advisories in locked dependencies.

### Requirement 7: Configuration and secrets hygiene
**Objective:** As the engineer, I want no secrets in the repository or image, so that the submission and the published image are safe.

#### Acceptance Criteria
1. The Setup shall commit only a `.env.example` containing placeholders or non-secret local defaults, never a real `.env`.
2. The Setup shall exclude `.env`, `vendor` and `node_modules` from the repository, the submission and the image build context.
3. The Setup shall keep `notes/` out of Git (listed in `.gitignore`), the submission zip and the image build context.
4. The Setup shall include `.kiro/specs/` in the repository and the zip as design evidence, shall exclude `.kiro/` from the image build context, and the specs shall paraphrase the exercise and not copy it verbatim.
5. The Setup shall read all runtime configuration from environment variables.
6. If the application key is missing at start in a local environment, then the Setup shall generate it.
7. If a required variable is missing at start in a non-local environment, then the Setup shall fail with a message naming the variable.

### Requirement 8: Laravel Boost and working notes
**Objective:** As the engineer, I want version-correct Laravel guidance and a paper trail, so that AI-assisted work is grounded and explainable in the call.

#### Acceptance Criteria
1. The Setup shall install Laravel Boost and its installation shall be completed inside the container.
2. The Setup shall create `notes/time.md`, `notes/ai-log.md` and `notes/defense.md`, all untracked by Git.
3. When the spec completes, the Setup shall append to `notes/defense.md` in Spanish the key decisions, trade-offs, what could break and 3 to 5 likely interview questions with short answers.
4. When the spec completes, the Setup shall record the real time spent in `notes/time.md`.
