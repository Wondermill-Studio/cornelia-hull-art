# Convenience targets. Everything except `hooks` runs inside the dev stack
# (`doppler run -- podman compose`), so start it first with `make up`.
#
#   make up DOPPLER=        # run the stack without Doppler (compose defaults + .env)

DOPPLER ?= doppler run --
COMPOSE ?= podman compose
DC      := $(DOPPLER) $(COMPOSE)
EXEC    := $(DC) exec app
IMAGE   := localhost/cornelia-hull-art-dev:latest
BROWSER_IMAGE := mcr.microsoft.com/playwright:v1.65.2-noble
# One browser test run against the isolated browser-testing instance: lock,
# reset, build, test (containers/e2e/run.sh, docs/browser-testing.md).
E2E_RUN := DC='$(DC)' IMAGE='$(IMAGE)' sh containers/e2e/run.sh
E2E_SERVICES := e2e-app e2e-queue e2e-scheduler e2e-mail

.DEFAULT_GOAL := help
.PHONY: help doctor image up down restart logs ps shell migrate seed fresh tinker demo-catalog demo-series atelier-import atelier-publish test lint fix test-db types build ci browser-image e2e e2e-gate e2e-browsers screenshots guide-screenshots hooks release-deps release-test release hostdb-up hostdb-down hostdb-test hostdb-check release-rehearsal-image release-rehearsal release-rehearsal-down release-operator-image release-remote

