.PHONY: test test-all test-php test-php-local test-go test-go-contract

PHPUNIT ?= ../../../vendor/bin/phpunit
GO ?= go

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

test: test-php test-php-local test-go test-go-contract

test-all: test

test-php:
	$(call run_phpunit,phpunit)

test-php-local:
	$(call run_phpunit,phpunit-local)

test-go:
	cd scheduler && $(GO) test -count=1 ./...

test-go-contract:
	cd scheduler && M2ENERGETIC_CONTRACT=1 $(GO) test -count=1 ./...
