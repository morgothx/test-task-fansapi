# Setup instructions

There are two ways to run the project. Both need only Docker. Nothing is installed on the host, and no real
upstream is ever called: the upstream of this exercise is simulated inside the application.

**Requirements.** Install Docker with Compose v2 (tried with Docker 29.1.3 and Compose 5.1.3). Run `make` and the scripts on the
host, in the project folder: they call `docker compose` themselves, so do not run them inside a container. Without `make`
(on Windows, for example), use the commands in "Without make" below. Free the ports
`8200` for the application and `5435` for PostgreSQL (full path only). If `5435` is taken, start with
`FORWARD_DB_PORT=5436 make up`.

## 1. Quick path: two commands, no build

This runs the published image, `camilocastroarteaga/fansapi-profile-fetch:v1.0.0` for linux/amd64, with PostgreSQL,
Redis, Horizon and the scheduler. Write no `.env` and generate no key: a one-shot `keygen` service creates the
application key the first time. From the zip, skip the `curl`: the file is already in the project folder.

```bash
curl -fsSLO https://raw.githubusercontent.com/morgothx/test-task-fansapi/main/docker-compose.hub.yml
docker compose -f docker-compose.hub.yml up -d --wait
curl http://localhost:8200/health
```

Expect `up --wait` to return when every service is healthy, and `/health` to answer `200`.

Run one refresh through the real queue:

```bash
docker compose -f docker-compose.hub.yml exec app php artisan incident:baseline
docker compose -f docker-compose.hub.yml exec app php artisan profiles:refresh madison420ivy --scenario=new_format
```

Open <http://localhost:8200/profiles?refresh=5>. The page reloads itself every 5 seconds. With the correct handler,
`madison420ivy` shows `121000` likes after a few seconds.

To see the incident, start the stack again with the broken handler and repeat the two commands above:

```bash
FANSAPI_HANDLER=broken docker compose -f docker-compose.hub.yml up -d --wait
```

The same refresh now ends at `0` likes and revision `11` while the job reports `completed`. Run the same `up -d`
without the variable to go back to the correct handler.

Delete everything, including the key and the database:

```bash
docker compose -f docker-compose.hub.yml down -v
```

How the key is created, and how production supplies it from a secret: `docs/docker-hub.md`.

## 2. Full path: from the repository or the zip

This builds the development image, starts five services and runs the tests. The services are `app` on port 8200,
`horizon`, `scheduler`, `db` and `redis`. `make` is a shortcut: each target is a plain `docker compose` command, and
the `Makefile` shows which.

```bash
make up
make test
```

`make up` creates `.env` from `.env.example`, builds the image, starts everything and waits until it is healthy.
**The first `make up` compiles the PHP extensions and installs the dependencies, so it takes several minutes.**
Later runs reuse the build. `make test` runs the whole suite against a separate test database. Expect
`Tests: 439 passed`. The last full run is in `docs/evidence/tests-latest.txt`.

### See the incident, then the fix

```bash
make demo ARGS="new_format --handler=broken"
make demo ARGS="new_format --handler=safe"
make demo ARGS=reset
```

The first command shows the incident, the second the fix, and the third puts the starting data back. Expect this
from the broken handler:

```
likes     120000 -> 0
revision  10 -> 11
upstream  HTTP 200
job       completed
attempt   marked_success (decision complete)
DAMAGE: the job reports completed but the stored data went from 120000 likes / revision 10 to 0 / 11.
```

Expect `likes 120000 -> 121000` and `attempt applied` from the correct handler. Run `scripts/demo.sh` with no
arguments to list every case: `old_format`, `rate_limited`, `server_error`, `older_revision`, `account_not_found`,
`recovery`, `replay` and more.

### Reproduce and measure

```bash
make reproduce
make reproduce-fixed
make workload-before
make workload-mixed
make workload-after
make workload-compare
```

`make reproduce` runs the incident through Redis, Horizon, HTTP and PostgreSQL and prints the table of what was
damaged. `make reproduce-fixed` runs the same scenarios with the correct handler. The three workloads and their
comparison measure the queue. The recorded results are in `docs/evidence/`: `incident-reproduction.md` and
`workload-comparison.md`.

### The two switches

Set them in `.env`: `FANSAPI_HANDLER=broken|safe` chooses the incident or the fix, and
`FANSAPI_QUEUE_PROTECTION=on|off` chooses account isolation and retry control. Workers and the scheduler keep the
settings they started with, so after changing one, run:

```bash
docker compose exec horizon php artisan horizon:terminate
docker compose restart scheduler
```

`make demo`, `make reproduce` and the workload targets do this for you and restore `.env` afterwards. The broken
handler is refused unless `FANSAPI_FAKE_UPSTREAM=true`, because the incident exists only in the simulator.

### Without make

Run these from the project folder, in a shell with `bash` (the scripts need it).

| `make` target | Plain command |
|---|---|
| `make up` | `cp .env.example .env && docker compose up -d --build --wait` |
| `make test` | `docker compose up -d --wait db redis && ./scripts/ensure-testing-db.sh && docker compose run --rm -T -e RUN_MIGRATIONS=false app composer test` |
| `make demo ARGS="..."` | `./scripts/demo.sh ...` |
| `make reproduce` | `./scripts/reproduce.sh broken` |
| `make reproduce-fixed` | `./scripts/reproduce.sh safe` |
| `make workload-before` | `./scripts/workload.sh broken off before` |
| `make workload-mixed` | `./scripts/workload.sh safe off mixed` |
| `make workload-after` | `./scripts/workload.sh safe on after` |
| `make workload-compare` | `docker compose exec -T app php artisan workload:compare docs/evidence/workload-before.json docs/evidence/workload-mixed.json docs/evidence/workload-after.json --output=docs/evidence/workload-comparison.md` |
| `make down` | `docker compose down` |

An Artisan command always runs in a container, never on the host: `docker compose exec app php artisan <command>`.

### Clean up

```bash
make down
docker compose down -v
```

The first command stops the stack and keeps the data. The second stops it and deletes the data.
