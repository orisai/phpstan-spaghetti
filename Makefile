_: list

## Config

PHPCS_CONFIG=tools/phpcs.xml
PHPSTAN_CONFIG=tools/phpstan.neon
PHPSTAN_BASELINE_CONFIG=tools/phpstan.baseline.neon
PHPUNIT_CONFIG=tools/phpunit.xml

LINT_PHP ?= php7.4

## Install

update: ## Update PHP dependencies to the newest set composer.json allows
	$(PRE_PHP) "$(shell command -v composer)" update --no-interaction --no-progress --prefer-dist $(ARGS)

profile-php74: ## Install the dependency set for PHP 7.4, the oldest supported version, into vendor-php74
	$(PRE_PHP) php tools/profile-php74.php
	COMPOSER=composer.php74.json COMPOSER_VENDOR_DIR=vendor-php74 $(PRE_PHP) php7.4 "$(shell command -v composer)" update --no-interaction --no-progress --prefer-dist $(ARGS)

## QA

cs: ## Check PHP files coding style
	mkdir -p var/tools/PHP_CodeSniffer
	$(PRE_PHP) "vendor/bin/phpcs" src tests --standard=$(PHPCS_CONFIG) --parallel=$(LOGICAL_CORES) $(ARGS)

csf: ## Fix PHP files coding style
	mkdir -p var/tools/PHP_CodeSniffer
	$(PRE_PHP) "vendor/bin/phpcbf" src tests --standard=$(PHPCS_CONFIG) --parallel=$(LOGICAL_CORES) $(ARGS)

lint: ## Check src parses on PHP 7.4, the oldest supported version: make lint LINT_PHP=php7.4
	find src -name '*.php' -print0 | xargs -0 -n1 -P$(LOGICAL_CORES) $(LINT_PHP) -d display_errors=stderr -l > /dev/null

phpstan: ## Analyse code with PHPStan
	mkdir -p var/tools
	$(PRE_PHP) "vendor/bin/phpstan" analyse src tests -c $(PHPSTAN_CONFIG) $(ARGS)

phpstan-baseline: ## Add PHPStan errors to baseline
	make phpstan ARGS="-b $(PHPSTAN_BASELINE_CONFIG)"

## Tests

.PHONY: tests
tests: ## Run all tests
	$(PRE_PHP) $(PHPUNIT_COMMAND) $(ARGS)

tests-php74: ## Run all tests on PHP 7.4 with the vendor-php74 set (make profile-php74 first), spawned analyses included
	COMPOSER_VENDOR_DIR=vendor-php74 $(PRE_PHP) php7.4 "vendor-php74/bin/paratest" -c $(PHPUNIT_CONFIG) --runner=WrapperRunner -p$(LOGICAL_CORES) $(ARGS)

## Utilities

.SILENT: $(shell grep -h -E '^[a-zA-Z0-9_-]+:.*?$$' $(MAKEFILE_LIST) | sort -u | awk 'BEGIN {FS = ":.*?"}; {printf "%s ", $$1}')

list:
	awk 'BEGIN {FS = ":.*##"; printf "Usage:\n  make \033[36m<target>\033[0m\n"}'
	@max_len=0; \
	for target in $$(grep -h -E '^[a-zA-Z0-9_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "} {print $$1}'); do \
		len=$${#target}; \
		if [ $$len -gt $$max_len ]; then \
			max_len=$$len; \
		fi \
	done; \
	awk -v max_len=$$max_len 'BEGIN {FS = ":.*?## "; last_section=""} \
	/^## /{last_section=sprintf("\n\033[1m%s\033[0m", substr($$0, 4)); next} \
	/^[a-zA-Z0-9_-]+:.*?## /{if (last_section != "") { printf "%s\n", last_section; last_section=""; } printf "  \033[36m%-*s\033[0m %s\n", max_len + 1, $$1, $$2}' $(MAKEFILE_LIST)

PRE_PHP=XDEBUG_MODE=off

PHPUNIT_COMMAND="vendor/bin/paratest" -c $(PHPUNIT_CONFIG) --runner=WrapperRunner -p$(LOGICAL_CORES)

LOGICAL_CORES=$(shell nproc || sysctl -n hw.logicalcpu || wmic cpu get NumberOfLogicalProcessors || echo 4)
