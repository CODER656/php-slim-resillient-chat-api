.DEFAULT_GOAL := help

PHP      ?= php
COMPOSER ?= composer
PORT     ?= 8080

# ──────────────────────────────────────────────────────────────────────────────

.PHONY: help
help: ## Show this help message
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}'

# ──────────────────────────────────────────────────────────────────────────────

.PHONY: install
install: ## Install Composer dependencies
	$(COMPOSER) install

.PHONY: install-prod
install-prod: ## Install Composer dependencies (no dev, optimised autoloader)
	$(COMPOSER) install --no-dev --optimize-autoloader

# ──────────────────────────────────────────────────────────────────────────────

.PHONY: serve
serve: ## Start the built-in PHP dev server on localhost:$(PORT)
	$(PHP) -S localhost:$(PORT) -t public

# ──────────────────────────────────────────────────────────────────────────────

.PHONY: test
test: ## Run the full PHPUnit test suite
	$(COMPOSER) test

.PHONY: test-filter
test-filter: ## Run tests matching FILTER= (e.g. make test-filter FILTER=Idempotency)
	$(PHP) vendor/bin/phpunit --colors=always --filter=$(FILTER)

.PHONY: test-coverage
test-coverage: ## Generate HTML coverage report in build/coverage/
	$(PHP) vendor/bin/phpunit --colors=always --coverage-html build/coverage

# ──────────────────────────────────────────────────────────────────────────────

.PHONY: analyse
analyse: ## Run PHPStan static analysis (level 8)
	$(COMPOSER) analyse

.PHONY: check
check: test analyse ## Run tests + static analysis (full CI check)

# ──────────────────────────────────────────────────────────────────────────────

.PHONY: dump
dump: ## Regenerate the optimised Composer autoloader
	$(COMPOSER) dump-autoload --optimize

.PHONY: clean
clean: ## Remove generated build artefacts
	rm -rf build/

# ──────────────────────────────────────────────────────────────────────────────

.PHONY: docker-build
docker-build: ## Build the Docker image
	docker compose build

.PHONY: docker-up
docker-up: ## Start the API in Docker (http://localhost:8080)
	docker compose up --build -d

.PHONY: docker-down
docker-down: ## Stop and remove containers
	docker compose down

.PHONY: docker-logs
docker-logs: ## Tail container logs
	docker compose logs -f api
