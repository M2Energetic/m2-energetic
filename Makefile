.PHONY: test test-all test-php test-php-local test-benchmark

PHPUNIT ?= ../../../vendor/bin/phpunit
PHP ?= php

define run_phpunit
	@set -eu; \
	version_output="$$($(PHPUNIT) --version)"; \
	major="$$(printf '%s\n' "$$version_output" | sed -n 's/^PHPUnit \([0-9][0-9]*\).*/\1/p')"; \
	case "$$major" in \
		6|7|8) config="tests/$(1)-6.xml.dist" ;; \
		9) config="tests/$(1)-9.xml.dist" ;; \
		10) config="tests/$(1)-10.xml.dist" ;; \
		11|12|13) config="tests/$(1)-12.xml.dist" ;; \
		*) config="tests/$(1).xml.dist" ;; \
	esac; \
	if [ ! -f "$$config" ]; then config="tests/$(1).xml.dist"; fi; \
	printf '%s\n' "$(PHPUNIT) -c $$config"; \
	$(PHPUNIT) -c "$$config"
endef

define run_phpunit_local
	@set -eu; \
	version_output="$$($(PHP) -d auto_prepend_file=$(CURDIR)/tests/local_component_registrar.php $(PHPUNIT) --version)"; \
	major="$$(printf '%s\n' "$$version_output" | sed -n 's/^PHPUnit \([0-9][0-9]*\).*/\1/p')"; \
	case "$$major" in \
		6|7|8) config="tests/$(1)-6.xml.dist" ;; \
		9) config="tests/$(1)-9.xml.dist" ;; \
		10) config="tests/$(1)-10.xml.dist" ;; \
		11|12|13) config="tests/$(1)-12.xml.dist" ;; \
		*) config="tests/$(1).xml.dist" ;; \
	esac; \
	if [ ! -f "$$config" ]; then config="tests/$(1).xml.dist"; fi; \
	printf '%s\n' "$(PHP) -d auto_prepend_file=$(CURDIR)/tests/local_component_registrar.php $(PHPUNIT) -c $$config"; \
	$(PHP) -d auto_prepend_file=$(CURDIR)/tests/local_component_registrar.php $(PHPUNIT) -c "$$config"
endef

test: test-php test-php-local test-benchmark

test-all: test

test-php:
	$(call run_phpunit,phpunit)

test-php-local:
	$(call run_phpunit_local,phpunit-local)

test-benchmark:
	$(PHP) tests/benchmark/run_benchmark_test.php
