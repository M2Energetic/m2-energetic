#!/usr/bin/env bash
set -Eeuo pipefail

MAGENTO_VERSION=${MAGENTO_VERSION:?MAGENTO_VERSION is required}
PHP_VERSION=${PHP_VERSION:?PHP_VERSION is required}
RUNNER_TEMP=${RUNNER_TEMP:-${TMPDIR:-/tmp}}
CI_ROOT="$RUNNER_TEMP/m2energetic-ci/macos-amd64-magento-${MAGENTO_VERSION}-php-${PHP_VERSION}"
LOG_DIR="$CI_ROOT/diagnostics"
MAGENTO_ROOT="$RUNNER_TEMP/magento"

stop_owned_process() {
    local pid_file=$1
    local identity=$2
    local label=$3
    local pid
    local process_command
    local attempt

    [[ -s "$pid_file" ]] || return 0
    pid=$(tr -d '\r\n' < "$pid_file")
    if [[ ! "$pid" =~ ^[1-9][0-9]*$ ]]; then
        printf 'Refusing to stop %s: invalid PID in %s\n' "$label" "$pid_file" >&2
        return 1
    fi
    if ! kill -0 "$pid" 2>/dev/null; then
        rm -f "$pid_file"
        return 0
    fi

    process_command=$(ps -ww -p "$pid" -o command= 2>/dev/null || true)
    if [[ "$process_command" != *"$identity"* ]]; then
        printf 'Refusing to stop PID %s for %s: process does not own expected data path %s\n' \
            "$pid" "$label" "$identity" >&2
        return 1
    fi

    printf 'Stopping CI-owned %s process PID %s\n' "$label" "$pid"
    kill -TERM "$pid" 2>/dev/null || true
    for attempt in {1..30}; do
        if ! kill -0 "$pid" 2>/dev/null; then
            rm -f "$pid_file"
            return 0
        fi
        process_command=$(ps -ww -p "$pid" -o command= 2>/dev/null || true)
        if [[ "$process_command" != *"$identity"* ]]; then
            rm -f "$pid_file"
            return 0
        fi
        sleep 1
    done

    process_command=$(ps -ww -p "$pid" -o command= 2>/dev/null || true)
    if [[ "$process_command" == *"$identity"* ]] && kill -0 "$pid" 2>/dev/null; then
        kill -KILL "$pid" 2>/dev/null || true
    fi
    for attempt in {1..10}; do
        kill -0 "$pid" 2>/dev/null || break
        sleep 1
    done
    if kill -0 "$pid" 2>/dev/null; then
        printf 'Could not stop CI-owned %s process PID %s\n' "$label" "$pid" >&2
        return 1
    fi
    rm -f "$pid_file"
}

collect_diagnostics() {
    mkdir -p "$LOG_DIR/magento-log" "$LOG_DIR/energetic"
    if [[ -d "$MAGENTO_ROOT/var/log" ]]; then
        cp -R "$MAGENTO_ROOT/var/log/." "$LOG_DIR/magento-log/" 2>/dev/null || true
    fi
    if [[ -f "$MAGENTO_ROOT/var/energetic/scheduler/process.log" ]]; then
        mkdir -p "$LOG_DIR/energetic/scheduler"
        cp "$MAGENTO_ROOT/var/energetic/scheduler/process.log" \
            "$LOG_DIR/energetic/scheduler/process.log" 2>/dev/null || true
    fi
    for file in "$CI_ROOT/mariadb.log" "$CI_ROOT/opensearch.log"; do
        if [[ -f "$file" ]]; then
            cp "$file" "$LOG_DIR/$(basename "$file")" 2>/dev/null || true
        fi
    done
}

cleanup_status=0
stop_owned_process \
    "$CI_ROOT/mariadb-launcher.pid" \
    "$CI_ROOT/mysql-data" \
    MariaDB || cleanup_status=1
stop_owned_process \
    "$CI_ROOT/opensearch.pid" \
    "$CI_ROOT/opensearch-data" \
    OpenSearch || cleanup_status=1
collect_diagnostics
exit "$cleanup_status"
