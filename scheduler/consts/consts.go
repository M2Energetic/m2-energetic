package consts

import "time"

const (
	Concurrency           = 4
	MaxExecutionTime      = 5 * time.Second
	RedisCacheTag         = "m2nrgtc"
	RedisCacheLifetimeSec = 100

	PartDataKeySuffix        = "part_data"
	PartDataVersionKeySuffix = "part_data_version"
	NoMoreDataKey            = "__no_more_data__"

	// setting this too high may cause 'is_scheduler_off'
	// detection to be too sensitive
	PartCacheSaveInterval = 20 * time.Millisecond

	UdpBufferSize        = 65507
	MysqlMaxOpenConns    = 10
	MysqlMaxIdleConns    = 1
	MysqlConnMaxIdleTime = 5 * time.Second
	CachedFalse          = "__CACHED_FALSE__"
	ContextDeadline      = 2 * time.Minute
	EnableScheduleWatch  = false

	LogPrint                = false
	DebugTrace              = false // if enabled also set DebugExitAfterTime to non-zero value to limit trace duration
	DebugExitAfterPipeline  = false
	DebugExitAfterTime      = 0 * time.Second // set 0 to disable
	DebugSkipSavePartCache  = false
	DebugOutputQueriesYamls = false
)

var SupportedFullActionNames = []string{"catalog_product_view"}
