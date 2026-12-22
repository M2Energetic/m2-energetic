#!/usr/bin/env bash
set -Eeuo pipefail

MODULE_SOURCE_INPUT=${1:?Usage: run-macos-integration-with-benchmark.sh <module-checkout>}
MODULE_SOURCE_DIR=$(cd "$MODULE_SOURCE_INPUT" && pwd -P)
RUNNER_TEMP=${RUNNER_TEMP:-${TMPDIR:-/tmp}}
MAGENTO_ROOT="$RUNNER_TEMP/magento"
CLEANUP_SCRIPT="$MODULE_SOURCE_DIR/.github/scripts/cleanup-macos-ci-services.sh"
GITHUB_WORKSPACE=${GITHUB_WORKSPACE:?GITHUB_WORKSPACE is required}

cleanup() {
    local status=$?
    local cleanup_status=0
    trap - EXIT

    if [[ ! -f "$CLEANUP_SCRIPT" \
        && -f "$MAGENTO_ROOT/ci-module/.github/scripts/cleanup-macos-ci-services.sh" \
    ]]; then
        CLEANUP_SCRIPT="$MAGENTO_ROOT/ci-module/.github/scripts/cleanup-macos-ci-services.sh"
    fi

    if [[ -f "$CLEANUP_SCRIPT" ]]; then
        bash "$CLEANUP_SCRIPT" || cleanup_status=$?
    else
        printf 'macOS CI service cleanup script is unavailable: %s\n' "$CLEANUP_SCRIPT" >&2
        cleanup_status=1
    fi

    if [[ "$status" -eq 0 && "$cleanup_status" -ne 0 ]]; then
        status=$cleanup_status
    fi
    exit "$status"
}
trap cleanup EXIT

checkout_package() {
    local package_directory=$1
    local local_source=$2
    local repository_url=$3
    local checkout_path="$GITHUB_WORKSPACE/$package_directory"

    [[ ! -e "$checkout_path" ]] || {
        printf 'Refusing to overwrite package checkout path: %s\n' "$checkout_path" >&2
        return 1
    }

    if [[ -f "$local_source/composer.json" ]]; then
        ln -s "$local_source" "$checkout_path"
    else
        git clone --depth 1 --single-branch --branch main \
            "$repository_url" \
            "$checkout_path"
    fi
    [[ -f "$checkout_path/composer.json" ]]
}

export CI_DEFER_MACOS_SERVICE_CLEANUP=1
bash "$MODULE_SOURCE_DIR/.github/scripts/run-magento-integration.sh" "$MODULE_SOURCE_DIR"

[[ -d "$MAGENTO_ROOT/ci-module/.github/scripts" ]] || {
    printf 'Installed M2Energetic CI scripts were not found below %s\n' "$MAGENTO_ROOT" >&2
    exit 1
}

cd "$MAGENTO_ROOT/ci-module/.github/scripts"
printf '\nRunning the optional Collector and Benchmark integration stages in the same macOS runner step.\n'
checkout_package \
    collector \
    /opt/act-input/m2-energetic-collector \
    https://github.com/M2Energetic/m2-energetic-collector.git
export COLLECTOR_SOURCE_DIR="$GITHUB_WORKSPACE/collector"
checkout_package \
    bench \
    /opt/act-input/m2-energetic-benchmark \
    https://github.com/M2Energetic/m2-energetic-benchmark.git
export BENCHMARK_PACKAGE_SOURCE_DIR="$GITHUB_WORKSPACE/bench"
bash install-m2energetic-collector.sh
bash install-m2energetic-benchmark.sh
bash collect-samples.sh
bash run-benchmark.sh
php validate-energetic-session-stats.php "$MAGENTO_ROOT"
