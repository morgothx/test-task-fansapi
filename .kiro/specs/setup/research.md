# Research Log: setup

## Summary
Greenfield, light discovery. Reference implementation: `../docket` (same stack: FrankenPHP, Postgres, Compose, pinned tags, SHA-pinned Actions). Findings below were checked on 2026-12-22.

## Findings
- **PHP / image**: php.net ChangeLog-8 lists 8.6.1 and 8.5.14 both released 17 Dec 2026 with the same fixes. Two Apache-module CVEs (CVE-2026-151113, CVE-2026-150630) do not apply to FrankenPHP; CVE-2024-8928 (temp files from aborted requests) does. Docker Hub has `dunglas/frankenphp:1.14.2-php8.6.1-trixie` and `1.14.2-php8.5.14-trixie` (plan B).
- **Packagist** (latest stable, PHP constraint): laravel/laravel v13.11.0 (^8.3), laravel/framework v13.49.0 (^8.3), horizon v5.52.0 (^8.2), scout v11.11.0 (^8.2), boost v2.11.2 (^8.2), pest v5.5.0 (^8.4), pest-plugin-laravel v5.0.1 (^8.4). Open-ended carets admit 8.6; real resolution is proven only by `composer install` in the container.
- **Env precedence**: Laravel's Dotenv is immutable, so a variable already present in the process environment (even empty) wins over `.env`. Passing `env_file: .env` to containers would freeze an empty `APP_KEY` generated later. Decision: containers do not use `env_file`; Laravel reads the bind-mounted `.env`, and Compose only injects host names (`DB_HOST`, `REDIS_HOST`).

## Unverified (verify during implementation, log in notes/ai-log.md)
- `boost:install` behaviour (interactive, which files it writes) and how its MCP server is launched when PHP is only in a container.
- `shivammathur/setup-php` support for 8.6 (avoided: CI reuses the Compose stack instead).
- Horizon default gate behaviour in v5.52 (design sets an explicit gate).

## Synthesis
- **Generalization**: one Dockerfile, one set of Compose services, used by dev, tests and CI (no second toolchain to drift).
- **Build vs adopt**: adopt docket's Dockerfile and Caddyfile shape; drop Node, Vite, Mailpit, MinIO (no UI, no mail, no files).
- **Simplification**: no production image stage in this spec; spec 5 adds it. No Octane, no worker mode.
