# Research Log: scaling-and-delivery

## Verified in this session
- **FansAPI rate limits** (docs.onlyfansapi.com, text index `llms.txt`, "Rate Limiting Overview"): plans Free 60, Basic 1,000, Pro 5,000 requests per minute; Enterprise custom. "Rate limits apply per team/workspace: all API keys and all connected accounts under one team share a single per-minute budget. Fixed 60-second window, no separate burst allowance." Headers `X-Rate-Limit-Limit-Minute` / `X-Rate-Limit-Remaining-Minute`, also `_meta._rate_limits` in the body.
- **Caching** (same text, "Caching and Rate Limits", "Cache control"): only Get Profile Details is cached, for 24 hours (and Fanvue's public profile for 15 minutes); a cached answer costs 0 credits but still counts against the rate limit ("the rate limiter runs before the cache lookup"); `?fresh=true` skips the cache and costs credits.
- **Exercise text** was recovered from the first message of the working session and stored in `notes/enunciado-source.md` (private notes, outside Git and the zip). The checklist of requirement 8 is built from it.
- The repository tracks `.claude/skills/**`, `CLAUDE.md`, `.mcp.json`, `boost.json`; `.claude/settings.local.json` and `.idea` are not tracked (to be confirmed by the ignore review task).

## To verify while implementing (not yet verified)
- FrankenPHP documentation for running as non-root (capability removal and a port above 1023); the dev image already runs as `app` on 8000 with the capability removed, which only shows that it works here.
- Whether QEMU/binfmt is available on this machine for an arm64 build (`docker buildx ls` shows only the default builder with amd64 and compatible platforms listed); otherwise the arm64 image is documented as not built here.
- Memory per Horizon worker process: to be measured with `ps` in the running container; any figure before that is an assumption.
- gitleaks image name and version to pull via Docker.

## Decisions and corrections
- **Uniqueness keys.** The reviewer's ~417,000 (579/s x 720 s) is the ceiling if every lock lived its whole lifetime. A lock is released when the job finishes, so in steady state the number alive is the jobs pending or running (Little's law again, about 290 running plus the backlog) plus the keys of killed jobs that wait out the 720 s. Both figures are given, labelled.
- **Held attempts keep their lock** while they wait, so a throttled account's backlog keeps one key and one queue entry per job for the whole cooling.
- **`APP_KEY`:** the reviewer's `docker compose run --rm app php artisan key:generate --show` cannot work once the compose file refuses to start without a key (the entrypoint runs first). The README uses `openssl rand -base64 32` (no PHP needed) and `docker run --rm --entrypoint php <image> artisan key:generate --show`; both are checked in the tasks.
