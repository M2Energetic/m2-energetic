#!/usr/bin/env bash
set -Eeuo pipefail

MAGENTO_ROOT=${MAGENTO_ROOT:-${RUNNER_TEMP:-${TMPDIR:-/tmp}}/magento}
BENCHMARK_PACKAGE="$MAGENTO_ROOT/vendor/pcode/m2-energetic-benchmark"
BENCHMARK_PACKAGE_SOURCE_INPUT=${BENCHMARK_PACKAGE_SOURCE_DIR:?BENCHMARK_PACKAGE_SOURCE_DIR must point to the M2EnergeticBenchmark checkout}
BENCHMARK_PACKAGE_SOURCE=$(cd "$BENCHMARK_PACKAGE_SOURCE_INPUT" && pwd -P)

[[ -x "$MAGENTO_ROOT/bin/magento" ]] || {
    printf 'Magento CLI not found: %s/bin/magento\n' "$MAGENTO_ROOT" >&2
    exit 1
}
[[ -n "$BENCHMARK_PACKAGE_SOURCE" && -f "$BENCHMARK_PACKAGE_SOURCE/composer.json" ]] || {
    printf 'Benchmark package source is missing or invalid: %s\n' "${BENCHMARK_PACKAGE_SOURCE:-}" >&2
    exit 1
}
grep -Fq '"name": "pcode/m2-energetic-benchmark"' "$BENCHMARK_PACKAGE_SOURCE/composer.json" || {
    printf 'Unexpected Composer package in %s/composer.json\n' "$BENCHMARK_PACKAGE_SOURCE" >&2
    exit 1
}
[[ -n "${MAGENTO_PUBLIC_KEY:-}" && -n "${MAGENTO_PRIVATE_KEY:-}" ]] || {
    printf 'Magento Marketplace credentials are required to install the benchmark package.\n' >&2
    exit 1
}
export COMPOSER_AUTH
COMPOSER_AUTH=$(python3 - <<'PY_COMPOSER_AUTH'
import json
import os

auth = {
    "http-basic": {
        "repo.magento.com": {
            "username": os.environ["MAGENTO_PUBLIC_KEY"],
            "password": os.environ["MAGENTO_PRIVATE_KEY"],
        }
    }
}
github_token = os.environ.get("GITHUB_TOKEN")
if github_token:
    auth["github-oauth"] = {"github.com": github_token}
print(json.dumps(auth, separators=(",", ":")))
PY_COMPOSER_AUTH
)

log() {
    printf '\n[%s] %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*"
}

[[ -f "$MAGENTO_ROOT/app/etc/config.php" ]] || {
    printf 'Magento module configuration was not created: %s/app/etc/config.php\n' "$MAGENTO_ROOT" >&2
    exit 1
}
php -r '
$config = require $argv[1];
if (1 !== ($config["modules"]["PCODE_M2EnergeticCollector"] ?? 0)) {
    fwrite(STDERR, "PCODE_M2EnergeticCollector is not enabled; benchmark module dependencies are unavailable.\n");
    exit(1);
}
' "$MAGENTO_ROOT/app/etc/config.php"

log 'Adding the local M2EnergeticBenchmark package checkout to Magento Composer'
(
    cd "$MAGENTO_ROOT"
    composer config repositories.m2energetic-benchmark \
        "{\"type\":\"path\",\"url\":\"$BENCHMARK_PACKAGE_SOURCE\",\"options\":{\"symlink\":true}}" --json
    composer require --no-interaction --no-progress pcode/m2-energetic-benchmark:^1.0
)

[[ -L "$BENCHMARK_PACKAGE" ]] || {
    printf 'Composer did not create the expected benchmark path-repository symlink: %s\n' "$BENCHMARK_PACKAGE" >&2
    ls -la "$MAGENTO_ROOT/vendor/pcode" >&2 || true
    exit 1
}
[[ "$(cd "$BENCHMARK_PACKAGE" && pwd -P)" == "$(cd "$BENCHMARK_PACKAGE_SOURCE" && pwd -P)" ]] || {
    printf 'Composer resolved the benchmark package to an unexpected path: %s\n' "$BENCHMARK_PACKAGE" >&2
    exit 1
}

log 'Enabling M2EnergeticBenchmark and applying its Magento schema'
(
    cd "$MAGENTO_ROOT"
    php bin/magento module:enable PCODE_M2EnergeticBenchmark
    php bin/magento setup:upgrade --no-interaction
    php bin/magento module:status --enabled | grep -Fx 'PCODE_M2EnergeticBenchmark'
    php bin/magento help energetic-benchmark:generate-targets --no-ansi
)
