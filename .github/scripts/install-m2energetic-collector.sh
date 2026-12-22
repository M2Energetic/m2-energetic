#!/usr/bin/env bash
set -Eeuo pipefail

MAGENTO_ROOT=${MAGENTO_ROOT:-${RUNNER_TEMP:-${TMPDIR:-/tmp}}/magento}
COLLECTOR_SOURCE_INPUT=${COLLECTOR_SOURCE_DIR:?COLLECTOR_SOURCE_DIR must point to the M2EnergeticCollector checkout}
COLLECTOR_SOURCE_DIR=$(cd "$COLLECTOR_SOURCE_INPUT" && pwd -P)

[[ -f "$MAGENTO_ROOT/bin/magento" ]] || {
    printf 'Magento CLI not found: %s/bin/magento\n' "$MAGENTO_ROOT" >&2
    exit 1
}
[[ -f "$COLLECTOR_SOURCE_DIR/composer.json" ]] || {
    printf 'Collector composer.json not found: %s\n' "$COLLECTOR_SOURCE_DIR" >&2
    exit 1
}
grep -Fq '"name": "energetic/m2-energetic-collector"' "$COLLECTOR_SOURCE_DIR/composer.json" || {
    printf 'Unexpected Composer package in %s\n' "$COLLECTOR_SOURCE_DIR/composer.json" >&2
    exit 1
}

log() {
    printf '\n[%s] %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*"
}

log 'Adding the local M2EnergeticCollector checkout to Magento Composer'
source "$MAGENTO_ROOT/ci-module/.github/scripts/configure-magento-composer-auth.sh"
configure_magento_composer_auth
(
    cd "$MAGENTO_ROOT"
    # Give the untagged path checkout a stable version matching the ^1.0 test requirement.
    composer config repositories.m2energetic-collector \
        "{\"type\":\"path\",\"url\":\"$COLLECTOR_SOURCE_DIR\",\"options\":{\"symlink\":true,\"versions\":{\"energetic/m2-energetic-collector\":\"1.999.0\"}}}" --json
    composer require --no-interaction --no-progress energetic/m2-energetic-collector:^1.0
)

COLLECTOR_PACKAGE_LINK="$MAGENTO_ROOT/vendor/energetic/m2-energetic-collector"
[[ -L "$COLLECTOR_PACKAGE_LINK" ]] || {
    printf 'Composer did not create the expected collector path-repository symlink: %s\n' "$COLLECTOR_PACKAGE_LINK" >&2
    ls -la "$MAGENTO_ROOT/vendor/energetic" >&2 || true
    exit 1
}
[[ "$(cd "$COLLECTOR_PACKAGE_LINK" && pwd -P)" == "$COLLECTOR_SOURCE_DIR" ]] || {
    printf 'Composer resolved the collector package to an unexpected path: %s\n' "$COLLECTOR_PACKAGE_LINK" >&2
    exit 1
}

log 'Enabling M2EnergeticCollector and applying its Magento schema'
(
    cd "$MAGENTO_ROOT"
    php bin/magento module:enable Energetic_M2EnergeticCollector
    php bin/magento setup:upgrade --no-interaction
    php bin/magento module:status --enabled | grep -Fx 'Energetic_M2EnergeticCollector'
)

log 'M2EnergeticCollector is installed and enabled'