help: ## Show this help
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-13s\033[0m %s\n", $$1, $$2}'

doctor: ## Check the host tools the dev stack needs (changes nothing)
	@command -v podman >/dev/null || { echo "missing: podman"; exit 1; }
	@podman compose version >/dev/null 2>&1 || { echo "missing: a compose provider for podman (docker-compose or podman-compose)"; exit 1; }
	@[ -z "$(DOPPLER)" ] || command -v doppler >/dev/null || { echo "missing: doppler CLI"; exit 1; }
	@[ -z "$(DOPPLER)" ] || doppler secrets --only-names >/dev/null 2>&1 || { echo "doppler is not set up here; run: doppler login && doppler setup"; exit 1; }
	@podman compose ps >/dev/null 2>&1 || { echo "podman compose cannot reach podman; run: systemctl --user start podman.socket"; exit 1; }
	@echo "ok"

# Built with podman directly, not `compose build`: the compose provider can
# forward Docker Desktop credentials that Podman's registry pulls reject.
image: ## Build the dev image (rerun after changing containers/app)
	podman build -t $(IMAGE) containers/app

up: doctor ## Start the dev stack (corneliahull.localhost: app :8000, vite :5173, mailpit :8025)
	@podman image exists $(IMAGE) || $(MAKE) image
	@# The browser-testing instance shares db's network namespace; remove it
	@# first so db can be recreated when its settings change.
	$(DC) --profile browser rm --stop --force $(E2E_SERVICES)
	$(DC) up -d
	@echo "App http://corneliahull.localhost:8000  ·  Mail http://corneliahull.localhost:8025"

down: ## Stop the dev stack and the browser-testing instance (volumes are kept)
	$(DC) --profile browser down

restart: down up ## Restart the dev stack

logs: ## Follow logs from all services
	$(DC) logs -f

ps: ## List running services
	$(DC) ps

shell: ## Open a shell in the app container
	$(EXEC) bash

migrate: ## Run database migrations in the app container
	$(EXEC) php artisan migrate

seed: ## Seed the database in the app container
	$(EXEC) php artisan db:seed

fresh: ## Drop everything, re-migrate and seed (dev data is lost)
	$(EXEC) php artisan migrate:fresh --seed

tinker: ## Open Laravel Tinker in the app container
	$(EXEC) php artisan tinker

# The archive is outside the project, so the running containers cannot see
# it. One short-lived container gets it as /archive, read-only, for this one
# command; nothing about `make up` changes. See docs/development.md.
demo-catalog: ## Fill the local site from the artwork archive, read-only (ARTWORK_ARCHIVE=/path ARGS="--dry-run")
	@[ -n "$(ARTWORK_ARCHIVE)" ] || { echo 'Say where the archive is: ARTWORK_ARCHIVE=/path/to/archive make demo-catalog ARGS="--dry-run"'; exit 1; }
	@[ -d "$(ARTWORK_ARCHIVE)/Catalog" ] || { echo "ARTWORK_ARCHIVE has no Catalog folder with the ledgers in it."; exit 1; }
	@$(DC) run --rm --no-deps -T -e DEV_ROLE=one-off -v "$(ARTWORK_ARCHIVE):/archive:ro" app php artisan demo:catalog --archive=/archive $(ARGS)

# An Atelier Catalog package holds unpublished work and lives outside the
# project. One short-lived container gets it as /atelier-package, read-only,
# for this one command. See docs/development.md.
atelier-import: ## Bring an Atelier Catalog package into the local site as drafts (PACKAGE=/path ARGS="--dry-run")
	@[ -n "$(PACKAGE)" ] || { echo 'Say where the package is: PACKAGE=/path/to/package make atelier-import ARGS="--dry-run"'; exit 1; }
	@[ -f "$(PACKAGE)/catalog.json" ] || { echo "PACKAGE has no catalog.json in it."; exit 1; }
	@$(DC) run --rm --no-deps -T -e DEV_ROLE=one-off -v "$(PACKAGE):/atelier-package:ro" app php artisan atelier:import /atelier-package $(ARGS)

atelier-publish: ## Publish the complete drafts from Atelier Catalog on the local site (ARGS="--site=development --except=ART-0007")
	$(EXEC) php artisan atelier:publish $(ARGS)

demo-series: ## Add sample made-to-order series, painted in code (ARGS="--remove" moves them to the trash)
	$(EXEC) php artisan demo:series $(ARGS)

test-db: ## Create the separate test database if missing (safe to repeat)
	@$(DC) exec -T db sh -c 'mariadb -uroot -p"$$MARIADB_ROOT_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS cornelia_test; GRANT ALL PRIVILEGES ON cornelia_test.* TO \"$$MARIADB_USER\"@\"%\";"'

test: test-db ## Run the PHP test suite (MariaDB, database cornelia_test)
	$(EXEC) php artisan test

lint: ## Check formatting and lint (Pint + vp check)
	$(EXEC) composer lint:check
	$(EXEC) npm run check

fix: ## Auto-fix formatting and lint
	$(EXEC) composer lint
	$(EXEC) npm run check:fix

types: ## Static analysis (PHPStan + tsc)
	$(EXEC) composer types:check
	$(EXEC) npm run types:check

build: ## Production asset build
	$(EXEC) npm run build

ci: test-db release-test ## Everything CI runs
	$(EXEC) npm run build
	$(EXEC) composer ci:check

# The release tool (tools/release, docs/plans/deployment-engineering.md) has
# its own Composer packages and never boots the application.
release-deps: ## Install the release tool's packages (safe to repeat)
	$(EXEC) composer install -d tools/release --no-interaction --prefer-dist --no-progress --quiet

release-test: release-deps ## The release tool's tests and static analysis
	$(EXEC) sh -c 'cd tools/release && vendor/bin/phpunit && vendor/bin/phpstan analyse --no-progress --memory-limit=1G'

release: release-deps ## Run the release tool, e.g. make release ARGS="build HEAD" or ARGS="inspect releases/….tar.gz"
	$(EXEC) php tools/release/bin/release $(ARGS)

browser-image: ## Fetch the Playwright browser image if missing (about 2 GB)
	@podman image exists $(BROWSER_IMAGE) || podman pull $(BROWSER_IMAGE)

e2e: browser-image ## Browser tests on a fresh, isolated test instance (ARGS="..." passes Playwright options)
	@$(E2E_RUN) $(ARGS)

e2e-gate: browser-image ## Only the tests tagged @gate, as the CI browser job runs them
	@$(E2E_RUN) --grep @gate $(ARGS)

# Opt-in, never part of `make e2e` or CI: the public pages' tests and the core
# studio journeys in Firefox and WebKit, one engine per run, each on a fresh
# instance (playwright.browsers.config.ts). Both engines are in the browser
# image already. WebKit here is not Safari; see docs/browser-testing.md.
ENGINES ?= firefox webkit
e2e-browsers: browser-image ## A focused selection of the browser tests in Firefox and WebKit (ENGINES="webkit" for one)
	@status=0; for engine in $(ENGINES); do \
		echo "== $$engine =="; \
		E2E_ENGINE=$$engine $(E2E_RUN) --config=playwright.browsers.config.ts $(ARGS) || status=1; \
	done; exit $$status

screenshots: browser-image ## Screenshot every styleguide page, theme and viewport into storage/app/browser/screenshots
	@$(E2E_RUN) --config=playwright.screenshots.config.ts $(ARGS)

guide-screenshots: browser-image ## Retake the guide's pictures (synthetic pieces only) into docs/guide/images
	@$(E2E_RUN) --config=playwright.guide.config.ts $(ARGS)

hooks: ## Install git hooks (requires lefthook)
	lefthook install

# A disposable MariaDB configured like the Hostinger server
# (docs/host-matched-database.md): 12.3.4, wait_timeout 20 s, READ COMMITTED,
# utf8mb4 forced. In memory on 127.0.0.1:3307; the dev database is never
# touched. Only the run below sees it: the port, a throwaway user and
# HOST_MATCHED_DB=1 are set for that one command.
HOSTDB_ENV := -e DB_PORT=3307 -e DB_USERNAME=hostdb -e DB_PASSWORD=hostdb -e HOST_MATCHED_DB=1

hostdb-up: ## Start the host-matched MariaDB (empty, in memory)
	$(DC) --profile hostdb up -d --wait hostdb

hostdb-down: ## Stop the host-matched MariaDB and discard its data
	$(DC) --profile hostdb rm -s -f hostdb

hostdb-check: hostdb-up ## Show the host-matched MariaDB's version and settings
	$(DC) exec -T hostdb mariadb -uhostdb -phostdb -P3307 -h127.0.0.1 -e "SELECT VERSION(), @@wait_timeout, @@transaction_isolation, @@character_set_server, @@collation_server, @@max_user_connections, @@log_bin"

# One run at a time: two runs would share its one test database and empty
# each other's tables. A second run waits for the first.
hostdb-test: hostdb-up ## The PHP suite against the host-matched MariaDB (ARGS="--group=host-db" for its own tests)
	flock -w 3600 storage/framework/hostdb-test.lock $(DC) exec -T $(HOSTDB_ENV) app php artisan test $(ARGS)

# The deployment rehearsal (tools/release/README.md): the release tool, over
# SSH, against a disposable Hostinger-shaped target with MariaDB 12.3, built
# from containers/rehearsal. Its own compose project, network and volume; it
# never touches the dev stack's database. The archives are built in the app
# container (make up first).
REHEARSAL_IMAGE := localhost/cornelia-rehearsal:latest
REHEARSAL := $(COMPOSE) -f containers/rehearsal/compose.yaml

release-rehearsal-image: ## Build the rehearsal target's image (rerun after changing containers/rehearsal)
	podman build -t $(REHEARSAL_IMAGE) containers/rehearsal

release-rehearsal: release-deps ## Rehearse install, deploy, rollback, backup, restore and recovery on a fresh disposable target
	@podman image exists $(REHEARSAL_IMAGE) || $(MAKE) release-rehearsal-image
	$(REHEARSAL) down -v --remove-orphans
	$(REHEARSAL) up -d --wait rh-db rh-mail rh-host rh-operator
	DC='$(DC)' sh containers/rehearsal/rehearse.sh

release-rehearsal-down: ## Stop the rehearsal and discard its target, database and keys
	$(REHEARSAL) down -v --remove-orphans

OPERATOR_IMAGE := localhost/cornelia-operator:latest

release-operator-image: ## Build the operator's container for make release-remote (rerun after changing containers/operator)
	podman build -t $(OPERATOR_IMAGE) containers/operator

release-remote: release-deps ## Operate a real target with your SSH agent, e.g. ARGS="status staging"; RELEASE_SETTINGS=stg puts Doppler's settings at /settings/settings.env
	OPERATOR_IMAGE='$(OPERATOR_IMAGE)' sh containers/operator/run.sh $(ARGS)
