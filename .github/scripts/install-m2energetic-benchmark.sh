#!/usr/bin/env bash
set -Eeuo pipefail

MAGENTO_ROOT=${MAGENTO_ROOT:-${RUNNER_TEMP:-${TMPDIR:-/tmp}}/magento}
BENCHMARK_PACKAGE="$MAGENTO_ROOT/vendor/energetic/m2-energetic-benchmark"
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
grep -Fq '"name": "energetic/m2-energetic-benchmark"' "$BENCHMARK_PACKAGE_SOURCE/composer.json" || {
    printf 'Unexpected Composer package in %s/composer.json\n' "$BENCHMARK_PACKAGE_SOURCE" >&2
    exit 1
}

log() {
    printf '\n[%s] %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*"
}

[[ -f "$MAGENTO_ROOT/app/etc/config.php" ]] || {
    printf 'Magento module configuration was not created: %s/app/etc/config.php\n' "$MAGENTO_ROOT" >&2
    exit 1
}
php -r '
$config = require $argv[1];
if (1 !== ($config["modules"]["Energetic_M2EnergeticCollector"] ?? 0)) {
    fwrite(STDERR, "Energetic_M2EnergeticCollector is not enabled; benchmark module dependencies are unavailable.\n");
    exit(1);
}
' "$MAGENTO_ROOT/app/etc/config.php"

log 'Adding the local M2EnergeticBenchmark package checkout to Magento Composer'
source "$MAGENTO_ROOT/ci-module/.github/scripts/configure-magento-composer-auth.sh"
configure_magento_composer_auth
(
    cd "$MAGENTO_ROOT"
    # Give the untagged path checkout a stable version matching the ^1.0 test requirement.
    composer config repositories.m2energetic-benchmark \
        "{\"type\":\"path\",\"url\":\"$BENCHMARK_PACKAGE_SOURCE\",\"options\":{\"symlink\":true,\"versions\":{\"energetic/m2-energetic-benchmark\":\"1.999.0\"}}}" --json
    composer require --no-interaction --no-progress energetic/m2-energetic-benchmark:^1.0
)

[[ -L "$BENCHMARK_PACKAGE" ]] || {
    printf 'Composer did not create the expected benchmark path-repository symlink: %s\n' "$BENCHMARK_PACKAGE" >&2
    ls -la "$MAGENTO_ROOT/vendor/energetic" >&2 || true
    exit 1
}
[[ "$(cd "$BENCHMARK_PACKAGE" && pwd -P)" == "$(cd "$BENCHMARK_PACKAGE_SOURCE" && pwd -P)" ]] || {
    printf 'Composer resolved the benchmark package to an unexpected path: %s\n' "$BENCHMARK_PACKAGE" >&2
    exit 1
}

log 'Enabling M2EnergeticBenchmark and applying its Magento schema'
(
    cd "$MAGENTO_ROOT"
    php bin/magento module:enable Energetic_M2EnergeticBenchmark
    php bin/magento setup:upgrade --no-interaction
    php bin/magento module:status --enabled | grep -Fx 'Energetic_M2EnergeticBenchmark'
    php bin/magento help energetic-benchmark:generate-targets --no-ansi
)
