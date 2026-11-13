#!/bin/bash

set -euo pipefail

# ---------------------------------------------------------------------------
# list_tables.sh
#
# Lists metadata tables (from MetadataTablesInterface::TABLES_COLUMNS) that
# contain more than a configurable number of rows.
#
# DB connection is read from app/etc/env.php.  Individual values can be
# overridden with environment variables: DB_HOST, DB_PORT, DB_USER,
# DB_PASS, DB_NAME, DB_PREFIX.
#
# Usage:
#   ./list_tables.sh [--min-rows=N]
#
# Options:
#   --min-rows=N   Minimum row threshold (default: 100).
#   -h, --help     Show this help message.
# ---------------------------------------------------------------------------

MIN_ROWS=100
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MODULE_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"

# ---- argument parsing -----------------------------------------------------
show_help() {
    sed -n '/^# Usage:/,/^# ---/p' "${BASH_SOURCE[0]}" | sed 's/^# \?//'
    exit 0
}

for arg in "$@"; do
    case "$arg" in
        --min-rows=*)
            MIN_ROWS="${arg#*=}"
            ;;
        --min-rows)
            echo "Error: --min-rows requires a value (e.g. --min-rows=50)" >&2
            exit 1
            ;;
        -h|--help)
            show_help
            ;;
        *)
            echo "Error: Unknown argument: $arg" >&2
            echo "Run '$0 --help' for usage." >&2
            exit 1
            ;;
    esac
done

if ! [[ "$MIN_ROWS" =~ ^[0-9]+$ ]]; then
    echo "Error: --min-rows must be a non-negative integer, got: $MIN_ROWS" >&2
    exit 1
fi

# ---- findMagentoRoot (mirrors the PHP implementation) ---------------------
normalize_path() {
    local path="$1"
    if [[ "$path" == "." ]]; then
        echo "$(pwd)"
    elif [[ "${path:0:1}" != "/" ]]; then
        echo "$(pwd)/${path}"
    else
        echo "$path"
    fi
}

search_up_for_magento_root() {
    local dir
    dir="$(realpath "$1" 2>/dev/null || echo "$1")"
    while [[ "$dir" != "/" ]]; do
        if [[ -f "$dir/app/bootstrap.php" ]]; then
            echo "$dir"
            return 0
        fi
        dir="$(dirname "$dir")"
    done
    if [[ -f "/app/bootstrap.php" ]]; then
        echo "/"
        return 0
    fi
    return 1
}

find_magento_root() {
    local candidates=(
        "${MAGE_ROOT:-}"
        "$(pwd)"
        "$SCRIPT_DIR"
    )

    for candidate in "${candidates[@]}"; do
        [[ -z "$candidate" ]] && continue
        local normalized
        normalized="$(normalize_path "$candidate")"
        local root
        root="$(search_up_for_magento_root "$normalized" 2>/dev/null)" || continue
        echo "$root"
        return 0
    done

    echo "Error: Could not locate Magento root. Run from Magento root or set MAGE_ROOT." >&2
    exit 1
}

MAGENTO_ROOT="$(find_magento_root)"

# ---- locate MetadataTablesInterface.php -----------------------------------
INTERFACE_FILE="${MODULE_ROOT}/../m2-energetic-collector/src/Api/MetadataTablesInterface.php"
if [[ ! -f "$INTERFACE_FILE" ]]; then
    echo "Error: MetadataTablesInterface.php not found at: $INTERFACE_FILE" >&2
    exit 1
fi

# ---- extract table names from the PHP interface ---------------------------
TABLES=()
while IFS= read -r table; do
    TABLES+=("$table")
done < <(grep -oP "^\s+'(?!include_columns|exclude_columns)([a-z_0-9]+)'\s*=>\s*\[" "$INTERFACE_FILE" \
    | grep -oP "'\K[a-z_0-9]+" \
    | sort)

