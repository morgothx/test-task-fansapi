# Thin wrappers over `docker compose`; every target has a direct equivalent
# (listed in SETUP_INSTRUCTIONS.md). Nothing here needs PHP or Composer on the host.
SHELL := /bin/bash
.PHONY: up down test test-evidence shell artisan image demo reproduce reproduce-fixed workload-before workload-mixed workload-after workload-compare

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

# Production image for this machine's architecture (the multi-architecture build and push are in the README).
IMAGE ?= fansapi-profile-fetch:v1.0.0
image:
	docker build --target production -t $(IMAGE) .

shell:
	$(COMPOSE) exec app bash

artisan:
	$(COMPOSE) exec app php artisan $(ARGS)

# The same two-account workload with the two switches fixed (handler, queue protection). See scripts/workload.sh.
workload-before: .env
	./scripts/workload.sh broken off before

workload-mixed: .env
	./scripts/workload.sh safe off mixed

workload-after: .env
	./scripts/workload.sh safe on after

workload-compare:
	$(COMPOSE) exec -T app php artisan workload:compare docs/evidence/workload-before.json docs/evidence/workload-mixed.json docs/evidence/workload-after.json --output=docs/evidence/workload-comparison.md

# The incident through the real path, with the broken handler (damage visible) or the correct one. See scripts/reproduce.sh.
# Live demo, one command with parameters: make demo ARGS="new_format --handler=broken". See scripts/demo.sh.
demo: .env
	./scripts/demo.sh $(ARGS)

reproduce: .env
	./scripts/reproduce.sh broken

reproduce-fixed: .env
	./scripts/reproduce.sh safe
