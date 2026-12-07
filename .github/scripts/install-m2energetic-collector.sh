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
grep -Fq '"name": "pcode/m2-energetic-collector"' "$COLLECTOR_SOURCE_DIR/composer.json" || {
    printf 'Unexpected Composer package in %s\n' "$COLLECTOR_SOURCE_DIR/composer.json" >&2
    exit 1
}
[[ -n "${MAGENTO_PUBLIC_KEY:-}" && -n "${MAGENTO_PRIVATE_KEY:-}" ]] || {
    echo 'Magento Marketplace credentials are required to install M2EnergeticCollector.' >&2
    exit 1
}
export COMPOSER_AUTH
COMPOSER_AUTH=$(python3 - <<'PY_COMPOSER_AUTH'
import json
import os

print(json.dumps({
    "http-basic": {
        "repo.magento.com": {
            "username": os.environ["MAGENTO_PUBLIC_KEY"],
            "password": os.environ["MAGENTO_PRIVATE_KEY"],
        }
    }
}, separators=(",", ":")))
PY_COMPOSER_AUTH
)

log() {
    printf '\n[%s] %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*"
}

log 'Adding the local M2EnergeticCollector checkout to Magento Composer'
(
    cd "$MAGENTO_ROOT"
    composer config repositories.m2energetic-collector \
        "{\"type\":\"path\",\"url\":\"$COLLECTOR_SOURCE_DIR\",\"options\":{\"symlink\":true}}" --json
    composer require --no-interaction --no-progress pcode/m2-energetic-collector:^1.0
)

COLLECTOR_PACKAGE_LINK="$MAGENTO_ROOT/vendor/pcode/m2-energetic-collector"
[[ -L "$COLLECTOR_PACKAGE_LINK" ]] || {
    printf 'Composer did not create the expected collector path-repository symlink: %s\n' "$COLLECTOR_PACKAGE_LINK" >&2
    ls -la "$MAGENTO_ROOT/vendor/pcode" >&2 || true
    exit 1
}
[[ "$(cd "$COLLECTOR_PACKAGE_LINK" && pwd -P)" == "$COLLECTOR_SOURCE_DIR" ]] || {
    printf 'Composer resolved the collector package to an unexpected path: %s\n' "$COLLECTOR_PACKAGE_LINK" >&2
    exit 1
}

log 'Enabling M2EnergeticCollector and applying its Magento schema'
(
    cd "$MAGENTO_ROOT"
    php bin/magento module:enable PCODE_M2EnergeticCollector
    php bin/magento setup:upgrade --no-interaction
    php bin/magento module:status --enabled | grep -Fx 'PCODE_M2EnergeticCollector'
)

log 'M2EnergeticCollector is installed and enabled'
