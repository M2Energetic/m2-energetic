#!/usr/bin/env bash
set -Eeuo pipefail

MAGENTO_ROOT=${MAGENTO_ROOT:-${RUNNER_TEMP:-${TMPDIR:-/tmp}}/magento}
MODULE_ROOT="$MAGENTO_ROOT/ci-module"
BENCHMARK_PACKAGE="$MAGENTO_ROOT/vendor/energetic/m2-energetic-benchmark"
BENCHMARK_SOURCE=${BENCHMARK_PACKAGE_SOURCE_DIR:-$MODULE_ROOT/.github/benchmark-package}
BENCHMARK_DIRECTORY="$MAGENTO_ROOT/var/energetic/benchmark"
WEB_PORT=${MAGENTO_WEB_PORT:-8080}
VEGETA_VERSION=12.12.0
case "$(uname -s):$(uname -m)" in
    Linux:x86_64)
        CI_ARCH=amd64
        VEGETA_SHA256=e7ce26c8fa4b9e1a3668aa7f82a4d77fca6a6d955f8dd5e843816115cc568450
        ;;
    Linux:aarch64|Linux:arm64)
        CI_ARCH=arm64
        VEGETA_SHA256=b531e93c02727bc84938f3762910fcd3b676cc75d73715960f3cde9c02f5293c
        ;;
    Darwin:x86_64)
        CI_ARCH=darwin_amd64
        VEGETA_SHA256=683b3300b0c7acf4b875c39a3a6ffd5a185231281ac190736411a888ae8cc587
        ;;
    *)
        printf 'Unsupported benchmark runner platform: %s/%s.\n' "$(uname -s)" "$(uname -m)" >&2
        exit 1
        ;;
esac
if [[ "$CI_ARCH" == darwin_amd64 ]]; then
    VEGETA_ARCHIVE="vegeta_${VEGETA_VERSION}_${CI_ARCH}.tar.gz"
else
    VEGETA_ARCHIVE="vegeta_${VEGETA_VERSION}_linux_${CI_ARCH}.tar.gz"
fi
VEGETA_ARCHIVE_PATH="${RUNNER_TEMP:-${TMPDIR:-/tmp}}/$VEGETA_ARCHIVE"
VEGETA_INSTALL_DIRECTORY="${RUNNER_TEMP:-${TMPDIR:-/tmp}}/vegeta-$VEGETA_VERSION-$CI_ARCH"
WEB_PID=
WEB_LOG="$MAGENTO_ROOT/var/log/energetic-ci-benchmark-web.log"
SCHEDULER_PID_FILE="$MAGENTO_ROOT/var/energetic/scheduler/process.pid"
SCHEDULER_LOCK_FILE="$MAGENTO_ROOT/var/energetic/scheduler/process.lock"
SCHEDULER_WRAPPER="$MAGENTO_ROOT/vendor/energetic/m2-energetic/bin/m2energetic-scheduler"
SCHEDULER_HOST=
SCHEDULER_PORT=
SCHEDULER_PID=
SCHEDULER_STARTED_BY_BENCHMARK=false

[[ -x "$MAGENTO_ROOT/bin/magento" ]] || {
    printf 'Magento CLI is not executable: %s\n' "$MAGENTO_ROOT/bin/magento" >&2
    exit 1
}
[[ -f "$MAGENTO_ROOT/app/bootstrap.php" ]] || {
    printf 'Magento bootstrap not found below %s\n' "$MAGENTO_ROOT" >&2
    exit 1
}
[[ -x "$MAGENTO_ROOT/bin/magento" \
    && -f "$MAGENTO_ROOT/app/etc/config.php" \
    && -f "$BENCHMARK_SOURCE/composer.json" \
    && -f "$BENCHMARK_SOURCE/benchmark/run_benchmark.php" ]] || {
    printf 'Magento CLI or benchmark package source is missing below %s\n' "$MODULE_ROOT" >&2
    exit 1
}
[[ -L "$BENCHMARK_PACKAGE" ]] || {
    printf 'Benchmark package is not installed from the local checkout: %s\n' "$BENCHMARK_PACKAGE" >&2
    exit 1
}
[[ "$(cd "$BENCHMARK_PACKAGE" && pwd -P)" == "$(cd "$BENCHMARK_SOURCE" && pwd -P)" ]] || {
    printf 'Magento resolved the benchmark package to an unexpected source: %s\n' "$BENCHMARK_PACKAGE" >&2
    exit 1
}
php -r '
$config = require $argv[1];
if (1 !== ($config["modules"]["Energetic_M2EnergeticBenchmark"] ?? 0)) {
    fwrite(STDERR, "Energetic_M2EnergeticBenchmark is not enabled.\n");
    exit(1);
}
' "$MAGENTO_ROOT/app/etc/config.php"

