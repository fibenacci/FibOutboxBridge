.DEFAULT_GOAL := help
RUN := docker compose run --rm php

.PHONY: help build install shell phpstan cs-check cs-fix phpcs test test-integration test-admin lint shop-up shop-install shop-admin shop-down

help: ## List the targets
	@grep -E '^[a-z-]+:.*##' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "%-12s %s\n", $$1, $$2}'

build: ## Build the PHP image
	docker compose build php

install: ## Install the Composer dependencies
	$(RUN) composer install

shell: ## Open a shell in the PHP container
	$(RUN) bash

phpstan: ## Run PHPStan
	$(RUN) vendor/bin/phpstan analyse -c phpstan.neon.dist --memory-limit=1G

cs-check: ## Check the code style without changing files
	$(RUN) vendor/bin/php-cs-fixer fix --config=php-cs-fixer.dist.php --dry-run --diff --allow-risky=yes

cs-fix: ## Fix the code style
	$(RUN) vendor/bin/php-cs-fixer fix --config=php-cs-fixer.dist.php --allow-risky=yes

phpcs: ## Run PHP_CodeSniffer
	$(RUN) vendor/bin/phpcs --standard=phpcs.xml.dist

test: ## Run the unit tests
	$(RUN) vendor/bin/phpunit --testsuite unit

test-integration: ## Run the integration tests against the test database
	docker compose up -d --wait mariadb
	$(RUN) vendor/bin/phpunit --testsuite integration

test-admin: ## Run the administration tests
	docker compose --profile tools run --rm node node --import ./tests/Administration/register-loader.mjs --test "tests/Administration/*.test.mjs"

lint: cs-check phpcs phpstan ## Run every static check

SHOP_SERVICE ?= shopware
SHOP := docker compose --profile shop exec -T $(SHOP_SERVICE)

shop-up: ## Start a local Shopware with the plugin mounted (http://localhost:8890/admin, admin / shopware)
	docker compose --profile shop up -d --wait $(SHOP_SERVICE)

shop-install: ## Install and activate the plugin in the local Shopware, then build the administration
	$(SHOP) bin/console plugin:refresh
	$(SHOP) bin/console plugin:install --activate --clearCache FibOutboxBridge
	$(MAKE) shop-admin

shop-admin: ## Rebuild the administration of the local Shopware after a change
	$(SHOP) bash -c './bin/build-administration.sh'
	$(SHOP) bin/console cache:clear

shop-down: ## Stop the local Shopware and drop its data
	docker compose --profile shop rm -sfv $(SHOP_SERVICE)
