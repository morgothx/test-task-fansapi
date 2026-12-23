# Thin wrappers over `docker compose`; every target has a direct equivalent
# (listed in the README). Nothing here needs PHP or Composer on the host.
SHELL := /bin/bash
.PHONY: up down test test-evidence shell artisan

COMPOSE ?= docker compose
TEST     = $(COMPOSE) run --rm -T -e RUN_MIGRATIONS=false app composer test

.env:
	cp .env.example .env

up: .env
	$(COMPOSE) up -d --build --wait

down:
	$(COMPOSE) down

test: .env
	$(COMPOSE) up -d --wait db redis
	./scripts/ensure-testing-db.sh
	$(TEST)

test-evidence: .env
	$(COMPOSE) up -d --wait db redis
	./scripts/ensure-testing-db.sh
	mkdir -p docs/evidence
	set -o pipefail; $(TEST) 2>&1 | tee docs/evidence/tests-latest.txt

shell:
	$(COMPOSE) exec app bash

artisan:
	$(COMPOSE) exec app php artisan $(ARGS)