if [[ ${#TABLES[@]} -eq 0 ]]; then
    echo "Error: No table names found in $INTERFACE_FILE" >&2
    exit 1
fi

# ---- read DB credentials from app/etc/env.php via inline PHP ---------------
ENV_PHP="${MAGENTO_ROOT}/app/etc/env.php"
if [[ ! -f "$ENV_PHP" ]]; then
    echo "Error: env.php not found at: $ENV_PHP" >&2
    exit 1
fi

read_db_config() {
    php -r '
        $env = require $argv[1];
        $conn = $env["db"]["connection"]["default"];
        $prefix = $env["db"]["table_prefix"] ?? "";
        echo $conn["host"] . "\n"
           . $conn["dbname"] . "\n"
           . $conn["username"] . "\n"
           . $conn["password"] . "\n"
           . $prefix . "\n";
    ' "$ENV_PHP"
}

mapfile -t DB_CONFIG < <(read_db_config)
DB_HOST="${DB_HOST:-${DB_CONFIG[0]}}"
DB_NAME="${DB_NAME:-${DB_CONFIG[1]}}"
DB_USER="${DB_USER:-${DB_CONFIG[2]}}"
DB_PASS="${DB_PASS:-${DB_CONFIG[3]}}"
DB_PREFIX="${DB_PREFIX:-${DB_CONFIG[4]}}"
DB_PORT="${DB_PORT:-3306}"

# ---- verify mysql is available --------------------------------------------
if ! command -v mysql &>/dev/null; then
    echo "Error: 'mysql' client not found in PATH." >&2
    exit 1
fi

# ---- query row counts and display results ---------------------------------
echo "Magento root:    $MAGENTO_ROOT"
echo "Module root:     $MODULE_ROOT"
echo "DB:              $DB_USER@$DB_HOST:$DB_PORT/$DB_NAME (prefix: '${DB_PREFIX:-<none>}')"
echo "Min rows filter: > $MIN_ROWS"
echo ""

# Build a single query against information_schema for speed (one round-trip).
TABLE_LIST=""
for table in "${TABLES[@]}"; do
    full_table="${DB_PREFIX}${table}"
    if [[ -n "$TABLE_LIST" ]]; then
        TABLE_LIST="${TABLE_LIST},"
    fi
    TABLE_LIST="${TABLE_LIST}'${full_table}'"
done

QUERY="SELECT TABLE_NAME, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = '${DB_NAME}' AND TABLE_NAME IN (${TABLE_LIST}) ORDER BY TABLE_ROWS DESC;"

RESULT=$(mysql \
    --host="$DB_HOST" \
    --port="$DB_PORT" \
    --user="$DB_USER" \
    --password="$DB_PASS" \
    --batch \
    --skip-column-names \
    -e "$QUERY" \
    "$DB_NAME" 2>&1) || {
    echo "Error: Failed to query the database." >&2
    echo "  $RESULT" >&2
    echo "" >&2
    echo "Hint: If the DB host is a container name (e.g. 'db'), run this script" >&2
    echo "      inside the container, or override connection with env vars:" >&2
    echo "      DB_HOST=127.0.0.1 DB_PORT=3306 $0" >&2
    exit 1
}

# Filter and display results
FOUND=0
printf "%-50s %s\n" "TABLE" "ROW_COUNT"
printf "%-50s %s\n" "$(printf '%0.s-' {1..50})" "---------"

while IFS=$'\t' read -r table_name row_count; do
    [[ -z "$table_name" ]] && continue
    # row_count from information_schema can be NULL
    if [[ "$row_count" == "NULL" ]]; then
        row_count=0
    fi
    if [[ "$row_count" -gt "$MIN_ROWS" ]]; then
        printf "%-50s %s\n" "$table_name" "$row_count"
        FOUND=$((FOUND + 1))
    fi
done <<< "$RESULT"

echo ""
echo "Tables with more than $MIN_ROWS rows: $FOUND / ${#TABLES[@]} total metadata tables"
