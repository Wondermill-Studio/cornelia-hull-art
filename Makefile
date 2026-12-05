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
BROWSER := $(DC) --profile browser run --rm browser

.DEFAULT_GOAL := help
.PHONY: help doctor image up down restart logs ps shell migrate seed fresh tinker test lint fix test-db types build ci browser-image e2e e2e-build screenshots hooks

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
	$(DC) up -d
	@echo "App http://corneliahull.localhost:8000  ·  Mail http://corneliahull.localhost:8025"

down: ## Stop the dev stack (the database volume is kept)
	$(DC) down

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

ci: test-db ## Everything CI runs
	$(EXEC) npm run build
	$(EXEC) composer ci:check

browser-image: ## Fetch the Playwright browser image if missing (about 2 GB)
	@podman image exists $(BROWSER_IMAGE) || podman pull $(BROWSER_IMAGE)

e2e: browser-image ## Browser tests in a headless browser (ARGS="..." passes Playwright options)
	$(BROWSER) npx playwright test $(ARGS)

e2e-build: browser-image build ## Smoke tests against compiled assets instead of the Vite dev server (pauses Vite)
	$(DC) stop vite
	$(EXEC) rm -f public/hot
	$(BROWSER) npx playwright test $(or $(ARGS),tests/Browser/smoke.spec.ts); status=$$?; $(DC) start vite; exit $$status

screenshots: browser-image ## Screenshot every styleguide page, theme and viewport into storage/app/browser/screenshots
	$(BROWSER) npx playwright test --config=playwright.screenshots.config.ts $(ARGS)

hooks: ## Install git hooks (requires lefthook)
	lefthook install
