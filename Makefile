.PHONY: test test-all test-php test-go test-go-contract

PHPUNIT ?= ../../../vendor/bin/phpunit
GO ?= go

test: test-php test-go test-go-contract

test-all: test

test-php:
	$(PHPUNIT) -c phpunit.xml.dist

test-go:
	cd scheduler && $(GO) test -count=1 ./...

test-go-contract:
	cd scheduler && M2ENERGETIC_CONTRACT=1 $(GO) test -count=1 ./...
