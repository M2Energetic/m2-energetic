# Magento 2 Energetic

![Magento 2 Energetic](media/M2Energetic.png)

Magento 2 optimization operating at the SQL level.

Flat lists of SQL queries for a page view are parallelized, and the entire batch of parallelized queries is executed at the beginning of the request.

## Requirements

- PHP 7.1–8.5+
- Go and [Vegeta](https://github.com/tsenart/vegeta) — required to run the benchmark

## Compatibility

- Magento Open Source / Commerce 2.4.6–2.4.10+
- MageOS 3.0.0–4.0.0+
- Hyva
- [Opengento FrankenPHP](https://github.com/opengento/magento2-frankengento)
- [MageOS Labs module worker mode](https://github.com/mage-os-lab/module-worker-mode)

The PDP (product detail page) is currently supported. On a clean Magento installation, the optimization delivers a speed improvement of around 25 ms—roughly the time taken by regular queries during a Magento 2 PDP request.

The project includes an extensive benchmark script for evaluating the effectiveness of the optimization.

Much greater speed improvements, in the range of 130 ms+ are possible in feature-rich Magento projects with extensive functionality on product pages. This requires collecting samples of SQL query lists for the relevant pages and processing them into schedules. This capability is provided by the [`m2-energetic-collector` module](https://github.com/M2Energetic/m2-energetic-collector). This is also the case when you have DB table prefix set on your Magento 2 DB.

## Installation

From your Magento root directory, run:

```bash
composer require pcode/m2-energetic
bin/magento module:enable PCODE_M2Energetic
bin/magento setup:upgrade
bin/magento cache:flush
```

## Configuration

By default no specific configuration is required. If you want to change settings add the `energetic` array to the top level of `app/etc/env.php`. The example below shows the available settings and their defaults. Optional connection overrides and the API key are commented out.

```php
'energetic' => [
    // Enable or disable Energetic. Default: true.
    'enabled' => true,

    // Enable table blacklisting based on database writes. Default: true.
    'tables_blacklist_enabled' => true,

    // Select the schedule set to use. Default: 'default'
    // or 'custom' in case of schedule generated from custom samples
    'schedule_type' => 'default',

    // Optional API key for schedule-generation API integrations.
    // 'api_key' => 'replace-with-your-api-key',

    // Host and UDP port for trigger messages. Defaults: 127.0.0.1 and 9456.
    'trigger' => [
        'host' => '127.0.0.1',
        'port' => 9456,
    ],

    // TCP port for scheduler requests and response timeout in seconds.
    // Defaults: port 9456, wait_time 10.
    'tcp' => [
        'port' => 9456,
        'wait_time' => 10,
    ],

    // Missing scheduler-version reads tolerated before Energetic marks the
    // scheduler unavailable for the request. Default: 10.
    'max_version_empty_load_count' => 10,

    // HTML block names whose queries should be excluded from query logging.
    // Default: [].
    'exclude_blocks' => [],

    // Requester used for internal HTTP requests. Allowed: 'curl' or 'native'.
    // Default: 'curl'.
    'url_requester_mode' => 'curl',

    // Optional MySQL connection overrides for the scheduler. Unspecified
    // values use db/connection/default from Magento's env.php.
    'mysql' => [
        // Database server host (and optionally port, e.g. '127.0.0.1:3307').
        // 'host' => '127.0.0.1',
        // Database server port. Default: 3306, or the port in host if specified.
        // 'port' => 3306,
        // Database username.
        // 'username' => 'magento',
        // Database password.
        // 'password' => 'replace-with-your-database-password',
        // Database name.
        // 'dbname' => 'magento',
    ],

    // Optional Redis connection overrides for the scheduler. Unspecified
    // values use Magento's cache Redis connection settings.
    'cache_redis' => [
        // Redis host (or Unix socket path) for the cache connection.
        // Unix socket example: '/run/redis/redis.sock' with port 0.
        // 'host' => '127.0.0.1',
        // Redis port (use 0 with a Unix socket path).
        // 'port' => 6379,
        // Redis password; leave unset to use Magento's cache Redis password.
        // 'password' => 'replace-with-your-redis-password',
        // Redis logical database; leave unset to use Magento's configured index.
        // 'database' => 0,
    ],

    // Optional Redis connection overrides when Magento sessions use Redis.
    // Unspecified values use Magento's session Redis connection settings.
    'session_redis' => [
        // Redis host (or Unix socket path) for the session connection.
        // Unix socket example: '/run/redis/session.sock' with port 0.
        // 'host' => '127.0.0.1',
        // Redis port (use 0 with a Unix socket path).
        // 'port' => 6379,
        // Redis password; leave unset to use Magento's session Redis password.
        // 'password' => 'replace-with-your-redis-password',
        // Redis logical database; leave unset to use Magento's configured index.
        // 'database' => 2,
    ],

    // Optional session-files path override, used when session/save is 'files'.
    // Defaults to Magento's session/save_path, then Magento's session directory.
    'session_files' => [
        // 'save_path' => '/path/to/php/sessions',
    ],

    // Diagnostic logging options. Defaults are shown below.
    'log' => [
        // Log SQL queries executed without a cached result.
        'uncached_queries' => false,
        // When true, omit uncacheable queries from the uncached-query log.
        'uncached_queries_only_cacheable' => true,
        // Log SQL queries whose results were served from cache.
        'cached_queries' => false,
        // Log queries that did not find a matching cached result.
        'missed_queries' => false,
        // Log timing information related to the trigger and query execution.
        'trigger_time' => false,
        // Log Energetic execution and cache statistics.
        'stats' => false,
        // Include PHP backtraces in query logs.
        'enable_backtrace' => false,
        // Maximum number of backtrace frames to include. Default: 12.
        'backtrace_depth' => 12,
        // Write logs into separate per-session files/directories.
        'per_session' => false,
    ],

    // Add a 10-second pause after a trigger to aid debugging. Default: false.
    'debug' => [
        'wait_after_trigger' => false,
    ],
],
```

`mysql`, `cache_redis`, and `session_redis` values are optional connection overrides, not substitutes for Magento's base connection configuration. Unset values fall back to Magento's `db/connection/default`, cache Redis, or session Redis settings as appropriate. `session_redis` applies only when Magento uses Redis for PHP sessions. Keep credentials private and replace any example values before enabling an override. The `crypt/key` and `backend/frontName` values are read from Magento's standard top-level configuration, not from the `energetic` array.

The scheduler has a separate configuration file at `var/energetic/scheduler/config.toml`. The Magento module creates this file and initializes `crypt_key` from Magento's `crypt/key` during setup.

```toml
# Read by the Magento module. Controls whether Magento cron manages the
# scheduler process. Default: true.
enable_cron = true

# Maximum number of SQL queries executed concurrently. Default: 4.
pipeline_concurrency = 4
# Maximum number of materialized queries accepted for one pipeline. Default: 10000.
max_materialized_queries = 10000
# Per-pipeline execution limit. Use a Go duration string. Default: 10s.
max_execution_time = "10s"
# Lifetime of scheduler results cached in Redis. Use a Go duration string.
# Default: 100s. Set to "0s" to disable expiration.
redis_cache_lifetime = "100s"
# How often partial cache results are saved. Default: 20ms.
part_cache_save_interval = "20ms"

# UDP trigger listener. Default: 127.0.0.1:9456.
udp_listen_addr = "127.0.0.1:9456"
# Maximum UDP packet buffer size in bytes. Default: 65507.
udp_buffer_size = 65507
# TCP listener for scheduler requests. Default: 127.0.0.1:9456.
tcp_listen_addr = "127.0.0.1:9456"

# MySQL connection-pool settings. Defaults: 10 open, 1 idle connection,
# and a 5-second maximum idle time.
mysql_max_open_conns = 10
mysql_max_idle_conns = 1
mysql_conn_max_idle_time = "5s"
# Maximum time allowed for a request context. Default: 2m.
context_timeout = "2m"

# Reload schedules when their files change. Default: true.
enable_schedule_watch = true
# Enable routine scheduler log output. Default: false.
log_print = false

# Diagnostics; all options default to false and should remain disabled during
# normal operation unless you are investigating an issue.
debug_trace = false
debug_exit_after_pipeline = false
# Zero disables the time-based exit. Default: 0s.
debug_exit_after_time = "0s"
debug_skip_save_part_cache = false
debug_output_queries_yamls = false

# Restart the scheduler process when its binary or config changes. Default: enabled.
enable_autorestart = true
# Check for changes every 5 seconds by default.
autorestart_interval = "5s"

# Required by the Go scheduler. Module setup writes a 64-character hex key here.
crypt_key = "<generated-64-character-hex-key>"
```

The durations use Go duration syntax (for example, `"10s"`, `"20ms"`, or `"2m"`). The scheduler also accepts environment-variable overrides prefixed with `M2ENERGETIC_SCHEDULER_` (for example, `M2ENERGETIC_SCHEDULER_PIPELINE_CONCURRENCY`). `enable_cron` is read by the Magento module; the other listed options are scheduler settings.

## Scheduler component

The scheduler is a separate, long-running process packaged with M2Energetic as a platform-specific binary. Magento cron manages its lifecycle, so it stays available between storefront requests rather than being launched for each request.

For a supported page request, the Energetic module sends the scheduler an encrypted UDP trigger with the request context. The scheduler selects the corresponding schedule and runs its SQL queries concurrently against Magento's MySQL database, then publishes the results to Redis. While Magento renders the page, the module looks up query results in Redis. If a result is not available, Magento executes that query against MySQL as usual.

```text
Magento 2 (Energetic module)
  ├── encrypted UDP trigger ──> Scheduler (long-running process)
  │                               ├── executes scheduled SQL ──> MySQL
  │                               └── publishes results ───────> Redis
  ├── reads scheduled results <───────────────────────────────── Redis
  └── cache miss: executes query ───────────────────────────────> MySQL
```

Magento and the scheduler need access to the same MySQL database and Redis service. In addition to UDP triggers, the scheduler listens for TCP messages on its configured TCP address for request/response operations.

## Benchmarking

For reliable results, run the benchmark on a quiet machine with no CPU-intensive tasks and low I/O activity.

Run both commands from the Magento root. First, generate the Vegeta target files from previously collected samples. `max-urls` is the positive maximum number of product URLs to generate per product type per store. Then run the benchmark using those target files:

```bash
php vendor/pcode/m2-energetic/tests/benchmark/generate_targets_files.php <max-urls>
```

```bash
php vendor/pcode/m2-energetic/tests/benchmark/run_benchmark.php
```

The benchmark requires the Vegeta CLI (`attack`, `report`, and `encode`) and system `curl`. The CI benchmark uses Vegeta `12.12.0`. To install that pinned release on Linux x86_64 into `~/.local/bin`:

```bash
VEGETA_VERSION=12.12.0
VEGETA_ARCHIVE="vegeta_${VEGETA_VERSION}_linux_amd64.tar.gz"
VEGETA_ARCHIVE_PATH="$HOME/.cache/$VEGETA_ARCHIVE"
VEGETA_URL="https://github.com/tsenart/vegeta/releases/download/v${VEGETA_VERSION}/${VEGETA_ARCHIVE}"
VEGETA_SHA256=e7ce26c8fa4b9e1a3668aa7f82a4d77fca6a6d955f8dd5e843816115cc568450

mkdir -p "$HOME/.cache" "$HOME/.local/bin"
curl --fail --location "$VEGETA_URL" --output "$VEGETA_ARCHIVE_PATH"
printf '%s  %s\n' "$VEGETA_SHA256" "$VEGETA_ARCHIVE_PATH" | sha256sum --check
tar -xzf "$VEGETA_ARCHIVE_PATH" -C "$HOME/.local/bin" vegeta
export PATH="$HOME/.local/bin:$PATH"
vegeta -version
```

On macOS, install Vegeta with Homebrew:

```bash
brew install vegeta
```
