# Implementation Plan

Sequential (no parallel markers): the scope is small and every step builds the toolchain the next one needs. Never run `git commit` or `git push`; at each checkpoint propose a Conventional Commit message and wait.

- [x] 1. Container runtime foundation
- [x] 1.1 Verify the pinned image and define the runtime image
  - Pull `dunglas/frankenphp:1.14.2-php8.5.14-trixie` first; 8.6.1 was tried and dropped (no pecl in its image), recorded in the ai-log
  - Define the image stages (base with required PHP extensions and non-root user matching the host UID, vendor, development), classic-mode web server config and PHP ini
  - Done when the image builds and `php -v` inside it prints 8.5.14 and the web server config has no worker block
  - _Requirements: 1.1, 1.2, 1.6, 2.2_
- [x] 1.2 Create the Laravel 13 skeleton inside the container
  - Run Composer in the container to create the project into the existing repository without clobbering `.gitignore`, `.kiro/` or `notes/`
  - Set the PHP platform pin and remove frontend scaffolding that has no build step; make `/` return a minimal response
  - Done when `composer.lock` is committed-ready, resolves on 8.5.14, and `php artisan about` runs in the container
  - _Requirements: 1.3, 1.4, 2.1, 2.3_
- [x] 1.3 Define environment files and ignore rules
  - Write `.env.example` with non-secret local defaults (Postgres, Redis, queue, Scout, test settings) and a `.dockerignore` that keeps `.env`, vendor, notes, `.kiro` and `.git` out of the build context
  - Done when `git status` shows no `.env`, `notes/` or vendor, and `.env.example` contains no real secret
  - _Requirements: 7.1, 7.2, 7.3, 7.4, 7.5_

- [x] 2. Compose stack and one-command start
- [x] 2.1 Compose services, entrypoint and health endpoint
  - Define app, horizon, scheduler, PostgreSQL and Redis with healthchecks, `depends_on` on healthy, and no `env_file` for the app containers
  - Write the entrypoint contract (key generation only in local, clear failure naming `APP_KEY` otherwise, optional migrations enabled only on the app service)
  - Write a failing health test first (200 when dependencies answer, 503 with the generic error body when the database is forced to fail), run it, then add the health endpoint
  - Done when `docker compose up -d --build --wait` reaches healthy on a clean checkout and `curl /health` returns 200
  - _Requirements: 1.2, 3.1, 3.2, 3.3, 3.4, 3.6, 7.6, 7.7_
- [x] 2.2 Makefile commands and restart safety
  - Add `up`, `down`, `test`, `test-evidence`, `shell`, `artisan` as thin wrappers over `docker compose`; `up` copies `.env.example` when `.env` is missing
  - Done when a second `make up` keeps stored data without error, and stopping Postgres makes `/health` return 503 until it returns
  - _Requirements: 2.3, 3.4, 3.5_

- [x] 3. Queue, search and Horizon foundations
- [x] 3.1 Redis queue, Horizon gate and Scout driver
  - Configure Redis as queue and cache backend, install and configure Horizon with a local-only dashboard gate, set Scout to the database driver
  - Done when `horizon:status` reports running inside the horizon service, and the dashboard gate denies access outside local in a test
  - _Requirements: 5.1, 5.2, 5.3, 5.4_

- [x] 4. Test infrastructure
- [x] 4.1 Pest, isolated test database and queue isolation
  - Install Pest with the Laravel plugin; configure a separate test database created idempotently on existing volumes, synchronous queue, Redis db 1 with its own prefix
  - Add tests asserting the active database is not the development one, the queue and Redis settings, queue connection `redis` and Scout driver `database` in the non-test configuration
  - Done when `make test` is green, exits non-zero when a test is made to fail, and leaves development data untouched
  - _Requirements: 4.1, 4.2, 4.4, 5.1, 5.2_
- [x] 4.2 Saved test evidence
  - `make test-evidence` writes the full output to the committed evidence folder
  - Done when the evidence file exists with the passing run
  - _Requirements: 4.3_

- [x] 5. Boost and CI
- [x] 5.1 Install Laravel Boost in the container
  - Require Boost as a dev dependency and run its installer inside the container; if its MCP server cannot start from the host, configure it to run through `docker compose exec`
  - Record installer behaviour and any surprise in `notes/ai-log.md`
  - Done when the Boost MCP server answers a version/docs query from this session
  - _Requirements: 8.1_
- [x] 5.2 GitHub Actions workflow
  - Workflow runs on push: copy `.env.example`, build the stack, run the test command, run a locked-dependency security audit; actions pinned by commit SHA
  - Done when the YAML lints locally and the workflow steps match the local commands (first real run happens after the repository is pushed)
  - _Requirements: 6.1, 6.2, 6.3, 6.4_

- [x] 6. Closing evidence and notes
- [x] 6.1 Clean-checkout verification
  - From a fresh clone in a temporary directory, run `make up` then `make test` and confirm health, Horizon status and green tests; confirm nothing needed host PHP
  - Done when the transcript is saved to the evidence folder
  - _Requirements: 2.2, 3.1, 3.2, 3.5, 4.1, 7.1_
- [x] 6.2 Notes, time and defense
  - Fill `notes/ai-log.md` (unverified items, env_file finding, tag/package results), record real minutes in `notes/time.md`, and append the Spanish defense entry (decisions, trade-offs, what could break, 3 to 5 interview questions) to `notes/defense.md`
  - Propose the Conventional Commit messages for the spec
  - Done when the three notes files are filled and none is tracked by Git
  - _Requirements: 1.4, 1.5, 7.3, 8.2, 8.3, 8.4_
