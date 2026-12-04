# Convenience targets. Container targets wrap `doppler run -- podman compose`;
# quality targets (test, lint, fix, types, build, ci) run with plain local
# PHP/Node so they work without containers or Doppler.
#
#   make up DOPPLER=        # run the stack without Doppler (compose defaults + .env)

DOPPLER ?= doppler run --
COMPOSE ?= podman compose
DC      := $(DOPPLER) $(COMPOSE)
EXEC    := $(DC) exec app
IMAGE   := localhost/cornelia-hull-art-dev:latest

.DEFAULT_GOAL := help
.PHONY: help doctor image up down restart logs ps shell migrate seed fresh tinker test lint fix types build ci ci-container hooks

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

up: doctor ## Start the dev stack (app :8000, vite :5173, mailpit :8025)
	@podman image exists $(IMAGE) || $(MAKE) image
	$(DC) up -d
	@echo "App http://localhost:8000  ·  Mail http://localhost:8025"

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

test: ## Run the PHP test suite locally
	php artisan test

lint: ## Check formatting and lint (Pint + vp check)
	composer lint:check
	npm run check

fix: ## Auto-fix formatting and lint
	composer lint
	npm run check:fix

types: ## Static analysis (PHPStan + tsc)
	composer types:check
	npm run types:check

build: ## Production asset build
	npm run build

ci: ## Everything CI runs, locally
	npm run build
	composer ci:check

ci-container: ## The same checks inside the dev image (no host PHP or Node needed)
	@podman image exists $(IMAGE) || $(MAKE) image
	podman run --rm -v .:/app $(IMAGE) sh -c 'npm run build && composer ci:check'

hooks: ## Install git hooks (requires lefthook)
	lefthook install
