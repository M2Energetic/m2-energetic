#!/usr/bin/env bash
set -Eeuo pipefail

MODULE_SOURCE_INPUT=${1:?Usage: run-magento-integration.sh <module-checkout>}
MODULE_SOURCE_DIR=$(cd "$MODULE_SOURCE_INPUT" && pwd -P)
CI_PLATFORM=${CI_PLATFORM:?CI_PLATFORM must be linux or macos}
MAGENTO_VERSION=${MAGENTO_VERSION:?MAGENTO_VERSION is required}
PHP_VERSION=${PHP_VERSION:?PHP_VERSION is required}
COMPOSER_VERSION=${COMPOSER_VERSION:?COMPOSER_VERSION is required}
MARIADB_VERSION=${MARIADB_VERSION:?MARIADB_VERSION is required}
REDIS_VERSION=${REDIS_VERSION:?REDIS_VERSION is required}
OPENSEARCH_VERSION=${OPENSEARCH_VERSION:?OPENSEARCH_VERSION is required}
OPENSEARCH_SNAPSHOT_SHA512=${OPENSEARCH_SNAPSHOT_SHA512:-}
JAVA_HOME=${JAVA_HOME:-}
OPENSEARCH_HOST=${OPENSEARCH_HOST:-127.0.0.1}
OPENSEARCH_PORT=${OPENSEARCH_PORT:-9200}

RUNNER_TEMP=${RUNNER_TEMP:-${TMPDIR:-/tmp}}
CI_ROOT="$RUNNER_TEMP/m2energetic-ci/${CI_PLATFORM}-magento-${MAGENTO_VERSION}-php-${PHP_VERSION}"
LOG_DIR="$CI_ROOT/diagnostics"
MAGENTO_ROOT="$CI_ROOT/magento"
SAMPLE_DATA_ROOT="$CI_ROOT/magento-sample-data"
OPENSEARCH_HOME=
OPENSEARCH_PID=
MARIADB_PID=
SCHEDULER_PID=
MARIADB_BASEDIR=
MARIADB_BASEDIR_ARGS=()
MYSQL_SOCKET="$CI_ROOT/mysql.sock"
MYSQL_DATA="$CI_ROOT/mysql-data"
MYSQL_LOG="$CI_ROOT/mariadb.log"
OPENSEARCH_LOG="$CI_ROOT/opensearch.log"
case "$MAGENTO_VERSION" in
    2.4.6-p15)
        MYSQL_SERVICE_TAG=10.11
        ;;
    2.4.9)
        MYSQL_SERVICE_TAG=12.3
        ;;
    *)
        echo "Unsupported Magento matrix version: $MAGENTO_VERSION" >&2
        exit 1
        ;;
esac
[[ "$MARIADB_VERSION" == "$MYSQL_SERVICE_TAG" ]] || {
    echo "Magento $MAGENTO_VERSION requires the matrix-pinned MariaDB $MYSQL_SERVICE_TAG; got $MARIADB_VERSION." >&2
    exit 1
}
case "$CI_PLATFORM:$MAGENTO_VERSION:$MARIADB_VERSION" in
    linux:2.4.6-p15:10.11|linux:2.4.9:12.3|macos:2.4.6-p15:10.11|macos:2.4.9:12.3)
        ;;
    *)
        echo "Unsupported integration matrix combination: $CI_PLATFORM:$MAGENTO_VERSION:MariaDB $MARIADB_VERSION." >&2
        exit 1
        ;;
esac