mkdir -p "$MAGENTO_ROOT/var/log" "$BENCHMARK_DIRECTORY" "$VEGETA_INSTALL_DIRECTORY"

stop_magento_web_server() {
    local status=$?
    local attempt
    trap - EXIT

    stop_benchmark_scheduler

    if [[ -n "$WEB_PID" ]]; then
        kill -TERM "$WEB_PID" 2>/dev/null || true
        for attempt in {1..20}; do
            kill -0 "$WEB_PID" 2>/dev/null || break
            sleep 0.1
        done
        if kill -0 "$WEB_PID" 2>/dev/null; then
            kill -KILL "$WEB_PID" 2>/dev/null || true
        fi
        wait "$WEB_PID" 2>/dev/null || true
    fi
    rm -f "$MAGENTO_ROOT/var/energetic/ci-benchmark-web-server.pid"
    exit "$status"
}

install_vegeta() {
    local url="https://github.com/tsenart/vegeta/releases/download/v$VEGETA_VERSION/$VEGETA_ARCHIVE"

    if [[ ! -x "$VEGETA_INSTALL_DIRECTORY/vegeta" ]]; then
        printf 'Downloading pinned Vegeta %s\n' "$VEGETA_VERSION"
        curl --fail --location --retry 3 --retry-delay 2 \
            "$url" \
            --output "$VEGETA_ARCHIVE_PATH"
        case "$(uname -s)" in
            Linux)
                printf '%s  %s\n' "$VEGETA_SHA256" "$VEGETA_ARCHIVE_PATH" \
                    | sha256sum --check
                ;;
            Darwin)
                printf '%s  %s\n' "$VEGETA_SHA256" "$VEGETA_ARCHIVE_PATH" \
                    | shasum -a 256 --check
                ;;
        esac
        tar -xzf "$VEGETA_ARCHIVE_PATH" \
            -C "$VEGETA_INSTALL_DIRECTORY" \
            vegeta
    fi

    [[ -x "$VEGETA_INSTALL_DIRECTORY/vegeta" ]] || {
        printf 'Vegeta executable was not installed in %s\n' "$VEGETA_INSTALL_DIRECTORY" >&2
        return 1
    }
    export PATH="$VEGETA_INSTALL_DIRECTORY:$PATH"
    vegeta -version 2>&1 | grep -Fq "Version: v$VEGETA_VERSION" || {
        printf 'Unexpected Vegeta version; expected v%s.\n' "$VEGETA_VERSION" >&2
        return 1
    }
    vegeta attack -help >/dev/null 2>&1
    vegeta report -help >/dev/null 2>&1
    vegeta encode -help >/dev/null 2>&1
    printf 'Vegeta is ready: %s\n' "$(vegeta -version 2>&1 | tr '\n' ' ')"
}

is_scheduler_lock_held() {
    [[ -f "$SCHEDULER_LOCK_FILE" ]] || return 1
    php -r '
        $lock = @fopen($argv[1], "c");
        if (false === $lock) {
            exit(2);
        }
        if (flock($lock, LOCK_EX | LOCK_NB)) {
            flock($lock, LOCK_UN);
            exit(1);
        }
        exit(0);
    ' "$SCHEDULER_LOCK_FILE"
}

is_expected_scheduler_process() {
    local pid=$1
    local process_args

    [[ "$pid" =~ ^[1-9][0-9]*$ ]] \
        && kill -0 "$pid" 2>/dev/null \
        || return 1

    case "$(uname -s)" in
        Linux)
            [[ -r "/proc/$pid/cmdline" \
                && -r "/proc/$pid/status" \
                && -x "/proc/$pid/exe" \
            ]] || return 1
            process_args=$(tr '\0' ' ' < "/proc/$pid/cmdline")
            [[ "$process_args" == *m2energetic-scheduler* \
                && "$(readlink "/proc/$pid/exe")" == *m2energetic-scheduler* \
            ]] || return 1
            awk '/^State:/ {exit ($2 == "Z" || $2 == "X")}' "/proc/$pid/status"
            ;;
        Darwin)
            process_args=$(ps -p "$pid" -o command=) || return 1
            [[ "$process_args" == *m2energetic-scheduler* ]] \
                && lsof -a -p "$pid" -d txt -Fn 2>/dev/null \
                    | grep -Fq '/m2energetic-scheduler'
            ;;
        *)
            return 1
            ;;
    esac
}

