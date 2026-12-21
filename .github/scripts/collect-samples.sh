#!/usr/bin/env bash
set -Eeuo pipefail

MAGENTO_ROOT=${MAGENTO_ROOT:-${RUNNER_TEMP:-${TMPDIR:-/tmp}}/magento}
MAGENTO_CLI="$MAGENTO_ROOT/bin/magento"
MAGENTO_WEB_PORT=${MAGENTO_WEB_PORT:-8080}
MAGENTO_WEB_PID_FILE="$MAGENTO_ROOT/var/energetic/ci-web-server.pid"
MAGENTO_WEB_LOG="$MAGENTO_ROOT/var/log/energetic-ci-web.log"
MAGENTO_ROUTER="$MAGENTO_ROOT/ci-module/.github/scripts/php-server-router.php"
SCHEDULER_PID_FILE="$MAGENTO_ROOT/var/energetic/scheduler/process.pid"
SCHEDULER_LOCK_FILE="$MAGENTO_ROOT/var/energetic/scheduler/process.lock"
SCHEDULER_LOG_FILE="$MAGENTO_ROOT/var/energetic/scheduler/process.log"
SCHEDULER_CRON_LOG="$MAGENTO_ROOT/var/log/energetic-ci-cron.log"
SCHEDULER_WRAPPER="$MAGENTO_ROOT/vendor/energetic/m2-energetic/bin/m2energetic-scheduler"
SCHEDULER_PID=
SCHEDULER_STARTED_BY_COLLECTION=false
SCHEDULER_HOST=127.0.0.1
SCHEDULER_PORT=9456
SAMPLES_ROOT="$MAGENTO_ROOT/var/energetic/samples"
ACTION_SAMPLES_DIRECTORY="$SAMPLES_ROOT/catalog_product_view"
SAMPLES_INFO_FILE="$ACTION_SAMPLES_DIRECTORY/samples.txt"
METADATA_TABLES_FILE="$SAMPLES_ROOT/metadata_tables.yaml"

[[ -f "$MAGENTO_CLI" ]] || {
    printf 'Magento CLI not found: %s\n' "$MAGENTO_CLI" >&2
    exit 1
}

[[ -f "$MAGENTO_ROOT/pub/index.php" && -f "$MAGENTO_ROUTER" ]] || {
    printf 'Magento public entry point or CI router is missing below %s\n' "$MAGENTO_ROOT" >&2
    exit 1
}
mkdir -p "$MAGENTO_ROOT/var/energetic" "$MAGENTO_ROOT/var/log"
if [[ ! -s "$MAGENTO_ROOT/pub/static/deployed_version.txt" ]]; then
    printf 'Initializing Magento static-content version for the local web server\n'
    (
        cd "$MAGENTO_ROOT"
        php bin/magento setup:static-content:deploy \
            --refresh-content-version-only \
            --no-interaction
    )
fi
[[ -s "$MAGENTO_ROOT/pub/static/deployed_version.txt" ]] || {
    printf 'Magento did not create %s/pub/static/deployed_version.txt\n' "$MAGENTO_ROOT" >&2
    exit 1
}

