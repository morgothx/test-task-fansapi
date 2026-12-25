# Running from the published image

Image: `camilocastroarteaga/fansapi-profile-fetch:v1.0.0` (also `:latest`), linux/amd64. Evidence: `docs/evidence/prod-image.md`.

## Two commands, nothing to configure
```bash
curl -fsSLO https://raw.githubusercontent.com/morgothx/test-task-fansapi/main/docker-compose.hub.yml
docker compose -f docker-compose.hub.yml up -d --wait
curl http://localhost:8200/health
```
No `.env` and no key to generate. Every variable has a default; set one in the shell or in a `.env` next to the compose file only to change it (`FANSAPI_IMAGE`, `APP_PORT`, `FANSAPI_HANDLER=broken` to see the incident, `LOG_LEVEL`, `DB_*`).

## Where the application key comes from (`APP_KEY_FILE`)
The image has no `.env` and no key of its own. The compose file starts a one-shot service, `keygen`, from the same image:

- it writes `base64:` plus 32 random bytes into the named volume `app-key` (file `/keys/app_key`) **only if that file does not exist or is empty**, so the key is created on the first start and kept on every later one (`down` keeps the volume; `down -v` deletes it and the next start makes a new key);
- it runs with `umask 077` and writes to a temporary file that is then moved into place, so no container can read half a key; the directory is `700` and the file `600`, both owned by the image's unprivileged user (uid 1000);
- it never prints the key, and then exits;
- `app`, `horizon` and `scheduler` wait for `keygen` to finish (`service_completed_successfully`), mount the volume read-only at `/keys` and receive `APP_KEY_FILE=/keys/app_key`.

At start, `docker/entrypoint.sh` does this: if `APP_KEY` is empty and `APP_KEY_FILE` names a file that is not empty, it exports the file's content as `APP_KEY`; an explicit `APP_KEY` always wins; if it is still empty and `APP_ENV` is not `local`, it stops with `APP_KEY is required when APP_ENV is not local`. Tests: `tests/Feature/EntrypointAppKeyTest.php`.

## In production
A generated key in a local volume is for trying the stack out. A real deployment should give the containers the key from its secret store, as the secret itself (`APP_KEY`), or as a file mounted from a secret (Docker/Swarm secret, Kubernetes secret) with `APP_KEY_FILE` pointing at it, and should not run `keygen` at all. All replicas must share the same key; rotating it invalidates what was encrypted with the old one (this application stores no encrypted data and uses no sessions, but the framework needs the key to be valid).

## What runs from the image
The image has no tests: run them from the repository or the zip (`make test`). From the image: `docker compose -f docker-compose.hub.yml exec app php artisan <command>` with `incident:baseline`, `profiles:refresh madison420ivy --scenario=new_format`, `incident:reproduce --output=storage/app/repro.md`, `incident:replay`, `fansapi:check-queue`, `workload:run`, `workload:compare`. `/profiles` shows the data. The compose file switches the simulated upstream on (`FANSAPI_FAKE_UPSTREAM=true`); the image itself has it off. Only `app` migrates.

## Publishing
I publish it after `docker login`:
```bash
docker build --target production --label org.opencontainers.image.revision=$(git rev-parse HEAD) \
  -t camilocastroarteaga/fansapi-profile-fetch:v1.0.0 -t camilocastroarteaga/fansapi-profile-fetch:latest .
docker push camilocastroarteaga/fansapi-profile-fetch:v1.0.0 && docker push camilocastroarteaga/fansapi-profile-fetch:latest
docker buildx imagetools inspect camilocastroarteaga/fansapi-profile-fetch:v1.0.0    # registry digest
```
amd64 only; arm64 is not published or verified. On Apple silicon the compose file pins `platform: linux/amd64` (runs emulated); to run natively, build there with `make up`. A multi-architecture build should run on a native machine: emulated compilation of the PHP extensions took more than half an hour here without finishing.

## The published image
`camilocastroarteaga/fansapi-profile-fetch:v1.0.0` and `:latest` are the same manifest: linux/amd64 only, built from commit `a9e2da4`. Registry digest: `sha256:ede62febd356371ec39c982b0f7ecc04520dca57f0dc62ea14b446158a6c78f6`. It was pulled from the registry with the local copy removed first, and the hub stack ran from it: `/health`, a refresh through the queue, `/profiles`, the same key in the three containers and the key kept across a restart. The record is `docs/evidence/prod-image.md`.

Built from the `production` stage of the `Dockerfile`: the application and production dependencies only, no tests, no notes, no `.env`. It runs as user 1000 (not root) on port 8000, sends its logs to the container's error output and answers `/health`.