has_scheduler_tcp_listener() {
    local pid=$1
    local listening_inode
    local process_fd
    local socket_inode
    local port_hex

    case "$(uname -s)" in
        Linux)
            port_hex=$(printf '%04X' "$SCHEDULER_PORT")
            for listening_inode in $(awk -v port="$port_hex" \
                '$2 ~ ":" port "$" && $4 == "0A" {print $10}' /proc/net/tcp); do
                for process_fd in /proc/"$pid"/fd/*; do
                    socket_inode=$(readlink "$process_fd" 2>/dev/null || true)
                    if [[ "$socket_inode" == "socket:[$listening_inode]" ]]; then
                        return 0
                    fi
                done
            done
            return 1
            ;;
        Darwin)
            lsof -nP -a -p "$pid" -iTCP:"$SCHEDULER_PORT" -sTCP:LISTEN >/dev/null 2>&1
            ;;
        *)
            return 1
            ;;
    esac
}

is_scheduler_tcp_reachable() {
    php -r '
        $socket = @stream_socket_client(
            "tcp://" . $argv[1] . ":" . $argv[2],
            $errorCode,
            $errorMessage,
            1
        );
        if (false === $socket) {
            exit(1);
        }
        fclose($socket);
    ' "$SCHEDULER_HOST" "$SCHEDULER_PORT"
}

read_scheduler_config() {
    local scheduler_config

    scheduler_config=$(php -r '
        $config = require $argv[1];
        $host = $config["energetic/trigger/host"] ?? "127.0.0.1";
        $port = $config["energetic/tcp/port"] ?? 9456;
        if (!is_string($host) || "" === trim($host) || false !== strpos($host, "|")) {
            fwrite(STDERR, "Invalid energetic/trigger/host configuration.\n");
            exit(1);
        }
        if (!is_int($port) && !ctype_digit((string) $port)) {
            fwrite(STDERR, "Invalid energetic/tcp/port configuration.\n");
            exit(1);
        }
        $port = (int) $port;
        if ($port < 1 || $port > 65535) {
            fwrite(STDERR, "Invalid energetic/tcp/port configuration.\n");
            exit(1);
        }
        echo $host, "|", $port;
    ' "$MAGENTO_ROOT/app/etc/env.php") || return 1

    IFS='|' read -r SCHEDULER_HOST SCHEDULER_PORT <<< "$scheduler_config"
    [[ "$SCHEDULER_HOST" =~ ^[A-Za-z0-9._:-]+$ ]] || {
        printf 'Invalid Magento energetic scheduler host: %s\n' "$SCHEDULER_HOST" >&2
        return 1
    }
    [[ "$SCHEDULER_PORT" =~ ^[1-9][0-9]*$ ]] || {
        printf 'Invalid Magento energetic TCP port: %s\n' "$SCHEDULER_PORT" >&2
        return 1
    }
}

stop_existing_scheduler() {
    local candidate_pid
    local attempt

    if [[ ! -s "$SCHEDULER_PID_FILE" ]]; then
        if is_scheduler_lock_held; then
            echo 'Energetic scheduler process lock is held, but its PID file is missing.' >&2
            return 1
        fi
        return 0
    fi

    candidate_pid=$(tr -d '\r\n' < "$SCHEDULER_PID_FILE")
    if ! is_expected_scheduler_process "$candidate_pid"; then
        if is_scheduler_lock_held; then
            echo 'Energetic scheduler process lock is held by a process that does not match its PID file.' >&2
            return 1
        fi
        rm -f "$SCHEDULER_PID_FILE"
        return 0
    fi

    printf 'Stopping prior Energetic scheduler PID %s before benchmark\n' "$candidate_pid"
    kill -TERM "$candidate_pid" 2>/dev/null || true
    for attempt in {1..50}; do
        is_scheduler_lock_held || break
        sleep 0.1
    done
    if is_scheduler_lock_held \
        && is_expected_scheduler_process "$candidate_pid"
    then
        kill -KILL "$candidate_pid" 2>/dev/null || true
    fi
    for attempt in {1..20}; do
        is_scheduler_lock_held || break
        sleep 0.1
    done
    if is_scheduler_lock_held; then
        printf 'Energetic scheduler PID %s did not release its process lock.\n' \
            "$candidate_pid" >&2
        return 1
    fi
    if [[ -f "$SCHEDULER_PID_FILE" ]] \
        && [[ "$(tr -d '\r\n' < "$SCHEDULER_PID_FILE")" == "$candidate_pid" ]]
    then
        rm -f "$SCHEDULER_PID_FILE"
    fi
}

stop_benchmark_scheduler() {
    local attempt

    [[ "$SCHEDULER_STARTED_BY_BENCHMARK" == true ]] \
        && [[ -n "$SCHEDULER_PID" ]] \
        || return 0

    if is_expected_scheduler_process "$SCHEDULER_PID"; then
        kill -TERM "$SCHEDULER_PID" 2>/dev/null || true
        for attempt in {1..50}; do
            is_scheduler_lock_held || break
            sleep 0.1
        done
        if is_scheduler_lock_held \
            && is_expected_scheduler_process "$SCHEDULER_PID"
        then
            kill -KILL "$SCHEDULER_PID" 2>/dev/null || true
        fi
    fi
    if [[ -f "$SCHEDULER_PID_FILE" ]] \
        && [[ "$(tr -d '\r\n' < "$SCHEDULER_PID_FILE")" == "$SCHEDULER_PID" ]]
    then
        rm -f "$SCHEDULER_PID_FILE"
    fi
}

start_benchmark_scheduler() {
    local attempt
    local scheduler_log="$MAGENTO_ROOT/var/log/energetic-ci-benchmark-cron.log"

    read_scheduler_config || return 1
    [[ -f "$SCHEDULER_WRAPPER" ]] || {
        printf 'M2Energetic scheduler wrapper not found: %s\n' "$SCHEDULER_WRAPPER" >&2
        return 1
    }
    stop_existing_scheduler || return 1

    printf 'Starting Energetic scheduler for benchmark at %s:%s\n' \
        "$SCHEDULER_HOST" "$SCHEDULER_PORT"
    if ! (
        cd "$MAGENTO_ROOT"
        php "$SCHEDULER_WRAPPER"
    ) >> "$scheduler_log" 2>&1
    then
        echo 'Magento energetic scheduler wrapper failed to start for benchmark.' >&2
        tail -n 80 "$scheduler_log" >&2 || true
        return 1
    fi

    [[ -s "$SCHEDULER_PID_FILE" ]] || {
        echo 'Energetic scheduler wrapper returned without writing its PID file.' >&2
        tail -n 80 "$scheduler_log" >&2 || true
        return 1
    }
    SCHEDULER_PID=$(tr -d '\r\n' < "$SCHEDULER_PID_FILE")
    SCHEDULER_STARTED_BY_BENCHMARK=true

    for attempt in {1..50}; do
        if is_expected_scheduler_process "$SCHEDULER_PID" \
            && is_scheduler_lock_held \
            && has_scheduler_tcp_listener "$SCHEDULER_PID" \
            && is_scheduler_tcp_reachable
        then
            printf 'Energetic scheduler is ready for benchmark (PID %s, %s:%s)\n' \
                "$SCHEDULER_PID" "$SCHEDULER_HOST" "$SCHEDULER_PORT"
            return 0
        fi
        is_expected_scheduler_process "$SCHEDULER_PID" || break
        sleep 0.1
    done

    if ! is_scheduler_tcp_reachable; then
        echo 'Could not connect to scheduler for benchmark.' >&2
    else
        echo 'Energetic scheduler did not pass PID, lock, and listener checks for benchmark.' >&2
    fi
    tail -n 80 "$scheduler_log" >&2 || true
    tail -n 80 "$MAGENTO_ROOT/var/energetic/scheduler/process.log" >&2 || true
    return 1
}

install_vegeta

[[ -s "$MAGENTO_ROOT/pub/static/deployed_version.txt" ]] || {
    printf 'Magento static content version is missing; run sample collection first.\n' >&2
    exit 1
}

start_benchmark_scheduler

export MAGENTO_PUB_DIR="$MAGENTO_ROOT/pub"
php -S "127.0.0.1:$WEB_PORT" \
    -t "$MAGENTO_ROOT/pub" \
    "$MODULE_ROOT/.github/scripts/php-server-router.php" \
    > "$WEB_LOG" 2>&1 &
WEB_PID=$!
trap stop_magento_web_server EXIT
printf '%s\n' "$WEB_PID" > "$MAGENTO_ROOT/var/energetic/ci-benchmark-web-server.pid"

web_server_ready=false
for attempt in {1..30}; do
    web_status=$(curl --silent --output /dev/null --max-time 3 \
        --write-out '%{http_code}' "http://127.0.0.1:$WEB_PORT/" 2>/dev/null || true)
    if [[ "$web_status" == 200 ]]; then
        web_server_ready=true
        break
    fi
    if ! kill -0 "$WEB_PID" 2>/dev/null; then
        printf 'Magento benchmark PHP server exited before becoming ready.\n' >&2
        cat "$WEB_LOG" >&2 2>/dev/null || true
        exit 1
    fi
    sleep 1
done
[[ "$web_server_ready" == true ]] || {
    printf 'Magento benchmark PHP server did not return HTTP 200 (last status %s).\n' \
        "${web_status:-none}" >&2
    cat "$WEB_LOG" >&2 2>/dev/null || true
    exit 1
}
(
    cd "$MAGENTO_ROOT"
    php bin/magento energetic-benchmark:generate-targets 1 --use-samples
)

printf 'Running the Energetic benchmark using the generated targets. This changes module state and runs DI compilation; the runner restores the original module state.\n'
(
    cd "$MAGENTO_ROOT"
    php "$BENCHMARK_PACKAGE/benchmark/run_benchmark.php"
)