mkdir -p "$CI_ROOT" "$LOG_DIR"
case "$CI_ROOT/" in
    "$RUNNER_TEMP"/*) ;;
    *) printf 'Refusing to use unexpected CI working directory: %s\n' "$CI_ROOT" >&2; exit 1 ;;
esac
exec > >(tee -a "$LOG_DIR/integration.log") 2>&1

log() {
    printf '\n[%s] %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*"
}

fail_with_tail() {
    local file=$1
    if [[ -f "$file" ]]; then
        printf '\n--- last 120 lines: %s ---\n' "$file"
        tail -n 120 "$file"
    fi
}

wait_for_tcp() {
    local host=$1
    local port=$2
    local timeout=$3
    local attempt
    for ((attempt = 0; attempt < timeout; attempt++)); do
        if php -r '
            $socket = @fsockopen($argv[1], (int) $argv[2], $errno, $errstr, 1);
            if ($socket) {
                fclose($socket);
                exit(0);
            }
            exit(1);
        ' "$host" "$port"; then
            return 0
        fi
        sleep 1
    done
    return 1
}

wait_for_redis() {
    local timeout=$1
    local attempt
    for ((attempt = 0; attempt < timeout; attempt++)); do
        if php -r '
            $socket = @fsockopen($argv[1], (int) $argv[2], $errno, $error, 1.0);
            if ($socket === false) {
                exit(1);
            }
            fwrite($socket, "*1\r\n$4\r\nPING\r\n");
            $response = fgets($socket);
            fclose($socket);
            exit($response === "+PONG\r\n" ? 0 : 1);
        ' "$REDIS_HOST" "$REDIS_PORT"; then
            return 0
        fi
        sleep 1
    done
    return 1
}

wait_for_http() {
    local host=$1
    local port=$2
    local timeout=$3
    local attempt
    for ((attempt = 0; attempt < timeout; attempt++)); do
        if curl --silent --fail --max-time 3 "http://${host}:${port}/" >/dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done
    return 1
}

wait_for_http_code() {
    local host=$1
    local port=$2
    local timeout=$3
    local expected_status=$4
    local attempt
    local status
    for ((attempt = 0; attempt < timeout; attempt++)); do
        status=$(curl --silent --output /dev/null --max-time 3 \
            --write-out '%{http_code}' "http://${host}:${port}/" 2>/dev/null || true)
        if [[ "$status" == "$expected_status" ]]; then
            return 0
        fi
        sleep 1
    done
    return 1
}

wait_for_opensearch() {
    local timeout=$1
    local attempt
    local response
    for ((attempt = 0; attempt < timeout; attempt++)); do
        response=$(curl --silent --show-error --max-time 3 \
            "http://${OPENSEARCH_HOST}:${OPENSEARCH_PORT}/" 2>/dev/null || true)
        if php -r '
            $response = json_decode(stream_get_contents(STDIN), true);
            exit(
                is_array($response)
                && ($response["version"]["number"] ?? null) === $argv[1]
                ? 0
                : 1
            );
        ' "$OPENSEARCH_VERSION" <<< "$response"; then
            printf '%s\n' "$response" > "$LOG_DIR/opensearch-version.json"
            return 0
        fi
        sleep 1
    done
    return 1
}

stop_pid() {
    local pid=${1:-}
    local attempt
    [[ -n "$pid" ]] || return 0
    kill -0 "$pid" 2>/dev/null || return 0
    kill -TERM "$pid" 2>/dev/null || true
    for attempt in {1..30}; do
        kill -0 "$pid" 2>/dev/null || break
        sleep 1
    done
    if kill -0 "$pid" 2>/dev/null; then
        kill -KILL "$pid" 2>/dev/null || true
    fi
    wait "$pid" 2>/dev/null || true
}

collect_diagnostics() {
    mkdir -p "$LOG_DIR"
    if [[ -d "$MAGENTO_ROOT/var/log" ]]; then
        cp -R "$MAGENTO_ROOT/var/log" "$LOG_DIR/magento-log" 2>/dev/null || true
    fi
    if [[ -d "$MAGENTO_ROOT/var/energetic" ]]; then
        mkdir -p "$LOG_DIR/energetic"
        for name in scheduler/process.log scheduler/process.pid; do
            if [[ -f "$MAGENTO_ROOT/var/energetic/$name" ]]; then
                mkdir -p "$LOG_DIR/energetic/$(dirname "$name")"
                cp "$MAGENTO_ROOT/var/energetic/$name" "$LOG_DIR/energetic/$name" 2>/dev/null || true
            fi
        done
    fi
    for file in "$MYSQL_LOG" "$OPENSEARCH_LOG"; do
        if [[ -f "$file" ]]; then
            cp "$file" "$LOG_DIR/$(basename "$file")" 2>/dev/null || true
        fi
    done
}

cleanup() {
    local status=$?
    trap - EXIT
    collect_diagnostics
    if [[ -n "$SCHEDULER_PID" ]]; then
        log "Stopping M2Energetic scheduler PID $SCHEDULER_PID"
        stop_pid "$SCHEDULER_PID"
    fi
    if [[ "$CI_PLATFORM" == macos ]]; then
        stop_pid "$MARIADB_PID"
        stop_pid "$OPENSEARCH_PID"
    fi
    collect_diagnostics
    if [[ "$status" -ne 0 ]]; then
        fail_with_tail "$LOG_DIR/integration.log"
    fi
    exit "$status"
}
trap cleanup EXIT

log "Starting Magento $MAGENTO_VERSION / PHP $PHP_VERSION integration on $CI_PLATFORM"
log "Redis is an explicit user requirement. Adobe marks Redis cache unsupported for these Magento releases; the version rows are experimental."
if [[ -z "${MAGENTO_PUBLIC_KEY:-}" || -z "${MAGENTO_PRIVATE_KEY:-}" ]]; then
    echo 'Configure the MAGENTO_PUBLIC_KEY and MAGENTO_PRIVATE_KEY GitHub Actions secrets to install Magento dependencies.' >&2
    exit 1
fi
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
if [[ "$CI_PLATFORM" == macos ]]; then
    echo '::warning title=macOS Intel OpenSearch snapshot::This job uses the upstream macOS x64 OpenSearch min development snapshot; it is not a production release and may change over time.'
fi
if [[ "$MAGENTO_VERSION" == 2.4.9 ]]; then
    echo '::warning title=Experimental Redis compatibility::Adobe does not support Redis cache for Magento 2.4.9. This requested integration matrix intentionally exercises Redis for default cache, page cache, sessions, and M2Energetic connections.'
fi

install_macports_mariadb_10_11() {
    local macports_package="$CI_ROOT/MacPorts-2.12.7-15-Sequoia.pkg"
    local macports_package_sha256=87b2e87ed7adc4aca947b42eb7ff991614cc0edfccb486237f2bbc75f28aae63
    local macports_prefix=/opt/local

    log 'Building MariaDB 10.11 with MacPorts because the Homebrew Intel bottle is not runnable'
    curl --fail --location --retry 3 --retry-delay 2 \
        'https://github.com/macports/macports-base/releases/download/v2.12.7/MacPorts-2.12.7-15-Sequoia.pkg' \
        --output "$macports_package"
    printf '%s  %s\n' "$macports_package_sha256" "$macports_package" \
        | shasum -a 256 --check
    sudo installer -pkg "$macports_package" -target /
    export PATH="$macports_prefix/bin:$macports_prefix/sbin:$PATH"
    sudo "$macports_prefix/bin/port" -N selfupdate
    sudo "$macports_prefix/bin/port" -N install mariadb-10.11-server

    MARIADB_HOME="$macports_prefix/lib/mariadb-10.11"
    MARIADB_BIN="$MARIADB_HOME/bin"
    MARIADB_SERVER="$MARIADB_BIN/mariadbd"
    [[ -x "$MARIADB_SERVER" ]] || MARIADB_SERVER="$MARIADB_BIN/mysqld"
    MARIADB_INSTALL_DB="$MARIADB_BIN/mariadb-install-db"
    [[ -x "$MARIADB_INSTALL_DB" ]] || MARIADB_INSTALL_DB="$MARIADB_BIN/mysql_install_db"
    [[ -x "$MARIADB_SERVER" && -x "$MARIADB_INSTALL_DB" ]] || {
        echo "MacPorts MariaDB server or install-db utility not found below $MARIADB_HOME." >&2
        exit 1
    }
    file "$MARIADB_SERVER" | grep -Eq 'Mach-O 64-bit .*x86_64' || {
        echo 'The MacPorts package does not contain an Intel macOS MariaDB server binary.' >&2
        exit 1
    }
    "$MARIADB_SERVER" --no-defaults --version >/dev/null
    [[ -f "$macports_prefix/share/mariadb-10.11/fill_help_tables.sql" ]] || {
        echo 'MacPorts MariaDB support SQL files were not installed below its prefix.' >&2
        exit 1
    }
    MARIADB_BASEDIR_ARGS=(--basedir="$macports_prefix")
}

install_homebrew_mariadb_10_11_bottle() {
    local cellar
    local opt

    HOMEBREW_NO_AUTO_UPDATE=1 brew install --force-bottle \
        groonga lz4 lzo openssl@3 pcre2 xz zstd || return 1
    cellar=$(brew --cellar)
    opt="$(brew --prefix)/opt"
    mkdir -p "$cellar" "$opt"
    tar -xzf "$MARIADB_BOTTLE" -C "$cellar"
    MARIADB_HOME="$cellar/mariadb@10.11/$MARIADB_FULL_VERSION"
    ln -sfn "$MARIADB_HOME" "$opt/mariadb@10.11"
    [[ -x "$MARIADB_HOME/bin/mariadbd" ]] \
        && "$(brew --prefix)/opt/openssl@3/bin/openssl" version >/dev/null 2>&1 \
        && "$MARIADB_HOME/bin/mariadbd" --no-defaults --version >/dev/null 2>&1
}

case "$CI_PLATFORM" in
    linux)
        [[ "$(uname -s)" == Linux && "$(uname -m)" == x86_64 ]] || {
            echo 'The Linux matrix requires an x86_64 Linux runner.' >&2
            exit 1
        }
        ;;
    macos)
        [[ "$(uname -s)" == Darwin && "$(uname -m)" == x86_64 ]] || {
            echo 'The macOS matrix requires an Intel x86_64 runner.' >&2
            exit 1
        }
        ;;
    *)
        echo "Unsupported CI_PLATFORM: $CI_PLATFORM" >&2
        exit 1
        ;;
esac

if [[ "$CI_PLATFORM" == macos ]]; then
    MARIADB_HOME=
    if [[ "$MARIADB_VERSION" == 10.11 ]]; then
        MARIADB_FULL_VERSION=10.11.19
        MARIADB_BOTTLE_SHA256=c429bbc82e0b3e40da70d9be543ac31327a796413ad7d37e8751758660829ebe
        MARIADB_BOTTLE="$CI_ROOT/mariadb@10.11-${MARIADB_FULL_VERSION}.sonoma.bottle.tar.gz"
        MARIADB_BOTTLE_URL="https://ghcr.io/v2/homebrew/core/mariadb/10.11/blobs/sha256:${MARIADB_BOTTLE_SHA256}"

        log "Downloading the pinned Homebrew MariaDB ${MARIADB_FULL_VERSION} Intel bottle"
        GHCR_TOKEN=$(curl --fail --silent --show-error \
            'https://ghcr.io/token?scope=repository%3Ahomebrew%2Fcore%2Fmariadb%3Apull' \
            | python3 -c 'import json, sys; print(json.load(sys.stdin)["token"])')
        curl --fail --location --retry 3 --retry-delay 2 \
            --header "Authorization: Bearer ${GHCR_TOKEN}" \
            "$MARIADB_BOTTLE_URL" --output "$MARIADB_BOTTLE"
        unset GHCR_TOKEN
        printf '%s  %s\n' "$MARIADB_BOTTLE_SHA256" "$MARIADB_BOTTLE" \
            | shasum -a 256 --check

        if command -v brew >/dev/null 2>&1 \
            && install_homebrew_mariadb_10_11_bottle; then
            MARIADB_BASEDIR="$MARIADB_HOME"
            MARIADB_BASEDIR_ARGS=(--basedir="$MARIADB_BASEDIR")
            log "Installed MariaDB ${MARIADB_FULL_VERSION} from its pinned Intel bottle"
        else
            log 'The Intel bottle failed its server-binary compatibility check'
            install_macports_mariadb_10_11
        fi
    else
        MARIADB_FULL_VERSION=12.3.4
        MARIADB_ARCHIVE="mariadb-${MARIADB_FULL_VERSION}-macos15-x86-64bit-sandbox.tar.gz"
        MARIADB_ARCHIVE_SHA256=64523409c8c841a004f283d60745c80a349b07336c7acbef6f6b05f11a0ba7a7
        MARIADB_ARCHIVE_URL="https://github.com/mariadb-corporation/mariadb-shell/releases/download/v26.12.0/${MARIADB_ARCHIVE}"
        log "Downloading the official MariaDB ${MARIADB_FULL_VERSION} macOS Intel sandbox server binary"
        curl --fail --location --retry 3 --retry-delay 2 \
            "$MARIADB_ARCHIVE_URL" --output "$CI_ROOT/$MARIADB_ARCHIVE"
        printf '%s  %s\n' "$MARIADB_ARCHIVE_SHA256" "$CI_ROOT/$MARIADB_ARCHIVE" \
            | shasum -a 256 --check
        tar -xzf "$CI_ROOT/$MARIADB_ARCHIVE" -C "$CI_ROOT"
        MARIADB_HOME="$CI_ROOT/mariadb-12.3.4-macos15-x86-64bit-sandbox"
        MARIADB_BASEDIR="$MARIADB_HOME"
        MARIADB_BASEDIR_ARGS=(--basedir="$MARIADB_BASEDIR")
    fi

    MARIADB_BIN="$MARIADB_HOME/bin"
    MARIADB_SERVER="$MARIADB_BIN/mariadbd"
    [[ -x "$MARIADB_SERVER" ]] || MARIADB_SERVER="$MARIADB_BIN/mysqld"
    MARIADB_INSTALL_DB="$MARIADB_HOME/scripts/mariadb-install-db"
    [[ -x "$MARIADB_INSTALL_DB" ]] || MARIADB_INSTALL_DB="$MARIADB_BIN/mariadb-install-db"
    [[ -x "$MARIADB_INSTALL_DB" ]] || MARIADB_INSTALL_DB="$MARIADB_BIN/mysql_install_db"
    [[ -x "$MARIADB_SERVER" && -x "$MARIADB_INSTALL_DB" ]] || {
        echo "MariaDB server or install-db utility not found below $MARIADB_HOME." >&2
        exit 1
    }
    file "$MARIADB_SERVER" | grep -Eq 'Mach-O 64-bit .*x86_64' || {
        echo 'The selected MariaDB package does not contain an Intel macOS server binary.' >&2
        exit 1
    }

    log 'Initializing and starting the isolated MariaDB service'
    mkdir -p "$MYSQL_DATA" "$CI_ROOT/mysql-tmp"
    "$MARIADB_INSTALL_DB" --no-defaults \
        --user="$(id -un)" \
        "${MARIADB_BASEDIR_ARGS[@]}" \
        --datadir="$MYSQL_DATA" \
        --tmpdir="$CI_ROOT/mysql-tmp" \
        --auth-root-authentication-method=normal \
        --skip-test-db
    "$MARIADB_SERVER" --no-defaults \
        --user="$(id -un)" \
        "${MARIADB_BASEDIR_ARGS[@]}" \
        --datadir="$MYSQL_DATA" \
        --tmpdir="$CI_ROOT/mysql-tmp" \
        --bind-address=127.0.0.1 \
        --port="$DB_PORT" \
        --socket="$MYSQL_SOCKET" \
        --pid-file="$CI_ROOT/mariadb.pid" \
        --log-error="$MYSQL_LOG" \
        >"$LOG_DIR/mariadb-stdout.log" 2>&1 &
    MARIADB_PID=$!
    wait_for_tcp "$DB_HOST" "$DB_PORT" 120 || {
        echo 'MariaDB did not accept TCP connections.' >&2
        fail_with_tail "$MYSQL_LOG"
        fail_with_tail "$LOG_DIR/mariadb-stdout.log"
        exit 1
    }
    MYSQL_SOCKET="$MYSQL_SOCKET" \
        DB_NAME="$DB_NAME" \
        DB_USER="$DB_USER" \
        DB_PASSWORD="$DB_PASSWORD" \
        php -r '
            $pdo = null;
            for ($attempt = 0; $attempt < 30; $attempt++) {
                try {
                    $pdo = new PDO(
                        "mysql:unix_socket=" . getenv("MYSQL_SOCKET"),
                        "root",
                        "",
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
                    );
                    break;
                } catch (PDOException $exception) {
                    if ($attempt === 29) {
                        throw $exception;
                    }
                    usleep(500000);
                }
            }
            $database = "`" . str_replace("`", "``", getenv("DB_NAME")) . "`";
            $user = $pdo->quote(getenv("DB_USER")) . "@" . $pdo->quote("%");
            $password = $pdo->quote(getenv("DB_PASSWORD"));
            $pdo->exec("CREATE DATABASE " . $database . " CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
            $pdo->exec("CREATE USER " . $user . " IDENTIFIED BY " . $password);
            $pdo->exec("GRANT ALL PRIVILEGES ON " . $database . ".* TO " . $user);
            $pdo->exec("FLUSH PRIVILEGES");
        '

    log "Verifying the preinstalled native Redis ${REDIS_VERSION} binary"
    wait_for_redis 120 || {
        echo 'The native Redis setup action did not leave Redis ready.' >&2
        exit 1
    }

    log "Downloading the official macOS x64 OpenSearch $OPENSEARCH_VERSION min snapshot"
    case "$OPENSEARCH_VERSION" in
        2.19.7-SNAPSHOT|3.9.0-SNAPSHOT) ;;
        *)
            echo "Unsupported macOS OpenSearch snapshot: $OPENSEARCH_VERSION." >&2
            exit 1
            ;;
    esac
    OPENSEARCH_ARCHIVE="opensearch-min-${OPENSEARCH_VERSION}-darwin-x64-latest.tar.gz"
    [[ "$OPENSEARCH_SNAPSHOT_SHA512" =~ ^[0-9a-f]{128}$ ]] || {
        echo 'A pinned 128-character OpenSearch snapshot SHA-512 is required for macOS.' >&2
        exit 1
    }
    OPENSEARCH_SNAPSHOT_URL="https://artifacts.opensearch.org/snapshots/core/opensearch/${OPENSEARCH_VERSION}/${OPENSEARCH_ARCHIVE}"
    OPENSEARCH_ARCHIVE_PATH="$CI_ROOT/$OPENSEARCH_ARCHIVE"
    curl --fail --location --retry 3 --retry-delay 2 \
        "$OPENSEARCH_SNAPSHOT_URL" --output "$OPENSEARCH_ARCHIVE_PATH"
    curl --fail --location --retry 3 --retry-delay 2 \
        "${OPENSEARCH_SNAPSHOT_URL}.sha512" --output "${OPENSEARCH_ARCHIVE_PATH}.sha512"
    curl --fail --location --retry 3 --retry-delay 2 \
        "${OPENSEARCH_SNAPSHOT_URL}.build-manifest.yml" \
        --output "$LOG_DIR/opensearch-snapshot-build-manifest.yml"
    grep -Eq "^[[:space:]]+version: ${OPENSEARCH_VERSION}$" \
        "$LOG_DIR/opensearch-snapshot-build-manifest.yml" || {
        echo 'The OpenSearch snapshot build manifest reports an unexpected version.' >&2
        exit 1
    }
    grep -Eq '^[[:space:]]+platform: darwin$' \
        "$LOG_DIR/opensearch-snapshot-build-manifest.yml" || {
        echo 'The OpenSearch snapshot build manifest does not declare platform darwin.' >&2
        exit 1
    }
    grep -Eq '^[[:space:]]+architecture: x64$' \
        "$LOG_DIR/opensearch-snapshot-build-manifest.yml" || {
        echo 'The OpenSearch snapshot build manifest does not declare architecture x64.' >&2
        exit 1
    }
    printf '%s  %s\n' "$OPENSEARCH_SNAPSHOT_SHA512" "$OPENSEARCH_ARCHIVE" \
        > "$CI_ROOT/opensearch-snapshot-expected.sha512"
    (
        cd "$CI_ROOT"
        expected_checksum=$(awk 'NR == 1 { print $1 }' opensearch-snapshot-expected.sha512)
        downloaded_checksum=$(awk 'NR == 1 { print $1 }' "${OPENSEARCH_ARCHIVE}.sha512")
        [[ "$downloaded_checksum" == "$expected_checksum" ]] || {
            echo 'The OpenSearch snapshot SHA-512 does not match the pinned matrix value.' >&2
            exit 1
        }
        shasum -a 512 --check "${OPENSEARCH_ARCHIVE}.sha512"
    )
    tar -xzf "$OPENSEARCH_ARCHIVE_PATH" -C "$CI_ROOT"
    OPENSEARCH_HOME="$CI_ROOT/opensearch-${OPENSEARCH_VERSION}"
    [[ -x "$OPENSEARCH_HOME/bin/opensearch" ]] || {
        echo "The OpenSearch snapshot archive did not contain an executable bin/opensearch: $OPENSEARCH_HOME" >&2
        exit 1
    }
    JAVA_HOME="$OPENSEARCH_HOME/jdk.app/Contents/Home"
    [[ -x "$JAVA_HOME/bin/java" ]] || {
        echo "The OpenSearch snapshot does not contain its expected macOS JDK at '$JAVA_HOME'." >&2
        exit 1
    }
    file "$JAVA_HOME/bin/java" | grep -Eq 'Mach-O 64-bit executable x86_64' || {
        echo 'The OpenSearch snapshot JDK is not a macOS Intel x86_64 executable.' >&2
        exit 1
    }
    export JAVA_HOME OPENSEARCH_JAVA_HOME="$JAVA_HOME"
    export PATH="$JAVA_HOME/bin:$PATH"
    OPENSEARCH_DATA="$CI_ROOT/opensearch-data"
    mkdir -p "$OPENSEARCH_DATA"
    (
        ulimit -n 8192 || true
        cd "$OPENSEARCH_HOME"
        export JAVA_HOME OPENSEARCH_PORT OPENSEARCH_JAVA_HOME
        export OPENSEARCH_JAVA_OPTS='-Xms512m -Xmx512m'
        ./bin/opensearch \
            -Ediscovery.type=single-node \
            -Ehttp.host="$OPENSEARCH_HOST" \
            -Ehttp.port="$OPENSEARCH_PORT" \
            -Etransport.port=9300 \
            -Epath.data="$OPENSEARCH_DATA" \
            >"$OPENSEARCH_LOG" 2>&1 &
        echo "$!" > "$CI_ROOT/opensearch.pid"
    )
    OPENSEARCH_PID=$(tr -d '\r\n' < "$CI_ROOT/opensearch.pid")
    [[ "$OPENSEARCH_PID" =~ ^[0-9]+$ ]] || {
        echo 'Could not determine the OpenSearch process ID.' >&2
        exit 1
    }
    wait_for_opensearch 900 || {
        echo "OpenSearch $OPENSEARCH_VERSION snapshot did not become ready." >&2
        fail_with_tail "$OPENSEARCH_LOG"
        exit 1
    }
    response=$(curl --fail --silent --show-error \
        "http://${OPENSEARCH_HOST}:${OPENSEARCH_PORT}/")
    printf '%s\n' "$response" > "$LOG_DIR/opensearch-version.json"
    php -r '
        $response = json_decode(stream_get_contents(STDIN), true);
        exit(
            is_array($response)
            && ($response["version"]["number"] ?? null) === $argv[1]
            ? 0
            : 1
        );
    ' "$OPENSEARCH_VERSION" < "$LOG_DIR/opensearch-version.json" || {
        echo 'OpenSearch snapshot returned an unexpected version.' >&2
        exit 1
    }
    kill -0 "$OPENSEARCH_PID" 2>/dev/null || {
        echo 'The OpenSearch process is no longer running after the readiness check.' >&2
        exit 1
    }
else
    log 'Verifying Linux service-container endpoints'
    wait_for_tcp "$DB_HOST" "$DB_PORT" 120 || {
        echo 'MariaDB service container did not become ready.' >&2
        exit 1
    }
    wait_for_redis 120 || {
        echo 'Redis service container did not become ready.' >&2
        exit 1
    }
    wait_for_opensearch 180 || {
        echo 'OpenSearch service container did not become ready.' >&2
        exit 1
    }
fi

COMPOSER_BIN=$(command -v composer)
if [[ "$CI_PLATFORM" == macos ]]; then
    COMPOSER_BIN="$RUNNER_TEMP/m2energetic-ci/composer.phar"
    curl --fail --location --retry 3 --retry-delay 2 \
        "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar" \
        --output "$COMPOSER_BIN"
    chmod +x "$COMPOSER_BIN"
fi
COMPOSER_VERSION_ACTUAL=$(php "$COMPOSER_BIN" --version --no-ansi | awk '{print $3}')
[[ "$COMPOSER_VERSION_ACTUAL" == "$COMPOSER_VERSION" ]] || {
    echo "Expected Composer $COMPOSER_VERSION, got $COMPOSER_VERSION_ACTUAL." >&2
    php "$COMPOSER_BIN" --version --no-ansi >&2
    exit 1
}
composer() {
    php "$COMPOSER_BIN" "$@"
}

log 'Checking Magento runtime requirements and PHP extensions'
[[ "$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')" == "$PHP_VERSION" ]] || {
    echo "The active PHP CLI version does not match $PHP_VERSION." >&2
    php -v
    exit 1
}
php -r '
$required = ["bcmath", "curl", "dom", "fileinfo", "ftp", "gd", "iconv", "intl", "mbstring", "openssl", "pdo_mysql", "soap", "sockets", "sodium", "xsl", "zip", "redis"];
$missing = array_values(array_filter($required, static function ($extension) {
    return !extension_loaded($extension);
}));
if ($missing) {
    fwrite(STDERR, "Missing PHP extensions: " . implode(", ", $missing) . PHP_EOL);
    exit(1);
}
printf("PHP %s with required Magento and M2Energetic extensions is ready.%s", PHP_VERSION, PHP_EOL);
'

log "Cloning the exact Magento Open Source release tag $MAGENTO_VERSION"
git clone --depth 1 --single-branch --branch "$MAGENTO_VERSION" \
    https://github.com/magento/magento2.git "$MAGENTO_ROOT"

log "Installing Magento dependencies with Composer $COMPOSER_VERSION"
(
    cd "$MAGENTO_ROOT"
    composer install --no-interaction --no-progress --prefer-dist --optimize-autoloader
)

log "Checking out matching Magento Sample Data tag $MAGENTO_VERSION"
git clone --depth 1 --single-branch --branch "$MAGENTO_VERSION" \
    https://github.com/magento/magento2-sample-data.git "$SAMPLE_DATA_ROOT"
log "Resolving annotated Sample Data tag $MAGENTO_VERSION to its commit"
git -C "$SAMPLE_DATA_ROOT" checkout --detach "refs/tags/$MAGENTO_VERSION^{}"
php "$SAMPLE_DATA_ROOT/dev/tools/build-sample-data.php" --ce-source="$MAGENTO_ROOT"

log 'Adding the current M2Energetic checkout as an in-project Composer path repository'
[[ -f "$MODULE_SOURCE_DIR/composer.json" ]] || {
    echo "The M2Energetic checkout has no composer.json: $MODULE_SOURCE_DIR" >&2
    exit 1
}
mv "$MODULE_SOURCE_DIR" "$MAGENTO_ROOT/ci-module"
(
    cd "$MAGENTO_ROOT"
    composer config repositories.m2energetic \
        '{"type":"path","url":"ci-module","options":{"symlink":true}}' --json
    composer require --no-interaction --no-progress --prefer-dist pcode/m2-energetic:^1.0
)

PACKAGE_LINK="$MAGENTO_ROOT/vendor/pcode/m2-energetic"
[[ -L "$PACKAGE_LINK" ]] || {
    echo 'Composer did not create the expected symlink for the local M2Energetic path package.' >&2
    ls -la "$MAGENTO_ROOT/vendor/pcode" >&2 || true
    exit 1
}
[[ "$(cd "$PACKAGE_LINK" && pwd -P)" == "$MAGENTO_ROOT/ci-module" ]] || {
    echo 'Composer resolved pcode/m2-energetic to a package other than the current workflow checkout.' >&2
    exit 1
}
[[ -f "$MAGENTO_ROOT/var/energetic/schedules/default_luma/magento/catalog_product_view/cold/simple/guest.yaml" ]] || {
    echo 'The Magento Composer installer did not deploy the module schedule map into var/energetic/schedules.' >&2
    exit 1
}

log 'Installing Magento and the linked sample-data modules'
ADMIN_PASSWORD="Ci-Magento-$(openssl rand -hex 10)!aA1"
(
    cd "$MAGENTO_ROOT"
    php bin/magento setup:install \
        --base-url='http://127.0.0.1/' \
        --db-host="$DB_HOST" \
        --db-port="$DB_PORT" \
        --db-name="$DB_NAME" \
        --db-user="$DB_USER" \
        --db-password="$DB_PASSWORD" \
        --admin-firstname=CI \
        --admin-lastname=Integration \
        --admin-email=ci@example.invalid \
        --admin-user=ci_admin \
        --admin-password="$ADMIN_PASSWORD" \
        --language=en_US \
        --currency=USD \
        --timezone=UTC \
        --use-rewrites=1 \
        --search-engine=opensearch \
        --opensearch-host="$OPENSEARCH_HOST" \
        --opensearch-port="$OPENSEARCH_PORT" \
        --opensearch-index-prefix=m2energetic_ci \
        --opensearch-enable-auth=0 \
        --opensearch-timeout=15 \
        --cache-backend=redis \
        --cache-backend-redis-server="$REDIS_HOST" \
        --cache-backend-redis-port="$REDIS_PORT" \
        --cache-backend-redis-db=0 \
        --page-cache=redis \
        --page-cache-redis-server="$REDIS_HOST" \
        --page-cache-redis-port="$REDIS_PORT" \
        --page-cache-redis-db=1 \
        --session-save=redis \
        --session-save-redis-host="$REDIS_HOST" \
        --session-save-redis-port="$REDIS_PORT" \
        --session-save-redis-db=2 \
        --use-sample-data
)

log 'Verifying successful Sample Data installation and fixture records'
SAMPLE_STATE="$MAGENTO_ROOT/var/.sample-data-state.flag"
[[ -f "$SAMPLE_STATE" ]] || {
    echo 'Magento did not write its Sample Data installation state file.' >&2
    exit 1
}
if grep -qi 'error' "$SAMPLE_STATE"; then
    echo 'Magento Sample Data reported an error state.' >&2
    cat "$SAMPLE_STATE" >&2
    exit 1
fi
grep -qi 'installed' "$SAMPLE_STATE" || {
    echo 'Magento Sample Data state is not marked installed.' >&2
    cat "$SAMPLE_STATE" >&2
    exit 1
}
php -r '
$dsn = sprintf("mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4", getenv("DB_HOST"), getenv("DB_PORT"), getenv("DB_NAME"));
$pdo = new PDO($dsn, getenv("DB_USER"), getenv("DB_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach (["catalog_product_entity", "catalog_category_entity", "cms_page"] as $table) {
    $count = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    printf("Sample Data fixture table %s: %d rows%s", $table, $count, PHP_EOL);
    if ($count < 1) {
        fwrite(STDERR, "Sample Data fixture table {$table} is empty." . PHP_EOL);
        exit(1);
    }
}
'

log 'Verifying module registration, enablement and Magento schema state'
(
    cd "$MAGENTO_ROOT"
    php bin/magento module:enable PCODE_M2Energetic
    php bin/magento setup:upgrade
    php bin/magento module:status --enabled > "$LOG_DIR/enabled-modules.log"
    grep -Fx 'PCODE_M2Energetic' "$LOG_DIR/enabled-modules.log"
    php bin/magento setup:db:status
    php bin/magento cache:flush
)

log 'Checking installed module schedule files and its generated scheduler key'
[[ -f "$MAGENTO_ROOT/var/energetic/scheduler/config.toml" ]] || {
    echo 'M2Energetic recurring setup did not create the scheduler configuration.' >&2
    exit 1
}
grep -Eq '^crypt_key = "[0-9a-f]{64}"$' "$MAGENTO_ROOT/var/energetic/scheduler/config.toml" || {
    echo 'The scheduler configuration does not contain the expected generated crypt key.' >&2
    exit 1
}

case "$CI_PLATFORM:$(uname -m)" in
    linux:x86_64) SCHEDULER_BINARY=m2energetic-scheduler-linux-amd64 ;;
    macos:x86_64) SCHEDULER_BINARY=m2energetic-scheduler-darwin-amd64 ;;
    *) echo "No scheduler artifact is mapped for $CI_PLATFORM/$(uname -m)." >&2; exit 1 ;;
esac
SCHEDULER_PATH="$MAGENTO_ROOT/ci-module/bin/$SCHEDULER_BINARY"
[[ -x "$SCHEDULER_PATH" ]] || chmod +x "$SCHEDULER_PATH"
[[ -x "$SCHEDULER_PATH" ]] || {
    echo "The expected scheduler executable is missing: $SCHEDULER_PATH" >&2
    exit 1
}
file "$SCHEDULER_PATH"
if [[ "$CI_PLATFORM" == macos ]]; then
    file "$SCHEDULER_PATH" | grep -Eq 'Mach-O 64-bit executable x86_64' || {
        echo 'The macOS scheduler artifact is not an Intel Mach-O executable.' >&2
        exit 1
    }
else
    file "$SCHEDULER_PATH" | grep -Eq 'ELF 64-bit.*x86-64' || {
        echo 'The Linux scheduler artifact is not an x86_64 ELF executable.' >&2
        exit 1
    }
fi

log 'Running the energetic cron group and waiting for the long-running scheduler'
CRON_LOG="$LOG_DIR/energetic-cron.log"
PID_FILE="$MAGENTO_ROOT/var/energetic/scheduler/process.pid"
PROCESS_LOCK="$MAGENTO_ROOT/var/energetic/scheduler/process.lock"
for attempt in {1..24}; do
    if ! (cd "$MAGENTO_ROOT" && php bin/magento cron:run --group=energetic) >> "$CRON_LOG" 2>&1; then
        echo 'Magento energetic cron invocation failed.' >&2
        fail_with_tail "$CRON_LOG"
        exit 1
    fi
    if [[ -s "$PID_FILE" ]]; then
        SCHEDULER_PID=$(tr -d '\r\n' < "$PID_FILE")
        if [[ "$SCHEDULER_PID" =~ ^[0-9]+$ ]] && kill -0 "$SCHEDULER_PID" 2>/dev/null; then
            break
        fi
        SCHEDULER_PID=
    fi
    sleep 5
done
[[ -n "$SCHEDULER_PID" ]] || {
    echo 'The M2Energetic scheduler did not write a live process PID after 120 seconds.' >&2
    fail_with_tail "$CRON_LOG"
    fail_with_tail "$MAGENTO_ROOT/var/energetic/scheduler/process.log"
    exit 1
}
python3 - "$PROCESS_LOCK" <<'PY_LOCK'
import fcntl
import os
import sys
path = sys.argv[1]
fd = os.open(path, os.O_CREAT | os.O_RDWR, 0o644)
try:
    try:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        print('Scheduler process lock is held.')
    else:
        print('Scheduler PID exists, but its process lock is not held.', file=sys.stderr)
        sys.exit(1)
finally:
    os.close(fd)
PY_LOCK
PROCESS_LOG="$MAGENTO_ROOT/var/energetic/scheduler/process.log"
if [[ "$CI_PLATFORM" == macos ]]; then
    grep -q 'autoconfig: unable to open lock file' "$PROCESS_LOG" && {
        echo 'Scheduler port 9456 is already taken by an existing runner process.' >&2
        fail_with_tail "$PROCESS_LOG"
        exit 1
    }
fi
for attempt in {1..30}; do
    if grep -q 'listening for UDP triggers on' "$PROCESS_LOG" \
        && grep -q 'listening for TCP messages on' "$PROCESS_LOG"; then
        break
    fi
    kill -0 "$SCHEDULER_PID" 2>/dev/null || {
        echo 'The scheduler exited before opening its trigger listeners.' >&2
        fail_with_tail "$PROCESS_LOG"
        exit 1
    }
    sleep 1
done
grep -q 'listening for UDP triggers on' "$PROCESS_LOG" || {
    echo 'Scheduler process log does not show a UDP trigger listener.' >&2
    fail_with_tail "$PROCESS_LOG"
    exit 1
}
grep -q 'listening for TCP messages on' "$PROCESS_LOG" || {
    echo 'Scheduler process log does not show a TCP message listener.' >&2
    fail_with_tail "$PROCESS_LOG"
    exit 1
}
kill -0 "$SCHEDULER_PID" 2>/dev/null || {
    echo 'The scheduler stopped before the integration check finished.' >&2
    exit 1
}

log "Magento $MAGENTO_VERSION, PHP $PHP_VERSION, current M2Energetic checkout, Sample Data, Redis, OpenSearch and the $SCHEDULER_BINARY runtime checks passed."
