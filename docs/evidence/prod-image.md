# Production image checks (task 2.2) - 2026-12-23T20:08:42Z
Image built with: docker build --target production -t fansapi-profile-fetch:prod-local .
(local image ID, not a registry digest)
Image ID: sha256:00ab371864ac4a42fd5eea77e80421b1371bafef06ced1b8073b0fc769d534c8  Architecture: linux/amd64  Size: 813564286 bytes

$ id (inside the image)
uid=1000(app) gid=1000(app) groups=1000(app)
Configured user: app  Healthcheck: [CMD-SHELL curl -fsS http://127.0.0.1:8000/health || exit 1]

$ php -m (extensions the worker needs)
pcntl pdo_pgsql posix redis 

$ what is NOT in the image
/app/tests absent
/app/docs absent
/app/notes absent
/app/.kiro absent
/app/.claude absent
/app/scripts absent
/app/.env absent
/app/.git absent

$ dev packages in vendor
none of pestphp / laravel/boost / phpunit
framework horizon prompts scout sentinel serializable-closure tinker 
$ top-level /app
app artisan bootstrap composer.json composer.lock config database docker public resources routes storage vendor 

# Hub compose smoke test (task 2.3) - 2026-12-23T20:10:56Z
Stack: docker-compose.hub.yml started with the local image above (FANSAPI_IMAGE=fansapi-profile-fetch:prod-local), APP_KEY from the key command, APP_PORT=8300, in a scratch directory outside the repository.

## Negative cases (docker compose config)
    == neither FANSAPI_IMAGE nor APP_KEY set:
    error while interpolating services.app.environment.APP_KEY: required variable APP_KEY is missing a value: APP_KEY is not set - generate one and put it in .env (see README, section Docker Hub)
    == image set, no APP_KEY:
    error while interpolating x-app.environment.APP_KEY: required variable APP_KEY is missing a value: APP_KEY is not set - generate one and put it in .env (see README, section Docker Hub)
    == both set:
    valid
    == key, no image:
    error while interpolating x-app.image: required variable FANSAPI_IMAGE is missing a value: FANSAPI_IMAGE is not set - put the image to run in .env (see README, section Docker Hub)
    
    == key command 1: echo "base64:$(openssl rand -base64 32)"
    base64:<44 chars>
    == key command 2: docker run --rm --entrypoint php IMAGE artisan key:generate --show
    base64:<44 chars>

## Start
$ docker compose -f docker-compose.hub.yml up -d --wait   -> all five containers up; app, db and redis report healthy; horizon and scheduler have no health check (disabled on purpose: they are not web servers)
app: Up 36 seconds (healthy)
db: Up 41 seconds (healthy)
horizon: Up 28 seconds
redis: Up 41 seconds (healthy)
scheduler: Up 28 seconds

## Who migrates (migration lines per container log)
app: 2 line(s) mentioning migrat
horizon: 0 line(s) mentioning migrat
scheduler: 0 line(s) mentioning migrat
app-1  |   Creating migration table ...................................... 13.09ms DONE
app-1  |    INFO  Running migrations.  

## User of the web container
uid=1000(app) gid=1000(app) groups=1000(app)

## /health from the host
GET /health -> 200

## One refresh through the real queue (incident:baseline, then profiles:refresh madison420ivy --scenario=new_format)
profiles row: likes 121000, revision 11, no failure reason; refresh_attempts row: outcome applied, http 200, decision complete, protection on, attempt 1 (read from the database in the stack)

## Logs reach docker compose logs (stderr, JSON, context fields; one line, bodies not logged)
horizon-1  | {"message":"upstream attempt finished","context":{"account":"acct_demo","profile":"madison420ivy","job_id":"19bb4c4f-0110-43af-9173-e3f67d49b5c1","attempt":1,"outcome":"response","http_status":200,"rate_limit_limit":60,"rate_limit_remaining":59,"body_bytes":314},"level":200,"level_name":"INFO","channel":"production","datetime":"2026-12-23T20:10:43.426114+00:00","extra":{}}

## Simulator routes: on in this stack, 404 when the switch is off
FANSAPI_FAKE_UPSTREAM=true (this stack): 200
switch not set (image default): 404

## incident:reproduce and the other commands run from the image
`docker compose exec app php artisan incident:reproduce --output=storage/app/repro.md` ran every scenario through the real queue and HTTP path and wrote the table (handler seen: Safe, because the stack uses FANSAPI_HANDLER=safe; set FANSAPI_HANDLER=broken in `.env` and restart to see the incident). The default output path `docs/evidence/...` does not exist in the image (no docs there), so the README names `--output=storage/app/...` for the image. Without that option the command stops with a file error after running (seen once with `/tmp/...`: the path is resolved inside the application directory).
Commands available in the image (php artisan list): fansapi:check-queue, incident:baseline, incident:reproduce, incident:replay, profiles:dispatch-due, profiles:refresh, profiles:track, workload:run, workload:compare. Not in the image: the tests, `scripts/workload.sh` and the `make` targets (repository tools).

## Not verified here
- The registry digest of a pushed multi-architecture image (exists only after the engineer's push).
- Behaviour on linux/arm64.
- The `json_stderr` channel has no unit test of its own: a test of its configuration text would only repeat the declaration, so its working state is shown by the log line above, taken from `docker compose logs`.

# Version tag, local image ID and architectures (task 2.4) - 2026-12-23T20:44:42Z
$ docker tag fansapi-profile-fetch:prod-local fansapi-profile-fetch:v1.0.0
Tags: v1.0.0 | Image ID (LOCAL, linux/amd64): sha256:00ab371864ac4a42fd5eea77e80421b1371bafef06ced1b8073b0fc769d534c8 | Registry digests: [] (empty: never pushed)

The local image ID above is NOT a registry digest. The digest of the multi-architecture manifest exists only after the repository owner pushes; it is then read with: docker buildx imagetools inspect camilocastroarteaga/fansapi-profile-fetch:v1.0.0   -> PENDING the push.

## arm64 attempt
$ docker run --privileged --rm tonistiigi/binfmt --install arm64   -> installed (supported: linux/amd64, linux/arm64, linux/386; emulators qemu-aarch64). This registers an emulator on the host until reboot.
$ docker buildx create --name fansapi-multi --driver docker-container   -> builder running with platforms linux/amd64, linux/arm64
$ docker buildx build --builder fansapi-multi --platform linux/amd64,linux/arm64 --target production --output type=oci,dest=image.tar .
Result: the amd64 half is the image above. The arm64 half was STOPPED by the assistant after about 31 minutes (1850 s of emulated time) while still compiling the PHP extensions (intl) in the base stage under QEMU; it had not reached the production stage. No arm64 image was produced or run here. The builder was removed afterwards.
Consequence: linux/arm64 is NOT verified. The documented command builds both; running it on a native arm64 machine (or an arm64 CI runner) is the practical way, since emulated compilation is slow. If the push is done from an amd64 machine with emulation, expect a long build (the first ~25 minutes were spent on one extension).

# Rebuilt after the code review (entrypoint runs optimize in production) - 2026-12-25T02:15:18Z
The entrypoint now runs `php artisan optimize` when APP_ENV=production, so the image was rebuilt and the checks repeated. This section REPLACES the image ID, size and "start" results above; the other sections describe the earlier build and were not repeated (user, absent paths and extensions come from the same Dockerfile, which did not change).
$ make image   (docker build --target production -t fansapi-profile-fetch:v1.0.0 .)
Image ID (LOCAL, linux/amd64, not a registry digest): sha256:7a0e5e7cdec935ce6faabc9b6d49940c8abd2f86078674bcba9f08b398448eaf  Size: 813589579 bytes
$ id inside the image -> uid=1000(app) gid=1000(app)
$ docker run --rm -e APP_ENV=production -e APP_KEY=... IMAGE sh -c 'ls /app/bootstrap/cache; php artisan about --only=cache'
config.php events.php packages.php routes-v7.php services.php  ->  Config CACHED, Events CACHED, Routes CACHED, Views CACHED (cached when the container started, from that container's own variables)
$ docker compose -p fansapi_hubcheck -f docker-compose.hub.yml up -d --wait   (scratch .env outside the repository, port 8300, torn down with down -v afterwards)
all five containers up (app, db, redis healthy; horizon and scheduler healthy or without check as before); GET /health -> 200; the worker's /app/bootstrap/cache holds the same five files
incident:baseline then profiles:refresh madison420ivy --scenario=new_format through the queue: refresh_attempts row applied | complete | protection on; profiles row likes 121000, revision 11; upstream:reset ran (the simulator is on in this compose file)
Not repeated here: the arm64 build (still not verified), the registry digest (exists only after the push).

# Rebuilt after the external review (repair command, refresh_queued_at, /profiles page) - 2026-12-25T03:17:40Z
This section REPLACES the image ID and size of the two sections above.
Image ID (LOCAL, linux/amd64, not a registry digest): sha256:a9a4dbc6f325da0f7f5168b2feed322799ba73a358068264d8eb92ddd565a9cf  Size: 813604625 bytes
docker-compose.hub.yml in a scratch project (scratch .env outside the repository, port 8300, removed with down -v):
all containers up; GET /health -> 200; incident:baseline then profiles:refresh --scenario=new_format through the queue; GET /profiles -> 200 and the page shows madison420ivy with 121000; GET /profiles/1 -> 200; GET /profiles?q=madi -> 200 (Scout, database driver); profiles:repair --since=2020-01-01 --dry-run ran (0 profiles: the refresh was applied by the correct handler); migrations include refresh_queued_at; the worker's bootstrap/cache holds config, events, routes, services and packages caches (optimize at start).
Not checked: the page rendered in a browser (the browser extension was not connected; the HTML was checked with curl and tests), arm64, the registry digest.

# Published to Docker Hub - 2026-12-25T18:19:15Z
This section REPLACES the local image ID of the sections above (the image was rebuilt from a clean tree with the commit as a label).
Commit: a534bf7f896c52ce30126d3975e0963b6165964d (label org.opencontainers.image.revision)
Architecture: linux/amd64 ONLY (single-platform image, no arm64)
Tags: camilocastroarteaga/fansapi-profile-fetch:v1.0.0 and :latest (same manifest)
Registry digest (docker buildx imagetools inspect, both tags): sha256:1b4bb3e23e20f660bbd6bb054429d3f42c79d0dc6dcfe9e6619831f79dda9c80
Pull check: the local images with those tags were removed, then docker-compose.hub.yml (scratch .env outside the repository, port 8300, FANSAPI_IMAGE=camilocastroarteaga/fansapi-profile-fetch:v1.0.0) pulled the image from the registry; docker image inspect shows amd64 and the same digest.
Results: app, horizon, db and redis healthy; GET /health -> 200; incident:baseline then profiles:refresh --scenario=new_format through the queue; GET /profiles -> 200 and shows madison420ivy with 121000 (the job ran in Horizon). Stack removed with down -v.
docker-compose.hub.yml now pins platform: linux/amd64 on app, horizon and scheduler (shared block), so on Apple silicon it runs emulated without ambiguity.
Not checked: arm64 (no native arm64 build was made), a pull from a different machine.

# Republished with the key volume (keygen, APP_KEY_FILE) - 2026-12-25T18:32:33Z
This section REPLACES the commit and digest of the "Published to Docker Hub" section above (the Dockerfile and the entrypoint changed).
Commit: 6334c4429192b9bc1b82d2ace300f50744963f32 (label org.opencontainers.image.revision; clean working tree)
Architecture: linux/amd64 only. Tags: camilocastroarteaga/fansapi-profile-fetch:v1.0.0 and :latest (same manifest).
Registry digest (docker buildx imagetools inspect, both tags): sha256:61cac8426b18adca50d0c42c0b3051bf7850c4da83a259edc18f840cacfd146a
Local image ID: sha256:8df0eb2f116a31eed6dbce273bcc2cd4147034c61f8cc5ae652f742bed454138
Before publishing, the same Dockerfile and compose file were run from an empty folder with no .env: up --wait healthy, /health 200, the same key hash in app, horizon and scheduler, /keys 700 and the key file 600, key kept across down/up, refresh through the queue -> 121000, /profiles 200, no key in the logs, down -v.
Still to do after the repository push: the same check with the compose file downloaded from GitHub and the image pulled from the registry.

# Check from GitHub: empty folder, only the downloaded compose file - 2026-12-25T18:35:18Z
Setup: the local images with these tags were removed first; an empty folder held only docker-compose.hub.yml, downloaded with curl from https://raw.githubusercontent.com/morgothx/test-task-fansapi/main/docker-compose.hub.yml (identical to the repository's file, cmp); no .env, no FANSAPI_IMAGE, no APP_KEY (only APP_PORT=8300 in the shell to avoid the development stack on 8200).
Results:
- docker compose -f docker-compose.hub.yml up -d --wait: the image was pulled from the registry (linux/amd64, digest sha256:61cac8426b18adca50d0c42c0b3051bf7850c4da83a259edc18f840cacfd146a); keygen exited; db, redis, app, horizon and scheduler healthy.
- GET /health -> 200.
- Same key in the three containers (hashes only, the key is never shown): sha256 of /keys/app_key starts 124710632a2f26a5 in app, horizon and scheduler; the key in each container's cached configuration hashes to a55403423c5b8e68 in all three.
- /keys is drwx------ and app_key is -rw------- (owner app, uid 1000), 52 bytes.
- down then up (volume kept): the key file hash is unchanged.
- incident:baseline then profiles:refresh madison420ivy --scenario=new_format through the queue: GET /profiles -> 200 and shows 121000.
- The containers' logs contain no "base64:" line.
- down -v removed the volume (0 volumes left) and the network.
Not checked: arm64, a machine other than this one.

# Republished with profiles:repair --account - 2026-12-25T19:32:49Z
This section REPLACES the commit and digest of the sections above (the application code changed: profiles:repair has an --account option).
Commit: a7121a91ecebde74deda19bfb65f0300ea59f866 (label org.opencontainers.image.revision; clean working tree)
Architecture: linux/amd64 only. Tags: camilocastroarteaga/fansapi-profile-fetch:v1.0.0 and :latest (same manifest).
Registry digest (docker buildx imagetools inspect, both tags): sha256:9afd932dc23dd794ff75bf5af2bddac8f1d50b42d54b1e91faff3d7a1f74c28d
Local image ID: sha256:b148af9d85c6fd88129a2d6796bfd55bd6df9092b8407a99aae9dcafd872b1f2
Before pushing: php artisan profiles:repair --help inside the image lists --account.
Check from the registry: the local copies were removed; an empty folder held only docker-compose.hub.yml, downloaded from GitHub main; no .env, no variables except APP_PORT=8300. up --wait pulled the image (amd64, digest above) and every service became healthy; /health 200; the same key hash (starts fe9089f5b93ca5d2) in app, horizon and scheduler; profiles:repair --help shows --account; incident:baseline then profiles:refresh --scenario=new_format through the queue -> /profiles shows 121000 and answers 200; profiles:repair --since="2026-12-24 14:30:00-05:00" --account=acct_demo --dry-run ran (0 profiles); no "base64:" line in the logs; down -v removed the stack.
Not checked: arm64, another machine, a repair on really damaged data from the image.

# Republished with HORIZON_MAX_PROCESSES - 2026-12-25T20:04:23Z
This section REPLACES the commit and digest of the sections above (config/horizon.php, .env.example and docker-compose.hub.yml changed).
Commit: a9e2da4cbb8c4d660a74feb3cac32bc609d7fa4d (label org.opencontainers.image.revision; clean working tree)
Architecture: linux/amd64 only. Tags: camilocastroarteaga/fansapi-profile-fetch:v1.0.0 and :latest (same manifest).
Registry digest (docker buildx imagetools inspect, both tags): sha256:ede62febd356371ec39c982b0f7ecc04520dca57f0dc62ea14b446158a6c78f6
Local image ID before the check: sha256:5be78cc225b0c01b87eb1a1fc80694d1e9eab4c78fac4d5b9d4f41ef53b030e5
Check: the local copies were removed and the image was pulled again from the registry (digest above, amd64). A first run of this check was discarded: the first pull failed on a network timeout, so the stack was not up for the first part. The second run, in an empty folder with only docker-compose.hub.yml (copied from the repository, not downloaded: the file on GitHub main did not have HORIZON_MAX_PROCESSES until the owner pushed), no .env, only APP_PORT=8300:
- up --wait: all services healthy; /health 200; the same key hash (starts e4cf15e41be81ae5) in app, horizon and scheduler.
- Production maxProcesses in horizon's cached configuration: 10 by default; 5 with HORIZON_MAX_PROCESSES=5; 2 with =2; 3 with =3. Each change was applied with HORIZON_MAX_PROCESSES=<n> docker compose -f docker-compose.hub.yml up -d (containers recreated).
- fansapi:check-queue: exit 0 with 10, 5 and 3; exit 1 with 2 ("per-account limit (2) must be below the worker processes (2)").
- php artisan horizon:terminate alone: the horizon container came back (restart policy) with the same environment, so the value stayed 3. Changing the value needs the containers recreated with up -d, as docs/production-plan.md says.
- Back to the default: 10 again. incident:baseline then profiles:refresh --scenario=new_format through the queue: /profiles 200 and shows 121000. No "base64:" in the logs. down -v removed the stack.
Not checked: arm64, another machine, the compose file downloaded from GitHub for this version (needs the owner's push), Horizon's real process count under load.

# Quick path as a reviewer runs it, from GitHub main - 2026-12-25T20:08:12Z
Setup: development stack stopped so the default ports are free (8200); the local copy of camilocastroarteaga/fansapi-profile-fetch:v1.0.0 removed; an EMPTY folder; no .env and no environment variables at all (no APP_PORT, no APP_KEY, no FANSAPI_IMAGE).
Commands, exactly those of SETUP_INSTRUCTIONS.md, section 1:
- curl -fsSLO https://raw.githubusercontent.com/morgothx/test-task-fansapi/main/docker-compose.hub.yml -> downloaded; identical to the repository's file (cmp); it contains HORIZON_MAX_PROCESSES, so the owner's push had arrived.
- docker compose -f docker-compose.hub.yml up -d --wait -> the image was pulled from the registry (amd64, digest sha256:ede62febd356371ec39c982b0f7ecc04520dca57f0dc62ea14b446158a6c78f6); keygen exited; db, redis, app, horizon and scheduler healthy.
- curl http://localhost:8200/health -> {"status":"ok"}, HTTP 200.
- exec app php artisan incident:baseline -> madison420ivy on acct_demo, likes=120000 revision=10.
- exec app php artisan profiles:refresh madison420ivy --scenario=new_format -> queued with handler safe.
- http://localhost:8200/profiles (and ?refresh=5) -> HTTP 200, shows madison420ivy with 121000 after a few seconds.
- The same key hash (starts 4c78331d90ec48ea) in app, horizon and scheduler.
- docker compose -f docker-compose.hub.yml down -v -> stack and volumes removed (0 volumes left).
This closes the item "compose file downloaded from GitHub" that the HORIZON_MAX_PROCESSES section left open.
Not checked: arm64, another machine, a slow network.
