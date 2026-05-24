package consts

import "time"

const (
	CONCURRENCY              = 4
	MAX_EXECUTION_TIME       = 5 * time.Second
	REDIS_CACHE_TAG          = "m2nrgtc"
	REDIS_CACHE_LIFETIME_SEC = 100

	PART_DATA_KEY_SUFFIX         = "part_data"
	PART_DATA_VERSION_KEY_SUFFIX = "part_data_version"
	NO_MORE_DATA_KEY             = "__no_more_data__"

	// setting this too high may cause 'is_scheduler_off'
	// detection to be too sensitive
	PART_CACHE_SAVE_INTERVAL = 20 * time.Millisecond

	UDP_BUFFER_SIZE          = 65507
	MYSQL_MAX_OPEN_CONNS     = 10
	MYSQL_MAX_IDLE_CONNS     = 1
	MYSQL_CONN_MAX_IDLE_TIME = 5 * time.Second
	CACHED_FALSE             = "__CACHED_FALSE__"
	CONTEXT_DEADLINE         = 2 * time.Minute

	LOG_PRINT                  = false
	DEBUG_TRACE                = false // if enabled also set DEBUG_EXIT_AFTER_TIME to non-zero value to limit trace duration
	DEBUG_EXIT_AFTER_PIPELINE  = false
	DEBUG_EXIT_AFTER_TIME      = 0 * time.Second // set 0 to disable
	DEBUG_SKIP_SAVE_PART_CACHE = false
	DEBUG_OUTPUT_QUERIES_YAMLS = false
)

var SUPPORTED_FULL_ACTION_NAMES = []string{"catalog_product_view"}