stop_magento_web_server() {
    local status=$?
    local attempt
    trap - EXIT

    if [[ -n "${MAGENTO_WEB_PID:-}" ]]; then
        kill -TERM "$MAGENTO_WEB_PID" 2>/dev/null || true
        for attempt in {1..20}; do
            kill -0 "$MAGENTO_WEB_PID" 2>/dev/null || break
            sleep 0.1
        done
        if kill -0 "$MAGENTO_WEB_PID" 2>/dev/null; then
            kill -KILL "$MAGENTO_WEB_PID" 2>/dev/null || true
        fi
        wait "$MAGENTO_WEB_PID" 2>/dev/null || true
    fi
    rm -f "$MAGENTO_WEB_PID_FILE"

    stop_collection_scheduler

    exit "$status"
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

stop_collection_scheduler() {
    local attempt

    [[ "$SCHEDULER_STARTED_BY_COLLECTION" == true ]] \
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

    printf 'Stopping prior Energetic scheduler PID %s before sample collection\n' "$candidate_pid"
    kill -TERM "$candidate_pid" 2>/dev/null || true
    for attempt in {1..50}; do
        is_scheduler_lock_held || break
        sleep 0.1
    done

    if is_scheduler_lock_held; then
        if is_expected_scheduler_process "$candidate_pid"; then
            kill -KILL "$candidate_pid" 2>/dev/null || true
        fi
        for attempt in {1..20}; do
            is_scheduler_lock_held || break
            sleep 0.1
        done
    fi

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

read_scheduler_config() {
    local config_path="$MAGENTO_ROOT/app/etc/env.php"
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
    ' "$config_path") || return 1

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

start_scheduler() {
    local attempt

    read_scheduler_config || return 1
    [[ -f "$SCHEDULER_WRAPPER" ]] || {
        printf 'M2Energetic scheduler wrapper not found: %s\n' "$SCHEDULER_WRAPPER" >&2
        return 1
    }
    stop_existing_scheduler || return 1

    printf 'Starting a fresh Energetic scheduler for sample collection at %s:%s\n' \
        "$SCHEDULER_HOST" "$SCHEDULER_PORT"
    if ! (
        cd "$MAGENTO_ROOT"
        php "$SCHEDULER_WRAPPER"
    ) >> "$SCHEDULER_CRON_LOG" 2>&1
    then
        echo 'Magento energetic scheduler wrapper failed to start.' >&2
        tail -n 80 "$SCHEDULER_CRON_LOG" >&2 || true
        return 1
    fi

    [[ -s "$SCHEDULER_PID_FILE" ]] || {
        echo 'Energetic scheduler wrapper returned without writing its PID file.' >&2
        tail -n 80 "$SCHEDULER_CRON_LOG" >&2 || true
        return 1
    }
    SCHEDULER_PID=$(tr -d '\r\n' < "$SCHEDULER_PID_FILE")
    SCHEDULER_STARTED_BY_COLLECTION=true

    for attempt in {1..50}; do
        if is_expected_scheduler_process "$SCHEDULER_PID" \
            && is_scheduler_lock_held \
            && has_scheduler_tcp_listener "$SCHEDULER_PID" \
            && is_scheduler_tcp_reachable
        then
            printf 'Energetic scheduler is ready (PID %s, %s:%s)\n' \
                "$SCHEDULER_PID" "$SCHEDULER_HOST" "$SCHEDULER_PORT"
            return 0
        fi

        is_expected_scheduler_process "$SCHEDULER_PID" || break
        sleep 0.1
    done

    if ! is_scheduler_tcp_reachable; then
        echo 'Could not connect to scheduler' >&2
    else
        echo 'Energetic scheduler did not pass PID, lock, and listener checks.' >&2
    fi
    tail -n 80 "$SCHEDULER_CRON_LOG" >&2 || true
    tail -n 80 "$SCHEDULER_LOG_FILE" >&2 || true
    return 1
}

export MAGENTO_PUB_DIR="$MAGENTO_ROOT/pub"
php -S "127.0.0.1:$MAGENTO_WEB_PORT" \
    -t "$MAGENTO_ROOT/pub" \
    "$MAGENTO_ROUTER" \
    > "$MAGENTO_WEB_LOG" 2>&1 &
MAGENTO_WEB_PID=$!
trap stop_magento_web_server EXIT
printf '%s\n' "$MAGENTO_WEB_PID" > "$MAGENTO_WEB_PID_FILE"

web_server_ready=false
for attempt in {1..30}; do
    MAGENTO_WEB_STATUS=$(curl --silent --output /dev/null --max-time 3 \
        --write-out '%{http_code}' "http://127.0.0.1:$MAGENTO_WEB_PORT/" 2>/dev/null || true)
    if [[ "$MAGENTO_WEB_STATUS" == 200 ]]; then
        web_server_ready=true
        break
    fi
    if [[ "$MAGENTO_WEB_STATUS" == 500 ]]; then
        echo 'Magento local web endpoint returned HTTP 500 before becoming ready.' >&2
        cat "$MAGENTO_ROOT/var/log/exception.log" >&2 2>/dev/null || true
        cat "$MAGENTO_WEB_LOG" >&2 2>/dev/null || true
        exit 1
    fi
    kill -0 "$MAGENTO_WEB_PID" 2>/dev/null || {
        echo 'Magento PHP web server exited before becoming ready.' >&2
        cat "$MAGENTO_WEB_LOG" >&2 2>/dev/null || true
        exit 1
    }
    sleep 1
done
[[ "$web_server_ready" == true ]] || {
    printf 'Magento web server did not return HTTP 200 within 30 seconds (last status %s).\n' \
        "$MAGENTO_WEB_STATUS" >&2
    cat "$MAGENTO_WEB_LOG" >&2 2>/dev/null || true
    exit 1
}

start_scheduler || exit 1

printf 'Collecting Magento samples for store 1 and customer 1\n'
(
    cd "$MAGENTO_ROOT"
    php bin/magento energetic-collector:collect-samples \
        --auto \
        --store-id=1 \
        --customer-id=1
)

[[ -d "$ACTION_SAMPLES_DIRECTORY" ]] || {
    printf 'Sample output directory was not created: %s\n' "$ACTION_SAMPLES_DIRECTORY" >&2
    exit 1
}

for file in "$SAMPLES_INFO_FILE" "$METADATA_TABLES_FILE"; do
    [[ -s "$file" ]] || {
        printf 'Expected non-empty sample output file was not created: %s\n' "$file" >&2
        exit 1
    }
done

grep -Fxq 'store_id: 1' "$SAMPLES_INFO_FILE" || {
    printf 'Sample metadata does not identify store 1: %s\n' "$SAMPLES_INFO_FILE" >&2
    exit 1
}
grep -Fxq 'customer_id: 1' "$SAMPLES_INFO_FILE" || {
    printf 'Sample metadata does not identify customer 1: %s\n' "$SAMPLES_INFO_FILE" >&2
    exit 1
}
grep -Eq '^product_types: .+' "$SAMPLES_INFO_FILE" || {
    printf 'No product types were recorded in %s\n' "$SAMPLES_INFO_FILE" >&2
    exit 1
}

IFS=',' read -r -a product_types < <(
    sed -n 's/^product_types: //p' "$SAMPLES_INFO_FILE" | head -n 1
)
(( ${#product_types[@]} > 0 )) || {
    printf 'No product types were recorded in %s\n' "$SAMPLES_INFO_FILE" >&2
    exit 1
}

sample_count=0
for product_type in "${product_types[@]}"; do
    product_type=${product_type//[[:space:]]/}
    [[ "$product_type" =~ ^[a-z_]+$ ]] || {
        printf 'Invalid product type in %s: %s\n' "$SAMPLES_INFO_FILE" "$product_type" >&2
        exit 1
    }

    for variation in cold/guest cold/customer hot/guest hot/customer; do
        cache_state=${variation%%/*}
        customer_type=${variation##*/}
        file="$ACTION_SAMPLES_DIRECTORY/$cache_state/$product_type/$customer_type.yaml"
        [[ -s "$file" ]] || {
            printf 'Expected non-empty sample YAML file was not created: %s\n' "$file" >&2
            exit 1
        }
        grep -Eq '^collected_queries:' "$file" || {
            printf 'Sample YAML has no collected queries: %s\n' "$file" >&2
            exit 1
        }
        grep -Eq '^request_attributes:' "$file" || {
            printf 'Sample YAML has no request attributes: %s\n' "$file" >&2
            exit 1
        }
        ((sample_count += 1))
    done
done

printf 'Verified sample output directory: %s\n' "$ACTION_SAMPLES_DIRECTORY"
printf 'Verified %d sample YAML files across %d product types, samples.txt, and metadata_tables.yaml\n' \
    "$sample_count" "${#product_types[@]}"
